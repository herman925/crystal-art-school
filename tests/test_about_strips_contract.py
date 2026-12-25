#!/usr/bin/env python3
"""Static contract for the two independent About photograph strips.

The behavioural half of this is tests/fixtures/about_strips_harness.php, which runs the real
save function in memory. This file checks the things a static read can prove and a fixture
cannot: that the two strips are wired in the page, the hub and the loader, that the shared
renderer no longer pairs them, and that neither module can reach into the other's set.
"""

import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
INC = ROOT / "wp-content" / "themes" / "hello-elementor-child" / "inc"
ABOUT = (INC / "cas-about.php").read_text(encoding="utf-8")
SETS = (INC / "cas-about-photo-sets.php").read_text(encoding="utf-8")
MODULE = (INC / "cas-content-about-photos.php").read_text(encoding="utf-8")
HUB = (INC / "cas-content-hub.php").read_text(encoding="utf-8")
LOADER = (INC / "cas-content-editor.php").read_text(encoding="utf-8")
UI = (INC / "cas-content-ui.php").read_text(encoding="utf-8")
JS = (INC.parent / "js" / "cas-about-photos.js").read_text(encoding="utf-8")
CSS = (INC.parent / "css" / "cas-about-photos.css").read_text(encoding="utf-8")


def block(source: str, start: str, end: str) -> str:
    """The text from `start` to `end`. A function that ends the file has no trailing newline."""
    begin = source.index(start)
    try:
        stop = source.index(end, begin)
    except ValueError:
        # File-final function: take the closing brace that ends the file.
        stop = len(source.rstrip())
        if not source[:stop].endswith("}"):
            raise
        return source[begin:stop] + "\n"
    return source[begin:stop]


class StripDefinitions(unittest.TestCase):
    def test_cas_about_guards_its_sets_module_require(self):
        """Review #3, B2: a partial deploy must degrade, not fatal."""
        self.assertIn("is_readable( $cas_about_sets )", ABOUT,
                      "the require must be existence-guarded, or a partial deploy fatals")
        self.assertIn("require_once $cas_about_sets;", ABOUT)
        self.assertNotIn("require_once __DIR__ . '/cas-about-photo-sets.php';", ABOUT,
                         "the bare form is the fatal this guards against")
        self.assertIn("function cas_about_sets_loaded()", ABOUT)
        self.assertNotIn("function cas_about_photo_sets(", ABOUT,
                         "the sets must not be defined twice")
        self.assertNotIn("const CAS_ABOUT_LOWER_SNAPSHOT", ABOUT)

    def test_cas_about_defines_the_constants_it_needs_at_load_time(self):
        """Hook names are built from these at load time, so either file can ship alone."""
        for name in ("CAS_ABOUT_PHOTO_POST_TYPE", "CAS_ABOUT_PHOTO_META_SET"):
            self.assertIn("if ( ! defined( '%s' ) ) {" % name, ABOUT,
                          "%s must be guarded so cas-about.php can load without the sets module" % name)
            self.assertIn("if ( ! defined( '%s' ) ) {" % name, SETS,
                          "%s must be guarded in the sets module too" % name)

    def test_four_sets_with_two_live_drawing_strips(self):
        sets = block(SETS, "function cas_about_photo_sets()", "\n}\n")
        for key in ("'live-drawing'", "'live-drawing-lower'", "'exhibition'", "'artful-living'"):
            self.assertIn(key, sets, f"missing set {key}")

    def test_only_the_two_live_drawing_strips_are_managed(self):
        managed = block(SETS, "function cas_about_managed_strips()", "\n}\n")
        self.assertEqual(re.findall(r"'(live-drawing[a-z-]*)'", managed), ["live-drawing", "live-drawing-lower"])
        self.assertNotIn("exhibition", managed)
        self.assertNotIn("artful-living", managed)

    def test_lower_strip_has_its_own_shipped_stand_in(self):
        sets = block(SETS, "function cas_about_photo_sets()", "\n}\n")
        lower = sets[sets.index("'live-drawing-lower'") :]
        lower = lower[: lower.index("'exhibition'")]
        self.assertIn("livedrawing-1.jpg", lower, "the lower strip must still render the shipped photographs")
        self.assertIn("livedrawing-6.jpg", lower)


