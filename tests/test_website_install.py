"""Exercise the host consumer with disposable synthetic Git commits and document roots."""
import copy
import fcntl
import json
import os
from pathlib import Path
import signal
import sys
import tarfile
import tempfile
import unittest
from unittest.mock import patch

TOOLS = Path(__file__).resolve().parents[1] / "tools/website-release"
sys.path.insert(0, str(TOOLS))
import install
import package

ASSET = package.THEME + "js/example.js"
MODULE = package.THEME + "inc/example.php"
LOADER = package.THEME + "functions.php"
FORM = b"<?php /* synthetic account template */"


def put(base, name, data):
    p = base / name
    p.parent.mkdir(parents=True, exist_ok=True)
    p.write_bytes(data)


class WebsiteInstallTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.home = Path(tmp.name)
        self.root = self.home / "domains/crystalau.com/public_html"
        self.state = self.home / ".crystal-website-releases"
        repo = self.home / "repo"
        repo.mkdir()
        self.addCleanup(os.chdir, Path.cwd())
        os.chdir(repo)
        package.git("init", "-q")
        package.git("config", "user.email", "fixture@example.test")
        package.git("config", "user.name", "fixture")
        self.tools = repo / package.HERE
        self.tools.mkdir(parents=True)
        self.archive = self.home / "release.tar"
        self.before = {ASSET: b"/* old asset */", LOADER: b"<?php /* old loader */",
                       package.VIDEO: b"<?php /* expected Git comments */"}
        for path, data in self.before.items():
            put(repo, path, data)
            put(self.root, path, data)
        put(repo, package.RECIPE, b"# synthetic recipe")
        self.base = self.commit()
        pins = patch.multiple(package, VENDOR_REV=self.base, FORM_HASH=package.digest(FORM))
        pins.start()
        self.addCleanup(pins.stop)
        for root in package.ROOTS:
            (self.root / root).mkdir(parents=True, exist_ok=True)
        policy = json.loads((TOOLS / "policy.json").read_text())
        self.environment = policy["environment"]
        wp = patch.object(install.observe, "environment", return_value=self.environment)
        self.wp = wp.start()
        self.addCleanup(wp.stop)
        policy["baseline"] = self.base
        for path, rule in policy["exceptions"].items():
            host = b"fixture host " + path.encode()
            put(self.root, path, host)
            rule.update(decision="preserve-exact", installed=package.digest(host))
        policy["exceptions"][package.VIDEO]["git"] = package.digest(self.before[package.VIDEO])
        for group in ["tutor_dependencies", "tutor_patch_postimages"]:
            for path in policy[group]:
                value = b"fixture dependency " + path.encode()
                put(self.root, path, value)
                policy[group][path] = package.digest(value)
        put(self.root, package.FORM, FORM)
        self.policy = policy
        self.policy_file = self.tools / "policy.json"
        self.policy_file.write_text(json.dumps(policy))
        self.after = {ASSET: b"/* new asset */", MODULE: b"<?php /* new module */",
                      LOADER: b"<?php require __DIR__ . '/inc/example.php';"}
        for path, data in self.after.items():
            put(repo, path, data)
        (self.tools / "raw-paths.txt").write_text("\n".join(sorted(self.after)) + "\n")
        sha = self.commit()
        self.manifest, _, self.payload = package.plan(sha, sha, FORM)
        self.make_archive()
        (self.root / ASSET).chmod(0o640)
        put(self.root, "wp-content/uploads/untouched", b"unrelated fixture")

    def commit(self):
        package.git("add", "-A")
        package.git("commit", "-qm", "fixture")
        return package.git("rev-parse", "HEAD").decode().strip()

    def make_archive(self):
        data = package.archive(self.manifest, self.payload, self.home)
        self.plan = package.operator_plan(self.manifest, package.digest(data))
        self.plan.update(approval="synthetic approval only", site=install.site_id(self.root))

    def invoke(self, action, plan=None, authorization=True):
        content = json.dumps(self.plan if plan is None else plan).encode()
        key = package.digest(content)
        return install.operate(action, self.home, self.tools, content,
                               (action + ":" + key) if authorization else None,
                               self.archive if action == "install" else None)

    def receipt(self):
        return self.state / package.digest(json.dumps(self.plan).encode())

    def baseline(self):
        self.assertEqual((self.root / ASSET).read_bytes(), self.before[ASSET])
        self.assertEqual((self.root / LOADER).read_bytes(), self.before[LOADER])
        self.assertFalse((self.root / MODULE).exists())
        self.assertEqual((self.root / package.FORM).read_bytes(), FORM)
        self.assertEqual((self.root / "wp-content/uploads/untouched").read_bytes(), b"unrelated fixture")

    def test_serial_install_scoped_backup_and_reverse_rollback(self):
        sequence = []
        replace = install.replace_from

        def record(anchor, parent, name, exclusive):
            sequence.append(name)
            if name == Path(LOADER).name:
                self.assertTrue((self.root / MODULE).is_file())
            replace(anchor, parent, name, exclusive)

        with patch.object(install, "replace_from", record):
            result = self.invoke("install")
            self.assertEqual(result["phase"], "installed")
            self.assertEqual(set(result["paths"].values()), {"owned"})
            for p, data in self.after.items():
                self.assertEqual((self.root / p).read_bytes(), data)
            receipt = self.receipt()
            self.assertEqual(sorted(p.name for p in receipt.glob("backup-*")), ["backup-0", "backup-2"])
            self.assertEqual((receipt / "backup-0").read_bytes(), self.before[ASSET])
            self.assertEqual((self.root / ASSET).stat().st_mode & 0o777, 0o640)
            self.assertEqual(json.loads((receipt / "approval.json").read_text()), self.plan)
            with self.assertRaisesRegex(ValueError, "receipt exists"):
                self.invoke("install")
            self.assertEqual(self.invoke("rollback")["phase"], "rolled-back")
        self.assertEqual(sequence, ["example.js", "example.php", "functions.php", "functions.php", "example.js"])
        self.baseline()
        journal = receipt / "journal.json"
        unchanged = journal.stat().st_mtime_ns
        self.assertEqual(self.invoke("rollback"), self.invoke("status"))
        self.assertEqual(journal.stat().st_mtime_ns, unchanged)

    def test_noop_preserves_target_identity(self):
        for p in self.after:
            put(self.root, p, self.payload[p])
        self.policy["baseline"] = self.manifest["candidate"]
        self.policy_file.write_text(json.dumps(self.policy))
        sha = self.commit()
        self.manifest, _, self.payload = package.plan(sha, sha, FORM)
        self.make_archive()
        original = install.stamp(self.root / LOADER)
        self.assertEqual(self.invoke("install")["paths"], {})
        self.assertFalse(list(self.receipt().glob("backup-*")))
        self.assertEqual(original, install.stamp(self.root / LOADER))

    def test_approval_artifact_and_order(self):
        with self.assertRaisesRegex(ValueError, "explicit install authorization"):
            self.invoke("install", authorization=False)
        cases = [
            (dict(approval=""), "approval reference"),
            (dict(candidate="a"*40), "foreign artifact revision"),
            (dict(site=[]), "approved host"),
            (dict(artifact_sha256="0"*64), "artifact digest"),
            (dict(changes=self.plan["changes"][:-1]), "change set"),
            (dict(changes=list(reversed(self.plan["changes"]))), "dependencies before"),
        ]
        for field, error in cases:
            with self.subTest(error=error), self.assertRaisesRegex(ValueError, error):
                self.invoke("install", {**self.plan, **field})
        changed = copy.deepcopy(self.plan)
        changed["changes"][0]["old"] = "0"*64
        with self.assertRaisesRegex(ValueError, "pre/postimage mismatch"):
            self.invoke("install", changed)
        for name in [package.THEME + "../foreign", package.HERO, package.VIDEO, package.FORM]:
            changed["changes"][0]["path"] = name
            with self.assertRaisesRegex(ValueError, "unsafe change"):
                self.invoke("install", changed)
        self.baseline()

    def test_archive_and_filesystem_links(self):
        original = self.archive.read_bytes()
        for name, kind in [("../foreign", tarfile.REGTYPE), ("files/" + ASSET, tarfile.SYMTYPE)]:
            self.archive.write_bytes(original)
            with tarfile.open(self.archive, "a") as tar:
                member = tarfile.TarInfo(name)
                member.type = kind
                if kind == tarfile.SYMTYPE:
                    member.linkname = "/foreign"
                tar.addfile(member)
            plan = {**self.plan, "artifact_sha256": package.digest(self.archive.read_bytes())}
            with self.assertRaisesRegex(ValueError, "archive member"):
                self.invoke("install", plan)
        self.archive.write_bytes(original)
        parent = (self.root / ASSET).parent
        saved = self.home / "foreign"
        parent.rename(saved)
        parent.symlink_to(saved)
        with self.assertRaisesRegex(ValueError, "symlink"):
            self.invoke("install")
        self.assertEqual((saved / Path(ASSET).name).read_bytes(), self.before[ASSET])

    def test_pending_decision_version_and_dependency_drift(self):
        for p in [package.THEME + "style.css", package.ROOTS[1] + "cas-bunny-uploader.php"]:
            with self.assertRaisesRegex(ValueError, "header changed"):
                install.check_headers(p, b"/*\n * Version: 99\n */\n", self.environment)
        for path in self.policy["exceptions"]:
            policy = copy.deepcopy(self.policy)
            policy["exceptions"][path]["decision"] = "pending"
            self.policy_file.write_text(json.dumps(policy))
            with self.assertRaisesRegex(ValueError, "unresolved baseline exception"):
                self.invoke("install")
        self.policy_file.write_text(json.dumps(self.policy))
        self.wp.return_value = {**self.environment, "wordpress": "foreign"}
        with self.assertRaisesRegex(ValueError, "environment drift"):
            self.invoke("install")
        self.wp.return_value = self.environment
        path = next(iter(self.policy["tutor_patch_postimages"]))
        put(self.root, path, b"foreign")
        with self.assertRaisesRegex(ValueError, "inventory drift"):
            self.invoke("install")
        self.baseline()

    def test_install_lock_and_mid_release_failure(self):
        self.state.mkdir(mode=0o700)
        with install.directory(self.state) as fd:
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
            with self.assertRaises(BlockingIOError):
                self.invoke("install")
        replace = install.replace_from

        def fail_loader(anchor, parent, name, exclusive):
            if name == "functions.php":
                raise OSError("simulated replacement failure")
            replace(anchor, parent, name, exclusive)

        with patch.object(install, "replace_from", fail_loader), self.assertRaisesRegex(OSError, "simulated"):
            self.invoke("install")
        self.assertEqual(self.invoke("status")["phase"], "rolled-back")
        self.baseline()

    def test_read_only_parent_blocks_all_replacements_before_receipt(self):
        parent = (self.root / MODULE).parent
        parent.chmod(0o555)
        try:
            with self.assertRaisesRegex(ValueError, "target parent is not writable"):
                self.invoke("install")
            self.assertFalse(self.receipt().exists())
            self.baseline()
        finally:
            parent.chmod(0o755)

    def test_final_readback_failure_compensates(self):
        check = install.validate_site
        def readback(env, expected, changes):
            check(env, expected, changes)
            if expected[LOADER] == package.digest(self.after[LOADER]):
                raise ValueError("simulated readback failure")
        with patch.object(install, "validate_site", readback), self.assertRaisesRegex(ValueError, "readback failure"):
            self.invoke("install")
        self.assertEqual(set(self.invoke("status")["paths"].values()), {"restored"})
        self.baseline()

    def test_new_destination_occupied_after_backup(self):
        save = install.save
        def race(folder, journal):
            save(folder, journal)
            if any(e["path"] == MODULE and e["step"] == "applying" for e in journal["entries"]):
                put(self.root, MODULE, b"foreign addition")
        with patch.object(install, "save", race), self.assertRaisesRegex(ValueError, "preimage identity changed"):
            self.invoke("install")
        self.assertEqual((self.root / MODULE).read_bytes(), b"foreign addition")
        self.assertEqual((self.root / ASSET).read_bytes(), self.before[ASSET])
        self.assertEqual(self.invoke("status")["paths"][MODULE], "unattempted-drift")

    def test_immediate_readback_detects_corruption(self):
        replace = install.replace_from
        def corrupt(anchor, parent, name, exclusive):
            replace(anchor, parent, name, exclusive)
            put(self.root, ASSET, b"foreign bytes after rename")
        with patch.object(install, "replace_from", corrupt), self.assertRaisesRegex(ValueError, "rollback conflict"):
            self.invoke("install")
        state = self.invoke("status")
        self.assertIn("readback failed", state["failure"])
        self.assertEqual(state["paths"][ASSET], "conflict")
        self.assertEqual((self.root / ASSET).read_bytes(), b"foreign bytes after rename")
        self.assertFalse((self.root / MODULE).exists())

    def test_delayed_rollback_checks_boundary_and_backup(self):
        self.invoke("install")
        self.wp.return_value = {**self.environment, "wordpress": "upgraded"}
        with self.assertRaisesRegex(ValueError, "rollback environment drift"):
            self.invoke("rollback")
        self.wp.return_value = self.environment
        protected = self.root / package.HERO
        original = protected.read_bytes()
        protected.write_bytes(b"later hero")
        with self.assertRaisesRegex(ValueError, "protected path drift"):
            self.invoke("rollback")
        protected.write_bytes(original)
        (self.receipt() / "backup-2").write_bytes(b"bad backup")
        with self.assertRaisesRegex(ValueError, "backup changed"):
            self.invoke("rollback")
        self.assertEqual((self.root / LOADER).read_bytes(), self.after[LOADER])

    def test_foreign_identity_and_in_place_drift_block_rollback(self):
        self.invoke("install")
        with self.assertRaisesRegex(ValueError, "explicit rollback authorization"):
            self.invoke("rollback", authorization=False)
        loader = self.root / LOADER
        # A different writer installed identical bytes with a different inode.
        ours = self.home / "hold"
        loader.rename(ours)
        loader.write_bytes(self.after[LOADER])
        with self.assertRaisesRegex(ValueError, "rollback conflict"):
            self.invoke("rollback")
        self.assertEqual(self.invoke("status")["paths"][LOADER], "conflict")
        os.replace(ours, loader)
        put(self.root, MODULE, b"other worker")
        with self.assertRaisesRegex(ValueError, "rollback conflict"):
            self.invoke("rollback")
        self.assertEqual((self.root / MODULE).read_bytes(), b"other worker")
        self.assertEqual((self.root / ASSET).read_bytes(), self.after[ASSET])

    def test_kill_after_rename_and_interrupted_undo(self):
        replace = install.replace_from
        def killed(action, filename):
            pid = os.fork()
            if pid == 0:
                def stop(anchor, parent, name, exclusive):
                    replace(anchor, parent, name, exclusive)
                    if name == filename:
                        os.kill(os.getpid(), signal.SIGKILL)
                try:
                    with patch.object(install, "replace_from", stop):
                        self.invoke(action)
                finally:
                    os._exit(2)
            _, status = os.waitpid(pid, 0)
            self.assertTrue(os.WIFSIGNALED(status))
            self.assertEqual(os.WTERMSIG(status), signal.SIGKILL)
        killed("install", "functions.php")
        receipt = self.receipt() / "journal.json"
        initial = receipt.read_bytes()
        self.assertEqual(set(self.invoke("status")["paths"].values()), {"owned"})
        self.assertEqual(self.invoke("status")["phase"], "installing")
        self.assertEqual(receipt.read_bytes(), initial)
        with self.assertRaisesRegex(ValueError, "recover unfinished"):
            self.invoke("install", {**self.plan, "approval": "second release"})
        killed("rollback", "functions.php")
        self.assertEqual(self.invoke("status")["paths"][LOADER], "restored")
        self.assertEqual(self.invoke("rollback")["phase"], "rolled-back")
        self.baseline()


if __name__ == "__main__":
    unittest.main()
