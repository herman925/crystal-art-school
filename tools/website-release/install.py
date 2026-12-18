"""Host-side consumer of an independently verified website artifact (Linux)."""
import argparse
from contextlib import contextmanager
import fcntl
import io
import json
import os
from pathlib import Path
import pwd
import re
import stat
import subprocess
import sys
import tarfile
from tempfile import TemporaryDirectory
from uuid import uuid4

import observe
import package
from package import compare, digest, require, unique_keys


TOOLS = Path(__file__).resolve().parent
DIRECTORY = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW
FINAL = {"installed", "rolled-back"}
IMAGE_HELP_SCOPE = "image-help-v1"
CAPTIONS_SCOPE = "public-image-captions-v1"
FIXED_POLICIES = {IMAGE_HELP_SCOPE: "image-help-policy.json", CAPTIONS_SCOPE: "public-image-captions-policy.json"}
CAPTIONS_PATHS = [package.THEME + p for p in (
    "inc/cas-public-image-captions.php", "functions.php", "inc/cas-blog-templates.php",
    "inc/cas-course-single.php", "inc/cas-editable.php", "inc/cas-free-videos.php",
    "inc/cas-gallery.php", "inc/cas-home-course-overview.php", "inc/cas-lesson.php",
)]
SIZE_LIMIT = 128 * 1024 ** 2


def load(data):
    return json.loads(data, object_pairs_hook=unique_keys)


def owned_digest(owned):
    return digest(json.dumps(owned, sort_keys=True, separators=(",", ":")).encode())


def approved(plan_bytes):
    plan = load(plan_bytes)
    fields = {"approval", "site", "candidate", "artifact_sha256", "changes"}
    if "scope" in plan:
        require("profile" not in plan and (plan["scope"] in FIXED_POLICIES or
                (plan["scope"] == package.TUTOR_EXIT_SCOPE and plan["changes"] == [package.TUTOR_EXIT_CHANGE])),
                "invalid fixed scope")
        fields.add("scope")
        if plan["scope"] in FIXED_POLICIES:
            fields.add("scope_policy_sha256")
            require(re.fullmatch("[0-9a-f]{64}", plan.get("scope_policy_sha256", "")), "missing image help policy digest")
    if plan.get("profile") == package.HIGHLIGHTS_PROFILE:
        fields.update(("profile", "profile_tools", "highlights_observation_sha256"))
        pin = plan.get("highlights_observation_sha256")
        require(isinstance(pin, str) and re.fullmatch("[0-9a-f]{64}", pin),
                "verified Highlights preflight observation digest required")
        require(isinstance(plan["profile_tools"], dict) and set(plan["profile_tools"]) == set(package.HIGHLIGHTS_TOOLS)
                and all(isinstance(h, str) and re.fullmatch("[0-9a-f]{64}", h) for h in plan["profile_tools"].values()),
                "invalid Highlights observer digests")
    elif "profile" in plan:
        require(plan["profile"] == package.BLOG_PROFILE, "unrecognized release profile")
        package.require_blog_scope(plan["changes"])
        fields.update(("profile", "profile_tools", "blog_observation_sha256"))
        observation_pin = plan.get("blog_observation_sha256")
        require(isinstance(observation_pin, str) and re.fullmatch("[0-9a-f]{64}", observation_pin),
                "verified Blog preflight observation digest required")
        require(isinstance(plan["profile_tools"], dict) and set(plan["profile_tools"]) == set(package.BLOG_TOOLS)
                and all(isinstance(h, str) and re.fullmatch("[0-9a-f]{64}", h)
                        for h in plan["profile_tools"].values()),
                "invalid Blog observer digests")
    require(set(plan) == fields, "invalid plan fields")
    require(isinstance(plan["approval"], str) and plan["approval"].strip(), "owner approval reference required")
    require(re.fullmatch("[a-f0-9]{40}", plan["candidate"]), "immutable commit required")
    require(re.fullmatch("[a-f0-9]{64}", plan["artifact_sha256"]), "artifact SHA-256 required")
    for row in plan["changes"]:
        path = row["path"]
        require(path.startswith(package.ROOTS) and not package.protected(path)
                and all(re.fullmatch(r"[A-Za-z0-9_+-][A-Za-z0-9_.+-]*", s) for s in path.split("/")),
                f"protected or unsafe change: {path}")
        require(set(row) == {"path", "old", "new"} and re.fullmatch("[a-f0-9]{64}", row["new"])
                and (row["old"] is None or re.fullmatch("[a-f0-9]{64}", row["old"])), "invalid change row")
    return plan


