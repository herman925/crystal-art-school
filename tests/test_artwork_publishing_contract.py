#!/usr/bin/env python3
"""Contract and synthetic behaviour for artwork publishing (owner item 37 / e1304, review R001).

Scheduled publishing was never planned for artwork. The Scheduled option must be gone from
the artwork Status menu, no button or control labelled Schedule may publish an artwork
immediately, an artwork that is already scheduled must survive an ordinary save and
Quick Edit, and drafts, deliberate publish, updates, Published-to-Draft and every other
post type must keep working.

Payloads are modelled on what the shipped editor and list screen actually send, per the
independent re-review:
  - an ordinary block-editor save of a future-dated draft sends status=future
  - an ordinary block-editor save of an OVERDUE scheduled record sends status=publish, because
    core reports future+near-date as published, so the button reads Save
  - an ordinary block-editor save of a still-future scheduled record sends status=future
  - Quick Edit always sends _status, falling back to the first entry (publish) once Scheduled
    is removed
The harness reproduces core's pre-filter status conversion so these are the arrays the
module really receives.

The behaviour half runs the real module with WordPress stubbed in memory: no database,
HTTP, browser or persistent state. Anything depending on core's own rendering (the Status
menu markup, the button label) is source-verified and labelled as such.
"""
import json
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
THEME = ROOT / "wp-content/themes/hello-elementor-child"
MODULE = THEME / "inc/cas-artwork-publishing.php"
SCRIPT = THEME / "js/cas-artwork-publishing.js"
FUNCTIONS = THEME / "functions.php"
HARNESS = ROOT / "tests/fixtures/artwork_publishing_harness.php"

NOW = "2026-12-02 10:00:00"
FUTURE = "2026-12-09 09:00:00"
PAST = "2026-11-20 09:00:00"
QUICK_EDIT_STATUSES = {
    "-1": "&mdash; No Change &mdash;",
    "publish": "Published",
    "future": "Scheduled",
    "private": "Private",
    "pending": "Pending Review",
    "draft": "Draft",
}


def run_harness(insert_cases=(), rest_cases=(), quick_edit_cases=(), existing=None):
    payload = {
        "now": NOW,
        "now_gmt": NOW,
        "existing": existing or {},
        "insert_cases": list(insert_cases),
        "rest_cases": list(rest_cases),
        "quick_edit_cases": list(quick_edit_cases),
    }
    done = subprocess.run(
        ["php", str(HARNESS), str(MODULE)],
        input=json.dumps(payload),
        text=True,
        capture_output=True,
        check=True,
        timeout=20,
    )
    if done.stderr:
        raise AssertionError("harness stderr: " + done.stderr[-600:])
    return json.loads(done.stdout)


def insert_case(name, post_type="cas_artwork", core_status="draft", date=FUTURE, post_id=0, requested="draft", quick_edit=False):
    """core_status is the status core derives; requested is what the caller actually asked for."""
    return {
        "name": name,
        "data": {
            "post_type": post_type,
            "post_status": core_status,
            "post_date": date,
            "post_date_gmt": date,
            "post_modified": date,
            "post_modified_gmt": date,
        },
        "postarr": {"ID": post_id, "post_status": requested},
        "quick_edit": quick_edit,
    }


def strip_php_comments(source):
    """Keep code only: a doc comment that names a core function is not a call to it."""
    without_blocks = re.sub(r"/\*.*?\*/", "", source, flags=re.S)
    return re.sub(r"(?m)^\s*//.*$", "", without_blocks)


