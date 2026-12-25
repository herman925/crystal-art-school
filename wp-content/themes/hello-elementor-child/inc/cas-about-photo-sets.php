<?php
/**
 * The About photograph sets, the lower strip's rollout snapshot, and the render decision.
 *
 * EXTRACTED FROM cas-about.php SO THE FIXTURE RUNS PRODUCTION CODE. These functions used to
 * live in cas-about.php next to the page renderer, which meant the offline fixture could only
 * MIRROR them — and a mirror passes whatever it is told to pass. The initializer and the
 * stand-in are the two pieces the 2026-12-02 review found defects in, so the fixture executes
 * this file directly. Everything here is pure data plus option reads and one option write; the
 * page markup, the shortcode and the script stay in cas-about.php.
 *
 * cas-about.php requires this file, so there is one implementation, not two.
 */

defined( 'ABSPATH' ) || exit;

/*
 * Defined here AND in cas-about.php, each guarded. Both files need these at load time (hook
 * names), and either can ship without the other during a partial deploy, so neither may assume
 * the other defined them. First one to load wins; the other's guard skips it.
 */
if ( ! defined( 'CAS_ABOUT_PHOTO_POST_TYPE' ) ) {
	define( 'CAS_ABOUT_PHOTO_POST_TYPE', 'cas_about_photo' );
}

if ( ! defined( 'CAS_ABOUT_PHOTO_META_SET' ) ) {
	define( 'CAS_ABOUT_PHOTO_META_SET', '_cas_about_photo_set' );
}

/** The option holding the lower strip's captured rollout deck. Never rewritten once set. */
const CAS_ABOUT_LOWER_SNAPSHOT = 'cas_about_photo_lower_snapshot';

/**
 * The set keys whose Prepare action has not finished committing.
 *
 * THIS IS THE PER-STRIP READINESS GATE (review #3, B1). A prepare is two write phases: insert
 * every row as a draft, then publish them together. The first half failing leaves drafts, which
 * the public renderer ignores — that was N4's fix. The SECOND half failing left some rows
 * published and the rest draft, which put a truncated deck on the live page, did not self-heal,
 * and could be made permanent by an ordinary Save.
 *
 * So a strip is "preparing" from the moment its Prepare starts until the deck has been fully
 * published AND read back as complete. While it is preparing:
 *
 *   - the public renderer shows the COMPLETE deck that was there before, never the partial rows;
 *   - `apply()` refuses an ordinary Save for that strip, so the half-state cannot be committed;
 *   - only a retry of Prepare can move the strip forward.
 *
 * The marker is per set, so a stuck strip never blocks the other one.
 */
const CAS_ABOUT_PREPARING = 'cas_about_photo_preparing';

/** Option prefix for the deck a set was showing when its Prepare began. One option per set. */
const CAS_ABOUT_PRE_EDIT = 'cas_about_photo_pre_edit';

/**
 * The four photograph sets: what each is called, what a fallback file's alt text says,
 * and which files stand in until she publishes her own.
 *
 * The SETS are structure and stay in code — chapter 13 names which side of its essay each
 * strip sits on. What goes IN a set is hers, and the count is not fixed: Live drawing is six
 * photographs waiting on more. So the photographs are records, not Customizer slots.
 *
 * A set switches over ENTIRELY on its first published photograph. Mixing her uploads with
 * the shipped files would leave her looking for the delete button on one of ours.
 *
 * THE TWO LIVE-DRAWING STRIPS ARE INDEPENDENT SETS (2026-12-02). They used to be one set
 * rendered twice: the lower strip shuffled the same deck and rotated it by half, and the
 * page said so. That made the lower strip impossible to order — any order she set was
 * overwritten by the shuffle — and it meant editing one strip changed the other. There is
 * now a set per strip, each with its own upload and reorder list in the Content Hub.
 *
 * The shipped `files` for the lower strip are the same six photographs, so a site that has
 * never been edited still renders the pair as it looked before. They are only ever a
 * last-resort stand-in: see cas_about_photo_lower_snapshot().
 */
