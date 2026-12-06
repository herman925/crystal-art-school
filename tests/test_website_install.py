"""Exercise the host consumer with disposable synthetic Git commits and document roots."""
import copy
import fcntl
import json
import os
from pathlib import Path
import signal
import sys
from types import SimpleNamespace
import tarfile
import tempfile
import unittest
from unittest.mock import patch

TOOLS = Path(__file__).resolve().parents[1] / "tools/website-release"
sys.path.insert(0, str(TOOLS))
import blog_profile
import blog_smoke
import install
import package

ASSET = package.THEME + "js/example.js"
MODULE = package.THEME + "inc/example.php"
LOADER = package.THEME + "functions.php"
FORM = b"<?php /* synthetic account template */"
BLOG_TEMPLATE = TOOLS.parents[1] / package.BLOG_CHANGE["path"]


def put(base, name, data):
    p = base / name
    p.parent.mkdir(parents=True, exist_ok=True)
    p.write_bytes(data)


class BlogSmokeTest(unittest.TestCase):
    def html(self, route, after=False):
        id = blog_smoke.ROUTES[route]
        assets = blog_smoke.CSS_FILES - ({"post-530.css"} if id != 530 else set()) - ({"post-205.css"} if id is None else set())
        links = "".join(f'<link rel="stylesheet" href="{blog_smoke.ORIGIN}{blog_smoke.CSS_PREFIX}{n}?ver={2 if after else 1}">'
                        for n in sorted(assets))
        delta = blog_smoke.BLOCK.search(BLOG_TEMPLATE.read_text())[0]
        css = f'<style id="cas-blog-inline-css">.article {{color: black}}{delta if after else ""}</style>'
        main = '<main id="content">Home control</main>'
        if id:
            prose = '<p>Synthetic body <a href="https://example.invalid" target="_blank" rel="noopener">Link</a></p>'
            prose += '<div id="rank-math-rich-snippet-wrapper">Synthetic schema</div>'
            if id == 530:
                prose = f'<div data-elementor-type="wp-post" data-elementor-id="530"><div class="e-con e-con-full" style="padding: 23px">{prose}</div></div>'
            marker = " article-banner-width" if after else ""
            main = (f'<div data-elementor-type="single-post" data-elementor-id="205" class="post-{id}">'
                    '<header class="post-banner"><img src="/banner.png" alt=""><h1>Article</h1></header>'
                    f'<main id="content"><div class="article{marker}"><div class="byline">Author</div>{prose}'
                    '<aside class="blog-author-card">Author bio</aside><div class="blog-comments">Comments</div>'
                    '<div class="prevnext">Next post</div></div><section id="keep-reading">Related</section></main></div>')
        elif route == "/blog/":
            main = '<main id="content"><div id="blog-grid">Article cards</div></main>'
        return (f'<html><head><title>Fixture</title>{links}{css if route != "/" else ""}</head>'
                '<body class="elementor-kit-5"><header data-elementor-type="header" data-elementor-id="29">Header</header>'
                f'{main}<footer data-elementor-type="footer" data-elementor-id="30">Footer</footer></body></html>')

    def test_expected_delta_and_required_markers(self):
        for route in blog_smoke.ROUTES:
            before = blog_smoke.fingerprint(route, self.html(route), False)
            after = blog_smoke.fingerprint(route, self.html(route, True), True)
            self.assertEqual(before[0], after[0])
            self.assertEqual(set(before[1]), set(after[1]))
        route = "/how-to-collect-artworks/"
        for old, changed in [("article article-banner-width", "article"), ("e-con-full", "e-con-boxed"),
                             ('data-elementor-id="205"', 'data-elementor-id="206"')]:
            with self.subTest(old=old), self.assertRaises(ValueError):
                blog_smoke.fingerprint(route, self.html(route, True).replace(old, changed), True)

    def test_compares_real_content_shell_and_stylesheet_bytes(self):
        state = {"phase": False, "from": None, "to": None, "css": b"unchanged"}

        def response(path, mime, remaining):
            self.assertGreater(remaining, 0)
            if mime == b"text/css":
                return state["css"]
            html = self.html(path, state["phase"])
            if state["from"]:
                html = html.replace(state["from"], state["to"])
            return html.encode()

        with patch.object(blog_smoke, "get", side_effect=response):
            sample = blog_smoke.capture("old")
            before = sample["fingerprints"]
            self.assertEqual(sample["scope"], "sampled-public-output")
            self.assertEqual(sample["phase"], "old")
            self.assertEqual(sample["responses"], {r: package.digest(self.html(r).encode()) for r in blog_smoke.ROUTES})
            state["phase"] = True
            self.assertEqual(before, blog_smoke.capture("new")["fingerprints"])
            for old, new in [('rel="noopener"', 'rel="nofollow"'), ("Synthetic schema", "Different schema"),
                             ("Next post", "Changed footer links"), ("Home control", "Changed Home"),
                             ("Article cards", "Changed index")]:
                state.update({"from": old, "to": new})
                with self.subTest(old=old):
                    self.assertNotEqual(before, blog_smoke.capture("new")["fingerprints"])
            state.update({"from": None, "css": b"padding: 1px"})
            self.assertNotEqual(before, blog_smoke.capture("new")["fingerprints"])

    def test_transport_refuses_uncertain_or_unexpected_responses(self):
        valid = (b"HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=UTF-8\r\n"
                 b"X-Hcdn-Cache-Status: DYNAMIC\r\nX-Powered-By: PHP/8.3.37\r\n\r\n<html></html>")
        with patch.object(blog_smoke.subprocess, "run", return_value=SimpleNamespace(returncode=0, stdout=valid)) as run:
            self.assertEqual(blog_smoke.get("/", b"text/html", 3), b"<html></html>")
            self.assertEqual(run.call_args.args[0][-1], "https://crystalau.com/")
        for raw in (valid.replace(b"200 OK", b"302 Found"),
                    valid.replace(b"text/html", b"text/plain"), valid.split(b"\r\n\r\n")[0]):
            with patch.object(blog_smoke.subprocess, "run", return_value=SimpleNamespace(returncode=0, stdout=raw)), \
                    self.assertRaises(ValueError):
                blog_smoke.get("/", b"text/html", 3)


    def test_capture_requires_every_route_and_correct_phase(self):
        for missing in blog_smoke.ROUTES:
            for phase, installed in (("old", False), ("new", True), ("restored", False)):
                def response(path, mime, remaining):
                    if path == missing:
                        raise ValueError("unavailable route")
                    return self.html(path, installed).encode() if mime == b"text/html" else b"style"

                with self.subTest(phase=phase, missing=missing), patch.object(blog_smoke, "get", side_effect=response):
                    with self.assertRaisesRegex(ValueError, "unavailable route"):
                        blog_smoke.capture(phase)
        for route in ("/how-to-collect-artworks/", "/about-choosing-watercolor/", "/blog/"):
            with self.subTest(route=route), self.assertRaisesRegex(ValueError, "stylesheet does not match release phase"):
                blog_smoke.fingerprint(route, self.html(route, True), False)



