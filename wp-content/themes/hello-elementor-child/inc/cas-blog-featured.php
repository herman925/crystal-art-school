<?php
/**
 * The featured Blog article: one site-wide choice, set from the Posts list.
 *
 * Webpage Review AE001 / G005 / G008. The public Blog page carries one feature card
 * per topic chip, and until now every one of them was simply the newest article
 * (12.1「最新焦點文章按發布時間自動更換」). Staff could not choose.
 *
 * WHY THIS DOES NOT USE WORDPRESS'S OWN STICKY FLAG. Four independent reasons, and
 * each one is sufficient on its own:
 *
 *   1. The control is hidden from the restricted `cas_content` role. The classic
 *      checkbox is gated on `edit_others_posts` (wp-admin/includes/meta-boxes.php),
 *      and the block editor's Sticky panel only renders when the REST response
 *      advertises `wp:action-sticky`, which also requires `edit_others_posts`
 *      (class-wp-rest-posts-controller.php). This role does not have that capability
 *      and tests/test_content_role_contract.py asserts it never gains it.
 *   2. Every save path re-checks the same capability, so hiding the control is not
 *      what protects it — the server refuses it too.
 *   3. `cas_blog_posts()` reads through get_posts(), which forces
 *      `ignore_sticky_posts = true`, so stickiness is discarded before a feature card
 *      is chosen at all.
 *   4. Core only floats sticky posts on `is_home`; this site's Blog is a separate
 *      static Page rendering `[cas_blog]`, so sticky would do nothing there anyway.
 *
 * Granting `edit_others_posts` would fix only 1 and 2, break a role contract test,
 * and widen a deliberately restricted account. So the choice lives in its own option
 * and this file owns it.
 *
 * THE PATTERN IS THE CERTIFICATE PIN. inc/cas-certificates.php already ships an
 * approved single-selection picker: one post ID in one option, a per-row button on
 * the list screen, and an eligibility check before the choice may be set. This file
 * copies that shape rather than inventing a second one.
 *
 * WHAT THIS FILE MUST NEVER DO. It stores one option and nothing else. It does not
 * write to the chosen post — not its status, its content, its author, its terms or
 * its meta. Pinning an article is not editing it, and a staff account that may pin
 * its own article still saves that article through the normal editor.
 */

defined( 'ABSPATH' ) || exit;

/**
 * One option holds one post ID, which is what makes the choice single-select without
 * any enforcement code. 0 means "nothing chosen".
 */
const CAS_BLOG_FEATURED_OPTION = 'cas_blog_featured_post';

/** The stored choice as an integer, trusted for nothing on its own. */
function cas_blog_featured_id() {
	$value = get_option( CAS_BLOG_FEATURED_OPTION, 0 );

	return is_scalar( $value ) ? absint( $value ) : 0;
}

/**
 * Whether this post may occupy the public feature card.
 *
 * Published, public and not password-protected, and it must still be a blog post.
 * Draft, pending, private, trashed and deleted posts all fail, which is what makes a
 * stale choice collapse to the newest article instead of leaving the slot empty or
 * pointing a visitor at something they cannot read.
 */
function cas_blog_featured_eligible( $id ) {
	$post = get_post( $id );

	return $post
		&& 'post' === $post->post_type
		&& 'publish' === $post->post_status
		&& '' === (string) $post->post_password;
}

/**
 * The chosen article if it is still usable, otherwise 0.
 *
 * Callers treat 0 as "fall back to the existing newest-article rule", so the
 * fallback is the current code path rather than a second one that has to be kept in
 * step with it.
 */
function cas_blog_featured_choice() {
	$id = cas_blog_featured_id();

	return ( $id && cas_blog_featured_eligible( $id ) ) ? $id : 0;
}

/**
 * The posts a feature card may be drawn from.
 *
 * The grid below the card legitimately lists every published article, including a
 * password-protected one — it is a real article that a visitor can find and unlock.
 * The feature card is different: it is the page's headline, so it must be readable
 * without a password. Filtering here and NOT in the grid query is the point; see
 * cas_blog_feature_keys() for why the distinction is made at the card, not at the list.
 *
 * @param WP_Post[] $posts Posts in display order.
 *
 * @return WP_Post[] The subset eligible to hold a feature card, order preserved.
 */
