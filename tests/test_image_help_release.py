"""Filesystem unit tests for the fixed scope; no WordPress, GitHub, or live host."""
import json
from pathlib import Path
import sys
import tarfile
from tempfile import TemporaryDirectory
import unittest
from unittest.mock import patch

REPO = Path(__file__).resolve().parents[1]
TOOLS = REPO / 'tools/website-release'
sys.path.insert(0, str(TOOLS))
import image_help
import install
import package


class FixedScopeFixture:
    scope = install.IMAGE_HELP_SCOPE
    member_count = 11

    def candidate_bytes(self, path):
        return package.blob('d913c3639acd331989ef9b71e75ecd11ed3c4647:' + path)

    def setUp(self):
        temp = TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.home = Path(temp.name)
        self.root = self.home / 'domains/crystalau.com/public_html'
        self.policy = install.load((TOOLS / install.FIXED_POLICIES[self.scope]).read_bytes())
        self.base = self.policy['baseline']
        self.owned = {p: package.blob(oid) for p, oid in package.tree(self.base).items()}
        # Only the generated form and external dependency bytes are substituted in this filesystem double.
        self.owned[package.FORM] = b'<?php /* synthetic form */'
        form = package.digest(self.owned[package.FORM])
        patcher = patch.object(package, 'FORM_HASH', form)
        patcher.start()
        self.addCleanup(patcher.stop)
        owned = {p: package.digest(b) for p, b in self.owned.items()}
        self.policy.update(owned_sha256=install.owned_digest(owned))
        dep = {p: p.encode() for p in self.policy['dependencies']}
        self.policy['dependencies'] = {p: package.digest(b) for p, b in dep.items()}
        self.tools = self.home / 'tools'
        self.tools.mkdir()
        (self.tools / install.FIXED_POLICIES[self.scope]).write_text(json.dumps(self.policy))
        for p, data in {**self.owned, **dep}.items():
            path = self.root / p
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(data)
        mu = self.root / package.ROOTS[2]
        mu.chmod(0o555)
        self.addCleanup(mu.chmod, 0o755)
        patcher = patch.object(install.observe, 'environment', return_value=self.policy['environment'])
        patcher.start()
        self.addCleanup(patcher.stop)
        self.payload = {r['path']: self.candidate_bytes(r['path']) for r in self.policy['changes']}
        self.candidate = {**self.owned, **self.payload}
        self.manifest = dict(candidate=self.base, policy_commit=self.base,
                             files={p: dict(new=package.digest(b)) for p, b in self.candidate.items()})
        self.source = self.home / 'source.tar'
        self.source.write_bytes(package.archive(self.manifest, self.candidate, self.home))
        self.archive = self.home / 'image-help.tar'
        self.archive.write_bytes(image_help.derive(self.base, self.source, self.policy, self.home))
        self.create = next(r['path'] for r in self.policy['changes'] if r['old'] is None)
        self.plan = dict(scope=self.scope, candidate=self.base, site=install.site_id(self.root),
                         approval='unit fixture only', artifact_sha256=package.digest(self.archive.read_bytes()),
                         changes=self.policy['changes'], scope_policy_sha256=package.digest((self.tools / install.FIXED_POLICIES[self.scope]).read_bytes()))

    def invoke(self, action):
        plan = json.dumps(self.plan).encode()
        return install.operate(action, self.home, self.tools, plan, action + ':' + package.digest(plan),
                               self.archive if action == 'install' else None)

    def test_exact_delta_and_restoration(self):
        with tarfile.open(self.archive) as tar:
            self.assertEqual(len(tar.getnames()), self.member_count)
        self.assertEqual(self.invoke('install')['phase'], 'installed')
        self.assertTrue(all((self.root / p).read_bytes() == data for p, data in self.payload.items()))
        self.assertEqual(self.invoke('rollback')['phase'], 'rolled-back')
        self.assertTrue(all((self.root / p).read_bytes() == data for p, data in self.owned.items()))
        self.assertFalse(any((self.root / p).exists() for p in self.payload.keys() - self.owned.keys()))

    def test_non_absent_create_and_keep_drift_are_refused(self):
        target = self.root / self.create
        target.write_bytes(b'not absent')
        with self.assertRaisesRegex(ValueError, 'inventory drift'):
            self.invoke('install')
        self.assertEqual(target.read_bytes(), b'not absent')
        target.unlink()
        keep = self.root / package.VIDEO
        keep.write_bytes(b'drift')
        with self.assertRaisesRegex(ValueError, 'inventory drift'):
            self.invoke('install')
        self.assertFalse(target.exists())

    def test_rollback_refuses_other_inode_even_at_same_hash(self):
        self.invoke('install')
        target = self.root / self.create
        target.unlink()
        target.write_bytes(self.payload[self.create])
        with self.assertRaisesRegex(ValueError, 'rollback identity differs'):
            self.invoke('rollback')
        self.assertTrue(target.exists())

    def test_derivation_rejects_unrelated_owned_drift(self):
        self.manifest['files'][package.VIDEO]['new'] = '0' * 64
        self.source.write_bytes(package.archive(self.manifest, self.candidate, self.home))
        with self.assertRaisesRegex(ValueError, 'exact reviewed delta'):
            image_help.derive(self.base, self.source, self.policy, self.home)


