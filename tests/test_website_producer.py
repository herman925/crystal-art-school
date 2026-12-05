import hashlib
import io
import stat
import sys
import tempfile
import unittest
import zipfile
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "tools/website-release"))
import fetch_main as fetch


class ProducerTest(unittest.TestCase):
    sha = "a" * 40
    repo = dict(id=fetch.REPO_ID, full_name=fetch.REPO)
    workflow = dict(id=25, path=fetch.WORKFLOW)
    run_data = dict(id=12, run_attempt=3, workflow_id=25, path=fetch.WORKFLOW, repository=repo,
               head_repository=repo, event="push", head_branch="main", head_sha=sha,
               status="completed", conclusion="success")
    name = f"website-{sha}-12-3"

    def test_main_push_producer_and_attempt(self):
        fetch.check_run(self.workflow, self.run_data, self.sha, 12, 3)
        for k, v in dict(event="pull_request", id=13, run_attempt=2, workflow_id=24, path="other.yml",
                         head_branch="other", head_sha="b"*40, head_repository=dict(self.repo, id=123),
                         repository=dict(self.repo, full_name="other/repo"), conclusion="failure",
                         status="in_progress").items():
            with self.subTest(field=k), self.assertRaises(ValueError):
                fetch.check_run(self.workflow, {**self.run_data, k: v}, self.sha, 12, 3)
        with self.assertRaises(ValueError):
            fetch.check_run(self.workflow, dict(self.run_data, event="workflow_dispatch"), self.sha, 12, 3)
        with patch.object(fetch, "api", return_value=b'{"object":{"sha":"older","type":"commit"}}'):
            with self.assertRaisesRegex(ValueError, "main has moved"):
                fetch.check_main(self.sha)

    def test_artifact_belongs_to_selected_run(self):
        binding = dict(id=12, head_branch="main", head_sha=self.sha, repository_id=fetch.REPO_ID,
                       head_repository_id=fetch.REPO_ID)
        artifact = dict(id=44, expired=False, name=self.name, size_in_bytes=1000,
                        digest="sha256:" + self.sha + "0"*24, workflow_run=binding)
        def select(items):
            return fetch.check_artifact(dict(total_count=len(items), artifacts=items), 12, self.name, self.sha)
        self.assertEqual(select([artifact])["id"], 44)
        for items in [[], [artifact, artifact], [dict(artifact, expired=True)], [dict(artifact, name="other")],
                      [dict(artifact, workflow_run=dict(binding, id=13))], [dict(artifact, digest="missing")]]:
            with self.subTest(items=items), self.assertRaises(ValueError):
                select(items)

    def test_blog_profile_has_distinct_artifact_identity(self):
        profile = fetch.package.BLOG_PROFILE
        self.assertEqual(fetch.package.artifact_name(self.sha, 12, 3), self.name)
        named = fetch.package.artifact_name(self.sha, 12, 3, profile)
        self.assertEqual(named, f"website-blog-template-v1-{self.sha}-12-3")
        binding = dict(id=12, head_branch="main", head_sha=self.sha, repository_id=fetch.REPO_ID,
                       head_repository_id=fetch.REPO_ID)
        artifact = dict(id=44, expired=False, name=named, size_in_bytes=1000,
                        digest="sha256:" + self.sha + "0"*24, workflow_run=binding)
        info = dict(total_count=1, artifacts=[artifact])
        self.assertEqual(fetch.check_artifact(info, 12, named, self.sha)["id"], 44)
        with self.assertRaisesRegex(ValueError, "foreign or expired artifact"):
            fetch.check_artifact(info, 12, self.name, self.sha)

    def test_zip_digest_and_only_two_regular_members(self):
        for extra in (None, "../foreign", "credentials.txt", "symlink"):
            with self.subTest(extra=extra), tempfile.TemporaryDirectory() as tmp:
                stage = Path(tmp)
                buf = io.BytesIO()
                with zipfile.ZipFile(buf, "w") as archive:
                    archive.writestr("website.tar", b"fixture")
                    member = zipfile.ZipInfo("plan.json")
                    if extra == "symlink":
                        member.external_attr = (stat.S_IFLNK | 0o777) << 16
                    archive.writestr(member, b"{}")
                    if extra and extra != "symlink":
                        archive.writestr(extra, b"foreign")
                data = buf.getvalue()
                hashed = "sha256:" + hashlib.sha256(data).hexdigest()
                with self.assertRaisesRegex(ValueError, "digest differs"):
                    fetch.unpack(data, "sha256:" + "0"*64, stage)
                if extra:
                    with self.assertRaisesRegex(ValueError, "unexpected artifact members"):
                        fetch.unpack(data, hashed, stage)
                    self.assertEqual(list(stage.iterdir()), [])
                else:
                    fetch.unpack(data, hashed, stage)
                    self.assertEqual((stage / "website.tar").read_bytes(), b"fixture")
                    self.assertEqual((stage / "plan.json").read_bytes(), b"{}")


if __name__ == "__main__":
    unittest.main()