class TutorExitRollbackTest(unittest.TestCase):
    def test_unattempted_drift_is_not_a_completed_rollback(self):
        journal = {"scope": package.TUTOR_EXIT_SCOPE, "entries": [{"step": "waiting"}]}
        with patch.object(install, "save") as save, patch.object(
            install, "diagnose", return_value={MODULE: "unattempted-drift"}
        ), patch.object(install, "replace_from") as replace:
            with self.assertRaisesRegex(ValueError, "rollback disk baseline differs"):
                install.rollback(None, None, journal)
        self.assertEqual(journal["phase"], "rolling-back")
        save.assert_called_once()
        replace.assert_not_called()

    def test_closeout_requires_complete_baseline_and_target_identity(self):
        journal = {"scope": package.TUTOR_EXIT_SCOPE, "environment": {"wordpress": "7.1.5"},
                   "protected": {ASSET: "keep", "wp-admin/menu.php": "dependency"},
                   "entries": [{"step": "undone", "path": MODULE, "old": {"hash": "preimage"}}]}
        with patch.object(install, "save") as save, patch.object(install, "diagnose") as diagnose, patch.object(
            install, "validate_site", side_effect=[ValueError("inventory drift"), None, None]
        ) as verify:
            journal["phase"] = "disk-restored"
            with self.assertRaisesRegex(ValueError, "inventory drift"):
                install.close_tutor_exit_rollback(None, None, journal)
            diagnose.assert_not_called()
            diagnose.return_value = {MODULE: "unattempted-drift"}
            with self.assertRaisesRegex(ValueError, "rollback disk baseline differs"):
                install.close_tutor_exit_rollback(None, None, journal)
            self.assertEqual(journal["phase"], "disk-restored")
            save.assert_not_called()
            diagnose.return_value = {MODULE: "restored"}
            install.close_tutor_exit_rollback(None, None, journal)
        verify.assert_called_with(journal["environment"], {**journal["protected"], MODULE: "preimage"}, {},
                                  tutor_exit=True)
        self.assertEqual(verify.call_count, 3)
        self.assertEqual(journal["phase"], "rolled-back")
        save.assert_called_once()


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
                       package.HERO: b"<?php /* hero */", package.VIDEO: b"<?php /* signer */"}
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
        mu = self.root / package.ROOTS[2]
        mu.chmod(0o555)
        self.addCleanup(mu.chmod, 0o755)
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
        (self.tools / "raw-paths.txt").write_text("\n".join(sorted(self.before.keys() | self.after.keys())) + "\n")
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

    def test_highlights_fixed_scope_site_dependencies_and_recovery(self):
        # Synthetic bytes and private directories exercise installer machinery only.
        source = (TOOLS / "highlights_profile.py").read_bytes()
        name, = package.HIGHLIGHTS_TOOLS
        put(self.tools, name, source)
        pins = {name: package.digest(source)}
        helper = package.load_highlights(self.tools, pins)
        changes = self.plan["changes"]
        # The release only replaces files; use the fixture's two existing files.
        changes = [row for row in changes if row["old"]]
        del self.manifest["files"][MODULE], self.payload[MODULE]
        allowlist = self.tools / "raw-paths.txt"
        allowlist.write_text("".join(p + "\n" for p in allowlist.read_text().splitlines() if p != MODULE))
        self.manifest.update(profile=package.HIGHLIGHTS_PROFILE, profile_tools=pins)
        scope = patch.multiple(helper, SITE_SHA256=helper.digest(install.site_id(self.root)),
                       OWNED_MAP_SHA256=helper.digest(self.manifest["files"]),
                       CHANGES=changes, DEPENDENCIES=self.policy["tutor_dependencies"])
        scope.start()
        self.addCleanup(scope.stop)
        loader = patch.object(package, "load_highlights", return_value=helper)
        loader.start()
        self.addCleanup(loader.stop)
        self.make_archive()
        before = {p: row["old"] for p, row in self.manifest["files"].items()}
        observation = dict(profile=helper.PROFILE, site=self.plan["site"], owned=before,
                           dependencies=helper.DEPENDENCIES)
        self.plan["highlights_observation_sha256"] = helper.digest(observation)
        with self.assertRaisesRegex(ValueError, "six ordered"):
            self.invoke("install", dict(self.plan, changes=list(reversed(changes))))
        with self.assertRaisesRegex(ValueError, "physical root differs"):
            self.invoke("install", dict(self.plan, site=self.plan["site"][:-1] + [0]))
        with self.assertRaisesRegex(ValueError, "artifact digest"):
            self.invoke("install", dict(self.plan, artifact_sha256="0" * 64))
        with self.assertRaisesRegex(ValueError, "locked Highlights observation"):
            self.invoke("install", dict(self.plan, highlights_observation_sha256="0" * 64))
        dep = self.root / next(iter(helper.DEPENDENCIES))
        original = dep.read_bytes()
        dep.write_bytes(b"different dependency revision")
        with self.assertRaisesRegex(ValueError, "observed inventory or dependencies"):
            self.invoke("install")
        self.baseline()
        dep.write_bytes(original)
        self.assertEqual(self.invoke("install")["phase"], "installed")
        with self.assertRaisesRegex(ValueError, "explicit rollback authorization"):
            self.invoke("rollback", authorization=False)
        dep.write_bytes(b"drift before recovery")
        with self.assertRaisesRegex(ValueError, "observed inventory or dependencies"):
            self.invoke("rollback")
        self.assertEqual(self.invoke("status")["phase"], "installed")
        dep.write_bytes(original)
        self.assertEqual(self.invoke("rollback")["phase"], "rolled-back")
        self.baseline()

    def use_blog_fixture(self):
        # Model the exact one-row boundary with synthetic bytes in a private root.
        change = dict(path=ASSET, old=package.digest(self.before[ASSET]), new=package.digest(self.after[ASSET]))
        scope = patch.object(package, "BLOG_CHANGE", change)
        scope.start()
        self.addCleanup(scope.stop)
        del self.manifest["files"][MODULE], self.payload[MODULE]
        paths = self.tools / "raw-paths.txt"
        paths.write_text("".join(p + "\n" for p in paths.read_text().splitlines() if p != MODULE))
        self.payload[LOADER] = self.before[LOADER]
        kept = package.digest(self.before[LOADER])
        self.manifest["files"][LOADER] = dict(source="git", action="keep", old=kept, new=kept)
        self.manifest["profile"] = package.BLOG_PROFILE
        self.manifest["profile_tools"] = {}
        for name in package.BLOG_TOOLS:
            data = (TOOLS / name).read_bytes()
            put(self.tools, name, data)
            self.manifest["profile_tools"][name] = package.digest(data)
        # Authenticate real helper bytes, then replace only observation inputs in tests.
        observer = package.load_blog_observer(self.tools, self.manifest["profile_tools"])
        self.blog_files = dict(observer.FILE_PINS)
        self.blog_requests = []
        fixture_html = BlogSmokeTest().html

        def response(path, mime, remaining):
            if mime == b"text/css":
                return b"unchanged fixture stylesheet"
            # Exercise the real capture/phase checks while never using the network.
            with install.directory(self.state) as fd, self.assertRaises(BlockingIOError):
                fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
            after = (self.root / ASSET).read_bytes() == self.after[ASSET]
            self.blog_requests.append((path, after))
            return fixture_html(path, after).encode()

        observer.smoke.get = response
        self.blog_tutor = {p: "1" * 64 for group in ("tutor_dependencies", "tutor_patch_postimages")
                           for p in self.policy[group]}
        site = install.site_id(self.root)
        observer.SITE_SHA256 = package.digest(json.dumps(site, separators=(",", ":")).encode())

        def readback(tools, tutor_paths):
            return dict(paths=self.blog_files, trees=observer.TREE_PINS,
                        tutor_unqualified={p: self.blog_tutor[p] for p in tutor_paths})

        observer.dependency_readback = readback
        load = package.load_blog_observer

        def fixture_observer(tools, pins):
            load(tools, pins)
            return observer

        loader = patch.object(package, "load_blog_observer", side_effect=fixture_observer)
        loader.start()
        self.addCleanup(loader.stop)
        inventory = patch.object(package, "BLOG_FILE_MAP_SHA256", package.digest(
            json.dumps(self.manifest["files"], sort_keys=True, separators=(",", ":")).encode()))
        inventory.start()
        self.addCleanup(inventory.stop)
        self.make_archive()
        observation = dict(profile=package.BLOG_PROFILE, site=site,
                           owned={p: r["old"] for p, r in self.manifest["files"].items()},
                           **readback(self.tools, self.blog_tutor))
        observer.verify(observation, site, observation["owned"], self.blog_tutor)
        self.plan["blog_observation_sha256"] = package.blog_observation_digest(observation)

    def test_blog_profile_requires_verified_preflight_and_exact_artifact(self):
        self.use_blog_fixture()
        missing_pin = {k: v for k, v in self.plan.items() if k != "blog_observation_sha256"}
        with self.assertRaisesRegex(ValueError, "verified Blog preflight observation digest required"):
            self.invoke("install", missing_pin)
        self.assertFalse(self.state.exists())
        key = next(iter(self.blog_tutor))
        self.blog_tutor[key] = "2" * 64
        with self.assertRaisesRegex(ValueError, "locked Blog observation differs"):
            self.invoke("install")
        self.blog_tutor[key] = "1" * 64
        self.assertEqual(self.blog_requests, [])
        self.assertFalse(self.receipt().exists())
        revised = copy.deepcopy(self.manifest)
        revised["files"][LOADER]["new"] = "0" * 64
        with self.assertRaisesRegex(ValueError, "exact reviewed owned inventory"):
            package.operator_plan(revised, self.plan["artifact_sha256"])
        missing = {k: v for k, v in self.plan.items() if k not in ("profile", "profile_tools", "blog_observation_sha256")}
        with self.assertRaisesRegex(ValueError, "artifact and plan profile differ"):
            self.invoke("install", missing)
        for fields, message in [
            ({"profile": "other"}, "unrecognized release profile"),
            ({"changes": []}, "exact reviewed replacement"),
            ({"site": []}, "approved host"),
            ({"artifact_sha256": "0" * 64}, "artifact digest"),
        ]:
            with self.subTest(fields=fields), self.assertRaisesRegex(ValueError, message):
                self.invoke("install", {**self.plan, **fields})
        self.baseline()
        self.assertEqual(list(self.state.iterdir()), [])

    def test_blog_profile_rechecks_dependencies_at_readback(self):
        self.use_blog_fixture()
        old = install.blog_readback

        def changed_after_install(plan, tools, expected, tutor_paths, **kwargs):
            if expected[ASSET] == self.plan["changes"][0]["new"]:
                self.blog_files[next(iter(self.blog_files))] = "different"
            return old(plan, tools, expected, tutor_paths, **kwargs)

        with patch.object(install, "blog_readback", side_effect=changed_after_install):
            with self.assertRaisesRegex(ValueError, "Blog filesystem dependency drift"):
                self.invoke("install")
        self.assertEqual(self.invoke("status")["paths"], {ASSET: "restored"})
        self.baseline()

    def test_blog_observer_bytes_match_approved_reference(self):
        self.use_blog_fixture()
        # An ordinary edit to either file must prevent loading the verified bundle.
        for name in package.BLOG_TOOLS:
            original = (self.tools / name).read_bytes()
            put(self.tools, name, original + b"\n")
            with self.subTest(name=name), self.assertRaisesRegex(ValueError, "observer bytes differ"):
                self.invoke("install")
            put(self.tools, name, original)
        self.assertFalse(self.receipt().exists())
        self.baseline()

    def test_blog_public_render_drift_compensates_and_verifies_recovery(self):
        self.use_blog_fixture()
        baseline = {"fingerprints": {"home": "old"}, "phase": "old"}
        candidate = {"fingerprints": {"home": "changed"}, "phase": "new"}
        restored = {**baseline, "phase": "restored"}
        with patch.object(
                install, "blog_smoke", side_effect=[baseline, candidate, restored]) as smoke:
            with self.assertRaisesRegex(ValueError, "Blog public render drift"):
                self.invoke("install")
        self.assertEqual([c.args[-1] for c in smoke.call_args_list], ["old", "new", "restored"])
        result = self.invoke("status")
        self.assertEqual(result["paths"], {ASSET: "restored"})
        self.assertEqual(result["phase"], "rolled-back")
        self.assertEqual(result["blog_recovery"], "sampled-public-baseline-verified")
        self.baseline()

    def test_blog_failed_recovery_smoke_holds_after_disk_restore(self):
        self.use_blog_fixture()
        baseline = {"fingerprints": {"home": "old"}, "phase": "old"}
        with patch.object(
                install, "blog_smoke", side_effect=[baseline, ValueError("candidate unavailable"),
                                                   ValueError("public response unavailable")]):
            with self.assertRaisesRegex(ValueError, "disk restored; sampled public baseline unverified"):
                self.invoke("install")
        result = self.invoke("status")
        self.assertEqual(result["paths"], {ASSET: "restored"})
        self.assertEqual(result["phase"], "disk-restored")
        self.assertEqual(result["blog_disk_baseline"], {ASSET: self.plan["changes"][0]["old"]})
        self.assertEqual(result["blog_recovery"], "sampled-public-baseline-unverified")
        self.baseline()
        # An unfinished receipt blocks another release until the same receipt closes.
        with self.assertRaisesRegex(ValueError, "recover unfinished release"):
            self.invoke("install", {**self.plan, "approval": "another synthetic approval"})
        disk = install.stamp(self.root / ASSET)
        for response in (ValueError("Blog smoke stylesheet does not match release phase"),
                         {"phase": "restored", "fingerprints": {"home": "different"}}):
            with self.subTest(response=response), patch.object(
                    install, "blog_smoke", side_effect=[response]):
                with self.assertRaisesRegex(ValueError, "sampled public baseline unverified"):
                    self.invoke("rollback")
            self.assertEqual(self.invoke("status")["phase"], "disk-restored")
            self.assertEqual(install.stamp(self.root / ASSET), disk)
        with patch.object(
                install, "blog_smoke", return_value={**baseline, "phase": "restored"}) as smoke:
            self.assertEqual(self.invoke("rollback")["phase"], "rolled-back")
            self.assertEqual(smoke.call_args.args[-1], "restored")
        self.assertEqual(self.invoke("status")["blog_recovery"], "sampled-public-baseline-verified")
        self.assertEqual(install.stamp(self.root / ASSET), disk)

    def test_blog_profile_reuses_lock_keep_inventory_and_interrupted_rollback(self):
        self.use_blog_fixture()
        self.state.mkdir(mode=0o700)
        with install.directory(self.state) as fd:
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
            with self.assertRaises(BlockingIOError):
                self.invoke("install")
        self.blog_files[next(iter(self.blog_files))] = "different"
        with self.assertRaisesRegex(ValueError, "Blog filesystem dependency drift"):
            self.invoke("install")
        self.blog_files = dict(blog_profile.FILE_PINS)
        for path, detail in [(ASSET, "inventory drift"), (LOADER, "inventory drift"),
                             (MODULE, "unrecognized path")]:
            put(self.root, path, b"drift")
            with self.assertRaisesRegex(ValueError, detail):
                self.invoke("install")
            if path in self.before:
                put(self.root, path, self.before[path])
            else:
                (self.root / path).unlink()
        self.assertFalse(self.receipt().exists())
        self.assertEqual(self.invoke("install")["paths"], {ASSET: "owned"})
        journal_path = self.receipt() / "journal.json"
        original = journal_path.read_bytes()
        journal = json.loads(original)
        self.assertEqual(journal["profile"], package.BLOG_PROFILE)
        self.assertEqual(journal["blog_smoke_before"]["phase"], "old")
        self.assertEqual(journal["blog_smoke_after"]["phase"], "new")
        self.assertEqual(self.blog_requests, [(r, after) for after in (False, True) for r in blog_smoke.ROUTES])
        self.assertEqual(set(journal["blog_smoke_after"]["responses"]), set(blog_smoke.ROUTES))
        receipt_approval = self.receipt() / "approval.json"
        exact_approval = receipt_approval.read_bytes()
        receipt_approval.write_bytes(exact_approval + b"\n")
        with self.assertRaisesRegex(ValueError, "exact recorded approval"):
            self.invoke("rollback")
        self.assertEqual((self.root / ASSET).read_bytes(), self.after[ASSET])
        receipt_approval.write_bytes(exact_approval)
        self.assertEqual(journal["tutor_unqualified"], self.blog_tutor)
        t = next(iter(self.blog_tutor))
        self.blog_tutor[t] = "2" * 64
        with self.assertRaisesRegex(ValueError, "contextual Tutor state changed"):
            self.invoke("rollback")
        self.blog_tutor[t] = "1" * 64
        del journal["profile"]
        journal_path.write_text(json.dumps(journal))
        with self.assertRaisesRegex(ValueError, "receipt profile differs"):
            self.invoke("status")
        journal_path.write_bytes(original)
        replace = install.replace_from

        def stop_after_undo(anchor, parent, name, exclusive):
            replace(anchor, parent, name, exclusive)
            raise KeyboardInterrupt("simulated interruption after undo rename")

        with patch.object(install, "replace_from", stop_after_undo), self.assertRaises(KeyboardInterrupt):
            self.invoke("rollback")
        self.assertEqual(self.invoke("status")["paths"], {ASSET: "restored"})
        self.assertEqual(self.invoke("rollback")["phase"], "rolled-back")
        self.baseline()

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
        for name in [package.THEME + "../foreign", package.HERO, package.ROOTS[2] + "another.php", package.VIDEO, package.FORM]:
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

    def test_version_and_dependency_drift(self):
        for p in [package.THEME + "style.css", package.ROOTS[1] + "cas-bunny-uploader.php"]:
            with self.assertRaisesRegex(ValueError, "header changed"):
                install.check_headers(p, b"/*\n * Version: 99\n */\n", self.environment)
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