def check_headers(path, content, environment):
    if path == package.THEME + "style.css":
        expected = {"Version": environment["child_version"], "Template": environment["template"]}
    elif path == package.ROOTS[1] + "cas-bunny-uploader.php":
        expected = {"Version": environment["active_plugins"]["cas-bunny-uploader"]}
    else:
        return
    header = content[:8192].decode(errors="replace")
    for field, value in expected.items():
        match = re.search(r"^[ \t/*#@]*" + field + r":[ \t]*(.+?)\s*$", header, re.M | re.I)
        require(match and match[1].strip() == value, f"version or theme header changed: {path} {field}")


def fixed_policy(tools, plan):
    data = (tools / FIXED_POLICIES[plan["scope"]]).read_bytes()
    require(digest(data) == plan["scope_policy_sha256"], "approved image help policy digest differs")
    policy = load(data)
    require(policy["scope"] == plan["scope"] and plan["changes"] == policy["changes"], "image help scope differs")
    return policy


def inputs(archive, plan, tools):
    require(archive.resolve(strict=True) == archive.absolute() and archive.is_file() and
            archive.stat().st_size <= SIZE_LIMIT, "invalid artifact path, size or type")
    data = archive.read_bytes()
    require(digest(data) == plan["artifact_sha256"], "artifact digest differs from approval")
    scoped = plan.get("scope") == package.TUTOR_EXIT_SCOPE
    fixed_delta = plan.get("scope") in FIXED_POLICIES
    policy = fixed_policy(tools, plan) if fixed_delta else load((tools /
             ("tutor-exit-policy.json" if scoped else "policy.json")).read_bytes())
    if fixed_delta:
        paths = {row["path"] for row in policy["changes"]}
    elif scoped:
        require(policy["scope"] == plan["scope"], "Tutor Exit policy scope differs")
        paths = {package.TUTOR_EXIT_CHANGE["path"]}
    else:
        paths = allowed = set((tools / "raw-paths.txt").read_text().splitlines()) | {package.FORM}
    require(policy["environment"]["docroot"] == "~/domains/crystalau.com/public_html", "foreign site")
    with tarfile.open(fileobj=io.BytesIO(data), mode="r:") as tar:
        members = tar.getmembers()
        names = {"files/" + p for p in paths} | {"manifest.json"}
        require(len(members) == len(names) and {m.name for m in members} == names and
                all(m.type == tarfile.REGTYPE and m.mode == 0o644 for m in members),
                "unexpected archive member, duplicate or link")
        manifest = load(tar.extractfile("manifest.json").read())
        require(manifest["format"] == 1 and manifest["policy_commit"] == manifest["candidate"] ==
                plan["candidate"], "foreign artifact revision")
        require(("profile" in manifest) == ("profile" in plan) and
                manifest.get("profile") == plan.get("profile"), "artifact and plan profile differ")
        require(manifest.get("scope") == plan.get("scope"), "artifact and plan scope differ")
        compare(policy, {k: manifest[k] for k in policy}, "host policy mismatch")
        require(set(manifest["files"]) == paths, "artifact allowlist mismatch")
        if scoped or fixed_delta:
            owned = manifest["owned"]
            require(owned_digest(owned) == policy["owned_sha256"], "fixed scope owned inventory differs")
            require(owned.get(package.FORM) == package.FORM_HASH, "protected Account form differs")
            if fixed_delta:
                counts = (275, 9, 1) if plan["scope"] == CAPTIONS_SCOPE else (272, 10, 3)
                require((len(owned), len(paths), sum(p not in owned for p in paths)) == counts and
                        all(owned.get(row["path"]) == row["old"] for row in plan["changes"]), "image help preimages differ")
                require(all(not package.protected(p) for p in paths), "protected image help destination")
            else:
                require(owned.get(package.TUTOR_EXIT_CHANGE["path"]) == package.TUTOR_EXIT_CHANGE["old"],
                        "Tutor Exit builder preimage differs")
            allowed = set(owned) | paths
        for path in allowed:
            require(path == package.REWRITE or (path.startswith(package.ROOTS) and all(
                re.fullmatch(r"[A-Za-z0-9_+-][A-Za-z0-9_.+-]*", part) for part in path.split("/"))),
                f"unapproved destination: {path}")
        if plan.get("profile") == package.HIGHLIGHTS_PROFILE:
            require(manifest["profile_tools"] == plan["profile_tools"], "Highlights observer digests differ")
            package.load_highlights(tools, plan["profile_tools"]).require_scope(plan["changes"], manifest["files"])
        elif "profile" in plan:
            require(manifest["profile_tools"] == plan["profile_tools"], "Blog observer digests differ")
            package.require_blog_inventory(manifest["files"])
        changes = {}
        before = dict(policy["dependencies"]) if fixed_delta else {**policy["tutor_dependencies"], **policy["tutor_patch_postimages"]}
        if scoped or fixed_delta:
            require(not before.keys() & allowed, "Tutor Exit dependency overlaps owned inventory")
            before.update(owned)
        for path, row in manifest["files"].items():
            old, new = row["old"], row["new"]
            if fixed_delta:
                require((old, new) == next((r["old"], r["new"]) for r in plan["changes"] if r["path"] == path),
                        f"image help archive row differs: {path}")
            content = tar.extractfile("files/" + path).read()
            require(digest(content) == new and (old is None or re.fullmatch("[a-f0-9]{64}", old)),
                    f"invalid file digests: {path}")
            action = "keep" if old == new else ("create" if old is None else "replace")
            require(action == row["action"] and row["source"] == ("generated" if path == package.FORM else "git"),
                    f"invalid file action/source: {path}")
            if path == package.FORM:
                require(old == new == package.FORM_HASH, "Account override differs from pinned recipe")
            if old is not None:
                before[path] = old
            if action != "keep":
                require(not package.protected(path), f"protected file change: {path}")
                check_headers(path, content, policy["environment"])
                changes[path] = content
    ordered = [r["path"] for r in plan["changes"]]
    require(len(ordered) == len(changes) and set(ordered) == set(changes), "approved change set differs")
    tiers = [package.install_tier(p) for p in ordered]
    if plan.get("scope") == CAPTIONS_SCOPE:
        require(ordered == CAPTIONS_PATHS and plan["changes"][0]["old"] is None and
                all(row["old"] is not None for row in plan["changes"][1:]),
                "install caption helper, then loader, then its callers")
    else:
        require(tiers == sorted(tiers), "install dependencies before modules and loaders")
    for row in plan["changes"]:
        path = row["path"]
        require(row == dict(path=path, old=before.get(path), new=digest(changes[path])),
                f"approval pre/postimage mismatch: {path}")
    return policy["environment"], before, changes