function cas_blog_feature_candidates( $posts ) {
	$out = array();

	foreach ( (array) $posts as $post ) {
		if ( cas_blog_featured_eligible( $post->ID ) ) {
			$out[] = $post;
		}
	}

	return $out;
}


/* ------------------------------------------------------------------
   Public Blog page: the staff-only explanation
   ------------------------------------------------------------------ */

/**
 * The one line staff see on the Blog page when their choice is not being shown.
 *
 * Visitors never see it. It compares the RAW stored choice rather than the resolved
 * one, because the resolved value is already 0 for an unusable choice and a test
 * against it could never fire.
 *
 * Printed by cas_render_blog() before the empty state and before the list, so it
 * survives the case where every article has been unpublished and there is no card to
 * attach it to.
 *
 * @return string Markup, or '' when there is nothing to say or no one to say it to.
 */
function cas_blog_featured_notice() {
	if ( ! current_user_can( CAS_CONTENT_CAP ) ) {
		return '';
	}

	$chosen = cas_blog_featured_id();
	if ( ! $chosen || cas_blog_featured_eligible( $chosen ) ) {
		return '';
	}

	return '<p class="blog-featured-note" role="status" style="margin:0 0 14px;font-size:13px;line-height:1.6;color:var(--muted);max-width:70ch;">'
		. 'The chosen featured article is no longer published, so the newest article is shown instead. '
		. 'Clear or change it from the Posts list in the dashboard.</p>';
}


/* ------------------------------------------------------------------
   The Posts list: one control per row
   ------------------------------------------------------------------ */

/**
 * A column, so the state of the choice is visible without opening anything.
 *
 * Appended rather than inserted: inc/cas-blog-templates.php already owns a column on
 * this screen and re-orders `date`, and a second filter fighting over array position
 * is how columns silently disappear.
 */
add_filter( 'manage_post_posts_columns', static function ( $columns ) {
	$columns['cas_blog_featured'] = 'Blog feature';

	return $columns;
} );

