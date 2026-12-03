#!/usr/bin/env python3
"""Item 41 (e1445): the Add Medium path stays narrow.

Pins the source shape so a later edit cannot quietly widen it into general taxonomy
administration or drop the course boundary. Companion to tests/test_course_medium_add.php,
which drives the real handler. Run: python3 tests/test_course_medium_add_contract.py
"""
import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
THEME = ROOT / "wp-content/themes/hello-elementor-child"
MEDIUM = (THEME / "inc/cas-course-medium.php").read_text(encoding="utf-8")
ROLE = (THEME / "inc/cas-content-role.php").read_text(encoding="utf-8")
JS = (THEME / "js/cas-medium-add.js").read_text(encoding="utf-8")
CSS = (THEME / "css/cas-medium-add.css").read_text(encoding="utf-8")


class MediumAddContract(unittest.TestCase):
    def test_role_gains_no_taxonomy_capability(self):
        start = ROLE.index("function cas_content_role_caps")
        caps = ROLE[start:ROLE.index("\n}", start)]
        for forbidden in ["manage_categories", "edit_terms", "delete_terms", "manage_terms", "manage_options"]:
            self.assertNotIn(f"'{forbidden}'", caps, f"the role must not be granted {forbidden}")

    def test_core_rest_is_never_intercepted(self):
        """Core's terms endpoint must stay closed; no filter may open it."""
        for forbidden in ["rest_request_before_callbacks", "rest_request_after_callbacks",
                          "user_has_cap", "map_meta_cap", "add_cap("]:
            self.assertNotIn(forbidden, MEDIUM, f"{forbidden} must not appear: core stays untouched")

    def test_only_a_project_owned_action_is_added(self):
        self.assertIn("add_action( 'wp_ajax_cas_medium_add'", MEDIUM)
        self.assertNotIn("wp_ajax_nopriv_cas_medium_add", MEDIUM, "the action must never be reachable logged out")

    def test_course_context_is_required_before_creating(self):
        body = MEDIUM[MEDIUM.index("add_action( 'wp_ajax_cas_medium_add'"):]
        body = body[:body.index("\n} );")]
        # Course must be parsed, required, and authorized before the insert.
        order = ["cas_medium_add_course_id", "if ( ! $course_id )", "cas_medium_add_can_edit_course", "wp_insert_term"]
        positions = [body.index(step) for step in order]
        self.assertEqual(positions, sorted(positions), "course checks must precede the insert")
        self.assertIn("which course you are editing", body, "an unknown course must be refused clearly")

    def test_authorization_is_role_and_object_level(self):
        helper = MEDIUM[MEDIUM.index("function cas_medium_add_can_edit_course"):]
        helper = helper[:helper.index("\n}")]
        self.assertIn("cas_content_is_user", helper)
        self.assertIn("'courses' === $post->post_type", helper)
        self.assertIn("(int) $post->post_author === (int) $user_id", helper)
        self.assertIn("user_can( $user_id, 'edit_post', $post->ID )", helper)
        self.assertIn("'trash' !== $post->post_status", helper)

    def test_nonce_and_method_are_checked(self):
        body = MEDIUM[MEDIUM.index("add_action( 'wp_ajax_cas_medium_add'"):]
        body = body[:body.index("\n} );")]
        self.assertIn("wp_verify_nonce", body)
        self.assertIn("CAS_MEDIUM_ADD_NONCE", body)
        self.assertIn("'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' )", body)

    def test_creation_uses_core_only_and_fixed_taxonomy(self):
        self.assertIn("wp_insert_term( $name, CAS_MEDIUM_TAXONOMY )", MEDIUM)
        self.assertIn("const CAS_MEDIUM_TAXONOMY = 'course-category';", MEDIUM)
        # No hand-rolled term writing, and no course relationship writes.
        for forbidden in ["wp_update_term", "wp_delete_term", "wp_set_object_terms", "wp_set_post_terms", "$wpdb->insert"]:
            self.assertNotIn(forbidden, MEDIUM, f"{forbidden} must not appear")

    def test_duplicate_is_reported_not_hidden(self):
        body = MEDIUM[MEDIUM.index("add_action( 'wp_ajax_cas_medium_add'"):]
        body = body[:body.index("\n} );")]
        self.assertIn("term_exists", body)
        self.assertIn("already exists", body)
        self.assertIn("409", body)

    def test_audit_uses_the_existing_pattern(self):
        self.assertIn("cas_audit_log( 'medium-created'", MEDIUM)
        self.assertIn("function_exists( 'cas_audit_log' )", MEDIUM)

    def test_control_is_placed_beside_the_native_picker(self):
        """Placement moves our own node beside Tutor's wrapper; Tutor's markup is not edited."""
        self.assertIn("wrapper.parentElement.insertBefore(root, wrapper.nextSibling)", JS)
        self.assertIn("[data-cy=\"form-field-wrapper\"]", JS)
        # The named input is a React form name, not a DOM contract, so the label is the anchor.
        self.assertIn("label.textContent.trim() !== 'Medium'", JS)
        self.assertIn("label.closest('[data-cy=\"form-field-wrapper\"]')", JS)
        # The native field must never be renamed, replaced or removed.
        for forbidden in ["removeChild", ".remove()", "name = '", "removeAttribute('name')"]:
            self.assertNotIn(forbidden, JS, f"the native picker must not be altered: {forbidden}")

    def test_the_portal_popover_is_never_searched_from_inside_the_wrapper(self):
        """Tutor renders the picker list in a portal on document.body, not in the field wrapper."""
        self.assertNotIn("findSearch", JS)
        self.assertNotIn("placeholder=\"Search\"", JS)
        self.assertNotIn("typeInto", JS)

    def test_stock_add_is_neutralised_with_an_explanation(self):
        self.assertIn("cas-medium-stock-add-hidden", JS)
        self.assertIn("cas-medium-stock-add-hidden", CSS)
        self.assertIn("aria-disabled", JS)
        self.assertIn("Use \u201cAdd a Medium\u201d below", JS)
        self.assertIn("cas-medium-stock-add-hint", CSS)

    def test_one_truthful_conditional_instruction(self):
        """One instruction covers create and duplicate, keyed on what the person can see."""
        # The Search-visible branch.
        self.assertIn("Search box", JS)
        self.assertIn("exact name", JS)
        self.assertIn("clear or change", JS)
        self.assertIn("wait for the results to update", JS)
        self.assertIn("search for the name again", JS)
        self.assertIn("select it", JS)
        # The Search-absent / still-not-appearing fallback.
        self.assertIn("If Search is not there", JS)
        self.assertIn("save your edits", JS)
        self.assertIn("reopen this course", JS)
        # Honest disclaimer, and no auto-save claim.
        self.assertIn("been saved or selected for you", JS)

    def test_no_unreliable_empty_list_detector(self):
        """The archived control has no named categories input and no list toggle."""
        for absent in ["listIsEmpty", "listTrigger", "trigger.disabled",
                       'input[name="course_categories"]', "course_categories"]:
            self.assertNotIn(absent, JS, f"no detector may depend on {absent}")
        self.assertNotIn("readOnly", JS)

    def test_does_not_promise_a_tab_switch_refetch(self):
        """A tab switch is unverified, so it must not be offered as a refresh."""
        for claim in ["Lessons tab", "switch tab", "switch to the Lessons"]:
            self.assertNotIn(claim, JS, f"must not promise: {claim}")

    def test_never_assigns_or_claims_a_result(self):
        # Must not write the chosen value into the course field or the form.
        self.assertNotIn(".value = name", JS)
        self.assertNotIn("selected for you and", JS)
        # Must not claim the term is listed, shown, or auto-saved.
        for claim in ["is now listed", "now shows", "now available", "automatically saved"]:
            self.assertNotIn(claim, JS, f"must not claim: {claim}")

    def test_no_query_interceptor_or_vendor_patch(self):
        """The fix is instructions; it must not reach into Tutor's request layer."""
        for forbidden in ["XMLHttpRequest", "interceptors", "axios", "fetch =", "Route it to",
                          "staleTime", "invalidateQueries", "queryClient"]:
            self.assertNotIn(forbidden, JS, f"must not appear: {forbidden}")
        # And no permission change anywhere in the server module.
        for forbidden in ["user_has_cap", "map_meta_cap", "add_cap(", "rest_request_"]:
            self.assertNotIn(forbidden, MEDIUM, f"no capability or REST interception: {forbidden}")

    def test_unsaved_edits_and_native_save_are_untouched(self):
        """The control prevents its own navigation and submits only its own fields."""
        self.assertIn("event.preventDefault()", JS)
        self.assertIn("new URLSearchParams({", JS)
        self.assertNotIn("post_title", JS)
        self.assertNotIn("form.submit()", JS)
        self.assertNotIn("location.reload", JS)

    def test_ui_is_project_owned_not_an_interceptor(self):
        """The control is rendered by the project, not spliced into Tutor's request."""
        self.assertIn("'tutor_course_builder_footer'", MEDIUM)
        self.assertIn("data-course=", MEDIUM)
        self.assertIn("role=\"status\"", MEDIUM)
        self.assertIn('aria-labelledby="cas-medium-add-title"', MEDIUM)
        # No patching of vendor routes, axios, or fetch interception.
        for forbidden in ["XMLHttpRequest", "axios", "interceptors", "Route it to"]:
            self.assertNotIn(forbidden, JS, f"{forbidden} suggests interception")

    def test_client_posts_only_to_the_project_action(self):
        self.assertIn("'cas_medium_add'", JS)
        self.assertIn("URLSearchParams", JS)
        # Ignore prose: strip comments before checking the client never addresses core's route.
        code = re.sub(r"/\*.*?\*/", "", JS, flags=re.S)
        code = re.sub(r"(?m)^\s*//.*$", "", code)
        self.assertNotIn("/wp/v2/", code, "the client must not address core's terms route")
        self.assertNotIn("course-category", code, "the client must not name the taxonomy route")
        self.assertIn("same-origin", JS)

    def test_unrelated_work_is_not_folded_in(self):
        """Item 38 tags and items 40/43 photos stay separate."""
        self.assertNotIn("_cas_course_photo", MEDIUM)
        self.assertNotIn("course-tag' )", MEDIUM)


if __name__ == "__main__":
    unittest.main(verbosity=2)