function cas_about_photo_sets() {
	return [
		'live-drawing'       => [
			'label' => 'Live drawing — upper strip',
			'alt'   => 'Crystal drawing on location',
			'files' => [ 'livedrawing-1.jpg', 'livedrawing-2.jpg', 'livedrawing-3.jpg', 'livedrawing-4.jpg', 'livedrawing-5.jpg', 'livedrawing-6.jpg' ],
		],
		'live-drawing-lower' => [
			'label' => 'Live drawing — lower strip',
			'alt'   => 'Crystal drawing on location',
			'files' => [ 'livedrawing-1.jpg', 'livedrawing-2.jpg', 'livedrawing-3.jpg', 'livedrawing-4.jpg', 'livedrawing-5.jpg', 'livedrawing-6.jpg' ],
		],
		'exhibition'         => [
			'label' => 'Exhibitions',
			'alt'   => 'Exhibition',
			'files' => [ 'exhibition-1.jpg', 'exhibition-2.jpg', 'exhibition-3.jpg', 'exhibition-4.jpg' ],
		],
		'artful-living'      => [
			'label' => 'Artful Living',
			'alt'   => 'Artful Living',
			'files' => [ 'artful-living-1.jpg', 'artful-living-2.jpg', 'artful-living-3.jpg', 'artful-living-4.jpg' ],
		],
	];
}

/**
 * The two strips the Content Hub edits as separate upload and reorder lists.
 *
 * Deliberately a whitelist rather than "every set": Exhibitions and Artful Living keep the
 * per-photograph editor they already had, and no request can point this module at them.
 */
function cas_about_managed_strips() {
	return array( 'live-drawing', 'live-drawing-lower' );
}

const CAS_ABOUT_PHOTO_LIMIT = 6;
const CAS_ABOUT_PHOTO_FRAME = '_cas_about_photo_frame';

function cas_about_photo_write_versions_match() {
	return defined( 'CAS_ABOUT_PHOTO_RENDERER_V2' ) && defined( 'CAS_ABOUT_PHOTO_EDITOR_V2' );
}

function cas_about_photo_save_option( $set ) {
	return 'cas_about_photo_save_' . $set;
}

/** Read around the public row query without WordPress's request-local option cache. */
function cas_about_photo_save_state( $set ) {
	global $wpdb;
	$option = cas_about_photo_save_option( $set );
	$stored = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
	return (array) maybe_unserialize( $stored );
}

function cas_about_photo_save_state_write( $set, $state ) {
	update_option( cas_about_photo_save_option( $set ), $state, false );
	return $state === cas_about_photo_save_state( $set );
}

/** Hold the per-strip exception to the native write guard only while replaying a validated save. */
function cas_about_photo_writing_plan( $set, $write = null ) {
	static $writing = '';
	if ( null === $write ) {
		return '' !== $writing && $set === $writing;
	}
	$writing = $set;
	try {
		return $write();
	} finally {
		$writing = '';
	}
}

/** Share Home's crop values while storing them with this strip's own placement. */
function cas_about_photo_crop( $raw ) {
	if ( ! is_string( $raw ) ) {
		return false;
	}
	if ( '' === $raw ) {
		return '';
	}
	if ( ! function_exists( 'cas_image_frame' ) ) {
		require_once __DIR__ . '/cas-image-frame.php';
	}
	$frame = cas_image_frame( '#cas-crop=' . $raw );
	return is_array( $frame ) ? implode( ',', $frame ) : false;
}

function cas_about_photo_frame( $post_id, $set, $attachment ) {
	$stored = get_post_meta( $post_id, CAS_ABOUT_PHOTO_FRAME, true );
	$prefix = $set . ':' . $attachment . ':';
	if ( ! $attachment || ! is_string( $stored ) || ! str_starts_with( $stored, $prefix ) ) {
		return '';
	}
	return cas_about_photo_crop( substr( $stored, strlen( $prefix ) ) ) ?: '';
}

/** Serialize list writes and native photo edits through their status and metadata updates. */
function cas_about_photo_write_lock() {
	global $wpdb;
	static $locked = false;
	if ( $locked ) {
		return true;
	}
	$name = 'cas-about-photos-' . md5( DB_NAME . ':' . $wpdb->options );
	$locked = 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
	if ( $locked ) {
		register_shutdown_function( static function () use ( $wpdb, $name ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		} );
	}
	return $locked;
}

/**
 * Publish a row from a validated list. With no update array, check if this is the
 * row whose status the list editor is currently writing.
 */
function cas_about_photo_managed_publish( $id, $update = null ) {
	static $publishing = 0;
	if ( null === $update ) {
		return $id > 0 && $publishing === $id;
	}
	$publishing = $id;
	try {
		return wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) + $update, true );
	} finally {
		$publishing = 0;
	}
}