@contextmanager
def directory(path):
    """Pin each directory component; a renamed parent cannot redirect a write through a link."""
    require(path.is_absolute() and ".." not in path.parts, "expected absolute physical directory")
    fd = os.open("/", DIRECTORY)
    try:
        for part in path.parts[1:]:
            child = os.open(part, DIRECTORY, dir_fd=fd)
            os.close(fd)
            fd = child
        yield fd
    finally:
        os.close(fd)


def identity(st):
    return [st.st_dev, st.st_ino]


def snapshot(parent, name):
    try:
        fd = os.open(name, os.O_RDONLY | os.O_NONBLOCK | os.O_NOFOLLOW, dir_fd=parent)
    except FileNotFoundError:
        return None, None
    with os.fdopen(fd, "rb") as source:
        st = os.fstat(fd)
        require(stat.S_ISREG(st.st_mode) and st.st_size <= SIZE_LIMIT, f"invalid target type/size: {name}")
        attrs = sorted(os.listxattr(fd))
        data = source.read(st.st_size + 1)
        end = os.stat(name, dir_fd=parent, follow_symlinks=False)
        require(identity(st) == identity(end) and st.st_ctime_ns == end.st_ctime_ns, f"racing target: {name}")
        return dict(inode=identity(st), hash=digest(data), mode=stat.S_IMODE(st.st_mode),
                    uid=st.st_uid, gid=st.st_gid, xattrs=attrs), data


def stamp(path):
    with directory(path.parent) as parent:
        return snapshot(parent, path.name)[0]


