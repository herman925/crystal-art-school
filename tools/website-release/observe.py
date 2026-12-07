"""Emit scoped hashes and version metadata to stdout on the pinned WordPress host."""
import base64
import hashlib
import json
import os
from pathlib import Path
import stat
import subprocess
import sys


ROOTS = ("wp-content/themes/hello-elementor-child", "wp-content/plugins/cas-bunny-uploader",
         "wp-content/mu-plugins")
TUTOR = "wp-content/plugins/tutor"
TUTOR_EXIT_EXTERNAL = frozenset({
    "wp-content/plugins/tutor-pro/tutor-pro.php",
    "wp-admin/admin.php",
    "wp-admin/menu.php",
    "wp-admin/includes/menu.php",
    "wp-admin/includes/plugin.php",
    "wp-includes/version.php",
})


def fail(error):
    raise ValueError(str(error))


def physical(path):
    if path.resolve() != Path.cwd() / path:
        fail(f"symlink in inventory path: {path}")


def inventory(paths, *, tutor_exit=False, image_help_external=()):
    external = set(map(Path, TUTOR_EXIT_EXTERNAL)) if tutor_exit else set()
    external.update(map(Path, image_help_external))
    allowed = set(map(Path, paths))
    mu = Path(ROOTS[2])
    physical(mu)
    if stat.S_IMODE(mu.stat().st_mode) != 0o555:
        fail("expected 0555 MU directory")
    files = set()
    for path in allowed:
        if (path not in external and not any(Path(root) in path.parents for root in (*ROOTS, TUTOR))) or ".." in path.parts:
            fail(f"outside observed roots: {path}")
        physical(path)
        if path.is_dir():
            fail(f"expected a file at {path}")
        if path in external or Path(TUTOR) in path.parents:
            files.add(path)
    for root in ROOTS:
        physical(Path(root))
        for directory, dirs, names in os.walk(root, onerror=fail):
            for name in dirs:
                physical(Path(directory, name))
            for name in names:
                path = Path(directory, name)
                if path not in allowed:
                    fail(f"unrecognized path: {path}")
                files.add(path)
    hashes = {}
    for path in sorted(files):
        physical(path)
        if not path.is_file():
            fail(f"missing or non-regular file: {path}")
        with path.open("rb") as source:
            checksum = hashlib.sha256()
            for block in iter(lambda: source.read(1024 * 1024), b""):
                checksum.update(block)
        hashes[str(path)] = checksum.hexdigest()
    return hashes


def wp(*args):
    return subprocess.check_output(["wp", "--skip-plugins", "--skip-themes", *args], text=True).strip()


def environment(*, image_help=False):
    opts = ["list", "--fields=name,status,version", "--format=json", "--skip-update-check"]
    themes = json.loads(wp("theme", *opts))
    child, = (t for t in themes if t["status"] == "active")
    parent, = (t for t in themes if t["status"] == "parent")
    plugins = json.loads(wp("plugin", *opts))
    required = {"cas-bunny-uploader", "tutor", "tutor-pro"}
    if image_help:
        required.update(("elementor", "elementor-pro"))
    return dict(docroot="~/domains/crystalau.com/public_html", wordpress=wp("core", "version"),
                stylesheet=child["name"], child_version=child["version"], template=parent["name"],
                parent_version=parent["version"], active_plugins={
                    p["name"]: p["version"] for p in plugins if p["name"] in required and p["status"] == "active"
                })


if __name__ == "__main__":
    try:
        if sys.argv[1:] == ["--encode-paths"]:
            manifest = json.load(sys.stdin)
            groups = ("files", "tutor_patch_postimages", "tutor_dependencies")
            paths = sorted(p for group in groups for p in manifest[group])
            print(base64.b64encode(json.dumps(paths).encode()).decode())
            sys.exit(0)
        tutor_exit = sys.argv[1:2] == ["--tutor-exit"]
        if tutor_exit:
            del sys.argv[1]
        root = Path.home() / "domains/crystalau.com/public_html"
        if root.resolve(strict=True) != root:
            fail("unexpected physical document root")
        os.chdir(root)
        names = json.loads(base64.b64decode(sys.argv[1], validate=True))
        print(json.dumps(dict(environment=environment(), sha256=inventory(names, tutor_exit=tutor_exit)), sort_keys=True))
    except (OSError, ValueError, subprocess.CalledProcessError) as exc:
        sys.exit(f"Observation failed: {exc}")