/**
 * Is list editing blocked because the strips are not safely initialized yet?
 *
 * True when the lower strip's rollout deck has not been captured — the option is absent, or a
 * write failed. While that holds, `live-drawing` is still being read live to keep the public
 * page exactly as it was before the deploy, so an edit to either list would change what a
 * visitor sees through that read. Neither list may be edited until initialization completes.
 *
 * This is the guard that makes the N1 fallback safe: the live read exists only for as long as
 * nothing can move it. It also answers N3 — a strip nobody can save is not offered an editor.
 *
 * Captures on demand rather than assuming the `init` hook already ran, so an admin screen opened
 * in the same request as the deploy cannot race it.
 */
function cas_about_photos_strips_frozen() {
	if ( ! cas_about_photo_write_versions_match() ) {
		return true;
	}
	if ( 'absent' !== cas_about_photo_lower_snapshot_state() ) {
		return false;
	}

	// One attempt now; a successful capture unfreezes immediately.
	$result = cas_about_photo_lower_snapshot_capture();

	return is_wp_error( $result ) || 'absent' === cas_about_photo_lower_snapshot_state();
}

/** Is this set part-way through a Prepare that has not committed? */
function cas_about_photo_preparing( $key ) {
	$keys = get_option( CAS_ABOUT_PREPARING, array() );
	$keys = is_array( $keys ) ? $keys : array();

	return is_string( $key ) && '' !== $key && in_array( $key, $keys, true );
}

/** Mark a set as preparing. Written before the first insert, so a partial run cannot be missed. */
function cas_about_photo_mark_preparing( $key ) {
	$keys = get_option( CAS_ABOUT_PREPARING, array() );
	$keys = is_array( $keys ) ? array_values( array_filter( $keys, 'is_string' ) ) : array();

	if ( in_array( $key, $keys, true ) ) {
		return true;
	}

	$keys[] = $key;

	return update_option( CAS_ABOUT_PREPARING, $keys, false );
}

/** Clear the marker. Only a prepare that has verified itself complete may do this. */
function cas_about_photo_clear_preparing( $key ) {
	$keys = get_option( CAS_ABOUT_PREPARING, array() );
	$keys = is_array( $keys ) ? array_values( array_filter( $keys, 'is_string' ) ) : array();

	if ( ! in_array( $key, $keys, true ) ) {
		return true;
	}

	$keys = array_values( array_diff( $keys, array( $key ) ) );

	return update_option( CAS_ABOUT_PREPARING, $keys, false );
}

/** Every set currently preparing, for the screens and the runbook's checks. */
function cas_about_photos_preparing_sets() {
	$keys = get_option( CAS_ABOUT_PREPARING, array() );

	return is_array( $keys ) ? array_values( array_filter( $keys, 'is_string' ) ) : array();
}

/** True once this set has been managed by hand, so the stand-ins must not return. */
function cas_about_photo_ready( $key ) {
	$ready = get_option( 'cas_about_photo_ready', array() );

	return is_array( $ready ) && in_array( $key, $ready, true );
}

/**
 * Record that a set has been saved deliberately, even if it was saved empty.
 *
 * This is what stops an emptied strip being silently repopulated: without it, a set with no
 * published photographs falls back to the shipped files, so "delete them all" would look
 * like "put the same six pictures back". Written only by an explicit prepare, a successful
 * save, or a PUBLISHED per-photograph editor save on a MANAGED strip.
 */
function cas_about_photo_mark_ready( $key ) {
	$sets = cas_about_photo_sets();

	if ( ! isset( $sets[ $key ] ) ) {
		return false;
	}

	$ready = get_option( 'cas_about_photo_ready', array() );
	$ready = is_array( $ready ) ? array_values( array_unique( array_filter( $ready, 'is_string' ) ) ) : array();

	if ( in_array( $key, $ready, true ) ) {
		return true;
	}

	$ready[] = $key;

	return update_option( 'cas_about_photo_ready', $ready, false );
}

/*
 * THE INITIALIZER — one immutable snapshot, taken before either strip can be edited.
 *
 * Both strips used to render `live-drawing`. Before this change the lower strip was a LIVE READ
 * of the upper set, rotated by half. That looked like a zero-write deploy, and it was, but it
 * was not independent: reordering the upper strip moved the lower one, emptying the upper one
 * emptied the lower one, and pressing Prepare later froze whatever the upper strip had drifted
 * to. The review of 2026-12-02 measured exactly that, and it contradicts the promise printed on
 * both screens and in the staff guide.
 *
 * So the lower strip's rollout content is captured ONCE into an option and never read from the
 * upper set again:
 *
 *   - Captured on `init` at priority 1 — before any admin screen, save handler or render in the
 *     same request can change `live-drawing`.
 *   - Taken from `live-drawing`'s published order at that moment, so if nothing has been edited
 *     yet it is exactly what visitors were already seeing.
 *   - Written only if it does not already exist, so it is repeat-safe.
 *   - A read of the database plus ONE option write. No posts created, moved or published.
 *
 * If nothing is published to capture, the EMPTY CAPTURE is recorded and that is a finished state:
 * the query does not run again, and a record published afterwards is deliberately NOT captured
 * (review #2's N2 fix). In that state the strip renders its shipped files.
 *
 * While the capture is ABSENT — not attempted yet, or the write failed — the strip renders the
 * deck it showed before this change and every edit to either strip is frozen (review #2's N1).
 */

