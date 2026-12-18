"""Derive a fixed release from an authenticated standard main push."""
import argparse
import json
from pathlib import Path
import subprocess
import sys
import tarfile
from tempfile import TemporaryDirectory

import install
import package


def derive(revision, source, policy, stage):
    base = package.commit(policy['baseline'])
    package.git('merge-base', '--is-ancestor', base, revision)
    owned = {p: package.digest(package.blob(oid)) for p, oid in package.tree(base).items()}
    owned[package.FORM] = package.FORM_HASH
    package.require(install.owned_digest(owned) == policy['owned_sha256'], 'wrong installed baseline')
    wanted = {**owned, **{row['path']: row['new'] for row in policy['changes']}}
    files, payload = {}, {}
    with tarfile.open(source, 'r:') as tar:
        manifest = install.load(tar.extractfile('manifest.json').read())
        package.require(manifest['candidate'] == manifest['policy_commit'] == revision and
                        'profile' not in manifest and 'scope' not in manifest, 'not a standard main artifact')
        package.compare(wanted, {p: row['new'] for p, row in manifest['files'].items()},
                        'main owned bytes differ from the exact reviewed delta')
        for row in policy['changes']:
            path, old, new = row['path'], row['old'], row['new']
            data = tar.extractfile('files/' + path).read()
            package.require(owned.get(path) == old and package.digest(data) == new, 'release row differs')
            payload[path] = data
            files[path] = dict(old=old, new=new, source='git', action='create' if old is None else 'replace')
    manifest = dict(policy, format=1, policy_commit=revision, candidate=revision, files=files, owned=owned,
                    source_artifact_sha256=package.digest(source.read_bytes()))
    return package.archive(manifest, payload, stage)


def main(scope=install.IMAGE_HELP_SCOPE, entry="image_help.py", stem="image-help"):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--commit', required=True)
    parser.add_argument('--run', required=True, type=int)
    parser.add_argument('--attempt', required=True, type=int)
    parser.add_argument('--template', required=True, type=Path)
    parser.add_argument('--output', required=True, type=Path)
    args = parser.parse_args()
    revision = package.commit(args.commit)
    tools = Path(__file__).resolve().parent
    for name in dict.fromkeys((entry, 'image_help.py', 'fetch_main.py', 'package.py',
                               'install.py', 'observe.py', install.FIXED_POLICIES[scope])):
        package.require((tools / name).read_bytes() == package.blob(f'{revision}:{package.HERE}{name}'),
                        f'operator input differs from authenticated revision: {name}')
    policy_bytes = (tools / install.FIXED_POLICIES[scope]).read_bytes()
    policy = install.load(policy_bytes)
    args.output.mkdir(mode=0o700)
    subprocess.run([sys.executable, '-B', tools / 'fetch_main.py', '--commit', revision, '--run', str(args.run),
                    '--attempt', str(args.attempt), '--template', args.template,
                    '--output', args.output / 'verified-main'], check=True)
    with TemporaryDirectory(dir=args.output) as temp:
        stage = Path(temp)
        archive = stage / (stem + '.tar')
        data = derive(revision, args.output / 'verified-main/website.tar', policy, stage)
        archive.write_bytes(data)
        plan = dict(scope=scope, candidate=revision, artifact_sha256=package.digest(data),
                    changes=policy['changes'], site=None, approval='', scope_policy_sha256=package.digest(policy_bytes))
        environment, before, _ = install.inputs(archive.resolve(), plan, tools)
        archive.rename(args.output / archive.name)
    (args.output / 'plan-template.json').write_text(json.dumps(plan, indent=2) + '\n')
    (args.output / 'expected.json').write_text(json.dumps(dict(environment=environment, sha256=before,
        absent=[r['path'] for r in plan['changes'] if r['old'] is None]), indent=2, sort_keys=True) + '\n')


if __name__ == '__main__':
    try:
        main()
    except (OSError, ValueError, KeyError, subprocess.CalledProcessError, tarfile.TarError) as exc:
        sys.exit(f'Image help preparation refused: {exc}')