def store_file(path, data, mode=0o600, owner=None):
    with path.open("xb") as out:
        out.write(data)
        out.flush()
        if owner is not None:
            os.fchown(out.fileno(), owner["uid"], owner["gid"])
        os.fchmod(out.fileno(), mode)
        os.fsync(out.fileno())


def sync_dir(path):
    with directory(path) as fd:
        os.fsync(fd)


def save(folder, journal):
    tmp = folder / (".journal-" + uuid4().hex)
    store_file(tmp, json.dumps(journal, sort_keys=True).encode())
    os.replace(tmp, folder / "journal.json")
    sync_dir(folder)


def site_id(root):
    with directory(root) as fd:
        return [os.uname().nodename, str(root), os.geteuid(), *identity(os.fstat(fd))]


def validate_image_help(environment, expected, paths, policy):
    compare(environment, observe.environment(image_help=True), "image help environment drift")
    compare(expected, observe.inventory(expected.keys() | set(paths), image_help_external=policy["dependencies"]),
            "image help inventory drift")


def validate_site(environment, expected, changes, *, tutor_exit=False):
    compare(environment, observe.environment(), "environment drift")
    paths = expected.keys() | changes.keys()
    compare(expected, observe.inventory(paths, tutor_exit=True) if tutor_exit else observe.inventory(paths),
            "inventory drift")


def blog_readback(plan, tools, expected, tutor_paths, *, preflight=False):
    observer = package.load_blog_observer(tools, plan["profile_tools"])
    observation = observer.inventory(tools, plan["site"], expected, tutor_paths)
    observer.verify(observation, plan["site"], expected, tutor_paths)
    if preflight:
        require(package.blog_observation_digest(observation) == plan["blog_observation_sha256"],
                "locked Blog observation differs from approved preflight")
    return observation["tutor_unqualified"]


def blog_smoke(plan, tools, phase):
    observer = package.load_blog_observer(tools, plan["profile_tools"])
    return observer.smoke.capture(phase)


def prepare(folder, root, plan, changes, plan_id):
    journal = dict(site=site_id(root), plan_id=plan_id, phase="installing", entries=[])
    for i, row in enumerate(plan["changes"]):
        path = root / row["path"]
        with directory(path.parent) as parent:
            ds = os.fstat(parent)
            require(ds.st_dev == folder.stat().st_dev, "private stage must share target filesystem")
            require(ds.st_mode & 0o222 and os.access(".", os.W_OK | os.X_OK, dir_fd=parent, effective_ids=True),
                    f"target parent is not writable for this release: {path.parent}")
            old, data = snapshot(parent, path.name)
            require((old["hash"] if old else None) == row["old"], f"stale preimage: {path}")
        mode = old["mode"] if old else 0o644
        require(mode <= 0o777, "special permission bits require separate review")
        if old:
            require(not old["xattrs"], f"extended attributes require separate review: {path}")
            backup = folder / f"backup-{i}"
            store_file(backup, data)
            require(digest(backup.read_bytes()) == old["hash"], "backup verification failed")
            # Separate restoration inode keeps the private backup independent after rollback.
            undo = folder / f"undo-{i}"
            store_file(undo, backup.read_bytes(), mode, old)
        new = folder / f"new-{i}{path.suffix}"
        store_file(new, changes[row["path"]], mode, old)
        if path.suffix in (".php", ".js"):
            cmd = ["php", "-n", "-l"] if path.suffix == ".php" else ["node", "--check"]
            subprocess.run([*cmd, new], check=True, capture_output=True)
        after = stamp(new)
        require(after["hash"] == row["new"] and not after["xattrs"], "staged bytes or attributes differ")
        journal["entries"].append(dict(path=row["path"], parent=identity(ds), old=old, new=after,
                                       undo=stamp(undo) if old else None, step="waiting"))
    return journal


@contextmanager
def destination(root, journal, entry):
    require(site_id(root) == journal["site"], "foreign document root or host")
    path = root / entry["path"]
    with directory(path.parent) as parent:
        require(identity(os.fstat(parent)) == entry["parent"], f"parent identity changed: {path}")
        yield parent, path.name


def replace_from(anchor, parent, name, exclusive):
    # Keep the private anchor linked for the life of the receipt, preventing inode reuse.
    if exclusive:
        os.link(anchor, name, dst_dir_fd=parent)
    else:
        temp = anchor.with_name(".move-" + uuid4().hex)
        os.link(anchor, temp)
        os.replace(temp, name, dst_dir_fd=parent)
    os.fsync(parent)
    sync_dir(anchor.parent)