add_action( 'manage_post_posts_custom_column', static function ( $column, $id ) {
	if ( 'cas_blog_featured' !== $column ) {
		return;
	}

	$id = (int) $id;

	$chosen    = cas_blog_featured_id() === $id;
	$eligible  = cas_blog_featured_eligible( $id );
	$can_edit  = current_user_can( 'edit_post', $id );

	if ( ! current_user_can( CAS_CONTENT_CAP ) ) {
		echo '&mdash;';
		return;
	}

	/*
	 * Two rules, both of which the handler already enforces — a control is only offered
	 * where the action would actually succeed:
	 *
	 *   1. EDITING. Nothing here is actionable on an article this account cannot edit.
	 *      That covers a FOREIGN Feature button (an eligible article by another author)
	 *      just as much as a foreign Clear: the handler refuses both.
	 *
	 *   2. ELIGIBILITY. Feature needs a published, public article. Clear in the ROW needs
	 *      one too: a chosen-but-unpublished article is a STRANDED choice, and its
	 *      recovery is the notice — which is deliberately not gated on `edit_post`, so a
	 *      choice nobody can edit is still recoverable. Offering a row Clear for it would
	 *      put a second, differently-scoped control on the same state.
	 */
	if ( ! $can_edit ) {
		echo '&mdash;';
		return;
	}

	if ( ! $eligible ) {
		/*
		 * No control either way, and the reason is stated rather than left blank.
		 *
		 * A CHOSEN-but-unpublished article is the case Quick Edit creates: the row is
		 * redrawn for a state the footer never printed a form for, so there is no button
		 * to withdraw. The choice is not lost — it is recoverable through the stale notice
		 * — but that notice lives on this screen, not in this row, and the person needs to
		 * be told that refreshing is what surfaces it.
		 */
		if ( $chosen ) {
			echo 'Chosen; not shown while unpublished. ';
			echo '<span class="cas-blog-featured-stale">Refresh the Posts list to recover this choice.</span>';
		} else {
			echo 'Publish to feature';
		}

		return;
	}

	/*
	 * The control is printed here; its form is printed after the table closes.
	 *
	 * Core wraps the ENTIRE list — search box, bulk actions, every row — in
	 * `<form id="posts-filter">` (wp-admin/edit.php). Any form inside that is a nested
	 * form, wherever it sits, and the HTML5 parser DROPS the inner start tag. This was
	 * measured, not assumed: a form in a `<td>` inside posts-filter disappears from the
	 * parsed tree entirely, which would leave the button with no form owner and leak its
	 * hidden inputs into posts-filter to ride along on Search and Bulk Edit.
	 *
	 * So the form lives outside the shell and `form="…"` associates the two by id. That
	 * needs no JavaScript, and a plain standalone form on a normal page load is the
	 * design already known to work.
	 *
	 * QUICK EDIT. Core replaces a row with freshly rendered markup but does not re-run the
	 * footer, so a redrawn control can be drawn for a state the footer never printed a
	 * form for — a draft that has just been published, or a choice changed in another
	 * tab. The control therefore carries a fingerprint of the state it was drawn for, and
	 * its form carries the fingerprint it was printed for. When they disagree, or the
	 * form is absent, the control is swapped for an instruction to refresh. A button that
	 * would submit the wrong choice is worse than a sentence.
	 */
	$operation = $chosen ? 'clear' : 'choose';
	$target    = cas_blog_featured_form_id( $id, $operation );
	$state     = cas_blog_featured_state_token( $id, $operation );

	// Recorded so the forms can be printed after the table closes. A test asserts parity.
	// The first row to render captures the choice the page showed; every control on the
	// page is drawn against that same value.
	$GLOBALS['cas_blog_featured_rows'][ $id ] = $operation;
	if ( ! isset( $GLOBALS['cas_blog_featured_seen'] ) ) {
		$GLOBALS['cas_blog_featured_seen'] = cas_blog_featured_id();
	}

	echo '<button type="submit" class="button" form="' . esc_attr( $target ) . '"'
		. ' data-cas-blog-featured-state="' . esc_attr( $state ) . '" aria-label="'
		. esc_attr( ( $chosen ? 'Clear featured: ' : 'Feature on the Blog: ' ) . get_the_title( $id ) ) . '">'
		. ( $chosen ? 'Clear' : 'Feature' ) . '</button>';

	echo '<span class="cas-blog-featured-stale" hidden>Refresh the Posts list before using Feature or Clear.</span>';

	if ( $chosen ) {
		echo '<p style="margin:4px 0 0;"><strong>Featured on the Blog</strong></p>';
	}
}, 10, 2 );

/**
 * Hide Feature/Clear on a row whose form no longer matches, and say why.
 *
 * WHEN THIS RUNS. After core's Quick Edit replaces a row. That is the only event that can
 * leave a control drawn for one state next to a footer printed for another — a draft that
 * has just been published, or a choice changed in another tab.
 *
 * WHAT IT DOES. Compares the state stamp on each control with the stamp on its form. If
 * they match, nothing happens and the plain standalone form keeps working. If they differ
 * — or the form is gone, or has been replaced by another state's form — the button is
 * removed and the row shows a short instruction to refresh the Posts list.
 *
 * WHY NOT A REFRESH. A reload fires on the success of any row save and would discard an
 * unsaved Bulk Edit selection or a half-filled Quick Edit panel. Refreshing is left to the
 * person, who knows what else they have open.
 *
 * WHY NOT FETCH THE ROW. An earlier version asked the server to re-render the row. That
 * endpoint was dead code: it keyed off `id=` while core's inline save posts `post_ID`, so
 * it never fired, and a whole-row renderer is a second rendering path to keep correct. A
 * comparison against what the page already has needs no request at all.
 *
 * ACCESSIBILITY. The button is removed rather than hidden, so nothing focusable is left
 * pointing at a form that should not be submitted. The revealed note follows the control
 * in reading order, so it is met immediately after the row's action.
 *
 * WHAT EACH MODE GIVES YOU. Worth stating plainly, because the two are not the same:
 *
 *   - Theme JS DISABLED. Every control is a plain `<button type="submit" form="…">`, so
 *     Feature and Clear work normally on a page load, and Search and Bulk Edit are
 *     untouched. Native Quick Edit needs scripting, so this mode never reaches the
 *     stale-control case at all. A row redrawn as ineligible still shows the refresh
 *     instruction, because that is server-rendered and not hidden.
 *
 *   - Theme JS ENABLED. Everything above, plus: after a native Quick Edit the redrawn
 *     row is checked, and a control whose form no longer matches is withdrawn and
 *     replaced by the instruction. Without this the row would keep a button that submits
 *     a stale choice — which the server refuses, but only after the click.
 *
 * The script assumes ONE open inline editor, which is what core's Quick Edit does; it is
 * not written for several rows being edited at once.
 */