/**
 * Normalise a stored snapshot value to a de-duplicated list of attachment IDs.
 *
 * @param mixed $value Raw option value.
 *
 * @return int[]
 */
function cas_about_photo_snapshot_ids( $value ) {
	if ( ! is_array( $value ) ) {
		return array();
	}

	$ids = array();

	foreach ( $value as $id ) {
		$id = (int) $id;

		if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
			$ids[] = $id;
		}
	}

	return $ids;
}

/**
 * The initialization state of the lower strip's rollout deck.
 *
 * THREE STATES, AND THEY MUST NOT BE CONFLATED (review #2, N1 and N2). The first candidate
 * collapsed "never captured" and "captured, and there was nothing to capture" into the same
 * null, which produced two separate defects:
 *
 *   - N2: an empty capture did not short-circuit, so the capture re-ran on every request
 *     forever, and a LATE run would freeze whatever the upper strip had drifted to by then —
 *     the exact coupling the initializer exists to remove, only delayed.
 *   - N1: a FAILED option write was reported as success and silently degraded the strip to the
 *     six shipped files, which is a visible change on a live page compared with what it showed
 *     before the deploy.
 *
 * Distinguishing them lets each be handled for what it is:
 *
 *   'captured' — a deck of attachment IDs is stored. Normal steady state.
 *   'empty'    — the capture ran and there was nothing published to capture. Also a finished
 *                state: it must NOT re-run, so a later record does not get frozen by accident.
 *   'absent'   — never captured, or the write failed. Initialization has NOT completed, so the
 *                strip must keep showing what it showed before the deploy and neither list may
 *                be edited (see cas_about_photos_strips_frozen()).
 *
 * @return string 'captured' | 'empty' | 'absent'
 */
function cas_about_photo_lower_snapshot_state() {
	$value = get_option( CAS_ABOUT_LOWER_SNAPSHOT, null );

	if ( ! is_array( $value ) ) {
		return 'absent';
	}

	return cas_about_photo_snapshot_ids( $value ) ? 'captured' : 'empty';
}

/** The attachment IDs the lower strip showed on deploy day, or null if the capture holds none. */
function cas_about_photo_lower_snapshot() {
	if ( 'captured' !== cas_about_photo_lower_snapshot_state() ) {
		return null;
	}

	return cas_about_photo_snapshot_ids( get_option( CAS_ABOUT_LOWER_SNAPSHOT, array() ) );
}

/**
 * The deck the lower strip showed BEFORE this change, reproduced.
 *
 * ONLY AN EMERGENCY FALLBACK, used while the initializer has not completed ('absent'). Before
 * the split, the lower strip was the upper set's deck, shuffled per render, rotated by half;
 * this reproduces that exactly, so a deploy whose snapshot write failed shows visitors what the
 * site showed the day before rather than silently dropping to the six shipped files (N1).
 *
 * It is a live read of `live-drawing`, which is precisely the coupling B2 removed — so it is
 * paired with a hard edit lock: while this path is live, cas_about_photos_strips_frozen() is
 * false and neither list can be edited, which is what stops the read drifting under a visitor.
 * It reads posts directly rather than through cas_about_photo_items() so it cannot recurse into
 * the stand-in it is standing in for.
 *
 * @param string $key Set key the deck is for.
 *
 * @return array
 */