def install_entries(folder, root, journal):
    for i, entry in enumerate(journal["entries"]):
        with destination(root, journal, entry) as (parent, name):
            new = folder / f"new-{i}{Path(name).suffix}"
            require(stamp(new) == entry["new"], f"staged file changed: {name}")
            entry["step"] = "applying"
            save(folder, journal)
            if snapshot(parent, name)[0] != entry["old"]:
                entry["step"] = "waiting"  # No syscall attempted on this destination.
                save(folder, journal)
                raise ValueError(f"preimage identity changed: {name}")
            replace_from(new, parent, name, entry["old"] is None)
            require(snapshot(parent, name)[0] == entry["new"], f"readback failed: {name}")
            entry["step"] = "installed"
            save(folder, journal)


def undo_state(current, entry):
    step = entry["step"]
    if step == "waiting":
        return "untouched" if current == entry["old"] else "unattempted-drift"
    if step == "applying" and current == entry["old"]:
        return "untouched"
    if step in ("undoing", "undone") and current == entry["undo"]:
        return "restored"
    if step in ("applying", "installed", "undoing") and current == entry["new"]:
        return "owned"
    return "conflict"


def diagnose(root, journal):
    states = {}
    for entry in journal["entries"]:
        with destination(root, journal, entry) as (parent, name):
            states[entry["path"]] = undo_state(snapshot(parent, name)[0], entry)
    return states


def rollback(folder, root, journal):
    journal["phase"] = "rolling-back"
    save(folder, journal)
    for i in reversed(range(len(journal["entries"]))):
        entry = journal["entries"][i]
        if entry["step"] == "waiting":
            continue
        with destination(root, journal, entry) as (parent, name):
            state = undo_state(snapshot(parent, name)[0], entry)
            require(state != "conflict", f"rollback conflict: {entry['path']}")
            if state == "owned":
                require(stamp(folder / f"new-{i}{Path(name).suffix}") == entry["new"],
                        f"release inode anchor changed: {name}")
                undo = folder / f"undo-{i}"
                if entry["old"]:
                    require(digest((folder / f"backup-{i}").read_bytes()) == entry["old"]["hash"]
                            and stamp(undo) == entry["undo"] and entry["undo"]["hash"] == entry["old"]["hash"],
                            f"rollback backup changed: {name}")
                entry["step"] = "undoing"
                save(folder, journal)
                require(snapshot(parent, name)[0] == entry["new"], f"rollback identity changed: {name}")
                if entry["old"]:
                    replace_from(undo, parent, name, False)
                else:
                    os.unlink(name, dir_fd=parent)
                    os.fsync(parent)
                require(snapshot(parent, name)[0] == entry["undo"], f"rollback readback failed: {name}")
            entry["step"] = "waiting" if state == "untouched" else "undone"
            save(folder, journal)
    states = diagnose(root, journal)
    scoped = journal.get("scope") == package.TUTOR_EXIT_SCOPE
    require("conflict" not in states.values(), "rollback final readback conflict")
    if journal.get("profile") == package.BLOG_PROFILE:
        require(set(states.values()) <= {"restored", "untouched"}, "Blog rollback disk baseline differs")
        journal["blog_disk_baseline"] = {row["path"]: row["old"]["hash"] for row in journal["entries"]}
    fixed_delta = journal.get("scope") in FIXED_POLICIES
    if scoped or fixed_delta:
        require(set(states.values()) <= {"restored", "untouched"}, "Tutor Exit rollback disk baseline differs")
    journal["phase"] = "disk-restored" if scoped or fixed_delta or journal.get("profile") == package.BLOG_PROFILE else "rolled-back"
    save(folder, journal)


def image_help_baseline(journal, policy):
    protected = journal["protected"]
    dependencies = policy["dependencies"]
    require(all(protected.get(p) == h for p, h in dependencies.items()), "image help dependency receipt differs")
    rows = policy["changes"]
    owned = {p: h for p, h in protected.items() if p not in dependencies}
    require(not set(owned) & {row["path"] for row in rows}, "image help receipt overlaps changes")
    owned.update({row["path"]: row["old"] for row in rows if row["old"] is not None})
    require(owned_digest(owned) == policy["owned_sha256"], "image help receipt owned baseline differs")
    compare(policy["environment"], journal["environment"], "image help receipt environment differs")
    return {**owned, **dependencies}