class RenderPath(unittest.TestCase):
    def test_each_strip_renders_its_own_set(self):
        decks = block(SETS, "function cas_about_livedrawing_decks()", "\n}\n")
        self.assertIn("cas_about_photo_items( 'live-drawing' )", decks)
        self.assertIn("cas_about_photo_items( 'live-drawing-lower' )", decks)
        self.assertNotIn("shuffle(", decks, "a shuffled deck cannot honour a saved order")

    def test_the_page_pairs_the_rails_because_the_decks_can_share_photographs(self):
        page = block(ABOUT, "<?php\n\t\t\t/* TWO carousels stacked", "</div>\n\t\t\t<?php\n\t\t\t/* The three biography blocks")
        upper = re.search(r"cas_about_carousel\( 'car-livedrawing', '([^']+)', \$live_a, 5300, 700, '([^']+)' \)", page)
        lower = re.search(r"cas_about_carousel\( 'car-livedrawing-b', '([^']+)', \$live_b, 6900, 700, '([^']+)' \)", page)
        self.assertIsNotNone(upper, "the upper rail must pass a partner id: the decks can share photographs")
        self.assertIsNotNone(lower, "the lower rail must pass a partner id")
        self.assertEqual(upper.group(2), "car-livedrawing-b", "the rails must point at each other")
        self.assertEqual(lower.group(2), "car-livedrawing")
        self.assertIn("upper strip", upper.group(1))
        self.assertIn("lower strip", lower.group(1))

    def test_the_initializer_stores_once_and_never_rereads_the_upper_deck(self):
        capture = block(SETS, "function cas_about_photo_lower_snapshot_capture()", "\n}\n")
        # Repeat-safe: bails out when a capture already exists.
        self.assertIn("if ( 'absent' !== cas_about_photo_lower_snapshot_state() )", capture)
        self.assertIn("update_option( CAS_ABOUT_LOWER_SNAPSHOT, $ids, false )", capture)
        # Writes nothing but the option: no posts created, moved or published.
        for forbidden in ("wp_insert_post", "wp_update_post", "update_post_meta", "set_post_thumbnail", "wp_delete_post"):
            self.assertNotIn(forbidden, capture, f"the initializer must not {forbidden}")
        # Registered before anything that can edit live-drawing in the same request.
        self.assertIn("add_action( 'init', 'cas_about_photo_lower_snapshot_capture', 1 )", SETS)

    def test_the_stand_in_reads_the_snapshot_not_the_live_upper_set(self):
        split = block(SETS, "function cas_about_photo_split_stand_in( $key )", "\n}\n")
        self.assertIn("cas_about_photo_lower_snapshot()", split)
        self.assertNotIn("cas_about_photo_items( 'live-drawing' )", split,
                         "a live read of the upper set is the coupling this initializer replaces")
        self.assertNotIn("get_posts(", split)

    def test_the_stand_in_rotates_so_no_frame_collides(self):
        capture = block(SETS, "function cas_about_photo_lower_snapshot_capture()", "\n}\n")
        self.assertIn("array_slice( $ids, $half )", capture,
                      "without the rotation both rails show the same photograph on every frame")

    def test_the_ready_flag_is_what_stops_the_stand_in_returning(self):
        items = block(SETS, "function cas_about_photo_read_items( $key )", "\n}\n")
        self.assertIn("if ( $items || cas_about_photo_ready( $key ) )", items)
        self.assertIn("foreach ( $sets[ $key ]['files'] as $file )", items)
        # The fallback must be reachable only after the readiness check has passed.
        self.assertLess(items.index("cas_about_photo_ready"), items.index("foreach ( $sets[ $key ]['files']"))