function cas_about_photo_prior_deck( $key ) {
	$sets = cas_about_photo_sets();

	if ( ! isset( $sets[ $key ] ) ) {
		return array();
	}

	$posts = get_posts(
		array(
			'post_type'   => CAS_ABOUT_PHOTO_POST_TYPE,
			'post_status' => 'publish',
			'numberposts' => -1,
			'orderby'     => array( 'menu_order' => 'ASC', 'date' => 'DESC' ),
			'meta_key'    => CAS_ABOUT_PHOTO_META_SET, // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'  => 'live-drawing',           // phpcs:ignore WordPress.DB.SlowDBQuery
		)
	);

	$items = array();

	foreach ( (array) $posts as $post ) {
		$attachment = (int) get_post_thumbnail_id( $post );

		if ( ! $attachment ) {
			continue;
		}

		$items[] = array(
			'key'  => 'att-' . $attachment,
			'id'   => $attachment,
			'file' => '',
			'alt'  => $sets[ $key ]['alt'],
		);
	}

	if ( ! $items ) {
		return array();
	}

	// The pre-change renderer shuffled the shared deck once, then rotated it by half for the
	// second strip. Reproduced in that order.
	shuffle( $items );

	$half = (int) floor( count( $items ) / 2 );

	return array_merge( array_slice( $items, $half ), array_slice( $items, 0, $half ) );
}

/**
 * Capture the lower strip's rollout deck, once.
 *
 * Repeat-safety is keyed on the OPTION EXISTING, not on it holding a non-empty deck. That is the
 * N2 correction: an empty capture is a finished initialization, so it must not re-run, and a
 * late re-run must not freeze a deck the upper strip has drifted to since.
 *
 * A failed write is NOT swallowed (N1). The state is read back; if the value did not persist
 * the capture returns an error, and the caller leaves the strips in their pre-deploy state
 * rather than silently degrading the lower strip to the six shipped files.
 *
 * @return int|WP_Error Attachments captured (0 when there was nothing to capture), or an error
 *                      when the result could not be stored.
 */
function cas_about_photo_lower_snapshot_capture() {
	// Finished already — stored deck or stored empty. Steady state, and the repeat guarantee.
	if ( 'absent' !== cas_about_photo_lower_snapshot_state() ) {
		return 0;
	}

	// Captured only while the lower strip has no records of its own.
	$existing = get_posts(
		array(
			'post_type'   => CAS_ABOUT_PHOTO_POST_TYPE,
			'post_status' => 'any',
			'numberposts' => 1,
			'fields'      => 'ids',
			'meta_key'    => CAS_ABOUT_PHOTO_META_SET, // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'  => 'live-drawing-lower',     // phpcs:ignore WordPress.DB.SlowDBQuery
		)
	);

	if ( $existing ) {
		return 0;
	}

	/*
	 * A DIRECT QUERY, not cas_about_photo_items(): that function calls back into the stand-in,
	 * which reads this snapshot, which is not written yet. One level of indirection here keeps
	 * the capture independent of the render path it feeds.
	 */
	$posts = get_posts(
		array(
			'post_type'   => CAS_ABOUT_PHOTO_POST_TYPE,
			'post_status' => 'publish',
			'numberposts' => -1,
			'orderby'     => array( 'menu_order' => 'ASC', 'ID' => 'ASC' ),
			'meta_key'    => CAS_ABOUT_PHOTO_META_SET, // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'  => 'live-drawing',           // phpcs:ignore WordPress.DB.SlowDBQuery
		)
	);

	$ids = array();

	foreach ( (array) $posts as $post ) {
		$attachment = (int) get_post_thumbnail_id( $post );

		if ( $attachment && ! in_array( $attachment, $ids, true ) ) {
			$ids[] = $attachment;
		}
	}

	/*
	 * ROTATED BY HALF, AND THE ROTATION IS LOAD-BEARING. It is what the pre-change renderer did
	 * to the shared deck, and it is why the two rails do not open on the same photograph. It is
	 * baked into the stored value, so it is stable across requests instead of being recomputed
	 * against a moving upper deck. It is NOT sufficient on its own — the rails run on
	 * independent timers, so both keep their data-pair attribute for the script's avoidance
	 * guard. Rotation guarantees no collision at equal frame index; the guard covers the rest.
	 */
	if ( $ids ) {
		$half = (int) floor( count( $ids ) / 2 );
		$ids  = array_merge( array_slice( $ids, $half ), array_slice( $ids, 0, $half ) );
	}

	/*
	 * Stored even when empty: "captured, nothing to capture" is a real, finished state, and it is
	 * what stops a later run freezing a deck that has changed since.
	 */
	update_option( CAS_ABOUT_LOWER_SNAPSHOT, $ids, false );

	if ( 'absent' === cas_about_photo_lower_snapshot_state() ) {
		return new WP_Error(
			'about_snapshot_write',
			'The About photograph initializer could not store its result, so the strips stay in their pre-deploy state.'
		);
	}

	return count( $ids );
}

