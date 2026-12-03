#!/usr/bin/env python3
"""Check installed files without bootstrapping WordPress. No DB or licence required."""
import argparse
import json
from pathlib import Path
import re
import subprocess
import sys

HERE = Path(__file__).resolve().parent
PLUGINS = Path("wp-content/plugins")
HEADER = r"^[ \t/*#]*Version:[ \t]*(\S+)"
VERSIONS = {
    "wordpress": ("wp-includes/version.php", r"""^\$wp_version\s*=\s*['"]([^'"]+)"""),
    "tutor": (PLUGINS / "tutor/tutor.php", HEADER),
    "tutor-pro": (PLUGINS / "tutor-pro/tutor-pro.php", HEADER),
}


def check(baseline, pins, root, prefix):
    def read(*args):
        proc = subprocess.run(prefix + list(args), capture_output=True, text=True, timeout=20)
        if proc.returncode:
            raise ValueError(proc.stderr.strip() or f"{args[0]} failed")
        return proc.stdout

    differences = []

    def compare(name, expected, actual):
        if expected != actual:
            differences.append(f"{name}: expected {expected}, found {actual}")

    for name, (path, pattern) in VERSIONS.items():
        match = re.search(pattern, read("head", "-c", "8192", str(root / path)), re.MULTILINE)
        compare(name, baseline[name], match[1] if match else f"unrecognized version in {path}")
    state = baseline["order_ids"]
    if state not in ("before", "after"):
        raise ValueError("order_ids must select before (stock) or after (patched)")
    if not {"classes/Course.php", "classes/Utils.php"}.issubset(pins):
        raise ValueError("Native order ID manifest must include the complete Course.php and Utils.php pair")
    files = dict(baseline["sha256"])
    files.update({f"tutor/{path}": values[state] for path, values in pins.items()})
    for path, digest in files.items():
        actual = read("sha256sum", str(root / PLUGINS / path)).split()[0]
        compare(path, digest, actual)
    return differences


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--baseline", type=Path, required=True, help="expected release JSON")
    parser.add_argument("--root", type=Path, required=True, help="installed WordPress directory")
    parser.add_argument("--container", help="read the directory in this running local container as www-data")
    args = parser.parse_args()
    try:
        baseline = json.loads(args.baseline.read_text())
        manifest = HERE.parents[1] / "tools/vendor-patches" / f"tutor-{baseline['tutor']}-native-order-ids.json"
        pins = json.loads(manifest.read_text())
        prefix = ["docker", "exec", "-u", "www-data", args.container] if args.container else []
        diffs = check(baseline, pins, args.root, prefix)
        if diffs:
            raise ValueError("\n".join(diffs) + f"\nMatch the fixture to {args.baseline.name} before runtime tests.")
    except (OSError, KeyError, ValueError, subprocess.TimeoutExpired) as error:
        sys.exit(f"Runtime preflight failed: {error}")
    print(f"PASS {args.baseline.name}: WordPress {baseline['wordpress']}, Tutor {baseline['tutor']}, "
          f"Pro {baseline['tutor-pro']}, {len(pins) + len(baseline['sha256'])} SHA-256 checks ({baseline['order_ids']})")


if __name__ == "__main__":
    main()
