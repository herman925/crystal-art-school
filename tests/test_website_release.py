import json
import os
from pathlib import Path
import sys
import tarfile
import tempfile
import unittest
from unittest.mock import patch

TOOLS = Path(__file__).resolve().parents[1] / "tools/website-release"
sys.path.insert(0, str(TOOLS))
import observe
import package


class ReleaseTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        previous = Path.cwd()
        os.chdir(self.temp.name)
        self.addCleanup(os.chdir, previous)
        package.git("init", "-q")
        package.git("config", "user.name", "Fixture")
        package.git("config", "user.email", "fixture@example.test")
        self.code = package.THEME + "example.php"
        self.extra = package.THEME + "extra.js"
        self.write(self.code, "<?php /* old */\n")
        self.write(package.VIDEO, "<?php /* git */\n")
        self.write(package.HERO, "<?php /* hero */\n")
        self.write(package.RECIPE, "# fixture\n")
        base = self.commit()
        pins = patch.multiple(package, VENDOR_REV=base, FORM_HASH=package.digest(b"form"))
        pins.start()
        self.addCleanup(pins.stop)
        self.policy = json.loads((TOOLS / "policy.json").read_text())
        self.policy["baseline"] = base
        self.allow([self.code])
        self.policy_sha = self.commit()

    def write(self, path, data):
        path = Path(path)
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(data)

    def commit(self):
        package.git("add", "-A")
        package.git("commit", "-qm", "fixture")
        return package.git("rev-parse", "HEAD").decode().strip()

    def allow(self, paths):
        self.write(package.HERE + "policy.json", json.dumps(self.policy))
        self.write(package.HERE + "raw-paths.txt", "".join(p + "\n" for p in sorted([*paths, package.HERO, package.VIDEO])))

    def plan(self, target=None):
        return package.plan(self.policy_sha, target or self.policy_sha, b"form")

    def test_identical_and_reviewed_changes(self):
        manifest, expected, payload = self.plan()
        self.assertEqual({r["action"] for r in manifest["files"].values()}, {"keep"})
        self.assertEqual(set(payload), {self.code, package.FORM, package.HERO, package.VIDEO})
        self.assertEqual(len(expected), 17)
        self.write(self.code, "<?php /* new */\n")
        self.write(self.extra, "const fresh = 1;\n")
        self.allow([self.code, self.extra])
        self.policy_sha = self.commit()
        self.write(self.extra, "UNCOMMITTED")
        manifest, expected, payload = self.plan()
        self.assertEqual(manifest["files"][self.code], {
            "source": "git", "action": "replace", "old": package.digest(b"<?php /* old */\n"),
            "new": package.digest(b"<?php /* new */\n")})
        self.assertEqual(manifest["files"][self.extra]["action"], "create")
        self.assertIsNone(manifest["files"][self.extra]["old"])
        self.assertNotIn(self.extra, expected)
        self.assertEqual(payload[self.extra], b"const fresh = 1;\n")
        stage = Path("scratch")
        stage.mkdir()
        archive = package.archive(manifest, payload, stage)
        self.assertEqual(archive, package.archive(manifest, payload, stage))
        with tarfile.open(stage / "release.tar") as tar:
            self.assertEqual(set(tar.getnames()), {"manifest.json", *("files/" + p for p in payload)})
            self.assertEqual(json.load(tar.extractfile("manifest.json")), manifest)
            for name, row in manifest["files"].items():
                self.assertEqual(package.digest(tar.extractfile("files/" + name).read()), row["new"])

    def test_drift_stops_preflight(self):
        manifest, expected, _ = self.plan()
        for path in [self.code, package.FORM, package.HERO, package.VIDEO, *self.policy["tutor_patch_postimages"],
                     *self.policy["tutor_dependencies"], self.extra]:
            with self.subTest(path=path), self.assertRaisesRegex(ValueError, "inventory drift"):
                package.compare(expected, {**expected, path: "0" * 64}, "inventory drift")
        del expected[self.code]
        with self.assertRaisesRegex(ValueError, "inventory drift"):
            package.compare(self.plan()[1], expected, "inventory drift")
        with self.assertRaisesRegex(ValueError, "environment drift"):
            package.compare(manifest["environment"], {**manifest["environment"], "wordpress": "other"},
                            "environment drift")

    def test_outside_allowlist(self):
        self.write(self.extra, "surprise")
        with self.assertRaisesRegex(ValueError, "candidate scope"):
            self.plan(self.commit())
        private = "wp-content/uploads/photo"
        self.write(private, "fixture")
        self.allow([self.code, self.extra, private])
        self.policy_sha = self.commit()
        with self.assertRaisesRegex(ValueError, "outside website scope"):
            self.plan()

    def test_deletion_even_with_manifest_edit(self):
        Path(self.code).unlink()
        self.allow([])
        self.policy_sha = self.commit()
        with self.assertRaisesRegex(ValueError, "implicit deletions"):
            self.plan()

    def test_protected_git_files_require_baseline_bytes(self):
        for path in (package.HERO, package.VIDEO):
            original = Path(path).read_text()
            self.write(path, "<?php /* different */")
            with self.subTest(path=path), self.assertRaisesRegex(ValueError, "protected file change"):
                self.plan(self.commit())
            self.write(path, original)
        extra_mu = package.ROOTS[2] + "extra.php"
        self.write(extra_mu, "<?php")
        self.allow([self.code, extra_mu])
        self.policy_sha = self.commit()
        with self.assertRaisesRegex(ValueError, "protected file change"):
            self.plan()

    def test_changed_patch_and_symbolic_target_refused(self):
        self.write(package.RECIPE, "changed")
        with self.assertRaisesRegex(ValueError, "vendor inventory changed"):
            self.plan(self.commit())
        self.write(package.RECIPE, "# fixture\n")
        Path(self.extra).symlink_to(self.code)
        with self.assertRaisesRegex(ValueError, "unsupported Git mode"):
            self.plan(self.commit())
        with self.assertRaisesRegex(ValueError, "immutable commit"):
            package.commit("HEAD")

    def test_scoped_observer_requires_regular_files(self):
        for root in observe.ROOTS:
            Path(root).mkdir(parents=True, exist_ok=True)
        paths = [self.code, self.extra, package.VIDEO, package.HERO]
        mu = Path(observe.ROOTS[2])
        mu.chmod(0o755)
        with self.assertRaisesRegex(ValueError, "expected 0555"):
            observe.inventory(paths)
        mu.chmod(0o555)
        self.addCleanup(mu.chmod, 0o755)
        self.assertNotIn(self.extra, observe.inventory(paths))
        self.write(self.extra, "unexpected")
        with self.assertRaisesRegex(ValueError, "unrecognized path"):
            observe.inventory([self.code, package.VIDEO, package.HERO])
        Path(self.extra).unlink()
        Path(self.extra).symlink_to(Path(self.code).resolve())
        with self.assertRaisesRegex(ValueError, "symlink"):
            observe.inventory(paths)


if __name__ == "__main__":
    unittest.main()