function cas_blog_featured_admin_head() {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || 'edit-post' !== $screen->id ) {
		return;
	}
	?>
	<style>
		.cas-blog-featured-form { position: absolute; left: -9999px; width: 1px; height: 1px; overflow: hidden; }
		/*
		 * Only the REVEALED note is styled. Setting `display` on the element itself would
		 * beat the `hidden` attribute's own `display: none`, and every row would show the
		 * refresh warning even when its control is perfectly valid.
		 */
		.cas-blog-featured-stale:not([hidden]) { display: block; max-width: 18em; color: #646970; }
	</style>
	<script>
	(function () {
		'use strict';

		/* Replace a stale control with an instruction. Idempotent. */
		function reconcile(row) {
			if (!row) { return; }
			var button = row.querySelector('button[data-cas-blog-featured-state]');
			var note = row.querySelector('.cas-blog-featured-stale');

			/*
			 * No button means nothing can be submitted from this row. That covers the
			 * row Quick Edit redrew as ineligible, where the server already printed a
			 * visible refresh instruction — so there is nothing to withdraw and nothing
			 * to reveal.
			 */
			if (!button) { return; }

			var wanted = button.getAttribute('form');
			var form = wanted ? document.getElementById(wanted) : null;
			var stamped = button.getAttribute('data-cas-blog-featured-state');
			var fresh = form && form.getAttribute('data-cas-blog-featured-state') === stamped;

			if (fresh) { return; }

			/*
			 * Not offered: no dead button, and nothing left focusable that would submit.
			 * Only a note that shipped hidden is revealed; one already printed by the
			 * server is left exactly as it is.
			 */
			button.remove();
			if (note && note.hasAttribute('hidden')) { note.hidden = false; }
		}

		function reconcileAll() {
			var rows = document.querySelectorAll('tr[id^="post-"]');
			for (var i = 0; i < rows.length; i++) { reconcile(rows[i]); }
		}

		document.addEventListener('DOMContentLoaded', function () {
			reconcileAll();
			if (!window.jQuery) { return; }
			/*
			 * Core's inline save replaces the row inside its own ajax success handler.
			 * This listener runs after it, so the row is already the new markup.
			 */
			window.jQuery(document).on('ajaxSuccess', function (event, xhr, settings) {
				var data = typeof settings.data === 'string' ? settings.data : '';
				if (data.indexOf('action=inline-save') === -1) { return; }
				// Core posts post_ID; accept id as well so either shape is handled.
				var match = /(?:^|&)(?:post_ID|id)=(\d+)/.exec(data);
				if (!match) { return; }
				reconcile(document.getElementById('post-' + match[1]));
			});
		});
	}());
	</script>
	<?php
}
add_action( 'admin_head-edit.php', 'cas_blog_featured_admin_head' );

/**
 * Print the standalone forms after the table has closed.
 *
 * `admin_footer-edit.php` runs after core has closed `posts-filter`, so these are
 * siblings of it rather than nested inside it — the only position the parser keeps.
 *
 * The choice is read once here and stamped into every form, so all controls on a page
 * agree about the world they were drawn against, and a request built from a page that has
 * since gone out of date carries a stale expectation and is refused.
 */
add_action( 'admin_footer-edit.php', static function () {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || 'edit-post' !== $screen->id ) {
		return;
	}

	$seen = (int) ( $GLOBALS['cas_blog_featured_seen'] ?? 0 );

	foreach ( (array) ( $GLOBALS['cas_blog_featured_rows'] ?? array() ) as $id => $operation ) {
		echo cas_blog_featured_form( $id, $operation, $seen ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup from this file's own helper.
	}
} );