/**
 * Capture the snapshot on a normal page load, once, before anything can edit `live-drawing`.
 *
 * Nothing here depends on the request being an admin request, so the first visitor after
 * deploy is enough.
 */
add_action( 'init', 'cas_about_photo_lower_snapshot_capture', 1 );

/** Prune a permanently deleted attachment ID from the lower-strip and pre-edit rollout snapshots. */
function cas_about_photo_prune_deleted_attachment( $attachment_id ) {
	$id = (int) $attachment_id;
	if ( $id <= 0 ) {
		return;
	}
	$options = array( CAS_ABOUT_LOWER_SNAPSHOT );
	foreach ( cas_about_managed_strips() as $set ) {
		$options[] = cas_about_photo_pre_edit_option( $set );
	}
	foreach ( $options as $option ) {
		$stored = get_option( $option, null );
		if ( ! is_array( $stored ) ) {
			continue;
		}
		$ids = cas_about_photo_snapshot_ids( $stored );
		if ( ! in_array( $id, $ids, true ) ) {
			continue;
		}
		update_option( $option, array_values( array_diff( $ids, array( $id ) ) ), false );
	}
}
add_action( 'delete_attachment', 'cas_about_photo_prune_deleted_attachment', 10, 1 );

/**
 * The lower strip's stand-in: the captured deck, never a live read of the upper set.
 *
 * Returns null when there is nothing to stand in — the strip has its own records, or it has
 * been saved deliberately, or no capture exists.
 *
 * @return array|null
 */
function cas_about_photo_split_stand_in( $key ) {
	$sets = cas_about_photo_sets();

	if ( 'live-drawing-lower' !== $key || ! isset( $sets[ $key ] ) || ( cas_about_photo_ready( $key ) && ! cas_about_photo_preparing( $key ) ) ) {
		return null;
	}

	$snapshot = cas_about_photo_lower_snapshot();

	if ( null === $snapshot ) {
		return null;
	}

	$alt   = $sets['live-drawing-lower']['alt'];
	$items = array();

	foreach ( $snapshot as $attachment ) {
		$items[] = array(
			'key'  => 'att-' . $attachment,
			'id'   => $attachment,
			'file' => '',
			'alt'  => $alt,
		);
	}

	return $items;
}

/**
 * The photographs of one set, hers if she has published any and the shipped files if not.
 *
 * Each item is [ key, id, file, alt ]: `key` identifies the photograph to the pairing logic in
 * the script, `id` is an attachment or 0, and `alt` is the title she typed or, for a shipped
 * file, the set's wording plus the number in the FILENAME. Never the loop index.
 *
 * A set that has been saved deliberately does NOT fall back to the shipped files
 * (cas_about_photo_ready()). Emptying a strip therefore empties it.
 */
function cas_about_photo_items( $key ) {
	if ( ! in_array( $key, cas_about_managed_strips(), true ) ) {
		return cas_about_photo_read_items( $key );
	}
	$before = cas_about_photo_save_state( $key );
	if ( isset( $before['plan'] ) ) {
		return $before['deck'];
	}
	$items = cas_about_photo_read_items( $key );
	$after = cas_about_photo_save_state( $key );
	// The previous deck remains available if a full save passed between the two reads.
	return isset( $after['deck'] ) && ( $before['id'] ?? '' ) !== $after['id'] ? $after['deck'] : $items;
}