def close_image_help_rollback(folder, root, journal, policy):
    require(journal["phase"] == "disk-restored", "image help disk restore is not complete")
    rows = policy["changes"]
    before = image_help_baseline(journal, policy)
    validate_image_help(policy["environment"], before, [row["path"] for row in rows], policy)
    require(set(diagnose(root, journal).values()) <= {"restored", "untouched"}, "image help rollback differs")
    journal["phase"] = "rolled-back"
    save(folder, journal)


def close_tutor_exit_rollback(folder, root, journal):
    require(journal["phase"] == "disk-restored", "Tutor Exit disk restore is not complete")
    row = journal["entries"][0]
    baseline = {**journal["protected"], row["path"]: row["old"]["hash"]}
    validate_site(journal["environment"], baseline, {}, tutor_exit=True)
    require(set(diagnose(root, journal).values()) <= {"restored", "untouched"},
            "Tutor Exit rollback disk baseline differs")
    journal["phase"] = "rolled-back"
    save(folder, journal)


def close_blog_rollback(folder, root, journal, plan, tools):
    """Public recovery is required for closeout, never for disk compensation."""
    require(journal["phase"] == "disk-restored" and
            set(diagnose(root, journal).values()) <= {"restored", "untouched"},
            "Blog rollback disk baseline differs")
    try:
        restored = blog_smoke(plan, tools, "restored")
        require(restored["fingerprints"] == journal["blog_smoke_before"]["fingerprints"],
                "Blog public baseline differs after disk restore")
    except Exception:
        journal["blog_recovery"] = "sampled-public-baseline-unverified"
        save(folder, journal)
        raise ValueError("Blog disk restored; sampled public baseline unverified; retain reservation") from None
    require(set(diagnose(root, journal).values()) <= {"restored", "untouched"},
            "Blog rollback disk baseline differs after public smoke")
    journal["blog_smoke_restored"] = restored
    journal["blog_recovery"] = "sampled-public-baseline-verified"
    journal["phase"] = "rolled-back"
    save(folder, journal)


def highlights_readback(observer, plan, expected, *, preflight=False):
    observation = observer.inventory(plan["site"], expected)
    observer.verify(observation, plan["site"], expected)
    if preflight:
        require(observer.digest(observation) == plan["highlights_observation_sha256"],
                "locked Highlights observation differs from approved preflight")


