<?php
/**
 * Artwork is published immediately or kept as a draft. It is never scheduled.
 *
 * Scheduled publishing was never part of the agreed artwork workflow (owner item 37,
 * review R001, 2026-11-15: an artwork set to publish later did not appear). This module
 * makes that true in the four places it can be expressed:
 *
 *  1. The block editor Status menu — the Scheduled option is removed on the artwork
 *     screen only. WordPress ships that option as a hard-coded JavaScript constant with
 *     no PHP or JS filter, so the scoped removal is CSS plus the server guard below;
 *     "Reported limitations" in docs/ARTWORK-PUBLISHING-2026-12-02.md states exactly
 *     what that means.
 *  2. Quick Edit — the documented `quick_edit_statuses` filter drops Scheduled for this
 *     post type, and a save that would publish a scheduled artwork is refused because
 *     core's list has no option that can represent it.
 *  3. Block-editor Publish on a future-dated draft — the button is relabelled and
 *     "Schedule" never publishes. The recorded intent is an explicit publish-now.
 *  4. Every write path — an explicit request for the 'future' status is refused, and an
 *     artwork that is already scheduled is preserved on ordinary saves.
 *
 * Scope is the cas_artwork post type only. Posts, pages, courses, lessons and every
 * other content type keep core scheduling untouched, and cron is never touched. No
 * capability, nonce, role or ownership rule is added, removed or replaced: this is a
 * feature restriction layered on top of the checks every save already goes through.
 */
defined( 'ABSPATH' ) || exit;

/* cas-gallery.php owns the post type constant. If that file were rolled back while this
   one remained, the module must stop quietly rather than fatal the whole theme. */
if ( ! defined( 'CAS_ARTWORK_POST_TYPE' ) ) {
	return;
}

const CAS_ARTWORK_SCHEDULE_REFUSAL = 'Artwork is published immediately or saved as a draft. Scheduled publishing is not available for artwork.';
const CAS_ARTWORK_QUICK_EDIT_REFUSAL = 'This artwork is scheduled. Quick Edit cannot save it without publishing it, so open the artwork itself to edit it.';

/** True when this record is stored as a scheduled artwork. The stored status, never a derived one. */
function cas_artwork_is_scheduled( $post_id ) {
	return $post_id > 0 && 'future' === get_post_status( $post_id );
}

/**
 * Refuse an explicit schedule request, whatever the date.
 *
 * The requested status is read from $postarr / $request, not from the array core hands
 * the final filter: wp_insert_post() (wp-includes/post.php) rewrites 'future' to
 * 'publish' before wp_insert_post_data runs when the date is less than a minute ahead.
 * Reading the converted value there is what let an explicit schedule request become an
 * immediate publication, so it must never be used to decide intent.
 */
function cas_artwork_refuse_scheduling( $post_id ) {
	if ( cas_artwork_is_scheduled( $post_id ) ) {
		return null;
	}
	return new WP_Error( 'cas_artwork_no_scheduling', CAS_ARTWORK_SCHEDULE_REFUSAL, array( 'status' => 409 ) );
}

/**
 * The block editor saves through REST, so answer a refusal with a normal JSON error
 * instead of reaching wp_die(). Runs before core's future/publish conversion.
 *
 * A refused save can still carry the ordinary edits the person just made. Returning the
 * error alone would lose them on a draft they were not trying to publish, so the error
 * message says what to do instead and the draft remains exactly as it was.
 */
add_filter( 'rest_pre_insert_' . CAS_ARTWORK_POST_TYPE, function ( $prepared_post, $request ) {
	$status = $request['status'] ?? ( is_object( $prepared_post ) ? ( $prepared_post->post_status ?? '' ) : '' );
	if ( 'future' !== $status ) {
		return $prepared_post;
	}
	$refusal = cas_artwork_refuse_scheduling( absint( $request['id'] ?? 0 ) );
	return is_wp_error( $refusal ) ? $refusal : $prepared_post;
}, 10, 2 );

/**
 * Backstop for every other write path: Quick Edit, Bulk Edit, the classic editor,
 * XML-RPC, WP-CLI and any plugin calling wp_insert_post()/wp_update_post().
 *
 * The rules, in order, and why each exists:
 *
 *  1. Requested 'future' on a record that is NOT stored as scheduled — an explicit
 *     schedule attempt. Refused. The request is what decides intent, never the array
 *     core has already converted.
 *  2. Requested 'publish' on a record that IS stored as scheduled — this is not a
 *     deliberate publication. It is what both ordinary paths produce by accident:
 *     the block editor reports an overdue scheduled record as already published, so
 *     its button reads Save and posts publish; Quick Edit's list no longer contains a
 *     option matching the stored status, so the browser submits the first entry,
 *     publish. Publishing it would silently change a record the owner did not ask to
 *     change. It is refused instead.
 *  3. Requested 'future' on a record that IS stored as scheduled — an ordinary save of
 *     an existing scheduled artwork. Nothing to do: core's own conversion is kept, and
 *     the record is neither published nor unscheduled by this module.
 *  4. Requested 'publish' that core turned into 'future' because a future date was still
 *     on the record — a deliberate publish-now from a future-dated draft. The date is
 *     pinned and the artwork goes live immediately.
 *
 * Existing scheduled records are preserved in every case. This module never unschedules,
 * re-dates or publishes one, and cron remains untouched.
 */