function cas_about_photo_read_items( $key ) {
	$sets = cas_about_photo_sets();

	if ( ! isset( $sets[ $key ] ) ) {
		return [];
	}

	/*
	 * PER-STRIP READINESS GATE (review #3, B1). While this strip's Prepare has not committed,
	 * its rows are a work in progress: some may already be published. Rendering them would put a
	 * truncated deck on the live page. So the strip renders the complete deck that was there
	 * before instead, and keeps doing so until the prepare either finishes or is abandoned.
	 *
	 * This is checked BEFORE the records are read, so a half-published state can never win.
	 */
	if ( cas_about_photo_preparing( $key ) ) {
		$frozen = cas_about_photo_pre_edit_deck( $key );

		if ( null !== $frozen ) {
			return $frozen;
		}

		// Nothing to fall back to: the strip has never had a deck of its own. Render nothing
		// rather than a group of partial rows.
		return [];
	}

	$items = [];

	$posts = get_posts(
		[
			'post_type'   => CAS_ABOUT_PHOTO_POST_TYPE,
			'post_status' => 'publish',
			'numberposts' => -1,
			'cache_results' => ! in_array( $key, cas_about_managed_strips(), true ),
			'orderby'     => [
				'menu_order' => 'ASC',
				'date'       => 'DESC',
			],
			'meta_key'    => CAS_ABOUT_PHOTO_META_SET, // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'  => $key,                     // phpcs:ignore WordPress.DB.SlowDBQuery
		]
	);

	foreach ( $posts as $post ) {
		$attachment = (int) get_post_thumbnail_id( $post );

		if ( ! $attachment ) {
			continue;
		}

		$items[] = [
			'key'  => 'att-' . $attachment,
			'id'   => $attachment,
			'file' => '',
			'alt'  => get_the_title( $post ),
		];
		if ( in_array( $key, cas_about_managed_strips(), true ) ) {
			$frame = cas_about_photo_frame( (int) $post->ID, $key, $attachment );
			if ( $frame ) {
				$items[ count( $items ) - 1 ]['frame'] = $frame;
			}
		}
	}

	if ( $items || cas_about_photo_ready( $key ) ) {
		return $items;
	}

	$split = cas_about_photo_split_stand_in( $key );

	if ( null !== $split ) {
		return $split;
	}

	/*
	 * The initializer has not completed ('absent'): a write has not succeeded yet, or a fresh
	 * site has not seen a request since deploy. Show the deck the strip showed BEFORE this
	 * change rather than dropping to the shipped files, which would be a visible change on a
	 * live page (review #2, N1). cas_about_photos_strips_frozen() locks both lists while this
	 * path is live, so the read cannot drift under a visitor.
	 */
	if ( 'live-drawing-lower' === $key && 'absent' === cas_about_photo_lower_snapshot_state() ) {
		$prior = cas_about_photo_prior_deck( $key );

		if ( $prior ) {
			return $prior;
		}
	}

	foreach ( $sets[ $key ]['files'] as $file ) {
		preg_match( '/-(\d+)\.[a-z0-9]+$/i', $file, $m );

		$items[] = [
			'key'  => $file,
			'id'   => 0,
			'file' => 'about/' . $file,
			'alt'  => trim( $sets[ $key ]['alt'] . ' ' . ( $m ? $m[1] : '' ) ),
		];
	}

	return $items;
}

/**
 * The two stacked live-drawing strips, each from its OWN set.
 *
 * THE ORDER IS HERS NOW. These used to be one set rendered twice: a single deck shuffled per
 * render, with the second strip rotated by half. That made the strips impossible to order — the
 * shuffle overwrote any order she set — and it meant a photograph added to one strip appeared
 * in the other. Both are gone. Each strip reads its own set in menu_order.
 *
 * The two decks can still hold the same PHOTOGRAPHS while the lower strip is showing its
 * captured rollout deck; that is why both rails keep their data-pair attribute. Same pictures,
 * independently owned lists.
 */
function cas_about_livedrawing_decks() {
	return [
		cas_about_photo_items( 'live-drawing' ),
		cas_about_photo_items( 'live-drawing-lower' ),
	];
}

function cas_about_photo_pre_edit_option( $key ) {
	return CAS_ABOUT_PRE_EDIT . '_' . str_replace( '-', '_', $key );
}

/**
 * The complete deck a strip was showing when its Prepare began, or null if it had none.
 *
 * WHY THIS EXISTS. Review #3 found that the publish half of Prepare was not atomic: a failure
 * there left some rows published and the rest draft, so the live page showed a truncated deck.
 * The rows cannot be trusted while a prepare is unsettled, so this computes what the strip
 * showed BEFORE the prepare touched it, once, and stores it:
 *
 *   - for `live-drawing-lower`, the captured rollout deck (its stand-in), so the strip keeps
 *     showing exactly what visitors saw before anyone pressed Prepare;
 *   - for `live-drawing`, its published records at the moment Prepare began;
 *   - anything else in a managed set, likewise.
 *
 * "Before" is decided by which rows were already published, and it is captured the FIRST time
 * this is asked — before the prepare's first publish can run, because the marker is written
 * before the first insert. So partial rows created or published by the failing run are, by
 * construction, not part of it.
 *
 * Repeat-safe: the stored value is returned unchanged on every later call, and an empty deck is
 * stored too, so a strip that genuinely had nothing does not re-derive one later.
 *
 * @param string $key The set being prepared.
 *
 * @return array|null Null when nothing was ever captured for it (first-ever prepare of an
 *                    unpopulated strip), in which case the caller renders nothing.
 */