class ImageHelpRelease(FixedScopeFixture, unittest.TestCase):
    def test_selectable_minified_dependencies_are_required(self):
        paths = [
            'wp-content/plugins/elementor/assets/js/editor.min.js',
            *['wp-content/plugins/elementor/assets/js/packages/{0}/{0}.min.js'.format(name)
              for name in ('editor-controls', 'editor-panels', 'ui')],
            'wp-includes/js/dist/editor.min.js',
            'wp-includes/js/dist/block-editor.min.js',
        ]
        for path in paths:
            with self.subTest(path=path):
                self.assertIn(path, self.policy['dependencies'])
                self.assertIn(path.replace('.min.js', '.js'), self.policy['dependencies'])
                target = self.root / path
                original = target.read_bytes()
                target.write_bytes(b'drift')
                with self.assertRaisesRegex(ValueError, 'inventory drift'):
                    self.invoke('install')
                self.assertFalse((self.root / self.create).exists())
                target.write_bytes(original)
        self.assertEqual(self.invoke('install')['phase'], 'installed')
        target = self.root / paths[-1]
        original = target.read_bytes()
        target.write_bytes(b'drift')
        with self.assertRaisesRegex(ValueError, 'inventory drift'):
            self.invoke('rollback')
        self.assertTrue((self.root / self.create).exists())
        target.write_bytes(original)
        self.assertEqual(self.invoke('rollback')['phase'], 'rolled-back')

class CaptionsRelease(FixedScopeFixture, unittest.TestCase):
    scope = install.CAPTIONS_SCOPE
    member_count = 10

    def candidate_bytes(self, path):
        return package.blob('87ff5b82fe1f2bb4d86295212ab1cef1df085584:' + path)

    def test_loader_before_new_callers_and_after_new_module(self):
        self.assertEqual([r['path'] for r in self.plan['changes']], install.CAPTIONS_PATHS)
        self.plan['changes'][1], self.plan['changes'][2] = self.plan['changes'][2], self.plan['changes'][1]
        # Even a locally re-generated matching archive/policy cannot reorder the fixed paths.
        self.policy['changes'] = self.plan['changes']
        policy_file = self.tools / install.FIXED_POLICIES[self.scope]
        policy_file.write_text(json.dumps(self.policy))
        self.plan['scope_policy_sha256'] = package.digest(policy_file.read_bytes())
        self.archive.write_bytes(image_help.derive(self.base, self.source, self.policy, self.home))
        self.plan['artifact_sha256'] = package.digest(self.archive.read_bytes())
        with self.assertRaisesRegex(ValueError, 'then loader'):
            self.invoke('install')
        self.assertFalse((self.root / self.create).exists())


if __name__ == '__main__':
    unittest.main()
