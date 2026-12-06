"""Build or verify a local WordPress release tar from committed inputs."""
import argparse
from functools import lru_cache
from hashlib import sha256
import io
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tarfile
from types import ModuleType
from tempfile import NamedTemporaryFile, TemporaryDirectory


HERE = "tools/website-release/"
THEME = "wp-content/themes/hello-elementor-child/"
ROOTS = (THEME, "wp-content/plugins/cas-bunny-uploader/", "wp-content/mu-plugins/")
HERO = ROOTS[2] + "cas-hero-lock.php"
VIDEO = THEME + "inc/cas-video-token.php"
FORM = THEME + "inc/tutor-overrides/account-4.1.3.php"
VENDOR_REV = "c94dc761ab67c97c56922e9526b9fa6e76f84717"
RECIPE = "tools/vendor-patches/build-account-override.py"
FORM_HASH = "4db1b09d8285e3f532e47b5306ab2a013868982f906a90c6fa05e65754f3392c"
REWRITE = THEME + "img/.htaccess"
HIGHLIGHTS_PROFILE = "highlights-cover-v1"
HIGHLIGHTS_TOOLS = ("highlights_profile.py",)


def load_highlights(tools, expected):
    require(set(expected) == set(HIGHLIGHTS_TOOLS), "invalid Highlights observer digests")
    name, = HIGHLIGHTS_TOOLS
    data = (tools / name).read_bytes()
    require(digest(data) == expected[name], "Highlights observer bytes differ from plan")
    module = ModuleType("highlights_profile")
    exec(compile(data, name, "exec"), module.__dict__)
    return module


BLOG_PROFILE = "blog-template-v1"
TUTOR_EXIT_SCOPE = "tutor-exit-v1"
TUTOR_EXIT_CHANGE = dict(
    path=THEME + "inc/cas-content-builder.php",
    old="c8d3df7ba12225f9ed7618681863a2afaa47f6d5a2d2b4ed811d7a4ae334801e",
    new="8daf2358726cce2bd982ee147e50bfbe2d3d635b162cd28bef10d32d274c6ecb",
)
BLOG_TOOLS = ("blog_profile.py", "blog_smoke.py")
BLOG_FILE_MAP_SHA256 = "43b862b2b36338e0b793a2aa8b2490125681a41b2b9b01bc4a81548daa40f767"
BLOG_CHANGE = dict(
    path=THEME + "inc/cas-blog-templates.php",
    old="131a7d5ae4fbc492f8e41a91aba5e7824202764c1763350014603be1f65c79e2",
    new="d2911fd6d5eae4fd48d7565f87984a85663d029bd6d193b9c97e4b97868de146",
)


def require_blog_scope(changes):
    require(changes == [BLOG_CHANGE], "Blog profile requires the exact reviewed replacement")


def require_blog_inventory(files):
    require(digest(json.dumps(files, sort_keys=True, separators=(",", ":")).encode()) ==
            BLOG_FILE_MAP_SHA256, "Blog profile requires the exact reviewed owned inventory")


def load_blog_observer(tools, expected):
    require(set(expected) == set(BLOG_TOOLS), "invalid Blog observer digests")
    sources = {name: (tools / name).read_bytes() for name in BLOG_TOOLS}
    require(all(digest(data) == expected[name] for name, data in sources.items()),
            "Blog observer bytes differ from plan")
    name = "blog_profile.py"
    module = ModuleType("blog_profile")
    # Execute the verified snapshot, not a second read or an import-cache entry.
    exec(compile(sources[name], str(tools / name), "exec"), module.__dict__)
    smoke_name = "blog_smoke.py"
    module.smoke = ModuleType("blog_smoke")
    exec(compile(sources[smoke_name], str(tools / smoke_name), "exec"), module.smoke.__dict__)
    return module


def blog_observation_digest(observation):
    return digest(json.dumps(observation, sort_keys=True, separators=(",", ":")).encode())


def profile_args(profile):
    require(profile in (None, BLOG_PROFILE, HIGHLIGHTS_PROFILE), "unrecognized release profile")
    return ["--profile", profile] if profile else []


def artifact_name(revision, run, attempt, profile=None):
    require(profile in (None, BLOG_PROFILE, HIGHLIGHTS_PROFILE), "unrecognized release profile")
    prefix = "website" if profile is None else "website-" + profile
    return f"{prefix}-{revision}-{run}-{attempt}"


def require(condition, message):
    if not condition:
        raise ValueError(message)


def git(*args):
    return subprocess.check_output(["git", "--no-replace-objects", *args])


def commit(value):
    require(re.fullmatch("[a-f0-9]{40}", value), "a full immutable commit SHA is required")
    require(git("cat-file", "-t", value) == b"commit\n", f"expected commit {value}")
    return value


@lru_cache(maxsize=None)
def blob(oid):
    return git("cat-file", "blob", oid)


def digest(data):
    return sha256(data).hexdigest()