/**
 * Take the in-cell forms out of the table's layout without moving them out of the DOM.
 *
 * The parser only relocates a form it finds in a place a form cannot go. A form inside a
 * `<td>` is valid, so this is purely so the cell does not grow a form's block box. The
 * forms are submitted by their buttons through the `form` attribute, never clicked, so
 * hiding them from the pointer is harmless.
 *
 * The rule does one job: after Quick Edit saves a row, the list reloads once.
 *
 * Quick Edit swaps in a server-rendered `<tr>` and leaves the rest of the page — including
 * every other row's control and every other row's form — as it was at load time. The
 * swapped row is therefore drawn against the new state while its neighbours still point at
 * forms built for the old one, and a newer choice made in another tab is invisible to
 * both. Rather than teach the page to reconcile those, the row edit — the one event that
 * can change what "published" and "featured" mean under the controls — refreshes the list.
 * A reload is honest; a control that silently submits a stale choice is not.
 *
 * This listens on `ajaxSuccess` rather than patching core's handler, so it costs one
 * delegated listener and the page behaves identically when scripting is unavailable
 * (the forms are plain POSTs and still work).
 */
/**
 * A fingerprint of the state a control was drawn for.
 *
 * It covers exactly the inputs that decide which form a control needs: the post, the
 * operation, and the choice the page showed. Two renders of the same row in the same
 * overall state produce the same token, so a footer printed at load and a row redrawn
 * later can be compared without either storing a timestamp or guessing.
 *
 * Not a security token — the nonce does that job, per article and per operation. This
 * only decides whether a control and a form still describe the same world.
 *
 * @param int    $id        Post ID.
 * @param string $operation 'choose' or 'clear'.
 *
 * @return string
 */
function cas_blog_featured_state_token( $id, $operation ) {
	return substr(
		hash( 'sha256', (int) $id . '|' . ( 'clear' === $operation ? 'clear' : 'choose' ) . '|' . cas_blog_featured_id() ),
		0,
		16
	);
}

/**
 * The DOM id of the standalone form a row control submits.
 *
 * Quick Edit re-renders a row, so an id derived from the row's position would go stale.
 * It is derived from the post ID and the operation instead, and the button carries the
 * same value, so a redrawn row and its form always agree.
 *
 * @param int    $id        Post ID.
 * @param string $operation 'choose' or 'clear'.
 *
 * @return string
 */
function cas_blog_featured_form_id( $id, $operation ) {
	return 'cas-blog-featured-' . (int) $id . '-' . ( 'clear' === $operation ? 'clear' : 'choose' );
}

/**
 * The nonce action for one control.
 *
 * Binding the operation into the action is what makes an old 'choose' control useless
 * after the article has been chosen, and an old 'clear' control useless once the
 * choice has moved on — the nonce no longer matches what the request is asking for.
 *
 * @param int    $id        Post ID the control was drawn for.
 * @param string $operation 'choose' or 'clear'.
 *
 * @return string
 */
function cas_blog_featured_nonce_action( $id, $operation ) {
	return 'cas_blog_featured_' . (int) $id . '_' . ( 'clear' === $operation ? 'clear' : 'choose' );
}

/**
 * One standalone form, outside posts-filter.
 *
 * @param int    $id        Post ID the control acts on.
 * @param string $operation 'choose' or 'clear'.
 * @param int    $seen      The choice the page showed as current, or 0 for none.
 *
 * @return string
 */