class SaveBoundary(unittest.TestCase):
    def test_the_set_is_checked_against_the_managed_list(self):
        apply = block(MODULE, "function cas_about_photos_apply(", "\n}\n")
        self.assertIn("! in_array( $set, cas_about_managed_strips(), true )", apply)

    def test_every_query_is_scoped_to_one_set_key(self):
        records = block(MODULE, "function cas_about_photos_records( $set )", "\n}\n")
        self.assertIn("CAS_ABOUT_PHOTO_META_SET, // phpcs:ignore", records)
        self.assertIn("'meta_value'  => $set,", records)
        self.assertEqual(records.count("'meta_value'"), 1, "a second unscoped query would leak the other strip")

    def test_a_save_requires_a_permutation_of_this_sets_rows(self):
        apply = block(MODULE, "function cas_about_photos_apply(", "\n}\n")
        self.assertIn("cas_about_photos_same_set( $order, $existing )", apply)
        self.assertIn("Nothing has been saved", apply)

    def test_the_nonce_is_bound_to_the_strip(self):
        apply = block(MODULE, "function cas_about_photos_apply(", "\n}\n")
        self.assertIn("wp_verify_nonce( wp_unslash( $nonce ), 'cas_content_about_photos_' . $set )", apply)

    def test_removal_is_unpublish_not_delete(self):
        apply = block(MODULE, "function cas_about_photos_store_plan(", "\n}\n")
        self.assertIn("'post_status' => 'draft'", apply)
        for forbidden in ("wp_delete_post", "wp_trash_post", "wp_delete_attachment", "wp_delete_object_term_relationships"):
            self.assertNotIn(forbidden, MODULE, f"{forbidden} makes a removal irreversible")

    def test_uploads_must_be_public_images(self):
        guard = block(MODULE, "function cas_about_photos_attachment_ok( $attachment )", "\n}\n")
        for required in ("'attachment' === get_post_type", "wp_attachment_is_image", "! cas_private_is", "array( 'trash', 'private' )"):
            self.assertIn(required, guard)

    def test_b1_an_unprepared_strip_cannot_be_emptied_by_an_ordinary_save(self):
        apply = block(MODULE, "function cas_about_photos_apply(", "\n}\n")
        self.assertIn("! $existing && cas_about_photos_has_stand_in( $set )", apply,
                      "an empty save on a strip that is still showing a stand-in must be refused")
        self.assertIn("'about_photos_unprepared'", apply)
        guard = block(MODULE, "function cas_about_photos_has_stand_in( $set )", "\n}\n")
        self.assertIn("cas_about_photo_ready( $set )", guard,
                      "a deliberately emptied strip is a legitimate state and must not be guarded")
        self.assertIn("cas_about_photo_split_stand_in( $set )", guard)

    def test_b1_the_save_control_is_disabled_while_unprepared(self):
        page = block(MODULE, "function cas_about_photos_page( $set )", "\n}\n")
        self.assertIn("if ( $commits ) {", page)
        self.assertIn("array( 'disabled' => 'disabled' )", page,
                      "the ordinary Save must not be clickable on an unprepared strip")

    def test_m1_mark_ready_is_scoped_to_managed_strips_and_published_records(self):
        rule = block(SETS, "function cas_about_photo_save_marks_ready( $set, $status )", "\n}\n")
        self.assertIn("in_array( $key, cas_about_managed_strips(), true )", rule,
                      "a draft in an unmanaged set must not remove its shipped fallback")
        self.assertIn("'publish' === $status", rule,
                      "a draft save must not mark a strip ready")
        save = block(ABOUT, "'save_post_' . CAS_ABOUT_PHOTO_POST_TYPE", "\n}\n")
        self.assertIn("cas_about_photo_save_marks_ready( $set,", save,
                      "the save handler must ask the extracted rule")

    def test_m6_readiness_is_written_only_after_readback_verification(self):
        apply = block(MODULE, "function cas_about_photos_store_plan(", "\n}\n")
        verify = apply.index("$after !== array_map( 'intval', $kept )")
        mark = apply.index("cas_about_photo_mark_ready( $set )")
        self.assertGreater(mark, verify, "a save that fails read-back must not mark the strip ready")

    def test_n4_prepare_is_atomic_and_retryable(self):
        commit = block(MODULE, "function cas_about_photos_commit_stand_in( $set )", "\n}\n")
        # Drafts until the commit point: a partial run is invisible on the public page.
        self.assertIn("'post_status' => 'draft',", commit)
        self.assertIn("cas_about_photo_mark_preparing( $set )", commit,
                      "the gate must be entered before any write")
        self.assertIn("cas_about_photo_demote( $published )", commit,
                      "a failed publish must demote what it published")
        # Retry reuses rows rather than inserting duplicates.
        self.assertIn("$have[ $attachment ]", commit)
        # Ready only after the publish loop AND its completeness read-back; a partial run
        # leaves the strip preparing, so the gate stays closed.
        publish_at = commit.index("$published = array();")
        self.assertGreater(commit.index("cas_about_photo_mark_ready( $set )"), publish_at)
        self.assertIn("$live !== $entitled", commit, "the complete visible order must verify before the gate opens")
        # A failed thumbnail must not publish a blank frame, and must not delete anything.
        self.assertIn("if ( ! set_post_thumbnail( $copy, $attachment ) )", commit)
        for forbidden in ("wp_delete_post(", "wp_trash_post(", "wp_delete_attachment("):
            self.assertNotIn(forbidden, commit, f"{forbidden} makes a partial prepare irreversible")

    def test_d1_the_commit_control_is_rendered_in_both_branches(self):
        """Review #4, D1: the Finish button must not live only in the stand-in branch."""
        page = block(MODULE, "function cas_about_photos_page( $set )", "\n}\n")
        # The records branch must render the control too, or a failed publish leaves no exit.
        records_branch = page[page.index("if ( $records && ! $show_stand_in ) {"):page.index("} elseif ( $show_stand_in ) {")]
        self.assertIn("cas_about_photos_commit_button(", records_branch,
                      "the records branch must render the Finish control")
        stand_in_branch = page[page.index("} elseif ( $show_stand_in ) {"):page.index("} else {\n\t\techo '<input type=\"hidden\" name=\"cas_photos_order\"")]
        self.assertIn("cas_about_photos_commit_button(", stand_in_branch,
                      "the stand-in branch must render the same control")
        # One helper, so the two branches cannot drift apart.
        helper = block(MODULE, "function cas_about_photos_commit_button( $finishing )", "\n}\n")
        self.assertIn('name="cas_photos_commit"', helper)
        self.assertEqual(page.count("cas_about_photos_commit_button("), 2,
                         "the control must be rendered from exactly one helper in two places")

    def test_d1_the_picker_and_save_stay_closed_while_preparing(self):
        page = block(MODULE, "function cas_about_photos_page( $set )", "\n}\n")
        self.assertIn("if ( $preparing ) {", page)
        self.assertIn("array( 'disabled' => 'disabled' )", page)
        picker = page[page.index("N3: the picker is NOT rendered"):page.index("<div class=\"cas-editor-actions\">")]
        self.assertIn("$editable = ! $commits && ! $frozen;", page)
        self.assertIn("if ( ! $editable ) {", picker,
                      "the picker must be closed whenever there is nothing to add to")

    def test_n3_page_set_is_guarded_in_its_own_right(self):
        lookup = block(MODULE, "function cas_about_photos_page_set( $page )", "\n}\n")
        self.assertIn("! cas_about_photos_sets_loaded()", lookup)
        self.assertIn("return '';", lookup)

    def test_n4_attachment_is_validated_before_inserting(self):
        commit = block(MODULE, "function cas_about_photos_commit_stand_in( $set )", "\n}\n")
        check = commit.index("cas_about_photos_attachment_ok( $attachment )")
        insert = commit.index("wp_insert_post(")
        self.assertLess(check, insert, "validate first, so no half-made rows need deleting")

    def test_n1_a_failed_snapshot_write_is_not_swallowed(self):
        capture = block(SETS, "function cas_about_photo_lower_snapshot_capture()", "\n}\n")
        self.assertIn("update_option( CAS_ABOUT_LOWER_SNAPSHOT, $ids, false )", capture)
        self.assertIn("'about_snapshot_write'", capture,
                      "a write that did not persist must be reported, not reported as success")

    def test_n2_empty_capture_is_a_finished_state(self):
        state = block(SETS, "function cas_about_photo_lower_snapshot_state()", "\n}\n")
        self.assertIn("'captured' : 'empty'", state,
                      "an empty capture must be distinct from never having captured")
        capture = block(SETS, "function cas_about_photo_lower_snapshot_capture()", "\n}\n")
        self.assertIn("if ( 'absent' !== cas_about_photo_lower_snapshot_state() )", capture,
                      "repeat-safety must key on the option existing, not on it being non-empty")

    def test_n1_frozen_state_blocks_both_write_paths(self):
        self.assertIn("function cas_about_photos_strips_frozen()", SETS)
        frozen = block(SETS, "function cas_about_photos_strips_frozen()", "\n}\n")
        self.assertIn("'absent' !== cas_about_photo_lower_snapshot_state()", frozen)
        apply = block(MODULE, "function cas_about_photos_apply(", "\n}\n")
        self.assertIn("cas_about_photos_strips_frozen()", apply)
        commit = block(MODULE, "function cas_about_photos_commit_stand_in( $set )", "\n}\n")
        self.assertIn("cas_about_photos_strips_frozen()", commit)

    def test_n1_prior_deck_is_used_while_uninitialized(self):
        items = block(SETS, "function cas_about_photo_read_items( $key )", "\n}\n")
        self.assertIn("cas_about_photo_prior_deck( $key )", items,
                      "an uninitialized strip must show its pre-deploy deck, not the shipped six")
        prior = block(SETS, "function cas_about_photo_prior_deck( $key )", "\n}\n")
        self.assertIn("shuffle( $items )", prior,
                      "the prior deck must reproduce the pre-change shuffle+rotate")
        self.assertNotIn("cas_about_photo_items(", prior,
                         "the prior deck must not recurse into the renderer it stands in for")

    def test_every_record_is_gated_individually(self):
        apply = block(MODULE, "function cas_about_photos_apply(", "\n}\n")
        self.assertIn("current_user_can( 'edit_post', (int) $post->ID )", apply)

    def test_no_permission_escalation(self):
        for forbidden in ("add_cap(", "add_role(", "update_option( 'users", "set_role(", "wp_set_current_user"):
            self.assertNotIn(forbidden, MODULE)

    def test_publish_is_the_only_visible_status(self):
        apply = block(MODULE, "function cas_about_photos_store_plan(", "\n}\n")
        self.assertIn("if ( 'publish' !== $post->post_status ) {\n\t\t\t$update['post_status'] = 'publish';", apply,
                      "the About renderer only queries 'publish', so private is not visible")

    def test_capability_is_checked_on_the_screen_and_the_enqueue(self):
        self.assertIn("! current_user_can( CAS_CONTENT_CAP )", MODULE)
        self.assertIn("current_user_can( 'upload_files' )", MODULE)
        self.assertIn("wp_enqueue_media()", MODULE)