def tree(revision):
    paths = {}
    for entry in git("ls-tree", "-rz", revision, "--", "wp-content").split(b"\0"):
        if entry:
            info, path = entry.decode().split("\t", 1)
            mode, kind, oid = info.split()
            require((mode, kind) == ("100644", "blob"), f"unsupported Git mode at {path}")
            paths[path] = oid
    return paths


def generated_form(source, temp):
    recipe = temp / "recipe.py"
    recipe.write_bytes(blob(f"{VENDOR_REV}:{RECIPE}"))
    form = temp / "account.php"
    subprocess.run([sys.executable, "-I", recipe, source, form], check=True)
    result = form.read_bytes()
    require(digest(result) == FORM_HASH, "incorrect generated Account form")
    return result


def compare(expected, actual, label):
    for path in sorted(expected.keys() | actual.keys()):
        if path not in expected or path not in actual or expected[path] != actual[path]:
            raise ValueError(f"{label} at {path}: expected {expected.get(path)}, saw {actual.get(path)}")


def protected(path):
    return path.startswith(ROOTS[2]) or path in {VIDEO, FORM, REWRITE}


def plan(policy_sha, target, form):
    policy = json.loads(blob(f"{policy_sha}:{HERE}policy.json"))
    require(policy["environment"]["docroot"] == "~/domains/crystalau.com/public_html",
            "unrecognized document root")
    paths = blob(f"{policy_sha}:{HERE}raw-paths.txt").decode().splitlines()
    require(sorted(set(paths)) == paths, "raw paths must be sorted and unique")
    for path in paths:
        segments = path.split("/")
        require(path.startswith(ROOTS) and all(re.fullmatch(r"[A-Za-z0-9_+-][A-Za-z0-9_.+-]*", s)
                for s in segments) or path == REWRITE, f"outside website scope: {path}")
    require(FORM not in paths, "generated Account form cannot be a raw path")
    base = commit(policy["baseline"])
    git("merge-base", "--is-ancestor", base, target)
    # A change to a vendor patch or the recipe requires separate version qualification.
    require(git("rev-parse", target + ":tools/vendor-patches") ==
            git("rev-parse", VENDOR_REV + ":tools/vendor-patches"), "vendor inventory changed")
    old, new = tree(base), tree(target)
    require(not (old.keys() - new.keys()), f"implicit deletions: {sorted(old.keys() - new.keys())}")
    compare(dict.fromkeys(paths, True), dict.fromkeys(new, True), "candidate scope")
    expected = {**policy["tutor_patch_postimages"], **policy["tutor_dependencies"]}
    require(all(re.fullmatch(r"wp-content/plugins/tutor/(?:[\w-]+/)*[\w.-]+", p) and
                re.fullmatch("[0-9a-f]{64}", h)
                for p, h in expected.items()), "invalid external dependency pin")
    payload = {path: blob(new[path]) for path in paths}
    payload[FORM] = form
    files = {}
    for path, data in sorted(payload.items()):
        before = FORM_HASH if path == FORM else (digest(blob(old[path])) if path in old else None)
        after = digest(data)
        if before:
            expected[path] = before
        action = "keep" if before == after else ("create" if before is None else "replace")
        require(action == "keep" or not protected(path), f"protected file change requires separate review: {path}")
        files[path] = dict(source="generated" if path == FORM else "git", old=before, new=after,
                           action=action)
    manifest = dict(format=1, policy_commit=policy_sha, candidate=target, **policy, files=files,
                    account_recipe=f"{VENDOR_REV}:{RECIPE}",
                    account_source_sha256="e7108deaf2d8d182dc5476fc4f66974e8c77db95004b297cd1c131f0ee56883b")
    return manifest, expected, payload


def unique_keys(pairs):
    result = dict(pairs)
    require(len(result) == len(pairs), "duplicate observation field")
    return result


def install_tier(path):
    if path in (THEME + "functions.php", ROOTS[1] + "cas-bunny-uploader.php") or path.startswith(ROOTS[2]):
        return 2
    return int(path.endswith(".php") and path != FORM)


def operator_plan(manifest, package_hash):
    paths = sorted(manifest["files"], key=lambda p: (install_tier(p), p))
    result = dict(approval="", site=None, candidate=manifest["candidate"], artifact_sha256=package_hash,
                  changes=[dict(path=p, old=manifest["files"][p]["old"], new=manifest["files"][p]["new"])
                           for p in paths if manifest["files"][p]["action"] != "keep"])
    if manifest.get("profile") == HIGHLIGHTS_PROFILE:
        observer = load_highlights(Path(__file__).resolve().parent, manifest["profile_tools"])
        require({r["path"]: r for r in result["changes"]} == {r["path"]: r for r in observer.CHANGES},
                "Highlights replacement set differs")
        observer.require_scope(observer.CHANGES, manifest["files"])
        result.update(profile=HIGHLIGHTS_PROFILE, profile_tools=manifest["profile_tools"], changes=observer.CHANGES)
    elif "profile" in manifest:
        require(manifest["profile"] == BLOG_PROFILE, "unrecognized release profile")
        require_blog_scope(result["changes"])
        require_blog_inventory(manifest["files"])
        result["profile"] = BLOG_PROFILE
        result["profile_tools"] = manifest["profile_tools"]
    return result