function cas_blog_featured_form( $id, $operation, $seen = 0 ) {
	$id   = (int) $id;
	$op   = ( 'clear' === $operation ) ? 'clear' : 'choose';
	$seen = max( 0, (int) $seen );
	$out = '<form id="' . esc_attr( cas_blog_featured_form_id( $id, $op ) ) . '" method="post" action="'
		. esc_url( admin_url( 'admin-post.php' ) ) . '" class="cas-blog-featured-form" hidden'
		// The state this form was printed for; the control compares against it.
		. ' data-cas-blog-featured-state="' . esc_attr( cas_blog_featured_state_token( $id, $op ) ) . '">';

	ob_start();
	wp_nonce_field( cas_blog_featured_nonce_action( $id, $op ) );
	$out .= ob_get_clean();

	$out .= '<input type="hidden" name="action" value="cas_blog_featured">';
	$out .= '<input type="hidden" name="post_id" value="' . $id . '">';
	$out .= '<input type="hidden" name="operation" value="' . $op . '">';

	/*
	 * The choice the page believed was current when this control was drawn.
	 *
	 * For a clear that is the article being cleared; for a choose it is whatever was
	 * featured before, or 0 for nothing. It is what lets the server refuse a request
	 * whose page is out of date, and it is the value the conditional write compares
	 * against, so an overlapping request cannot erase a choice made after it.
	 */
	$out .= '<input type="hidden" name="expected_id" value="' . (int) $seen . '">';
	$out .= '</form>';

	return $out;
}

/**
 * The standing, row-independent Clear control.
 *
 * A per-row Clear button cannot be rendered for an article that has been deleted from
 * the library, or that staff may no longer edit — and those are exactly the states in
 * which a stranded choice most needs clearing. This prints a nonce-checked Clear as an
 * admin notice on the Posts list whenever a choice exists and the rows do not already
 * offer one. It names the choice so it is never an anonymous "clear something".
 */
add_action( 'admin_notices', static function () {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || 'edit-post' !== $screen->id || ! current_user_can( CAS_CONTENT_CAP ) ) {
		return;
	}

	$chosen = cas_blog_featured_id();
	if ( ! $chosen ) {
		return;
	}

	$post   = get_post( $chosen );
	$label  = $post ? get_the_title( $post ) : '';
	$usable = cas_blog_featured_eligible( $chosen );

	/*
	 * Only a choice that is no longer usable belongs here.
	 *
	 * An eligible article that staff merely cannot edit is NOT stranded: its row shows
	 * "Publish to feature" / no control, but someone who can edit it can still replace
	 * or clear it from that row, and clearing it is refused for everyone else by design.
	 * Offering a Clear in a notice for it would quietly contradict the permission scope
	 * — a content editor would be able to undo a colleague's live choice through the
	 * notice while the row and the handler both say no.
	 */
	if ( $usable ) {
		return;
	}

	$state = ( $post && 'post' === $post->post_type )
		? 'The chosen article “' . $label . '” is no longer published, so the newest article is shown instead.'
		: 'The chosen article no longer exists, so the newest article is shown instead.';

	echo '<div class="notice notice-warning"><p>' . esc_html( $state ) . '</p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( cas_blog_featured_nonce_action( $chosen, 'clear' ) );
	echo '<input type="hidden" name="action" value="cas_blog_featured">';
	echo '<input type="hidden" name="post_id" value="' . (int) $chosen . '">';
	echo '<input type="hidden" name="operation" value="clear">';
	// Clearing an unusable choice is allowed by design; naming it here keeps the
	// request tied to the choice the notice described.
	echo '<input type="hidden" name="expected_id" value="' . (int) $chosen . '">';
	echo '<p><button type="submit" class="button">Clear the featured article</button></p>';
	echo '</form></div>';
} );

/**
 * Choose or clear the featured article.
 *
 * Choosing needs the content capability, the ability to edit that exact post, a nonce
 * bound to this article and this operation, and eligibility — a choice whose article
 * cannot be edited or is not published is refused.
 *
 * Clearing needs the content capability and a nonce, and is refused while the stored
 * choice is an eligible article the caller cannot edit. It deliberately does NOT
 * require `edit_post` for an unusable choice, because the choice most needs clearing
 * when its article has been deleted or trashed, and requiring edit rights there would
 * strand it.
 *
 * Both operations write through cas_blog_featured_compare_and_swap(), so the value the
 * page expected is part of the UPDATE's WHERE clause rather than a check that precedes
 * it. An overlapping request therefore cannot erase a choice made after it.
 */