def operate(action, home, tools, plan_bytes, authorization=None, archive=None):
    plan = approved(plan_bytes)
    blog = plan.get("profile") == package.BLOG_PROFILE
    highlights = plan.get("profile") == package.HIGHLIGHTS_PROFILE
    key = digest(plan_bytes)
    scoped = plan.get("scope") == package.TUTOR_EXIT_SCOPE
    fixed_delta = plan.get("scope") in FIXED_POLICIES
    if fixed_delta:
        image_policy = fixed_policy(tools, plan)
    if action != "status":
        require(authorization == action + ":" + key, f"explicit {action} authorization for exact plan required")
    root = home / "domains/crystalau.com/public_html"
    state = home / ".crystal-website-releases"
    require(site_id(root) == plan["site"], "approved host or physical root differs")
    if highlights and action != "status":
        observer = package.load_highlights(tools, plan["profile_tools"])
        observer.require_scope(plan["changes"])
    if action == "install":
        require(root not in archive.absolute().parents, "keep the artifact outside the document root")
        environment, expected, changes = inputs(archive, plan, tools)
        if blog or highlights:
            tutor_paths = {p for p in expected if p.startswith(observe.TUTOR + "/")}
            expected = {p: h for p, h in expected.items() if p not in tutor_paths}
        state.mkdir(mode=0o700, exist_ok=True)
        sync_dir(home)

    def readback(environment, expected, changes):
        if fixed_delta:
            validate_image_help(environment, expected, changes, image_policy)
        else:
            validate_site(environment, expected, changes, **({"tutor_exit": True} if scoped else {}))

    with directory(state) as lock, directory(root) as site:
        st = os.fstat(lock)
        require(st.st_uid == os.geteuid() and stat.S_IMODE(st.st_mode) == 0o700, "unsafe private state")
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        require(identity(os.fstat(site)) == plan["site"][-2:], "document root changed")
        folder = state / key
        for other in state.iterdir():
            if other.name.startswith(".prepare-"):
                continue  # Interrupted before receipt publication and before any public write.
            require(re.fullmatch("[a-f0-9]{64}", other.name) and not other.is_symlink(), "foreign state entry")
            if other != folder and action != "status":
                require(load((other / "journal.json").read_bytes())["phase"] in FINAL,
                        f"recover unfinished release {other.name} first")
        original_cwd = os.open(".", DIRECTORY)
        try:
            os.fchdir(site)
            if action == "install":
                require(not folder.exists(), "receipt exists: inspect status or authorize rollback")
                if blog:
                    tutor_observed = blog_readback(plan, tools, expected, tutor_paths, preflight=True)
                    baseline_smoke = blog_smoke(plan, tools, "old")
                elif highlights:
                    highlights_readback(observer, plan, expected, preflight=True)
                else:
                    readback(environment, expected, changes)
                # Publish a durable complete receipt before attempting the first target.
                with TemporaryDirectory(dir=state, prefix=".prepare-") as scratch:
                    stage = Path(scratch) / "release"
                    stage.mkdir(mode=0o700)
                    journal = prepare(stage, root, plan, changes, key)
                    require(journal["site"] == plan["site"], "document root changed during staging")
                    journal["environment"] = environment
                    if scoped or fixed_delta:
                        journal["scope"] = plan["scope"]
                    if blog:
                        journal["profile"] = plan["profile"]
                        journal["tutor_unqualified"] = tutor_observed
                        journal["blog_smoke_before"] = baseline_smoke
                    if highlights:
                        journal["profile"] = plan["profile"]
                    journal["protected"] = {p: h for p, h in expected.items() if
                                            ((scoped or fixed_delta or "profile" in plan) and p not in changes) or
                                            p.startswith(observe.TUTOR + "/") or
                                            package.protected(p)}
                    save(stage, journal)
                    store_file(stage / "approval.json", plan_bytes)
                    sync_dir(stage)
                    if blog:
                        compare(tutor_observed, blog_readback(plan, tools, expected, tutor_paths),
                                "Blog contextual Tutor state changed during staging")
                    elif highlights:
                        highlights_readback(observer, plan, expected, preflight=True)
                    else:
                        readback(environment, expected, changes)
                    os.rename(stage, folder)
                    sync_dir(Path(scratch))
                    sync_dir(state)
                try:
                    install_entries(folder, root, journal)
                    after = {**expected, **{p: digest(data) for p, data in changes.items()}}
                    if blog:
                        compare(tutor_observed, blog_readback(plan, tools, after, tutor_paths),
                                "Blog contextual Tutor state changed during readback")
                        after_smoke = blog_smoke(plan, tools, "new")
                        require(baseline_smoke["fingerprints"] == after_smoke["fingerprints"], "Blog public render drift")
                        journal["blog_smoke_after"] = after_smoke
                    elif highlights:
                        highlights_readback(observer, plan, after)
                    else:
                        readback(environment, after, changes)
                    require(all(s == "owned" for s in diagnose(root, journal).values()), "final identity mismatch")
                    journal["phase"] = "installed"
                    save(folder, journal)
                except Exception as failure:
                    journal["failure"] = str(failure)
                    rollback(folder, root, journal)
                    if blog:
                        close_blog_rollback(folder, root, journal, plan, tools)
                    elif scoped:
                        close_tutor_exit_rollback(folder, root, journal)
                    elif fixed_delta:
                        close_image_help_rollback(folder, root, journal, image_policy)
                    raise
            else:
                journal = load((folder / "journal.json").read_bytes())
                require(journal["site"] == site_id(root) and journal["plan_id"] == key, "foreign receipt")
                require(("profile" in journal) == ("profile" in plan) and
                        journal.get("profile") == plan.get("profile"), "receipt profile differs")
                require(journal.get("scope") == plan.get("scope"), "receipt scope differs")
                if (scoped or fixed_delta) and action == "rollback":
                    require((folder / "approval.json").read_bytes() == plan_bytes,
                            "fixed-scope rollback requires exact recorded approval")
                if (blog or highlights) and action == "rollback":
                    require((folder / "approval.json").read_bytes() == plan_bytes,
                            "Blog rollback requires exact recorded approval" if blog else "Highlights rollback requires exact recorded approval")
                recorded = [dict(path=r["path"], old=r["old"]["hash"] if r["old"] else None,
                                 new=r["new"]["hash"]) for r in journal["entries"]]
                require(recorded == plan["changes"],
                        "receipt scope differs from approved plan")
                if action == "rollback" and journal["phase"] != "rolled-back":
                    if blog:
                        row = plan["changes"][0]
                        live = stamp(root / row["path"])
                        require(live and live["hash"] in (row["old"], row["new"]), "rollback Blog hash differs")
                        expected = {**journal["protected"], row["path"]: live["hash"]}
                        tutor_observed = journal["tutor_unqualified"]
                        compare(tutor_observed, blog_readback(plan, tools, expected, tutor_observed),
                                "Blog contextual Tutor state changed before rollback")
                    elif highlights:
                        current = dict(journal["protected"])
                        for row in plan["changes"]:
                            live = stamp(root / row["path"])
                            require(live and live["hash"] in (row["old"], row["new"]), "rollback Highlights hash differs")
                            current[row["path"]] = live["hash"]
                        highlights_readback(observer, plan, current)
                    elif fixed_delta:
                        image_help_baseline(journal, image_policy)
                        current = dict(journal["protected"])
                        states = diagnose(root, journal)
                        require(set(states.values()) <= {"owned", "restored", "untouched"}, "image help rollback identity differs")
                        for row in plan["changes"]:
                            live = stamp(root / row["path"])
                            if live:
                                require(live["hash"] in (row["old"], row["new"]), "image help rollback hash differs")
                                current[row["path"]] = live["hash"]
                            else:
                                require(row["old"] is None, "image help replacement missing")
                        readback(journal["environment"], current, [row["path"] for row in plan["changes"]])
                    elif scoped:
                        row = plan["changes"][0]
                        live = stamp(root / row["path"])
                        require(live and live["hash"] in (row["old"], row["new"]), "Tutor Exit rollback hash differs")
                        readback(journal["environment"], {**journal["protected"], row["path"]: live["hash"]}, {})
                    else:
                        compare(journal["environment"], observe.environment(), "rollback environment drift")
                        for path, hashed in journal["protected"].items():
                            live = stamp(root / path)
                            require(live and live["hash"] == hashed, f"rollback protected path drift: {path}")
                    if journal["phase"] != "disk-restored":
                        rollback(folder, root, journal)
                    if blog:
                        close_blog_rollback(folder, root, journal, plan, tools)
                    elif scoped:
                        close_tutor_exit_rollback(folder, root, journal)
                    elif fixed_delta:
                        close_image_help_rollback(folder, root, journal, image_policy)
            result = dict(receipt=key, phase=journal["phase"], failure=journal.get("failure"),
                          paths=diagnose(root, journal))
            if "blog_disk_baseline" in journal:
                result["blog_disk_baseline"] = journal["blog_disk_baseline"]
            if "blog_recovery" in journal:
                result["blog_recovery"] = journal["blog_recovery"]
            return result
        finally:
            os.fchdir(original_cwd)
            os.close(original_cwd)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=["identify", "install", "status", "rollback"])
    parser.add_argument("--plan", type=Path)
    parser.add_argument("--archive", type=Path)
    parser.add_argument("--authorize")
    args = parser.parse_args()
    home = Path(pwd.getpwuid(os.geteuid()).pw_dir)
    if args.action == "identify":
        print(json.dumps(site_id(home / "domains/crystalau.com/public_html")))
        return
    if not args.plan:
        parser.error("--plan is required")
    require(args.plan.resolve(strict=True) == args.plan.absolute() and args.plan.is_file()
            and home / "domains/crystalau.com/public_html" not in args.plan.absolute().parents,
            "use a physical approval file outside the document root")
    if (args.action == "install") != bool(args.archive):
        parser.error("--archive is required only for install")
    print(json.dumps(operate(args.action, home, TOOLS, args.plan.read_bytes(),
                             args.authorize, args.archive), indent=2))


if __name__ == "__main__":
    try:
        main()
    except (OSError, ValueError, KeyError, subprocess.CalledProcessError, tarfile.TarError) as exc:
        sys.exit(f"Release stopped: {exc}")
