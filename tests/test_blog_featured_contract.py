#!/usr/bin/env python3
"""Static contract for the Blog featured article picker (AE001). No WordPress needed.

Locks the properties that must not drift: the choice is one option and one post ID, the
handler checks the content capability, the object-level edit permission, a nonce and
eligibility, it never writes to the chosen post, and the reader honours the choice for
"All" and its own topic only.

Run: python3 tests/test_blog_featured_contract.py
"""
import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
THEME = ROOT / "wp-content" / "themes" / "hello-elementor-child"
FEATURED = (THEME / "inc" / "cas-blog-featured.php").read_text(encoding="utf-8")
TEMPLATES = (THEME / "inc" / "cas-blog-templates.php").read_text(encoding="utf-8")
FUNCTIONS = (THEME / "functions.php").read_text(encoding="utf-8")
ROLE = (THEME / "inc" / "cas-content-role.php").read_text(encoding="utf-8")


def selection_fn(source: str) -> str:
    """The pure selection rule, which the renderer calls."""
    return source.split("function cas_blog_feature_keys", 1)[1].split("\n}\n", 1)[0]


def handler_block(source: str) -> str:
    """The admin_post handler, from its hook to the end of the file."""
    start = source.index("add_action( 'admin_post_cas_blog_featured'")
    return source[start:]