add_action( 'admin_post_cas_blog_featured', static function () {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		wp_die( 'Use the control on the Posts list.', '', array( 'response' => 405 ) );
	}

	$value        = $_POST['post_id'] ?? null;
	$id           = is_scalar( $value ) ? absint( $value ) : 0;
	$op           = $_POST['operation'] ?? null;
	$op           = is_string( $op ) ? $op : '';
	$expected_raw = $_POST['expected_id'] ?? null;
	$expected     = is_scalar( $expected_raw ) ? absint( $expected_raw ) : -1;

	if ( ! current_user_can( CAS_CONTENT_CAP ) ) {
		wp_die( 'You cannot change the featured article.', '', array( 'response' => 403 ) );
	}

	if ( ! in_array( $op, array( 'choose', 'clear' ), true ) || $id < 1 ) {
		wp_die( 'Invalid action.', '', array( 'response' => 400 ) );
	}

	// The nonce action carries the operation, so a control rendered for one operation
	// cannot be replayed as the other.
	check_admin_referer( cas_blog_featured_nonce_action( $id, $op ) );

	// A request must say which choice it saw. Without it there is nothing to compare
	// against, so it is refused rather than treated as "whatever is there now".
	if ( $expected < 0 ) {
		wp_die( 'That request did not name the choice it expected. Reload the list and try again.', '', array( 'response' => 409 ) );
	}

	if ( 'choose' === $op ) {
		if ( 'post' !== get_post_type( $id ) ) {
			wp_die( 'Only a blog article can be featured.', '', array( 'response' => 400 ) );
		}
		// Object-level scope: an article this account may not edit is not theirs to feature.
		if ( ! current_user_can( 'edit_post', $id ) ) {
			wp_die( 'You cannot feature that article.', '', array( 'response' => 403 ) );
		}
		if ( ! cas_blog_featured_eligible( $id ) ) {
			wp_die( 'Publish the article before featuring it.', '', array( 'response' => 400 ) );
		}
	} elseif ( $expected !== $id ) {
		/*
		 * Clear removes exactly one choice, and `expected` is the choice the page showed.
		 * For a clear, that must be the article being cleared — anything else means the
		 * control and the request disagree about what is being removed.
		 */
		wp_die( 'That request is inconsistent. Reload the list and try again.', '', array( 'response' => 409 ) );
	}

	/*
	 * The permission check for a clear is about the choice being removed, so it is made
	 * against the EXPECTED choice, not whatever is stored by the time this line runs.
	 * An eligible expectation the caller cannot edit is refused; an unusable one is
	 * allowed, because a deleted or unpublished article has no owner to protect.
	 */
	if ( 'clear' === $op && cas_blog_featured_eligible( $expected ) && ! current_user_can( 'edit_post', $expected ) ) {
		wp_die( 'You cannot clear that featured article.', '', array( 'response' => 403 ) );
	}

	$after = ( 'choose' === $op ) ? $id : 0;

	if ( ! cas_blog_featured_compare_and_swap( $expected, $after ) ) {
		/*
		 * The swap did not apply. That is either a lost race — someone changed the choice
		 * after this page was drawn — or a same-value UPDATE, which MySQL reports as 0
		 * affected rows because the column already held the value being written.
		 *
		 * Those two are told apart by reading the stored value: if it already equals the
		 * requested outcome, the user's intent is satisfied and there is nothing to
		 * report. Only a genuinely different stored value is a refusal.
		 *
		 * The readback deliberately bypasses the options cache. A competing request has
		 * just written, and a cached value could still describe the state before that
		 * write — which would turn a real conflict into a false "already applied".
		 */
		if ( $after !== cas_blog_featured_stored_id() ) {
			wp_die(
				'That is no longer the featured article, so nothing was changed. Reload the list and try again.',
				'',
				array( 'response' => 409 )
			);
		}
	}

	wp_safe_redirect( admin_url( 'edit.php?post_type=post' ) );
	exit;
} );

/**
 * The stored option row, read without the options cache. Null when it does not exist.
 *
 * Reading through get_option() cannot tell "absent" from "present and 0": both come back
 * as `0`, and an absent option is additionally remembered in the `notoptions` cache. The
 * conditional write needs the difference — an absent row is a creation, a row holding
 * `0` is a cleared-but-existing choice — so it reads the row directly and the cache is
 * never consulted for this decision.
 *
 * @return array{option_id:int, option_value:string}|null
 */