class ArtworkPublishingStatic(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.source = MODULE.read_text(encoding="utf-8")
        cls.code = strip_php_comments(cls.source)
        cls.script = SCRIPT.read_text(encoding="utf-8")
        cls.functions = FUNCTIONS.read_text(encoding="utf-8")

    def test_module_is_loaded_after_the_artwork_type_and_cannot_fatal_a_partial_deploy(self):
        self.assertLess(self.functions.index("'/inc/cas-gallery.php'"), self.functions.index("'/inc/cas-artwork-publishing.php'"))
        require = self.functions[self.functions.index("'/inc/cas-artwork-publishing.php'") - 400:self.functions.index("'/inc/cas-artwork-publishing.php'") + 60]
        self.assertIn("is_readable(", require, "a partial deploy must not fatal the theme")
        self.assertIn("if ( ! defined( 'CAS_ARTWORK_POST_TYPE' ) ) { return; }", " ".join(self.source.split()),
                      "a reverse rollback of cas-gallery.php must not fatal the theme")

    def test_scope_is_the_artwork_post_type_only(self):
        collapsed = " ".join(self.source.split())
        self.assertIn("CAS_ARTWORK_POST_TYPE !== ( $data['post_type'] ?? '' )", collapsed)
        self.assertIn("'rest_pre_insert_' . CAS_ARTWORK_POST_TYPE", collapsed)
        self.assertIn("CAS_ARTWORK_POST_TYPE === $post_type", collapsed)
        for other in ("'post'", "'courses'", "'lesson'", "'cas_showcase'", "'page'"):
            self.assertNotIn(other, collapsed, f"the artwork restriction must not name {other}")

    def test_no_capability_nonce_or_role_is_added_removed_or_replaced(self):
        for forbidden in (
            "add_cap(", "remove_cap(", "add_role(", "remove_role(", "user_has_cap",
            "map_meta_cap", "wp_set_current_user", "current_user_can", "wp_verify_nonce",
            "wp_create_nonce", "check_admin_referer",
        ):
            self.assertNotIn(forbidden, self.code, f"{forbidden} has no place in a feature restriction")

    def test_no_content_is_written_migrated_or_scheduled_completed(self):
        collapsed = " ".join(self.code.split())
        for forbidden in (
            "wp_insert_post(", "wp_update_post(", "wp_delete_post(", "update_post_meta(",
            "wp_schedule_event", "wp_publish_post(",
        ):
            self.assertNotIn(forbidden, collapsed)

    def test_cron_and_stored_schedules_are_never_touched(self):
        self.assertNotIn("_future_post_hook", self.source)
        self.assertNotIn("_publish_post_hook", self.source)
        self.assertNotIn("update_option(", self.source)

    def test_status_menu_removal_targets_the_scheduled_radio_option(self):
        """Source-verified against the shipped editor markup, not stub-verified.

        WP 7.1.3 wp-includes/js/dist/editor.js renders the Status menu as a RadioControl
        with className 'editor-change-status__options'; each option is
        'components-radio-control__option' containing input[value="future"].
        """
        css = self.source[self.source.index("function cas_artwork_publishing_css"):]
        scheduled = 'body.post-type-cas_artwork .editor-change-status__options .components-radio-control__option:has(input[value="future"])'
        self.assertIn(scheduled, css)

    def test_no_status_or_date_selector_is_unscoped(self):
        css = self.source[self.source.index("function cas_artwork_publishing_css"):self.source.index("add_action( 'admin_enqueue_scripts'")]
        css = css[css.index("<<<'CSS'") + len("<<<'CSS'"):css.index("CSS;")]
        selectors = [line.strip().rstrip(",").strip() for line in css.splitlines()]
        selectors = [s for s in selectors if s.startswith("body.")]
        self.assertTrue(selectors, "the artwork CSS must contain scoped selectors")
        for selector in selectors:
            self.assertTrue(selector.startswith("body.post-type-cas_artwork"), f"unscoped selector: {selector}")

    def test_client_script_does_not_convert_schedule_to_publish(self):
        """Converting the derived request would make a button labelled Schedule quietly publish."""
        collapsed = " ".join(self.script.split())
        self.assertNotIn("'editor.preSavePost'", collapsed)
        self.assertNotIn("hooks.addFilter", collapsed)
        # The only place status becomes publish is the explicit "Publish now" action.
        self.assertEqual(collapsed.count("status: 'publish'"), 1)
        self.assertIn("function publishNow()", collapsed)

    def test_client_script_uses_documented_slots_only(self):
        collapsed = " ".join(self.script.split())
        self.assertIn("editor.PluginPostStatusInfo", collapsed)
        self.assertIn("editor.PluginPrePublishPanel", collapsed)
        # No DOM rewriting of core's own controls, and no direct REST call.
        for forbidden in ("querySelector", "innerHTML", "textContent", "fetch(", "XMLHttpRequest"):
            self.assertNotIn(forbidden, collapsed)

    def test_client_script_publish_now_is_explicit_and_saves(self):
        collapsed = " ".join(self.script.split())
        self.assertIn("'Publish now'", collapsed)
        self.assertIn("dispatch.editPost( { status: 'publish' } )", collapsed)
        self.assertIn("dispatch.savePost()", collapsed)

    def test_client_script_is_scoped_and_survives_a_partial_deploy(self):
        collapsed = " ".join(self.script.split())
        self.assertIn("var POST_TYPE = 'cas_artwork'", collapsed)
        self.assertIn("'cas_artwork'", collapsed)
        for post_type in ("'post'", "'courses'", "'lesson'"):
            self.assertNotIn(post_type, collapsed)
        self.assertIn("is_readable( $path )", " ".join(self.source.split()))

    def test_documented_quick_edit_filter_is_used(self):
        self.assertIn("'quick_edit_statuses'", self.source)


class ArtworkPublishingBehaviour(unittest.TestCase):
    def one(self, case, existing=None):
        return run_harness(insert_cases=[case], existing=existing)["insert"][0]

    # --- the two ordinary paths the re-review found broken ---------------------------

    def test_overdue_scheduled_artwork_saved_from_the_block_editor_stays_scheduled(self):
        """The editor reports an overdue scheduled record as published, so it posts status=publish."""
        case = insert_case("block editor save, overdue", core_status="publish", date=PAST, post_id=486, requested="publish")
        result = self.one(case, existing={"486": "future"})
        self.assertEqual(result["outcome"], "saved")
        self.assertEqual(result["data"]["post_status"], "future", "an overdue scheduled artwork must not be published")
        self.assertEqual(result["data"]["post_date"], PAST, "its stored date must not be rewritten")

    def test_still_future_scheduled_artwork_saved_from_the_block_editor_stays_scheduled(self):
        case = insert_case("block editor save, still future", core_status="future", date=FUTURE, post_id=486, requested="future")
        result = self.one(case, existing={"486": "future"})
        self.assertEqual(result["outcome"], "saved")
        self.assertEqual(result["data"]["post_status"], "future")
        self.assertEqual(result["data"]["post_date"], FUTURE)

    def test_quick_edit_on_a_scheduled_artwork_is_refused_not_published(self):
        """Scheduled is removed from the list, so the browser submits the first entry, publish."""
        case = insert_case("quick edit, overdue", core_status="publish", date=PAST, post_id=486, requested="publish", quick_edit=True)
        result = self.one(case, existing={"486": "future"})
        self.assertEqual(result["outcome"], "refused")
        self.assertEqual(result["response"], 409)
        self.assertIn("scheduled", result["message"].lower())

    def test_quick_edit_on_a_still_future_scheduled_artwork_does_not_publish_it(self):
        case = insert_case("quick edit, still future", core_status="future", date=FUTURE, post_id=486, requested="future", quick_edit=True)
        result = self.one(case, existing={"486": "future"})
        # An explicit future request on a stored scheduled record is a plain save of that
        # record, not a schedule attempt. Quick Edit cannot send it once the option is
        # removed, but if it did, the record must still not be published.
        self.assertEqual(result["outcome"], "saved")
        self.assertEqual(result["data"]["post_status"], "future")

    # --- future-dated drafts: never a Schedule button that publishes ------------------

    def test_a_schedule_button_on_a_future_dated_draft_is_refused_with_a_way_to_continue(self):
        """The shipped editor sends status=future for a future-dated draft, because it derives Schedule."""
        case = insert_case("block editor Schedule press", core_status="future", date=FUTURE, post_id=500, requested="future")
        result = self.one(case, existing={"500": "draft"})
        self.assertEqual(result["outcome"], "refused")
        self.assertEqual(result["response"], 409)
        self.assertIn("draft", result["message"].lower(), "the message must tell the person they can keep editing")

    def test_a_schedule_press_with_a_past_date_is_refused_not_published(self):
        case = insert_case("schedule press, past date", core_status="future", date=PAST, post_id=0, requested="future")
        result = self.one(case)
        self.assertEqual(result["before_filter_status"], "publish", "core's conversion must be what the test relies on")
        self.assertEqual(result["outcome"], "refused")
        self.assertEqual(result["response"], 409)

    def test_explicit_publish_now_on_a_future_dated_draft_publishes_immediately(self):
        """The scripted Publish now sends status=publish; the server pins the date."""
        case = insert_case("Publish now", core_status="future", date=FUTURE, post_id=500, requested="publish")
        result = self.one(case, existing={"500": "draft"})
        self.assertEqual(result["outcome"], "saved")
        self.assertEqual(result["data"]["post_status"], "publish")
        self.assertEqual(result["data"]["post_date"], NOW)
        self.assertEqual(result["data"]["post_date_gmt"], NOW)
        self.assertEqual(result["data"]["post_modified"], NOW)

    # --- unchanged ordinary workflows -------------------------------------------------

    def test_ordinary_draft_save_is_unchanged(self):
        result = self.one(insert_case("draft", core_status="draft", date=PAST, requested="draft"))
        self.assertEqual(result["outcome"], "saved")
        self.assertEqual(result["data"]["post_status"], "draft")
        self.assertEqual(result["data"]["post_date"], PAST)

    def test_new_draft_with_a_future_date_stays_a_draft(self):
        result = self.one(insert_case("future-dated draft", core_status="draft", date=FUTURE, requested="draft"))
        self.assertEqual(result["outcome"], "saved")
        self.assertEqual(result["data"]["post_status"], "draft")

    def test_quick_edit_on_an_ordinary_draft_still_works(self):
        case = insert_case("quick edit draft", core_status="draft", date=PAST, post_id=500, requested="draft", quick_edit=True)
        result = self.one(case, existing={"500": "draft"})
        self.assertEqual(result["outcome"], "saved")
        self.assertEqual(result["data"]["post_status"], "draft")

    def test_deliberate_immediate_publish_is_unchanged(self):
        result = self.one(insert_case("publish now", core_status="publish", date=NOW, requested="publish"))
        self.assertEqual(result["outcome"], "saved")
        self.assertEqual(result["data"]["post_status"], "publish")
        self.assertEqual(result["data"]["post_date"], NOW)

    def test_update_of_published_artwork_keeps_its_publication_date(self):
        result = self.one(insert_case("update published", core_status="publish", date=PAST, post_id=500, requested="publish"), existing={"500": "publish"})
        self.assertEqual(result["outcome"], "saved")
        self.assertEqual(result["data"]["post_status"], "publish")
        self.assertEqual(result["data"]["post_date"], PAST)

    def test_published_to_draft_still_works(self):
        result = self.one(insert_case("published to draft", core_status="draft", date=PAST, post_id=500, requested="draft"), existing={"500": "publish"})
        self.assertEqual(result["outcome"], "saved")
        self.assertEqual(result["data"]["post_status"], "draft")

    def test_private_save_is_untouched(self):
        result = self.one(insert_case("private", core_status="private", date=PAST, post_id=500, requested="private"), existing={"500": "publish"})
        self.assertEqual(result["outcome"], "saved")
        self.assertEqual(result["data"]["post_status"], "private")

    # --- every other post type keeps core scheduling ----------------------------------

    def test_every_other_post_type_keeps_core_scheduling(self):
        for post_type in ("post", "page", "courses", "lesson", "cas_showcase", "cas_faq"):
            with self.subTest(post_type=post_type):
                result = self.one(insert_case(post_type, post_type=post_type, core_status="future", date=FUTURE, requested="publish"))
                self.assertEqual(result["outcome"], "saved")
                self.assertEqual(result["data"]["post_status"], "future", "core scheduling must remain for other types")
                self.assertEqual(result["data"]["post_date"], FUTURE)

    def test_other_post_types_still_publish_normally(self):
        result = self.one(insert_case("post publish", post_type="post", core_status="publish", date=NOW, requested="publish"))
        self.assertEqual(result["outcome"], "saved")
        self.assertEqual(result["data"]["post_status"], "publish")

    # --- REST path --------------------------------------------------------------------

    def test_rest_refuses_a_schedule_request_for_a_future_dated_draft(self):
        case = run_harness(rest_cases=[{"name": "draft schedule", "prepared": {"post_status": "future"}, "request": {"id": 500, "status": "future"}}], existing={"500": "draft"})["rest"][0]
        self.assertEqual(case["outcome"], "error")
        self.assertEqual(case["status"], 409)

    def test_rest_leaves_ordinary_saves_alone(self):
        out = run_harness(
            existing={"486": "future", "500": "draft"},
            rest_cases=[
                {"name": "draft", "prepared": {"post_status": "draft"}, "request": {"id": 500, "status": "draft"}},
                {"name": "publish now", "prepared": {"post_status": "publish"}, "request": {"id": 500, "status": "publish"}},
                {"name": "existing scheduled", "prepared": {"post_status": "future"}, "request": {"id": 486, "status": "future"}},
            ],
        )["rest"]
        self.assertEqual((out[0]["outcome"], out[0]["status"]), ("prepared", "draft"))
        self.assertEqual((out[1]["outcome"], out[1]["status"]), ("prepared", "publish"))
        self.assertEqual((out[2]["outcome"], out[2]["status"]), ("prepared", "future"))

    # --- Quick Edit list --------------------------------------------------------------

    def test_quick_edit_drops_scheduled_for_artwork_only(self):
        out = run_harness(quick_edit_cases=[
            {"name": "artwork", "statuses": QUICK_EDIT_STATUSES, "post_type": "cas_artwork"},
            {"name": "post", "statuses": QUICK_EDIT_STATUSES, "post_type": "post"},
            {"name": "courses", "statuses": QUICK_EDIT_STATUSES, "post_type": "courses"},
        ])["quick_edit"]
        artwork, post, courses = out[0]["statuses"], out[1]["statuses"], out[2]["statuses"]
        self.assertNotIn("future", artwork)
        self.assertEqual(artwork["publish"], "Published")
        self.assertEqual(artwork["draft"], "Draft")
        self.assertEqual(post, QUICK_EDIT_STATUSES)
        self.assertEqual(courses, QUICK_EDIT_STATUSES)


class ArtworkPublishingGaps(unittest.TestCase):
    """Gaps this suite cannot close by source or stub test. Each one needs real WordPress."""

    def test_gap_is_documented(self):
        gaps = MODULE.read_text(encoding="utf-8")
        self.assertIn("Reported limitations", gaps, "the module must point at its documented limitations")
        doc = (ROOT / "docs/ARTWORK-PUBLISHING-2026-12-02.md")
        text = doc.read_text(encoding="utf-8")
        for phrase in ("Chrome", "Status menu", "wp_insert_post_data", "rollback", "Publish now"):
            self.assertIn(phrase, text, f"the limitations document must cover {phrase}")


if __name__ == "__main__":
    unittest.main(verbosity=2)