class BlogFeaturedContract(unittest.TestCase):
    def test_module_is_loaded_after_the_templates_it_feeds(self):
        self.assertIn("inc/cas-blog-featured.php", FUNCTIONS)
        self.assertLess(
            FUNCTIONS.index("inc/cas-blog-templates.php"),
            FUNCTIONS.index("inc/cas-blog-featured.php"),
            "the picker supplies a value cas_blog_render_list() reads",
        )

    def test_the_choice_is_one_option_holding_one_post_id(self):
        self.assertIn("const CAS_BLOG_FEATURED_OPTION = 'cas_blog_featured_post';", FEATURED)
        # Single-select is a property of the storage, not of extra enforcement code.
        self.assertIn("function cas_blog_featured_compare_and_swap", FEATURED)
        # Every write goes through that one helper; nothing writes the option directly.
        self.assertNotIn("update_option( CAS_BLOG_FEATURED_OPTION", FEATURED)

    def test_handler_requires_capability_post_type_nonce_and_operation(self):
        block = handler_block(FEATURED)
        self.assertIn("current_user_can( CAS_CONTENT_CAP )", block)
        self.assertIn("'post' !== get_post_type( $id )", block)
        # The nonce is bound to article AND operation, so an old control cannot be replayed.
        self.assertIn("check_admin_referer( cas_blog_featured_nonce_action( $id, $op ) )", block)
        self.assertIn("in_array( $op, array( 'choose', 'clear' ), true )", block)
        self.assertIn("'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' )", block)

    def test_choosing_requires_object_level_edit_permission(self):
        choose = handler_block(FEATURED).split("'choose' === $op", 1)[1].split("} else {", 1)[0]
        self.assertIn("current_user_can( 'edit_post', $id )", choose)

    def test_choosing_requires_a_published_article(self):
        choose = handler_block(FEATURED).split("'choose' === $op", 1)[1].split("} else {", 1)[0]
        self.assertIn("cas_blog_featured_eligible( $id )", choose)

    def test_clearing_applies_only_to_the_still_current_choice(self):
        block = handler_block(FEATURED)
        # An out-of-date page must not clear a newer choice made elsewhere.
        self.assertIn("elseif ( $expected !== $id )", block)
        self.assertIn("409", block)
        # And the write itself is conditional on the expected value, not a plain update.
        self.assertIn("cas_blog_featured_compare_and_swap( $expected, $after )", block)
        self.assertNotIn("update_option( CAS_BLOG_FEATURED_OPTION", block)

    def test_clearing_an_active_choice_requires_edit_rights(self):
        block = handler_block(FEATURED)
        self.assertIn(
            "cas_blog_featured_eligible( $expected ) && ! current_user_can( 'edit_post', $expected )",
            block,
        )

    def test_a_stranded_choice_can_be_cleared_without_edit_rights(self):
        # The edit check is scoped to eligible choices only, so deleted/trashed/draft
        # choices — the case that most needs clearing — are not blocked by it.
        block = handler_block(FEATURED)
        self.assertFalse(
            re.search(r"if \( ! current_user_can\( 'edit_post', \$expected \) \)", block),
            "an unconditional edit_post check would strand a deleted or trashed choice",
        )

    def test_row_independent_clear_is_only_for_an_invalid_choice(self):
        # Offering it for an eligible article staff cannot edit would let a content
        # editor undo a colleague's live choice through the notice while the row and the
        # handler both refuse — a silent contradiction of the permission scope.
        notice = FEATURED.split("add_action( 'admin_notices'", 1)[1].split("add_action( 'admin_post_cas_blog_featured'", 1)[0]
        self.assertIn("if ( $usable ) {", notice)
        self.assertIn("return;", notice)
        # And the clear it offers names the invalid choice it is showing.
        self.assertIn("name=\"expected_id\"", notice)

    def test_the_clear_control_is_row_independent(self):
        # A deleted article has no row, so a per-row-only control could never clear it.
        self.assertIn("add_action( 'admin_notices'", FEATURED)
        notice = FEATURED.split("add_action( 'admin_notices'", 1)[1]
        self.assertIn("'edit-post' !== $screen->id", notice)
        self.assertIn("name=\"operation\" value=\"clear\"", notice)
        self.assertIn("cas_blog_featured_nonce_action( $chosen, 'clear' )", notice)

    def test_controls_are_never_forms_inside_the_table(self):
        # Core wraps the whole list in <form id="posts-filter">, so a form in a cell would
        # be nested and the parser would drop it. The cell must hold only a control.
        column = FEATURED.split("manage_post_posts_custom_column", 1)[1].split("}, 10, 2 );", 1)[0]
        # Prose in the closure comment mentions the tag; only emitted markup matters.
        self.assertNotIn("echo '<form", column)
        self.assertNotIn('echo "<form', column)
        self.assertIn('type="submit" class="button" form="', column)

    def test_displayed_control_requires_edit_permission(self):
        # A control the handler would refuse must not be shown — this covers a FOREIGN
        # Feature button as much as a foreign Clear.
        column = FEATURED.split("manage_post_posts_custom_column", 1)[1].split("}, 10, 2 );", 1)[0]
        self.assertIn("$can_edit  = current_user_can( 'edit_post', $id );", column)
        self.assertIn("if ( ! $can_edit )", column)

    def test_ineligible_rows_offer_no_control(self):
        # Feature needs a published public article; a stranded Clear belongs to the notice.
        column = FEATURED.split("manage_post_posts_custom_column", 1)[1].split("}, 10, 2 );", 1)[0]
        self.assertIn("if ( ! $eligible )", column)
        self.assertIn("Publish to feature", column)
        self.assertIn("Chosen; not shown while unpublished", column)

    def test_first_selection_inserts_without_overwriting(self):
        # Core's add_option() is INSERT ... ON DUPLICATE KEY UPDATE, which overwrites.
        # A first selection must lose cleanly instead.
        self.assertNotIn("add_option( CAS_BLOG_FEATURED_OPTION", FEATURED)
        cas = FEATURED.split("function cas_blog_featured_compare_and_swap", 1)[1].split("\n}\n", 1)[0]
        self.assertIn("INSERT IGNORE INTO", cas)
        self.assertIn("1 === $inserted", cas)

    def test_control_and_form_carry_the_same_state_stamp(self):
        # The comparison that decides whether a control may stay live.
        self.assertIn("function cas_blog_featured_state_token", FEATURED)
        column = FEATURED.split("manage_post_posts_custom_column", 1)[1].split("}, 10, 2 );", 1)[0]
        self.assertIn("data-cas-blog-featured-state", column)
        form_fn = FEATURED.split("function cas_blog_featured_form(", 1)[1].split("\n}\n", 1)[0]
        self.assertIn("data-cas-blog-featured-state", form_fn)

    def test_no_unused_row_stamp_is_shipped(self):
        # A row class was added so the script could find rows, but the script finds them by
        # `post-<id>` from core's post_ID and never reads the class. Unused markup is a
        # second thing to keep correct, so it is not shipped.
        self.assertNotIn("add_filter( 'post_class'", FEATURED)
        self.assertNotIn("cas-blog-featured-row-", FEATURED)
        head = FEATURED.split("function cas_blog_featured_admin_head", 1)[1].split("\n}\n", 1)[0]
        code = re.sub(r"/\*[\s\S]*?\*/|//[^\n]*", "", head)
        self.assertIn("getElementById('post-' +", code)

    def test_no_whole_row_renderer_is_shipped(self):
        # A second rendering path, and the previous one never fired: it keyed off `id=`
        # while core's inline save posts `post_ID`.
        self.assertNotIn("wp_ajax_cas_blog_featured_row", FEATURED)
        self.assertNotIn("_get_list_table", FEATURED)

    def test_stale_control_is_withdrawn_and_explained(self):
        head = FEATURED.split("function cas_blog_featured_admin_head", 1)[1].split("\n}\n", 1)[0]
        code = re.sub(r"/\*[\s\S]*?\*/|//[^\n]*", "", head)
        self.assertIn("button.remove()", code)
        self.assertIn(".cas-blog-featured-stale", code)
        self.assertIn("data-cas-blog-featured-state", code)
        self.assertIn("post_ID", code, "core sends post_ID, not id")
        # No reload, no fetch, no row replacement.
        for forbidden in ("location.reload", "location.href", "wp.ajax.post", "replaceWith", "replaceChildren"):
            self.assertNotIn(forbidden, code)

    def test_conflict_readback_bypasses_the_options_cache(self):
        # A competing request has just written; a cached value could describe the state
        # before that write.
        block = handler_block(FEATURED)
        self.assertIn("cas_blog_featured_stored_id()", block)
        self.assertNotIn("$after !== cas_blog_featured_id()", block)
        stored = FEATURED.split("function cas_blog_featured_stored_id", 1)[1].split("\n}\n", 1)[0]
        self.assertIn("cas_blog_featured_row()", stored)
        self.assertNotIn("get_option(", stored)

    def test_zero_is_distinguished_from_absent(self):
        # An absent row is a creation; a row holding 0 is a cleared choice.
        cas = FEATURED.split("function cas_blog_featured_compare_and_swap", 1)[1].split("\n}\n", 1)[0]
        self.assertIn("null === $row", cas)
        self.assertIn("INSERT IGNORE INTO", cas)
        self.assertIn("UPDATE {$wpdb->options}", cas)
        # Creation must be decided by row presence, not by the caller's expectation.
        self.assertNotIn("0 === $expected && 0 !== $after", cas)

    def test_standalone_forms_print_after_the_table(self):
        # The forms live outside posts-filter, printed by the footer hook, and are
        # reached by the form attribute so the association survives Quick Edit.
        self.assertIn("add_action( 'admin_footer-edit.php'", FEATURED)
        footer = FEATURED.split("add_action( 'admin_footer-edit.php'", 1)[1].split("function cas_blog_featured_form(", 1)[0]
        self.assertIn("cas_blog_featured_form( $id, $operation, $seen )", footer)
        self.assertIn("'edit-post' !== $screen->id", footer)
        form_fn = FEATURED.split("function cas_blog_featured_form( $id, $operation, $seen = 0 )", 1)[1].split("\n}\n", 1)[0]
        self.assertIn("method=\"post\"", form_fn)
        self.assertIn("name=\"expected_id\"", form_fn)

    def test_only_eligible_articles_are_drawn_for_the_card(self):
        # The fallback must skip a password-protected article; the grid must not.
        self.assertIn("function cas_blog_feature_candidates", FEATURED)
        candidates = FEATURED.split("function cas_blog_feature_candidates", 1)[1].split("\n}", 1)[0]
        self.assertIn("cas_blog_featured_eligible( $post->ID )", candidates)
        renderer = TEMPLATES.split("function cas_blog_render_list", 1)[1].split("id=\"blog-filters\"", 1)[0]
        self.assertIn("cas_blog_feature_candidates( $posts )", renderer)
        self.assertIn("cas_blog_feature_keys( $candidates,", renderer)

    def test_the_grid_query_is_not_narrowed(self):
        # Filtering at the card only. Narrowing the shared query would also empty the
        # homepage rail and hide real articles from the public list.
        posts_fn = TEMPLATES.split("function cas_blog_posts()", 1)[1].split("\n}", 1)[0]
        self.assertNotIn("has_password", posts_fn)
        self.assertNotIn("post_password", posts_fn)
        self.assertIn("'post_status'      => 'publish'", posts_fn)

    def test_stale_notice_is_printed_independently_of_the_list(self):
        # It must survive the case where every article is unpublished and there is no list.
        renderer = TEMPLATES.split("function cas_render_blog()", 1)[1].split("return ob_get_clean();", 1)[0]
        notice = renderer.index("cas_blog_featured_notice()")
        empty  = renderer.index("No posts are published yet.")
        self.assertLess(notice, empty, "the notice must be printed before the empty-state branch")
        helper = FEATURED.split("function cas_blog_featured_notice", 1)[1].split("\n}", 1)[0]
        self.assertIn("current_user_can( CAS_CONTENT_CAP )", helper)
        self.assertIn("! $chosen || cas_blog_featured_eligible( $chosen )", helper)

    def test_eligibility_requires_a_published_public_post(self):
        elligible = FEATURED.split("function cas_blog_featured_eligible", 1)[1].split("\n}", 1)[0]
        for requirement in ("'post' === $post->post_type", "'publish' === $post->post_status",
                            "'' === (string) $post->post_password"):
            self.assertIn(requirement, elligible)

    def test_no_capability_is_widened(self):
        # The role keeps its shape; the picker borrows existing capabilities only.
        self.assertNotIn("'edit_others_posts'", FEATURED)
        self.assertNotIn("add_cap(", FEATURED)
        self.assertNotIn("add_role(", FEATURED)
        self.assertNotIn("'edit_others_posts'", ROLE.split("function cas_content_role_caps", 1)[1].split("\n}", 1)[0])

    def test_the_action_never_edits_the_article(self):
        # Storing a choice is not editing an article. No write may target the post itself.
        for forbidden in ("wp_update_post(", "wp_insert_post(", "wp_delete_post(",
                          "update_post_meta(", "delete_post_meta(", "wp_set_post_terms(",
                          "wp_set_object_terms(", "wp_update_post_status(", "set_post_thumbnail("):
            self.assertNotIn(forbidden, FEATURED)
        # update_option is the only approved write.
        self.assertEqual(re.findall(r"\bupdate_(?!option)\w+\(", FEATURED), [])

    def test_reader_honours_all_and_its_own_topic_only(self):
        rule = selection_fn(TEMPLATES)
        self.assertIn("'All' === $key", rule)
        self.assertIn("$key === $chosen_topic", rule)
        self.assertIn("(int) $post->ID === $chosen", rule)

    def test_reader_falls_back_to_newest_when_nothing_is_chosen(self):
        # cas_blog_featured_choice() returns 0 for an unusable choice, and the newest
        # rule is still the branch that runs in that case.
        choice = FEATURED.split("function cas_blog_featured_choice", 1)[1].split("\n}", 1)[0]
        self.assertIn("0", choice)
        rule = selection_fn(TEMPLATES)
        self.assertIn("'All' === $key || $topic( $post ) === $key", rule)
        # The renderer resolves the choice through the eligibility check, never raw.
        renderer = TEMPLATES.split("function cas_blog_render_list", 1)[1].split("$active = 'All';", 1)[0]
        self.assertIn("cas_blog_featured_choice()", renderer)
        self.assertNotIn("cas_blog_featured_id()", renderer)

    def test_label_names_the_rule_that_placed_the_card(self):
        self.assertIn("$is_featured ? 'Featured' : 'Latest'", TEMPLATES)
        self.assertNotIn('<span class="bf-kicker">Latest<?php', TEMPLATES)

    def test_homepage_rail_and_the_shared_query_are_untouched(self):
        # Reordering cas_blog_posts() would silently reorder the Home rail too.
        posts_fn = TEMPLATES.split("function cas_blog_posts()", 1)[1].split("\n}", 1)[0]
        self.assertIn("'orderby'          => 'date'", posts_fn)
        self.assertIn("'order'            => 'DESC'", posts_fn)
        self.assertNotIn("cas_blog_featured", posts_fn)

    def test_stale_notice_compares_the_raw_choice(self):
        # $chosen has already been resolved to 0 for an unusable choice, so a notice
        # that tested a resolved value for eligibility could never fire.
        helper = FEATURED.split("function cas_blog_featured_notice", 1)[1].split("\n}", 1)[0]
        self.assertIn("cas_blog_featured_id()", helper)
        self.assertIn("! $chosen || cas_blog_featured_eligible( $chosen )", helper)
        self.assertIn("current_user_can( CAS_CONTENT_CAP )", helper)
        # And the list renderer no longer carries a second, divergent copy.
        renderer = TEMPLATES.split("function cas_blog_render_list", 1)[1].split("id=\"blog-filters\"", 1)[0]
        self.assertNotIn("blog-featured-note", renderer)

    def test_admin_column_is_appended_not_reordered(self):
        # cas-blog-templates.php already owns a column here and moves `date`.
        block = FEATURED.split("manage_post_posts_columns", 1)[1]
        self.assertIn("$columns['cas_blog_featured'] = 'Blog feature';", block)
        self.assertNotIn("unset(", block.split("} );", 1)[0])


if __name__ == "__main__":
    unittest.main(verbosity=2)