function cas_blog_featured_row() {
	global $wpdb;

	$row = $wpdb->get_row(
		$wpdb->prepare( "SELECT option_id, option_value FROM {$wpdb->options} WHERE option_name = %s", CAS_BLOG_FEATURED_OPTION ),
		ARRAY_A
	);

	if ( ! $row || ! isset( $row['option_id'], $row['option_value'] ) ) {
		return null;
	}

	return array(
		'option_id'    => (int) $row['option_id'],
		'option_value' => (string) $row['option_value'],
	);
}

/**
 * The stored choice as an integer, read past the cache.
 *
 * Used for conflict readback, where a cached value could still describe the state before
 * a competing request wrote. It deliberately does not use get_option().
 *
 * @return int
 */
function cas_blog_featured_stored_id() {
	$row = cas_blog_featured_row();

	return $row ? max( 0, (int) $row['option_value'] ) : 0;
}

/**
 * Apply a new choice only if the stored one is still what the caller expected.
 *
 * Two states are distinguished, and it matters:
 *
 *   - the row is ABSENT — nothing has ever been chosen. Creating it is an
 *     `INSERT IGNORE`, which reports 1 only when it actually created the row. A
 *     competing request that created it first makes this return 0 and the loser is
 *     refused, so an overlapping first selection can never overwrite the winner.
 *
 *   - the row EXISTS — it may hold a real choice or `0` after a clear. Both are a
 *     replacement of a known prior state, so both are a conditional `UPDATE` whose
 *     WHERE clause carries the exact bytes read. That is what makes Choose → Clear →
 *     Choose work: after a clear the row exists holding `0`, and the next Choose
 *     replaces it rather than trying — and failing — to insert again.
 *
 * @param int $expected The choice the caller saw: 0 for "nothing chosen".
 * @param int $after    The new choice, or 0 to clear.
 *
 * @return bool True when this call performed the write.
 */
function cas_blog_featured_compare_and_swap( $expected, $after ) {
	global $wpdb;

	$expected = max( 0, (int) $expected );
	$after    = max( 0, (int) $after );

	$row = cas_blog_featured_row();

	/*
	 * Absent row. Only "create with something" is a creation; every other combination is
	 * either already satisfied or describes a page that is out of date.
	 */
	if ( null === $row ) {
		if ( 0 !== $expected ) {
			return false;
		}
		if ( 0 === $after ) {
			return true; // Clearing nothing; nothing to write.
		}

		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
				CAS_BLOG_FEATURED_OPTION,
				(string) $after,
				'no'
			)
		);

		cas_blog_featured_forget_caches();

		/*
		 * 0 affected rows means a competing request created the row first. Nothing was
		 * overwritten — INSERT IGNORE cannot overwrite — so this is a clean loss.
		 */
		return 1 === $inserted;
	}

	/*
	 * The row exists. Compare the caller's expectation to what is stored, and let that
	 * gate the write. Comparing the UPDATE against the value just read would only prove
	 * the row did not change during the read.
	 */
	$current = max( 0, (int) $row['option_value'] );
	if ( $current !== $expected ) {
		return false;
	}

	$changed = $wpdb->query(
		$wpdb->prepare(
			"UPDATE {$wpdb->options} SET option_value = %s WHERE option_id = %d AND BINARY option_value = BINARY %s",
			(string) $after,
			$row['option_id'],
			$row['option_value']
		)
	);

	cas_blog_featured_forget_caches();

	/*
	 * 0 rows means either a competing writer moved the value between the read and the
	 * UPDATE, or the UPDATE set the column to the value it already held (MySQL reports
	 * that as 0 affected rows too). The caller distinguishes them by re-reading the
	 * stored value, which is why that readback bypasses the cache.
	 */
	return 1 === $changed;
}

/**
 * Drop the caches a raw options write invalidates.
 *
 * The read is deliberately uncached — a cached value could be stale enough to pass the
 * comparison after the row had already moved — so every cache touched by the write has
 * to be dropped for later reads in the same request to see the result.
 */
function cas_blog_featured_forget_caches() {
	wp_cache_delete( CAS_BLOG_FEATURED_OPTION, 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	wp_cache_delete( 'alloptions', 'options' );
}
