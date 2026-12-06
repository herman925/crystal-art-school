"""Derive the fixed Tutor Exit delta from the standard verified main-push artifact."""
import argparse
import json
from pathlib import Path
import subprocess
import sys
import tarfile
from tempfile import TemporaryDirectory

import install
import package


def derive(revision, source, policy, temp):
    package.git("merge-base", "--is-ancestor", package.commit(policy["baseline"]), revision)
    owned = {p: package.digest(package.blob(oid)) for p, oid in package.tree(policy["baseline"]).items()}
    owned[package.FORM] = package.FORM_HASH
    row = package.TUTOR_EXIT_CHANGE
    path = row["path"]
    with tarfile.open(source, "r:") as tar:
        manifest = install.load(tar.extractfile("manifest.json").read())
        package.require(manifest["candidate"] == manifest["policy_commit"] == revision and
                        "profile" not in manifest and "scope" not in manifest, "not the standard main artifact")
        content = tar.extractfile("files/" + path).read()
    package.require(owned.get(path) == row["old"] and package.digest(content) == row["new"],
                    "reviewed Tutor Exit preimage or candidate differs")
    files = {path: dict(old=row["old"], new=row["new"], source="git", action="replace")}
    delta = dict(policy, format=1, policy_commit=revision, candidate=revision, files=files, owned=owned,
                 source_artifact_sha256=package.digest(source.read_bytes()))
    return package.archive(delta, {path: content}, temp)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--commit", required=True)
    parser.add_argument("--run", type=int, required=True)
    parser.add_argument("--attempt", type=int, required=True)
    parser.add_argument("--template", type=Path, required=True)
    parser.add_argument("--output", type=Path, required=True)
    args = parser.parse_args()
    revision = package.commit(args.commit)
    tools = Path(__file__).resolve().parent
    for name in ("tutor_exit.py", "fetch_main.py", "package.py", "install.py", "observe.py", "tutor-exit-policy.json"):
        package.require((tools / name).read_bytes() == package.blob(f"{revision}:{package.HERE}{name}"),
                        f"operator tool differs from authenticated revision: {name}")
    package.require(package.digest(package.blob(f"{revision}:tests/test_builder_hub_return.php")) ==
                    "f7a24427ad4df1ad401715d5422520cd82eb63928ea8a729981f64b61a280b8d",
                    "reviewed Tutor Exit source test differs")
    policy = install.load((tools / "tutor-exit-policy.json").read_bytes())
    args.output.mkdir(mode=0o700)
    subprocess.run([sys.executable, "-B", tools / "fetch_main.py", "--commit", revision,
                    "--run", str(args.run), "--attempt", str(args.attempt), "--template", args.template,
                    "--output", args.output / "verified-main"], check=True)
    with TemporaryDirectory(dir=args.output) as scratch:
        stage = Path(scratch)
        archive = stage / "tutor-exit.tar"
        data = derive(revision, args.output / "verified-main/website.tar", policy, stage)
        archive.write_bytes(data)
        plan = dict(scope=package.TUTOR_EXIT_SCOPE, candidate=revision, artifact_sha256=package.digest(data),
                    changes=[package.TUTOR_EXIT_CHANGE], site=None, approval="")
        _, expected, _ = install.inputs(archive.resolve(), plan, tools)
        archive.rename(args.output / archive.name)
    (args.output / "plan-template.json").write_text(json.dumps(plan, indent=2) + "\n")
    (args.output / "expected.json").write_text(json.dumps(dict(environment=policy["environment"],
                                                              sha256=expected), indent=2, sort_keys=True) + "\n")


if __name__ == "__main__":
    try:
        main()
    except (OSError, ValueError, KeyError, subprocess.CalledProcessError, tarfile.TarError) as exc:
        sys.exit(f"Tutor Exit release preparation refused: {exc}")