class Wiring(unittest.TestCase):
    def test_loader_requires_the_module_once(self):
        self.assertEqual(LOADER.count("'cas-content-about-photos'"), 1)

    def test_the_hub_offers_two_separate_strip_screens(self):
        about = HUB[HUB.index("'name'  => 'About'") :]
        about = about[: about.index("'muted'")]
        self.assertIn("cas_about_photos_page_slug( 'live-drawing' )", about)
        self.assertIn("cas_about_photos_page_slug( 'live-drawing-lower' )", about)
        self.assertIn("'Exhibition and Artful Living photos'", about)

    def test_the_strip_screens_share_the_editor_shell(self):
        self.assertIn("cas_about_managed_strips()", UI)
        self.assertIn("cas_about_photos_page_slug", UI)

    def test_page_slugs_are_derived_and_cannot_alias(self):
        slug = block(MODULE, "function cas_about_photos_page_slug( $set )", "\n}\n")
        self.assertIn("'cas-content-about-photos-'", slug)
        lookup = block(MODULE, "function cas_about_photos_page_set( $page )", "\n}\n")
        self.assertIn("cas_about_photos_page_slug( $set ) === $page", lookup)
        self.assertNotIn("str_contains", lookup)
        self.assertNotIn("strpos", lookup)

    def test_r1_every_module_hook_is_guarded_against_a_partial_deploy(self):
        """A missing sets module must degrade to "screens not registered", never to a fatal."""
        self.assertIn("function cas_about_photos_sets_loaded()", MODULE)
        guard = block(MODULE, "function cas_about_photos_sets_loaded()", "\n}\n")
        for fn in ("cas_about_managed_strips", "cas_about_photo_sets", "cas_about_photo_write_versions_match"):
            self.assertIn("function_exists( '%s' )" % fn, guard)

        # Each entry point that reaches into the sets module must consult the guard first.
        menu = block(MODULE, "function cas_about_photos_menu()", "\n}\n")
        self.assertIn("if ( ! cas_about_photos_sets_loaded() )", menu)
        self.assertLess(menu.index("cas_about_photos_sets_loaded"), menu.index("cas_about_photo_sets()"))

        allowed = MODULE[MODULE.index("add_filter( 'cas_content_allowed_pages'"):]
        allowed = allowed[: allowed.index("\n} );")]
        self.assertIn("! cas_about_photos_sets_loaded()", allowed)
        self.assertLess(allowed.index("cas_about_photos_sets_loaded"), allowed.index("cas_about_managed_strips()"))

        enqueue = MODULE[MODULE.index("add_action( 'admin_enqueue_scripts'"):]
        self.assertLess(enqueue.index("cas_about_photos_sets_loaded"), enqueue.index("cas_about_photos_page_set("))

    def test_r1_the_sets_module_carries_no_hook_that_needs_the_page_module(self):
        """The reverse direction: the sets module must load standalone."""
        self.assertNotIn("cas_about_photos_page_slug(", SETS)
        self.assertNotIn("cas_about_photos_apply(", SETS)

    def test_allowlist_is_extended_through_the_named_filter(self):
        self.assertIn("add_filter( 'cas_content_allowed_pages'", MODULE)