function cas_about_photo_pre_edit_deck( $key ) {
	$sets = cas_about_photo_sets();

	if ( ! isset( $sets[ $key ] ) ) {
		return null;
	}

	$option = cas_about_photo_pre_edit_option( $key );
	$stored = get_option( $option, null );

	if ( is_array( $stored ) ) {
		// Already captured. An empty array is a real answer: the strip had nothing.
		$ids = cas_about_photo_snapshot_ids( $stored );

		return cas_about_photo_deck_items( $key, $ids );
	}

	/*
	 * First ask. The stand-in is what the lower strip was showing, so it wins where it exists —
	 * it is the only source that reproduces the pre-deploy appearance exactly.
	 */
	$split = cas_about_photo_split_stand_in( $key );

	if ( null !== $split ) {
		$ids = array();

		foreach ( $split as $item ) {
			$ids[] = (int) $item['id'];
		}

		update_option( $option, $ids, false );

		return cas_about_photo_deck_items( $key, $ids );
	}

	/*
	 * Otherwise: this set's own records that were already PUBLISHED. Rows a failing prepare
	 * created are drafts, so they cannot be mistaken for the prior deck.
	 */
	$posts = get_posts(
		array(
			'post_type'   => CAS_ABOUT_PHOTO_POST_TYPE,
			'post_status' => 'publish',
			'numberposts' => -1,
			'orderby'     => array( 'menu_order' => 'ASC', 'ID' => 'ASC' ),
			'meta_key'    => CAS_ABOUT_PHOTO_META_SET, // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'  => $key,                     // phpcs:ignore WordPress.DB.SlowDBQuery
		)
	);

	$ids = array();

	foreach ( (array) $posts as $post ) {
		$attachment = (int) get_post_thumbnail_id( $post );

		if ( $attachment && ! in_array( $attachment, $ids, true ) ) {
			$ids[] = $attachment;
		}
	}

	update_option( $option, $ids, false );

	return $ids ? cas_about_photo_deck_items( $key, $ids ) : null;
}

/** Build render items for a list of attachment IDs in a set's shape. */
function cas_about_photo_deck_items( $key, $ids ) {
	$sets = cas_about_photo_sets();

	if ( ! isset( $sets[ $key ] ) || ! is_array( $ids ) ) {
		return array();
	}

	$items = array();

	foreach ( $ids as $id ) {
		$id = (int) $id;

		if ( $id <= 0 ) {
			continue;
		}

		$items[] = array(
			'key'  => 'att-' . $id,
			'id'   => $id,
			'file' => '',
			'alt'  => $sets[ $key ]['alt'],
		);
	}

	return $items;
}

/** Drop the pre-edit deck once a prepare has committed, so the next one captures fresh. */
function cas_about_photo_clear_pre_edit_deck( $key ) {
	if ( ! is_string( $key ) || '' === $key ) {
		return false;
	}

	$option = cas_about_photo_pre_edit_option( $key );

	if ( false === get_option( $option, false ) ) {
		return true;
	}

	return delete_option( $option );
}

/**
 * Should saving one photograph record mark its whole set as deliberately managed?
 *
 * Extracted from the `save_post` closure so this decision is testable without WordPress. It
 * was the source of review finding M1: the first version marked ANY set ready on ANY save,
 * including the drafts the staff guide tells her to create. On a set with no published records
 * that removed its shipped fallback and blanked the strip — and it reached Exhibitions and
 * Artful Living, which this change is supposed to leave exactly as it was.
 *
 * Three conditions, all required:
 *   - the strip is one this module manages (Exhibitions and Artful Living are untouched);
 *   - the record is PUBLISHED (a draft must not count as "the set is now hers");
 *   - the posted set key is a real set.
 *
 * @param string $set        The set key the editor posted, before clamping.
 * @param string $status     The saved record's resulting post status.
 *
 * @return bool
 */
function cas_about_photo_save_marks_ready( $set, $status ) {
	if ( ! is_string( $set ) || '' === $set ) {
		return false;
	}

	$key = cas_about_photo_set_key( $set );

	if ( $key !== $set ) {
		// The posted value was not a real set; the clamp changed it, so do not act on it.
		return false;
	}

	return in_array( $key, cas_about_managed_strips(), true ) && 'publish' === $status;
}

/**
 * A set key, or the first set. There is no "unassigned" state: a photograph filed nowhere
 * would be invisible on the page and look published in the admin.
 */
function cas_about_photo_set_key( $value ) {
	$sets  = cas_about_photo_sets();
	$value = is_string( $value ) ? $value : '';

	return isset( $sets[ $value ] ) ? $value : key( $sets );
}
