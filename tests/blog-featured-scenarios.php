<?php
/**
 * Handler scenarios for the Blog featured picker (AE001).
 *
 * Loaded by tests/test_blog_featured.php in a child process, one scenario per process,
 * because the real handler's success path ends in `exit`. Each closure sets up the
 * synthetic world and posts the form; the parent asserts on the reported state.
 *
 * Not runnable on its own.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	/* A permitted choice. */
	'choose' => static function () {
		publish( 11, 'publish', 'Diary' );
		publish( 12, 'publish', 'Tools' );
		$GLOBALS['user']['editable'] = array( 11 );
		$_POST = array( 'post_id' => '11', 'operation' => 'choose', 'expected_id' => '0' );
		run_handler();
	},

	/* Choosing another article replaces the single stored choice. */
	'switch' => static function () {
		publish( 11, 'publish', 'Diary' );
		publish( 12, 'publish', 'Tools' );
		seed_option( CAS_BLOG_FEATURED_OPTION, 11 );
		$GLOBALS['user']['editable'] = array( 11, 12 );
		$_POST = array( 'post_id' => '12', 'operation' => 'choose', 'expected_id' => '11' );
		run_handler();
	},

	/* Clearing the choice, which restores the newest-article rule.
	   A clear names the choice it was drawn for, and must still be current. */
	'clear' => static function () {
		publish( 11, 'publish', 'Diary' );
		seed_option( CAS_BLOG_FEATURED_OPTION, 11 );
		$GLOBALS['user']['editable'] = array( 11 );
		$_POST = array( 'post_id' => '11', 'operation' => 'clear', 'expected_id' => '11' );
		run_handler();
	},

	/* An outdated page must not clear a newer choice. */
	'clear_stale_expected' => static function () {
		publish( 11, 'publish', 'Diary' );
		publish( 12, 'publish', 'Diary' );
		// Someone else chose 12 after this page was drawn.
		seed_option( CAS_BLOG_FEATURED_OPTION, 12 );
		$GLOBALS['user']['editable'] = array( 11, 12 );
		// This control still believes 11 is the choice.
		$_POST = array( 'post_id' => '11', 'operation' => 'clear', 'expected_id' => '11' );
		run_handler();
	},

	/* A clear with no expectation at all cannot prove which choice it meant. */
	'clear_missing_expected' => static function () {
		publish( 11, 'publish', 'Diary' );
		seed_option( CAS_BLOG_FEATURED_OPTION, 11 );
		$GLOBALS['user']['editable'] = array( 11 );
		$_POST = array( 'post_id' => '11', 'operation' => 'clear' );
		run_handler();
	},

	/* An active choice may only be cleared by staff who can edit that article. */
	'clear_active_foreign' => static function () {
		publish( 11, 'publish', 'Diary' );
		seed_option( CAS_BLOG_FEATURED_OPTION, 11 );
		$GLOBALS['user']['editable'] = array();   // cannot edit 11
		$_POST = array( 'post_id' => '11', 'operation' => 'clear', 'expected_id' => '11' );
		run_handler();
	},

	/* A still-current but UNUSABLE choice can be cleared without edit rights,
	   which is the stranded case: the article was trashed underneath the choice. */
	'clear_stale_choice_without_edit_right' => static function () {
		publish( 21, 'trash', 'Diary' );
		seed_option( CAS_BLOG_FEATURED_OPTION, 21 );
		$GLOBALS['user']['editable'] = array();
		$_POST = array( 'post_id' => '21', 'operation' => 'clear', 'expected_id' => '21' );
		run_handler();
	},

	/* A deleted article has no row and no post type; clearing must still work. */
	'clear_deleted_choice' => static function () {
		// 99 is the stored choice but no longer exists in the library at all.
		seed_option( CAS_BLOG_FEATURED_OPTION, 99 );
		$GLOBALS['user']['editable'] = array();
		$_POST = array( 'post_id' => '99', 'operation' => 'clear', 'expected_id' => '99' );
		run_handler();
	},

	/* An unpublished article cannot be chosen. */
	'choose_unpublished' => static function () {
		publish( 51, 'publish', 'Diary' );
		publish( 52, 'draft', 'Diary' );
		$GLOBALS['user']['editable'] = array( 51, 52 );
		$_POST = array( 'post_id' => '52', 'operation' => 'choose', 'expected_id' => '0' );
		run_handler();
	},

	/* An article this account may not edit cannot be chosen. */
	'choose_foreign' => static function () {
		publish( 61, 'publish', 'Diary' );
		publish( 62, 'publish', 'Diary' );
		$GLOBALS['user']['editable'] = array( 61 );
		$_POST = array( 'post_id' => '62', 'operation' => 'choose', 'expected_id' => '0' );
		run_handler();
	},

	/* The nonce check still applies. */
	'bad_nonce' => static function () {
		publish( 71, 'publish', 'Diary' );
		$GLOBALS['user']['editable'] = array( 71 );
		$GLOBALS['nonce_ok'] = false;
		$_POST = array( 'post_id' => '71', 'operation' => 'choose', 'expected_id' => '0' );
		run_handler();
	},

	/* The content capability still applies. */
	'no_cap' => static function () {
		publish( 71, 'publish', 'Diary' );
		$GLOBALS['user']['editable'] = array( 71 );
		$GLOBALS['user']['cap'] = false;
		$_POST = array( 'post_id' => '71', 'operation' => 'choose', 'expected_id' => '0' );
		run_handler();
	},

	/* A 'choose' nonce cannot authorise a 'clear' (and the reverse): the nonce action
	   carries the operation, so an outdated control cannot be replayed as the other. */
	'nonce_bound_to_operation' => static function () {
		publish( 11, 'publish', 'Diary' );
		seed_option( CAS_BLOG_FEATURED_OPTION, 11 );
		$GLOBALS['user']['editable'] = array( 11 );
		// A control drawn as "clear" that arrives claiming "choose".
		$_POST = array( 'post_id' => '11', 'operation' => 'choose', 'expected_id' => '0' );
		$GLOBALS['nonce_action_override'] = cas_blog_featured_nonce_action( 11, 'clear' );
		run_handler();
	},

	/* Re-choosing the SAME article that is already featured.
	   expected == id and after == id, so the compare matches and the write is a no-op
	   rewrite of the same value. It must be allowed, must not error, and must leave the
	   same choice in place -- pressing Feature twice is a plausible double click. */
	'choose_same_again' => static function () {
		publish( 11, 'publish', 'Diary' );
		seed_option( CAS_BLOG_FEATURED_OPTION, 11 );
		$GLOBALS['user']['editable'] = array( 11 );
		$_POST = array( 'post_id' => '11', 'operation' => 'choose', 'expected_id' => '11' );
		run_handler();
	},

	/* An overlapping Clear drawn from a page that showed "nothing featured" must not
	   erase a choice made after that page loaded. The stored value has moved on. */
	'clear_overlapping_superseded' => static function () {
		publish( 11, 'publish', 'Diary' );
		publish( 12, 'publish', 'Diary' );
		// The page was drawn when nothing was featured; by now 12 has been chosen.
		seed_option( CAS_BLOG_FEATURED_OPTION, 12 );
		$GLOBALS['user']['editable'] = array( 11, 12 );
		// A stale clear for "nothing" cannot even name an article, so model the closest
		// real case: a clear for 11 from a page that thought 11 was featured.
		$_POST = array( 'post_id' => '11', 'operation' => 'clear', 'expected_id' => '11' );
		run_handler();
	},

	/* A Choose from a stale page must not clobber a newer choice either. */
	'choose_overlapping_stale' => static function () {
		publish( 11, 'publish', 'Diary' );
		publish( 12, 'publish', 'Diary' );
		publish( 13, 'publish', 'Diary' );
		// The page thought nothing was featured; someone has since chosen 12.
		seed_option( CAS_BLOG_FEATURED_OPTION, 12 );
		$GLOBALS['user']['editable'] = array( 11, 12, 13 );
		$_POST = array( 'post_id' => '13', 'operation' => 'choose', 'expected_id' => '0' );
		run_handler();
	},

	/* FIRST-TIME SELECTION RACE.
	   Two people choose from a page that both saw "nothing featured". The first insert
	   wins; the second must be refused, not silently overwrite. This is the exact defect
	   add_option()'s ON DUPLICATE KEY UPDATE caused. */
	'first_selection_loses_race' => static function () {
		publish( 11, 'publish', 'Diary' );
		publish( 12, 'publish', 'Diary' );
		// The other request already created the row after this page was drawn.
		seed_option( CAS_BLOG_FEATURED_OPTION, 12 );
		$GLOBALS['user']['editable'] = array( 11, 12 );
		$_POST = array( 'post_id' => '11', 'operation' => 'choose', 'expected_id' => '0' );
		run_handler();
	},

	/* FIRST-TIME SELECTION, no contention: the insert succeeds. */
	'first_selection_wins' => static function () {
		publish( 11, 'publish', 'Diary' );
		$GLOBALS['user']['editable'] = array( 11 );
		$_POST = array( 'post_id' => '11', 'operation' => 'choose', 'expected_id' => '0' );
		run_handler();
	},

	/* SAME VALUE: choosing the article that is already featured. MySQL reports 0
	   affected rows for a same-value UPDATE, so the handler must not read that as a
	   lost race. */
	'same_value_choose' => static function () {
		publish( 11, 'publish', 'Diary' );
		seed_option( CAS_BLOG_FEATURED_OPTION, 11 );
		$GLOBALS['user']['editable'] = array( 11 );
		$_POST = array( 'post_id' => '11', 'operation' => 'choose', 'expected_id' => '11' );
		run_handler();
	},

	/* CHANGE AWAY AND BACK.
	   A -> B -> A. Choosing A again after B is a normal choose and must succeed. */
	'change_away_and_back' => static function () {
		publish( 11, 'publish', 'Diary' );
		publish( 12, 'publish', 'Diary' );
		// The page shows B (12) as current; the operator chooses A (11) again.
		seed_option( CAS_BLOG_FEATURED_OPTION, 12 );
		$GLOBALS['user']['editable'] = array( 11, 12 );
		$_POST = array( 'post_id' => '11', 'operation' => 'choose', 'expected_id' => '12' );
		run_handler();
	},

	/* FULL CYCLE: Choose -> Clear -> Choose.
	   After a clear the option row EXISTS holding "0". The next choose must replace it,
	   not attempt a second insert and fail. This is the defect this pass fixes. */
	'cycle_choose_clear_choose' => static function () {
		publish( 11, 'publish', 'Diary' );
		$GLOBALS['user']['editable'] = array( 11 );
		// Choose.
		$_POST = array( 'post_id' => '11', 'operation' => 'choose', 'expected_id' => '0' );
		run_handler();
		// Clear.
		$_POST = array( 'post_id' => '11', 'operation' => 'clear', 'expected_id' => '11' );
		run_handler();
		// Choose again, against the cleared (zero-valued but present) row.
		$_POST = array( 'post_id' => '11', 'operation' => 'choose', 'expected_id' => '0' );
		run_handler();
	},

	/* The same cycle, but the second choose is a DIFFERENT article. */
	'cycle_choose_clear_choose_other' => static function () {
		publish( 11, 'publish', 'Diary' );
		publish( 12, 'publish', 'Diary' );
		$GLOBALS['user']['editable'] = array( 11, 12 );
		$_POST = array( 'post_id' => '11', 'operation' => 'choose', 'expected_id' => '0' );
		run_handler();
		$_POST = array( 'post_id' => '11', 'operation' => 'clear', 'expected_id' => '11' );
		run_handler();
		$_POST = array( 'post_id' => '12', 'operation' => 'choose', 'expected_id' => '0' );
		run_handler();
	},

	/* Clear when nothing was ever chosen: no row exists, nothing to write. */
	'clear_when_absent' => static function () {
		publish( 11, 'publish', 'Diary' );
		$GLOBALS['user']['editable'] = array( 11 );
		$_POST = array( 'post_id' => '11', 'operation' => 'clear', 'expected_id' => '11' );
		run_handler();
	},

	/* Only blog posts are eligible, not pages. */
	'wrong_post_type' => static function () {
		$GLOBALS['posts'][81] = new StubPost( 81, 'publish', 'page' );
		$GLOBALS['user']['editable'] = array( 81 );
		$_POST = array( 'post_id' => '81', 'operation' => 'choose', 'expected_id' => '0' );
		run_handler();
	},

	/* An operation that is not choose/clear is refused. */
	'bad_operation' => static function () {
		publish( 82, 'publish', 'Diary' );
		$GLOBALS['user']['editable'] = array( 82 );
		$_POST = array( 'post_id' => '82', 'operation' => 'delete' );
		run_handler();
	},

	/* GET is refused: the action is reachable only from the list button.
	   Everything else about this request is valid, so only the method check can refuse it. */
	'not_post_request' => static function () {
		publish( 91, 'publish', 'Diary' );
		$GLOBALS['user']['editable'] = array( 91 );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST = array( 'post_id' => '91', 'operation' => 'choose', 'expected_id' => '0' );
		run_handler();
	},

	/* Choosing must not modify the article it points at. */
	'post_untouched' => static function () {
		publish( 91, 'publish', 'Diary' );
		$GLOBALS['post_before'] = serialize( $GLOBALS['posts'][91] );
		$GLOBALS['user']['editable'] = array( 91 );
		$_POST = array( 'post_id' => '91', 'operation' => 'choose', 'expected_id' => '0' );
		run_handler();
	},
);