class ClientScript(unittest.TestCase):
    def test_reorder_rebuilds_the_order_field_from_the_dom(self):
        self.assertIn("order.value = ids.join( ',' )", JS)
        self.assertIn("'input[name=\"cas_photos_order\"]'", JS)

    def test_first_and_last_row_buttons_are_disabled(self):
        self.assertIn("up.disabled = index === 0", JS)
        self.assertIn("down.disabled = index === rows.length - 1", JS)

    def test_the_picker_only_accepts_images(self):
        self.assertIn("var library = { type: 'image' };", JS)
        self.assertIn("library.cas_hero_media = casAboutPhotos.mediaNonce;", JS)
        self.assertIn("data.type !== 'image'", JS)

    def test_the_script_degrades_without_wp_media(self):
        self.assertIn("choose.disabled = true", JS)

    def test_the_stylesheet_targets_only_this_screen(self):
        selectors = re.findall(r"^([.#][^\s{,]+)", CSS, re.MULTILINE)
        for selector in selectors:
            self.assertTrue(
                selector.startswith(".cas-about-photos") or selector.startswith(".cas-photo"),
                f"{selector} is not scoped to the strip screens",
            )


class NoRegressionsInTheSharedRenderer(unittest.TestCase):
    def test_the_pair_argument_still_exists_for_a_future_paired_rail(self):
        match = re.search(r"function cas_about_carousel\([^)]*\)", ABOUT)
        self.assertIsNotNone(match, "the carousel renderer must still exist")
        self.assertIn("$pair = ''", match.group(0))

    def test_exhibitions_and_artful_living_are_untouched(self):
        self.assertIn("cas_about_photo_items( 'exhibition' )", ABOUT)
        self.assertIn("cas_about_photo_items( 'artful-living' )", ABOUT)

    def test_about_contact_still_posts_to_the_existing_ajax_handler(self):
        form = re.search(r'<form class="contact-card".*?</form>', ABOUT, re.S).group(0)
        for marker in ('method="post"', "admin-ajax.php", "cas_contact_submit", "cas_contact_nonce",
                       'name="website"', 'id="contact-status"'):
            self.assertIn(marker, form)
        ajax = ABOUT[ABOUT.index("/* ---- the contact form"):]
        self.assertIn("fetch(form.getAttribute('action')", ajax)

    def test_deployed_loader_preserves_elementor_blog_and_contact_modules(self):
        for module in ("cas-content-elementor-blog", "cas-content-blog", "cas-content-contact"):
            self.assertEqual(LOADER.count(f"'{module}'"), 1)


if __name__ == "__main__":
    unittest.main(verbosity=2)
