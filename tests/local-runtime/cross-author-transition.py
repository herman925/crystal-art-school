#!/usr/bin/env python3
"""Exercise the release order and stale modules in a disposable, already pinned loopback WordPress."""
import argparse
import io
import itertools
import json
import os
from pathlib import Path
import subprocess
import tarfile

HERE = Path(__file__).resolve().parent
REPO = HERE.parents[1]
BASE = "d572eaa016e9f93d8e441bfa215ceda6f4c27894"
THEME = "themes/hello-elementor-child/"
ORDER = [THEME + "js/cas-builder-sale.js"]
ORDER += [THEME + f"inc/cas-{name}.php" for name in (
    "content-about-photos", "content-role", "private-files", "content-elementor-blog",
    "content-builder", "builder-sale", "price-gate", "course-duration", "course-medium")]
ORDER += ["plugins/cas-bunny-uploader/includes.php", THEME + "inc/cas-content-hub.php"]
# The first two files are a browser asset and comments. PHP admission depends on the other ten.
REQUIRED = set(ORDER[2:])

COPY_FIXTURE = """
set -eu
mkdir "$1/themes" "$1/plugins"
for entry in /var/www/html/wp-content/*; do
    case "$entry" in */themes|*/plugins) continue;; esac
    ln -s "$entry" "$1/"
done
for kind in themes plugins; do
    for entry in /var/www/html/wp-content/"$kind"/*; do
        case "$entry" in
            */hello-elementor-child|*/cas-bunny-uploader) cp -R "$entry" "$1/$kind/";;
            *) ln -s "$entry" "$1/$kind/";;
        esac
    done
done
"""


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--container", required=True, help="synthetic loopback WordPress container")
    args = parser.parse_args()
    if os.getenv("CAS_RUNTIME_TESTS") != "1":
        parser.error("set CAS_RUNTIME_TESTS=1 for this synthetic fixture")
    subprocess.run(["python3", str(HERE / "preflight.py"), "--baseline", str(HERE / "duration-ca87a4b.json"),
                    "--container", args.container, "--root", "/var/www/html"], check=True)
    docker = ["docker", "exec", "-i", "-u", "www-data", args.container]
    root = subprocess.check_output(docker + ["mktemp", "-d", "/tmp/cas-transition.XXXXXXXX"], text=True).strip()
    php = docker + ["env", "CAS_RUNTIME_TESTS=1", f"CAS_TRANSITION_ROOT={root}", "php", root + "/check.php"]
    baseline = {p: subprocess.check_output(["git", "show", f"{BASE}:wp-content/{p}"], cwd=REPO) for p in ORDER}
    candidate = {p: (REPO / "wp-content" / p).read_bytes() for p in ORDER}
    if set(subprocess.check_output(["git", "diff", "--name-only", BASE, "--", "wp-content"], cwd=REPO, text=True).splitlines()) != {"wp-content/" + p for p in ORDER}:
        raise ValueError("release scope changed; reconcile the test order with the proposed plan")

    def stage(changes):
        archive = io.BytesIO()
        with tarfile.open(fileobj=archive, mode="w") as output:
            for name, data in changes.items():
                info = tarfile.TarInfo(name)
                info.size = len(data)
                output.addfile(info, io.BytesIO(data))
        subprocess.run(docker + ["tar", "xf", "-", "-C", root], input=archive.getvalue(), check=True)

    try:
        subprocess.run(docker + ["sh", "-c", COPY_FIXTURE, "copy-overlay", root], check=True)
        stage({**candidate, "check.php": (HERE / "cross-author-transition.php").read_bytes()})
        builder = THEME + "inc/cas-content-builder.php"
        for scope, files in (("own", baseline), ("shared", candidate)):
            stage({builder: files[builder]})
            result = json.loads(subprocess.check_output(php + ["first-price", scope]))
            if result.get("status_code") != 201:
                raise RuntimeError(f"Native draft creation failed ({scope}): {result}")
            print(f"PASS first price ({scope} builder): foreign type/marker preserved; native own draft paid/pending", flush=True)
        subprocess.run(php + ["seed"], check=True)
        previous = set(ORDER)
        all_new = set(ORDER)
        states = [(f"install {i:02}", set(ORDER[:i])) for i in range(len(ORDER) + 1)]
        states += [(f"rollback {i:02}", set(ORDER[:i])) for i in reversed(range(len(ORDER) + 1))]
        for path in ORDER:
            states += [(f"only new {Path(path).name}", {path}), (f"only old {Path(path).name}", all_new - {path})]
        for label, loaded in states:
            stage({p: (candidate if p in loaded else baseline)[p] for p in loaded ^ previous})
            expected = "shared" if REQUIRED <= loaded else "own"
            result = subprocess.run(php + [expected], capture_output=True, text=True, timeout=45)
            if result.returncode or result.stdout.strip() != "PASS":
                raise RuntimeError(f"{label}: {result.stdout[-1000:]} {result.stderr[-1200:]}")
            print(f"PASS {label}: {expected}", flush=True)
            previous = loaded

        # Keep the executed Hub bytecode and atomically exchange its on-disk inode.
        # Every other safeguard is current. Both directions must stay own-author.
        hub = ORDER[-1]
        for label, cached, disk in (("cached-forward", baseline, candidate), ("cached-rollback", candidate, baseline)):
            cache = root + "/" + label
            subprocess.run(docker + ["mkdir", cache], check=True)
            cached_php = php[:-1] + ["-d", "opcache.enable_cli=1", "-d", "opcache.validate_timestamps=0",
                                    "-d", "opcache.file_update_protection=0", "-d", "opcache.file_cache_only=1",
                                    "-d", f"opcache.file_cache={cache}"]
            stage({**candidate, hub: cached[hub], "disk-hub.php": disk[hub]})
            subprocess.run(cached_php + ["-r", "exit(opcache_compile_file($argv[1]) ? 0 : 1);", root + "/" + hub], check=True)
            subprocess.run(docker + ["mv", root + "/disk-hub.php", root + "/" + hub], check=True)
            result = subprocess.check_output(cached_php + [php[-1], label], text=True)
            subprocess.run(docker + ["rm", "-rf", "--", cache], check=True)
            if result.strip() != "PASS":
                raise RuntimeError(f"{label}: {result}")
            print(f"PASS {label}: own", flush=True)

        # Render, tab asset and save handler can each come from a different request.
        sale = THEME + "inc/cas-builder-sale.php"
        script = ORDER[0]
        stage(candidate)
        forms = {}
        generations = {"old": baseline, "new": candidate}
        for name, files in generations.items():
            stage({sale: files[sale]})
            forms[name] = json.loads(subprocess.check_output(php + ["render-sale"]))
        for writer, files in generations.items():
            stage({sale: files[sale]})
            scenarios = ("toggle-blank", "enter-zero", "positive", "keep-off")
            for renderer, widget, action in itertools.product(generations, generations, scenarios):
                amount = "5" if action == "positive" else "0"
                sample = {"form": forms[renderer], "script": generations[widget][script].decode(),
                          "entered": action in ("enter-zero", "positive"), "amount": amount, "on": action != "keep-off"}
                wire = subprocess.check_output(["node", str(HERE.parent / "test_builder_sale_zero.js"), "--transition"],
                                               input=json.dumps(sample).encode())
                result = json.loads(subprocess.check_output(php + ["check-sale", amount], input=wire))
                legacy = (renderer, widget, writer) == ("old", "old", "old")
                current = (renderer, widget, writer) == ("new", "new", "new")
                if action == "positive" and (writer == "new" or renderer == "old"):
                    ok = result.get("proposed") == "5.00"
                elif action == "keep-off" and (writer == "new" or legacy):
                    ok = result.get("proposed") == "" and result["remembered"] == ("0.00" if legacy else "")
                elif (legacy or (current and action == "enter-zero")) and action != "positive":
                    ok = result.get("proposed") == "0.00"
                else:
                    ok = result.get("status_code") in (400, 409)
                if not ok:
                    raise RuntimeError(f"{renderer}/{widget}/{writer} {action}: {result}")
                print(f"PASS sale render={renderer} widget={widget} save={writer} {action}: {result}", flush=True)
    finally:
        subprocess.run(docker + ["rm", "-rf", "--", root], check=True)


if __name__ == "__main__":
    main()
