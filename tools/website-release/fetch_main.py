"""Fetch a chosen main push artifact to the operator machine and verify its contents."""
import argparse
import hashlib
import io
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
from tempfile import TemporaryDirectory
import zipfile

import package


REPO = "herman925/crystal-art-school"
REPO_ID = 1249239893
WORKFLOW = ".github/workflows/website-package.yml"
LIMIT = 128 * 1024 * 1024


def api(endpoint):
    return subprocess.check_output(["gh", "api", "--hostname", "github.com", f"repos/{REPO}/{endpoint}"])


def check_run(workflow, run, revision, run_id, attempt):
    package.require(workflow["path"] == WORKFLOW and workflow["id"] == run["workflow_id"] and
                    run["path"] == WORKFLOW, "unexpected producing workflow")
    for field in ("repository", "head_repository"):
        repo = run[field]
        package.require(repo and repo["id"] == REPO_ID and repo["full_name"] == REPO, "foreign repository")
    package.require((run["id"], run["run_attempt"]) == (run_id, attempt), "run or attempt changed")
    package.require((run["event"], run["head_branch"], run["head_sha"]) == ("push", "main", revision),
                    "expected a push to main at the chosen SHA")
    package.require(run["status"] == "completed" and run["conclusion"] == "success", "run did not pass")


def check_artifact(info, run_id, name, revision):
    package.require(info["total_count"] == 1 and len(info["artifacts"]) == 1, "expected one named artifact")
    artifact = info["artifacts"][0]
    producer = artifact["workflow_run"]
    package.require(artifact["name"] == name and artifact["expired"] is False and
                    (producer["id"], producer["head_branch"], producer["head_sha"]) == (run_id, "main", revision)
                    and producer["repository_id"] == producer["head_repository_id"] == REPO_ID,
                    "foreign or expired artifact")
    package.require(0 < artifact["size_in_bytes"] <= LIMIT and
                    re.fullmatch("sha256:[0-9a-f]{64}", artifact["digest"]), "invalid artifact size or digest")
    return artifact


def unpack(data, expected_digest, stage):
    package.require("sha256:" + hashlib.sha256(data).hexdigest() == expected_digest, "ZIP digest differs")
    with zipfile.ZipFile(io.BytesIO(data)) as archive:
        members = archive.infolist()
        package.require(sorted(m.filename for m in members) == ["plan.json", "website.tar"] and
                        all(stat.S_IFMT(m.external_attr >> 16) in (0, stat.S_IFREG) for m in members) and
                        sum(m.file_size for m in members) <= LIMIT, "unexpected artifact members")
        for name in ("plan.json", "website.tar"):
            (stage / name).write_bytes(archive.read(name))


def check_main(revision):
    ref = json.loads(api("git/ref/heads/main"))["object"]
    package.require(ref["type"] == "commit" and ref["sha"] == revision, "authenticated main has moved")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--commit", required=True)
    parser.add_argument("--run", type=int, required=True)
    parser.add_argument("--attempt", type=int, required=True)
    parser.add_argument("--template", type=Path, required=True, help="pinned public Tutor template")
    parser.add_argument("--profile", choices=[package.BLOG_PROFILE, package.HIGHLIGHTS_PROFILE])
    parser.add_argument("--output", type=Path, required=True, help="new private local directory")
    args = parser.parse_args()
    revision = package.commit(args.commit)
    package.require(args.run > 0 and args.attempt > 0, "expected positive run and attempt numbers")
    package.require(package.git("rev-parse", "HEAD").decode().strip() == revision, "check out the chosen main SHA")
    package.git("diff", "--quiet", revision, "--", package.HERE)
    check_main(revision)
    workflow = json.loads(api("actions/workflows/website-package.yml"))
    run = f"actions/runs/{args.run}"
    check_run(workflow, json.loads(api(run)), revision, args.run, args.attempt)
    name = package.artifact_name(revision, args.run, args.attempt, args.profile)
    artifact = check_artifact(json.loads(api(f"{run}/artifacts?name={name}")), args.run, name, revision)
    with TemporaryDirectory(dir=args.output.parent) as scratch:
        stage = Path(scratch) / "verified"
        stage.mkdir(mode=0o700)
        data = api(f"actions/artifacts/{artifact['id']}/zip")
        package.require(len(data) == artifact["size_in_bytes"], "ZIP size differs")
        unpack(data, artifact["digest"], stage)
        expected = Path(scratch) / "expected.json"
        subprocess.run([sys.executable, "-B", Path(package.__file__), "verify", "--reference-only",
                        "--commit", revision, "--policy-commit", revision, "--template", args.template,
                        "--package", stage / "website.tar", "--plan-template", expected,
                        *package.profile_args(args.profile)], check=True)
        package.require(expected.read_bytes() == (stage / "plan.json").read_bytes(), "plan template differs")
        check_run(workflow, json.loads(api(run)), revision, args.run, args.attempt)
        check_main(revision)
        args.output.mkdir(mode=0o700)
        os.replace(stage, args.output)
    print(f"Verified GitHub run {args.run}, attempt {args.attempt}, artifact {artifact['id']}, "
          f"ZIP {artifact['digest']}, local output {args.output}")


if __name__ == "__main__":
    try:
        main()
    except (ValueError, KeyError, OSError, subprocess.CalledProcessError, zipfile.BadZipFile) as exc:
        sys.exit(f"Artifact refused: {exc}")