add_filter( 'wp_insert_post_data', function ( $data, $postarr ) {
	if ( CAS_ARTWORK_POST_TYPE !== ( $data['post_type'] ?? '' ) ) {
		return $data;
	}

	$requested = $postarr['post_status'] ?? '';
	$post_id   = absint( $postarr['ID'] ?? 0 );
	$stored    = cas_artwork_is_scheduled( $post_id );

	if ( 'future' === $requested ) {
		$refusal = cas_artwork_refuse_scheduling( $post_id );
		if ( is_wp_error( $refusal ) ) {
			wp_die( esc_html( $refusal->get_error_message() ), '', array( 'response' => (int) ( $refusal->get_error_data()['status'] ?? 409 ) ) );
		}
		// An existing scheduled artwork stays scheduled even when its date has passed and
		// core would have converted it to 'publish' during this save.
		$data['post_status'] = 'future';
		return $data;
	}

	if ( 'publish' === $requested && $stored ) {
		if ( cas_artwork_quick_edit_request() ) {
			wp_die( esc_html( CAS_ARTWORK_QUICK_EDIT_REFUSAL ), '', array( 'response' => 409 ) );
		}
		// The block editor's own report of an overdue scheduled record. Keep it scheduled.
		$data['post_status'] = 'future';
		return $data;
	}

	if ( 'publish' === $requested && 'future' === ( $data['post_status'] ?? '' ) ) {
		$now                       = current_time( 'mysql' );
		$now_gmt                   = current_time( 'mysql', true );
		$data['post_status']       = 'publish';
		$data['post_date']         = $now;
		$data['post_date_gmt']     = $now_gmt;
		$data['post_modified']     = $now;
		$data['post_modified_gmt'] = $now_gmt;
	}

	return $data;
}, 20, 2 );

/**
 * True on the inline-save request the Artwork list's Quick Edit sends. Read from the
 * request, not guessed: a save that carries no such marker is treated as the editor.
 */
function cas_artwork_quick_edit_request() {
	return isset( $_POST['_inline_edit'] ) || isset( $_POST['action'] ) && 'inline-save' === $_POST['action'];
}

/**
 * Quick Edit and Bulk Edit build their status list in PHP, and WordPress exposes that
 * list through the documented `quick_edit_statuses` filter.
 *
 * Scheduled is removed for artwork. For a record that is already scheduled this leaves
 * no option that represents the stored status, which is why case 2 above refuses the
 * save rather than letting the browser submit whichever entry it fell back to.
 */
add_filter( 'quick_edit_statuses', function ( $statuses, $post_type ) {
	if ( CAS_ARTWORK_POST_TYPE === $post_type && is_array( $statuses ) ) {
		unset( $statuses['future'] );
	}
	return $statuses;
}, 10, 2 );

/**
 * Remove the remaining date surfaces from the artwork admin screens, and hide the
 * Scheduled radio option in the block editor Status menu.
 *
 * The Scheduled radio is rendered by core from a hard-coded options array that exposes
 * no extension point, so its removal is a scoped CSS rule on the option whose value is
 * "future". `:has()` is Baseline widely available (December 2023) and WordPress admin
 * targets evergreen browsers only. If a browser ever failed to apply it the option
 * would reappear, and selecting it would still be refused by the server with a clear
 * message — the rule is the presentation half of a two-part restriction, not the only
 * guard.
 */
function cas_artwork_publishing_css() {
	return <<<'CSS'
/* Publishing is immediate or stays a draft: no date control and no Scheduled status
   on an artwork. Every selector is scoped to the artwork post type. */
body.post-type-cas_artwork .editor-post-panel__row:has(.editor-post-schedule__panel-dropdown),
body.post-type-cas_artwork .editor-post-schedule__panel-dropdown,
body.post-type-cas_artwork .block-editor-publish-date-time-picker,
body.post-type-cas_artwork .inline-edit-date,
body.post-type-cas_artwork .editor-change-status__options .components-radio-control__option:has(input[value="future"]) {
	display: none;
}
CSS;
}

add_action( 'admin_enqueue_scripts', function () {
	$screen = get_current_screen();
	if ( ! $screen || CAS_ARTWORK_POST_TYPE !== $screen->post_type ) {
		return;
	}
	wp_register_style( 'cas-artwork-publishing', false, array(), null );
	wp_enqueue_style( 'cas-artwork-publishing' );
	wp_add_inline_style( 'cas-artwork-publishing', cas_artwork_publishing_css() );
} );

/**
 * The block editor offers no supported way to rename the Publish/Schedule button for one
 * post type, so its wording is corrected on the artwork screen and the request it sends
 * is corrected by the documented `editor.preSavePost` filter.
 *
 * Without this, a draft carrying a future date shows a "Schedule" button and an
 * "Are you ready to schedule?" panel, then publishes immediately — the owner is told one
 * thing and gets another. Core exposes no supported way to rename that button for one
 * post type, so the script does not try: pressing it sends status=future, which the
 * server refuses with a clear message. Instead the script adds a permanent inline notice
 * and an explicit "Publish now" action through the documented `PluginPostStatusInfo` and
 * `PluginPrePublishPanel` slots. Nothing is silently published.
 */
add_action( 'enqueue_block_editor_assets', function () {
	$screen = get_current_screen();
	if ( ! $screen || CAS_ARTWORK_POST_TYPE !== $screen->post_type ) {
		return;
	}
	$path = get_stylesheet_directory() . '/js/cas-artwork-publishing.js';
	// A partial deploy that shipped this PHP without the script must not warn or fatal.
	if ( ! is_readable( $path ) ) {
		return;
	}
	wp_enqueue_script(
		'cas-artwork-publishing-editor',
		get_stylesheet_directory_uri() . '/js/cas-artwork-publishing.js',
		array( 'wp-hooks', 'wp-data', 'wp-dom-ready', 'wp-element', 'wp-components', 'wp-editor', 'wp-i18n' ),
		filemtime( $path ),
		true
	);
} );