def archive(manifest, payload, temp):
    members = {"manifest.json": (json.dumps(manifest, indent=2, sort_keys=True) + "\n").encode()}
    for path, data in payload.items():
        members["files/" + path] = data
        suffix = Path(path).suffix
        if suffix in (".php", ".js"):
            staged = temp / ("lint" + suffix)
            staged.write_bytes(data)
            command = ["php", "-n", "-l"] if suffix == ".php" else ["node", "--check"]
            result = subprocess.run([*command, staged], capture_output=True)
            require(result.returncode == 0, f"staged syntax check failed at {path}: "
                    + (result.stdout + result.stderr).decode(errors="replace"))
    output = temp / "release.tar"
    with tarfile.open(output, "w", format=tarfile.USTAR_FORMAT) as tar:
        for name, data in sorted(members.items()):
            member = tarfile.TarInfo(name)
            member.mode = 0o644
            member.size = len(data)
            tar.addfile(member, io.BytesIO(data))
    return output.read_bytes()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=["build", "verify"])
    parser.add_argument("--commit", required=True)
    parser.add_argument("--policy-commit", required=True)
    parser.add_argument("--template", type=Path, required=True)
    parser.add_argument("--profile", choices=[BLOG_PROFILE, HIGHLIGHTS_PROFILE])
    parser.add_argument("--package", type=Path, required=True)
    parser.add_argument("--plan-template", type=Path, help="write an ordered plan after verifying a main artifact")
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument("--reference-only", action="store_true")
    mode.add_argument("--observations", type=Path, help="JSON output of observe.py")
    args = parser.parse_args()
    if args.plan_template and (args.action != "verify" or args.commit != args.policy_commit):
        parser.error("an operator plan requires verify and the same candidate and policy commit")
    with TemporaryDirectory() as folder:
        temp = Path(folder)
        policy_sha = commit(args.policy_commit)
        require(Path(__file__).read_bytes() == blob(f"{policy_sha}:{HERE}package.py"),
                "run the packaging tool from the selected policy commit")
        manifest, expected, payload = plan(policy_sha, commit(args.commit),
                                           generated_form(args.template, temp))
        profile_tools = HIGHLIGHTS_TOOLS if args.profile == HIGHLIGHTS_PROFILE else BLOG_TOOLS if args.profile else ()
        if args.profile:
            manifest["profile"] = args.profile
            manifest["profile_tools"] = {n: digest(blob(f"{policy_sha}:{HERE}{n}")) for n in profile_tools}
            operator_plan(manifest, "")
        if args.observations:
            observation = json.loads(args.observations.read_bytes(), object_pairs_hook=unique_keys)
            if args.profile == HIGHLIGHTS_PROFILE:
                observer = load_highlights(Path(__file__).resolve().parent, manifest["profile_tools"])
                observer.verify(observation, observation["site"], {p: expected[p] for p in manifest["files"]})
            elif args.profile == BLOG_PROFILE:
                observer = load_blog_observer(Path(__file__).resolve().parent, manifest["profile_tools"])
                observer.verify(observation, observation["site"], {p: expected[p] for p in manifest["files"]},
                                expected.keys() - manifest["files"].keys())
            else:
                compare(manifest["environment"], observation["environment"], "environment drift")
                compare(expected, observation["sha256"], "inventory drift")
        data = archive(manifest, payload, temp)
        if args.action == "build":
            with NamedTemporaryFile(dir=args.package.parent) as output:
                output.write(data)
                output.flush()
                os.link(output.name, args.package)
        else:
            require(args.package.read_bytes() == data, "package differs from verified reconstruction")
            if args.plan_template:
                for name in ("install.py", "observe.py", "raw-paths.txt", "policy.json",
                             *profile_tools):
                    require(Path(HERE, name).read_bytes() == blob(f"{policy_sha}:{HERE}{name}"),
                            f"operator input differs from the verified commit: {name}")
                with args.plan_template.open("x") as draft:
                    proposed = operator_plan(manifest, digest(data))
                    if args.profile == HIGHLIGHTS_PROFILE and args.observations:
                        proposed.update(site=observation["site"], highlights_observation_sha256=observer.digest(observation))
                    elif args.profile == BLOG_PROFILE and args.observations:
                        proposed.update(site=observation["site"],
                                        blog_observation_sha256=blog_observation_digest(observation))
                    draft.write(json.dumps(proposed, indent=2) + "\n")
    changes = {p: r for p, r in manifest["files"].items() if r["action"] != "keep"}
    print(json.dumps(dict(candidate=args.commit, policy=args.policy_commit,
                          comparison="supplied observations" if args.observations else "reference only",
                          sha256=digest(data), packaged=len(payload), changes=changes,
                          production_approval="required"), indent=2))


if __name__ == "__main__":
    try:
        main()
    except (KeyError, OSError, ValueError, subprocess.CalledProcessError) as exc:
        sys.exit(f"Preflight refused: {exc}")
