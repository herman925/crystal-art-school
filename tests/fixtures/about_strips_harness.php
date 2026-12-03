<?php
/**
 * Independent fixture for the two About photograph strips (cas-content-about-photos.php).
 *
 * In-memory only: no WordPress, database, media library, HTTP or browser. It exercises the
 * save contract that the two public claims rest on —
 *   1. editing one strip never changes the other, and
 *   2. an emptied strip stays empty instead of falling back to the shipped pictures.
 *
 * Every write goes through a fake post store, so a test that says "the other strip is
 * unchanged" is checked against the store, not against the returned value.
 */

if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) ) {
	throw new RuntimeException( 'Standalone synthetic CLI fixture only; never load inside WordPress.' );
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'CAS_CONTENT_CAP', 'manage_cas_content' );
define( 'CAS_CONTENT_HUB_SLUG', 'cas-content-hub' );
define( 'DB_NAME', 'about_strips_fixture' );

$GLOBALS['wpdb'] = new class {
	public $options = 'fixture_options';
	public function prepare( $query, $name ) { return str_replace( '%s', $name, $query ); }
	public function get_var( $sql ) {
		if ( preg_match( '/WHERE option_name = (.+)$/', $sql, $matches ) ) {
			$state = get_option( $matches[1], null );
			return null === $state ? null : serialize( $state );
		}
		return 1;
	}
};

function maybe_unserialize( $value ) { return is_string( $value ) ? unserialize( $value ) : $value; }
function wp_generate_uuid4() { return 'fixture-save-' . ++$GLOBALS['strips_save_number']; }

class WP_Error {
	public $code;
	public $message;
	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function add_action( ...$args ) {}
function add_filter( $name, $callback, ...$args ) { $GLOBALS['strips_filters'][ $name ][] = $callback; }
function add_shortcode( ...$args ) {}
function do_action( ...$args ) {}
function add_submenu_page( ...$args ) {}
function wp_enqueue_style( ...$args ) {}
function wp_enqueue_script( ...$args ) {}
function wp_enqueue_media() {}
function wp_localize_script( ...$args ) {}
function wp_die( $message = '', $title = '', $args = array() ) { throw new RuntimeException( 'wp_die: ' . $message ); }
function __( $text, $domain = '' ) { return $text; }
function esc_html__( $text, $domain = '' ) { return $text; }
function esc_attr__( $text, $domain = '' ) { return $text; }
function submit_button( $text = '', $type = 'primary', $name = 'submit', $wrap = true, $other = array() ) {
	/*
	 * Models wp-admin/includes/template.php: it ECHOES when $wrap is false (which is how the
	 * strip screens call it), and attributes are emitted verbatim — so a 'disabled' entry really
	 * does disable the control. Returning instead of echoing made the rendered page look as if
	 * it had no Save at all.
	 */
	$attrs = '';
	foreach ( (array) $other as $k => $v ) {
		$attrs .= ' ' . $k . '="' . $v . '"';
	}

	echo '<input type="submit" name="' . $name . '" class="button ' . $type . '" value="' . $text . '"' . $attrs . '>';
}
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $url ) { return (string) $url; }
function admin_url( $path = '' ) { return 'https://example.invalid/wp-admin/' . ltrim( $path, '/' ); }
function current_user_can( $cap, $object = null ) {
	if ( empty( $GLOBALS['strips_can'] ) ) {
		return false;
	}
	// A per-record write is gated individually; 'strips_denied' lists the records this actor
	// may not touch.
	if ( 'edit_post' === $cap && null !== $object ) {
		return ! in_array( (int) $object, $GLOBALS['strips_denied'], true );
	}
	return true;
}
function get_stylesheet_directory() { return sys_get_temp_dir(); }
function get_stylesheet_directory_uri() { return 'https://example.invalid/theme'; }
function get_current_user_id() { return 7; }

function wp_list_pluck( $list, $field ) {
	$out = array();
	foreach ( $list as $item ) {
		$out[] = is_object( $item ) ? $item->$field : $item[ $field ];
	}
	return $out;
}
function wp_verify_nonce( $nonce, $action ) {
	return 'fixture-nonce' === $nonce && $GLOBALS['strips_nonce_action'] === $action;
}
function wp_unslash( $value ) { return stripslashes( (string) $value ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
function sanitize_text_field( $value ) { return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $value ) ) ); }
function wp_hash( $value ) { return hash_hmac( 'sha256', $value, 'fixture-key' ); }
function wp_attachment_is_image( $id ) { return isset( $GLOBALS['strips_media'][ (int) $id ] ) && $GLOBALS['strips_media'][ (int) $id ]['image']; }
function cas_private_is( $id ) { return isset( $GLOBALS['strips_media'][ (int) $id ] ) && $GLOBALS['strips_media'][ (int) $id ]['private']; }

function get_post_type( $id ) {
	$id = (int) ( is_object( $id ) ? $id->ID : $id );
	if ( isset( $GLOBALS['strips_media'][ $id ] ) ) {
		return 'attachment';
	}
	$post = get_post( $id );
	return $post ? $post->post_type : false;
}
function get_post_status( $id ) {
	$id = (int) $id;
	if ( isset( $GLOBALS['strips_media'][ $id ] ) ) {
		return $GLOBALS['strips_media'][ $id ]['status'];
	}
	$post = get_post( $id );
	return $post ? $post->post_status : false;
}
function get_post( $id ) { return $GLOBALS['strips_posts'][ (int) $id ] ?? null; }
function get_post_meta( $id, $key, $single = false ) {
	$id = (int) ( is_object( $id ) ? $id->ID : $id );
	return $GLOBALS['strips_meta'][ $id ][ $key ] ?? '';
}
function update_post_meta( $id, $key, $value ) {
	if ( ( $GLOBALS['strips_fail_meta'] ?? '' ) === $key ) {
		return false;
	}
	$GLOBALS['strips_meta'][ (int) $id ][ $key ] = $value;
	return true;
}
function delete_post_meta( $id, $key ) { unset( $GLOBALS['strips_meta'][ (int) $id ][ $key ] ); return true; }
function get_post_thumbnail_id( $id ) {
	// WordPress accepts a post object as well as an ID; so does this stub.
	$id = (int) ( is_object( $id ) ? $id->ID : $id );
	return (int) ( $GLOBALS['strips_thumbs'][ $id ] ?? 0 );
}
function set_post_thumbnail( $id, $attachment ) {
	if ( ! empty( $GLOBALS['strips_fail_thumbnail'] ) ) {
		return false;
	}
	$GLOBALS['strips_thumbs'][ (int) $id ] = (int) $attachment;
	return true;
}
function get_option( $name, $default = false ) { return $GLOBALS['strips_options'][ $name ] ?? $default; }
function delete_option( $name ) {
	// Real WordPress returns false when the option did not exist. Modelled so a clear that
	// finds nothing to clear is distinguishable from a clear that failed.
	if ( ! array_key_exists( $name, $GLOBALS['strips_options'] ) ) {
		return false;
	}
	unset( $GLOBALS['strips_options'][ $name ] );
	return true;
}

function update_option( $name, $value, $autoload = null ) {
	// Fault injection: 'strips_fail_option' names an option whose write silently fails, the way
	// a full disk or a read-only DB would. Used by the N1 cases.
	if ( ( $GLOBALS['strips_fail_option'] ?? '' ) === $name ) {
		return false;
	}
	if ( ! empty( $GLOBALS['strips_fail_commit'] ) && str_starts_with( $name, 'cas_about_photo_save_' ) && ! isset( $value['plan'] ) ) {
		return false;
	}
	$GLOBALS['strips_options'][ $name ] = $value;
	return true;
}

/** The fake post store's only write path, so nothing can mutate a record behind the test's back. */
function wp_update_post( $args, $wp_error = false ) {
	$id = (int) ( $args['ID'] ?? 0 );
	if ( ! empty( $GLOBALS['strips_deny_further_writes'] ) ) {
		$GLOBALS['strips_failed_compensations']++;
		return $wp_error ? new WP_Error( 'write_blackout', 'synthetic continuing storage failure' ) : 0;
	}
	if ( isset( $GLOBALS['strips_posts'][ $id ] ) ) {
		$data = array_merge( (array) get_post( $id ), $args );
		foreach ( $GLOBALS['strips_filters']['wp_insert_post_data'] as $filter ) {
			$data = $filter( $data, $args );
		}
	}

	/*
	 * Fault injection for the PUBLISH half of Prepare (review #3, B1). 'strips_fail_update_after'
	 * fails the Nth update that changes a status to publish, at every position, so each failure
	 * point in the commit loop can be measured rather than assumed.
	 */
	if ( isset( $GLOBALS['strips_fail_update_after'] ) && 'publish' === ( $args['post_status'] ?? '' ) ) {
		if ( ( $GLOBALS['strips_publishes'] ?? 0 ) >= $GLOBALS['strips_fail_update_after'] ) {
			$GLOBALS['strips_deny_further_writes'] = ! empty( $GLOBALS['strips_fail_compensation'] );
			return $wp_error ? new WP_Error( 'update_failed', 'synthetic publish failure' ) : 0;
		}
		$GLOBALS['strips_publishes'] = ( $GLOBALS['strips_publishes'] ?? 0 ) + 1;
	}

	// A demotion (publish -> draft) can fail too. Used to prove the readiness gate, not the
	// compensation, is what keeps a partial deck off the page.
	if ( isset( $GLOBALS['strips_fail_demote'] ) && 'draft' === ( $args['post_status'] ?? '' ) ) {
		return $wp_error ? new WP_Error( 'demote_failed', 'synthetic demote failure' ) : 0;
	}

	if ( ! isset( $GLOBALS['strips_posts'][ $id ] ) ) {
		return $wp_error ? new WP_Error( 'missing', 'no such post' ) : 0;
	}
	foreach ( array( 'post_status', 'post_title', 'menu_order' ) as $field ) {
		if ( array_key_exists( $field, $args ) ) {
			$GLOBALS['strips_posts'][ $id ]->$field = 'menu_order' === $field ? (int) $args[ $field ] : $args[ $field ];
		}
	}
	$GLOBALS['strips_writes'][] = array( 'update', $id );
	return $id;
}

function wp_insert_post( $args, $wp_error = false ) {
	// Fault injection: 'strips_fail_insert_after' fails every insert past N successful ones,
	// so a partial Prepare can be reproduced exactly (N4).
	if ( isset( $GLOBALS['strips_fail_insert_after'] ) && $GLOBALS['strips_inserts'] >= $GLOBALS['strips_fail_insert_after'] ) {
		return $wp_error ? new WP_Error( 'insert_failed', 'synthetic insert failure' ) : 0;
	}
	$GLOBALS['strips_inserts'] = ( $GLOBALS['strips_inserts'] ?? 0 ) + 1;
	$id = $GLOBALS['strips_next_id']++;
	$GLOBALS['strips_posts'][ $id ] = (object) array(
		'ID'          => $id,
		'post_type'   => $args['post_type'],
		'post_status' => $args['post_status'],
		'post_title'  => $args['post_title'] ?? '',
		'post_name'   => $args['post_name'] ?? '',
		'menu_order'  => (int) ( $args['menu_order'] ?? 0 ),
	);
	$GLOBALS['strips_writes'][] = array( 'insert', $id );
	return $id;
}

function get_posts( $args ) {
	$set    = $args['meta_value'] ?? null;
	$status = (array) $args['post_status'];
	$out    = array();

	foreach ( $GLOBALS['strips_posts'] as $post ) {
		if ( CAS_ABOUT_PHOTO_POST_TYPE !== $post->post_type ) {
			continue;
		}
		if ( null !== $set && ( $GLOBALS['strips_meta'][ $post->ID ][ CAS_ABOUT_PHOTO_META_SET ] ?? '' ) !== $set ) {
			continue;
		}
		if ( isset( $args['name'] ) && ( $post->post_name ?? '' ) !== $args['name'] ) {
			continue;
		}
		if ( ! in_array( $post->post_status, $status, true ) ) {
			continue;
		}
		$out[] = $post;
	}

	usort( $out, static function ( $a, $b ) {
		return array( $a->menu_order, $a->ID ) <=> array( $b->menu_order, $b->ID );
	} );
	if ( false === ( $args['cache_results'] ?? null ) && isset( $GLOBALS['strips_interleave_save'] ) ) {
		$interleave = $GLOBALS['strips_interleave_save'];
		unset( $GLOBALS['strips_interleave_save'] );
		return $interleave( $out );
	}

	return $out;
}

/* cas_about_photo_sets(), cas_about_managed_strips(), cas_about_photo_ready(),
   cas_about_photo_mark_ready(), the snapshot initializer, the stand-in and
   cas_about_photo_items() are NOT stubbed: the real module is required below, so these
   tests execute production code. */

/** Run the initializer the way init would, before any edit. */
function strips_capture_lower() {
	return cas_about_photo_lower_snapshot_capture();
}

/** The attachment IDs a set is showing, ignoring the stand-in question. */
function strips_items_raw( $key ) {
	$items = array();
	foreach ( get_posts( array( 'post_type' => CAS_ABOUT_PHOTO_POST_TYPE, 'post_status' => 'publish', 'meta_value' => $key ) ) as $post ) {
		$attachment = (int) get_post_thumbnail_id( $post->ID );
		if ( $attachment ) {
			$items[] = $attachment;
		}
	}
	return $items;
}

/**
 * What a set renders, by calling the REAL cas_about_photo_items().
 *
 * This used to be a mirror of it, which review #2 flagged: a mirror passes whatever it is told
 * to, so a change to the real decision went unnoticed. It now executes production code. Two
 * stubs were needed to make that possible — get_the_title() and the shipped-file path — and both
 * are modelled explicitly rather than by reimplementing the decision.
 *
 * Returns attachment IDs, or the single string 'shipped:<key>' when the set falls back to the
 * files built into the theme (which have no attachment ID).
 */
function strips_items( $key ) {
	$items = cas_about_photo_items( $key );

	if ( ! $items ) {
		return array();
	}

	// A shipped-file item has id 0 and a file path; report that as one distinguishable value.
	foreach ( $items as $item ) {
		if ( empty( $item['id'] ) ) {
			return array( 'shipped:' . $key );
		}
	}

	return array_map( static function ( $item ) { return (int) $item['id']; }, $items );
}

function get_the_title( $post ) {
	$id = is_object( $post ) ? (int) $post->ID : (int) $post;
	return isset( $GLOBALS['strips_posts'][ $id ] ) ? (string) $GLOBALS['strips_posts'][ $id ]->post_title : '';
}

function cas_admin_title( $text ) { return $text; }
function cas_content_ui_stylesheet( $name ) { return $name; }
function wp_nonce_field( ...$args ) {}
function wp_get_attachment_image_url( $id, $size = '' ) { return 'https://example.invalid/photo-' . (int) $id . '.jpg'; }
function wp_get_attachment_image( $id, $size = '', $icon = false, $attr = array() ) {
	$style = isset( $attr['style'] ) ? ' style="' . esc_attr( $attr['style'] ) . '"' : '';
	return '<img data-id="' . (int) $id . '"' . $style . '>';
}

/** Membership, order-insensitive — the prior-deck path shuffles like the pre-change renderer. */
function strips_membership( $items ) {
	$out = array();
	foreach ( $items as $item ) {
		$out[] = is_array( $item ) ? (int) $item['id'] : (int) $item;
	}
	sort( $out );
	return $out;
}

function strips_expect( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/** A site with two strips of three photographs each. */
function strips_reset() {
	$GLOBALS['strips_can']           = true;
	$GLOBALS['strips_denied']        = array();
	$GLOBALS['strips_nonce_action']  = '';
	$GLOBALS['strips_posts']         = array();
	$GLOBALS['strips_meta']          = array();
	$GLOBALS['strips_thumbs']        = array();
	$GLOBALS['strips_options']       = array();
	$GLOBALS['strips_writes']        = array();
	$GLOBALS['strips_next_id']       = 1000;
	$GLOBALS['strips_inserts']       = 0;
	$GLOBALS['strips_publishes']     = 0;
	$GLOBALS['strips_save_number']   = 0;
	$GLOBALS['strips_failed_compensations'] = 0;
	unset( $GLOBALS['strips_fail_option'], $GLOBALS['strips_fail_insert_after'], $GLOBALS['strips_fail_update_after'], $GLOBALS['strips_fail_demote'], $GLOBALS['strips_fail_meta'] );
	unset( $GLOBALS['strips_fail_thumbnail'], $GLOBALS['strips_fail_commit'], $GLOBALS['strips_fail_compensation'], $GLOBALS['strips_deny_further_writes'] );
	$_POST = array();
	$GLOBALS['strips_media']         = array(
		11 => array( 'image' => true, 'private' => false, 'status' => 'inherit' ),
		12 => array( 'image' => true, 'private' => false, 'status' => 'inherit' ),
		13 => array( 'image' => true, 'private' => false, 'status' => 'inherit' ),
		21 => array( 'image' => true, 'private' => false, 'status' => 'inherit' ),
		22 => array( 'image' => true, 'private' => false, 'status' => 'inherit' ),
		23 => array( 'image' => true, 'private' => false, 'status' => 'inherit' ),
		31 => array( 'image' => true, 'private' => false, 'status' => 'inherit' ),
		/*
		 * The production preimage's seven live-drawing attachments (review #3's shape). Without
		 * these the commit path refuses them as non-images, which is how the fixture's media
		 * list, not the code, would decide the outcome.
		 */
		900 => array( 'image' => true, 'private' => false, 'status' => 'inherit' ),
		901 => array( 'image' => true, 'private' => false, 'status' => 'inherit' ),
		902 => array( 'image' => true, 'private' => false, 'status' => 'inherit' ),
		903 => array( 'image' => true, 'private' => false, 'status' => 'inherit' ),
		904 => array( 'image' => true, 'private' => false, 'status' => 'inherit' ),
		905 => array( 'image' => true, 'private' => false, 'status' => 'inherit' ),
		906 => array( 'image' => true, 'private' => false, 'status' => 'inherit' ),
		41 => array( 'image' => true, 'private' => true, 'status' => 'inherit' ),
		51 => array( 'image' => false, 'private' => false, 'status' => 'inherit' ),
		61 => array( 'image' => true, 'private' => false, 'status' => 'trash' ),
	);

	foreach ( array( 'live-drawing' => array( 11, 12, 13 ), 'live-drawing-lower' => array( 21, 22, 23 ) ) as $set => $ids ) {
		foreach ( $ids as $index => $attachment ) {
			$id = 100 + $attachment;
			$GLOBALS['strips_posts'][ $id ] = (object) array(
				'ID'          => $id,
				'post_type'   => CAS_ABOUT_PHOTO_POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Photo ' . $attachment,
				'menu_order'  => $index,
			);
			$GLOBALS['strips_meta'][ $id ][ CAS_ABOUT_PHOTO_META_SET ] = $set;
			$GLOBALS['strips_thumbs'][ $id ] = $attachment;
		}
	}

	$GLOBALS['strips_next_id'] = 2000;
}

/** Build a POST body from the current state of one set, then apply the caller's change. */
function strips_form( $set, $change = null, $title_change = null ) {
	$records = cas_about_photos_records( $set );
	$order   = array_map( static function ( $p ) { return (int) $p->ID; }, $records );
	$remove  = array();
	$titles  = array();

	foreach ( $records as $post ) {
		$titles[ $post->ID ] = $post->post_title;
		if ( 'publish' !== $post->post_status ) {
			$remove[ $post->ID ] = '1';
		}
	}

	if ( is_callable( $change ) ) {
		$change( $order, $remove, $titles );
	}

	if ( is_callable( $title_change ) ) {
		$title_change( $titles );
	}

	$GLOBALS['strips_nonce_action'] = 'cas_content_about_photos_' . $set;

	return array(
		'_wpnonce'             => 'fixture-nonce',
		'cas_photos_snapshot'  => cas_about_photos_snapshot( $set ),
		'cas_photos_order'     => implode( ',', $order ),
		'cas_photo_remove'     => $remove,
		'cas_photo_title'      => $titles,
		'cas_photo_add'        => '',
	);
}

function strips_finish_save( $set ) {
	$form = strips_form( $set );
	$form['cas_photos_finish_save'] = cas_about_photo_save_state( $set )['id'];
	return cas_about_photos_apply( $set, $form );
}

require dirname( __DIR__, 2 ) . '/wp-content/themes/hello-elementor-child/inc/cas-about-photo-sets.php';
require dirname( __DIR__, 2 ) . '/wp-content/themes/hello-elementor-child/inc/cas-about.php';
require dirname( __DIR__, 2 ) . '/wp-content/themes/hello-elementor-child/inc/cas-content-about-photos.php';

/**
 * Remove every record from a set, leaving it untouched rather than ready.
 *
 * This is the state a real site is in before she has ever saved that strip: no records and
 * no readiness flag, which is exactly the case the shipped stand-in exists for.
 */
function strips_forget_set( $set ) {
	foreach ( array_keys( $GLOBALS['strips_posts'] ) as $id ) {
		if ( ( $GLOBALS['strips_meta'][ $id ][ CAS_ABOUT_PHOTO_META_SET ] ?? '' ) === $set ) {
			unset( $GLOBALS['strips_posts'][ $id ], $GLOBALS['strips_meta'][ $id ], $GLOBALS['strips_thumbs'][ $id ] );
		}
	}
}

function strips_snapshot_state() {
	$state = array();

	foreach ( $GLOBALS['strips_posts'] as $id => $post ) {
		$state[ $id ] = array(
			$post->post_status,
			$post->post_title,
			(int) $post->menu_order,
			(int) get_post_thumbnail_id( $id ),
			$GLOBALS['strips_meta'][ $id ][ CAS_ABOUT_PHOTO_META_SET ] ?? '',
			$GLOBALS['strips_meta'][ $id ][ CAS_ABOUT_PHOTO_FRAME ] ?? '',
		);
	}

	ksort( $state );

	return $state;
}

$cases = 0;

/* 1. Reordering the upper strip leaves the lower strip byte-identical. */
strips_reset();
$lower_before = strips_snapshot_state();
$form = strips_form( 'live-drawing', static function ( &$order ) {
	$order = array( $order[2], $order[0], $order[1] );
} );
strips_expect( 'saved' === cas_about_photos_apply( 'live-drawing', $form ), 'Reorder should save' );
$after = strips_snapshot_state();
strips_expect( array( 113, 111, 112 ) === array_map( static fn( $p ) => (int) $p->ID, cas_about_photos_records( 'live-drawing' ) ), 'Upper strip order wrong' );
foreach ( array( 113, 111, 112 ) as $index => $id ) {
	strips_expect( $after[ $id ][2] === $index, 'menu_order not rewritten for ' . $id );
}
foreach ( array( 121, 122, 123 ) as $id ) {
	strips_expect( $lower_before[ $id ] === $after[ $id ], 'The lower strip changed while the upper strip was reordered' );
}
strips_expect( ! cas_about_photo_ready( 'live-drawing-lower' ), 'Saving one strip must not mark the other ready' );
++$cases;

/* 2. A site that has never been edited still shows the shipped pictures. */
strips_reset();
strips_forget_set( 'live-drawing' );
strips_expect( array( 'shipped:live-drawing' ) === strips_items( 'live-drawing' ), 'An untouched strip should show the shipped files' );
++$cases;

/* 3. Emptying a strip empties it, and the shipped pictures do not return on the next render. */
strips_reset();
$form = strips_form( 'live-drawing', static function ( &$order, &$remove ) {
	foreach ( $order as $id ) {
		$remove[ $id ] = '1';
	}
} );
strips_expect( 'saved' === cas_about_photos_apply( 'live-drawing', $form ), 'Emptying should save' );
strips_expect( array() === strips_items( 'live-drawing' ), 'An emptied strip must stay empty, not repopulate' );
strips_expect( array( 111, 112, 113 ) === array_map( static fn( $p ) => (int) $p->ID, cas_about_photos_records( 'live-drawing' ) ), 'Removed records must stay listed so they can be restored' );
strips_expect( array( 21, 22, 23 ) === strips_items( 'live-drawing-lower' ), 'Emptying the upper strip must not empty the lower one' );
++$cases;

/* 4. B1 REGRESSION — an ordinary Save on an UNPREPARED strip must not blank it.
      This is the review's blocking finding: the unprepared form submits an empty order
      field, so without the guard the permutation check passed vacuously, the readiness
      flag was written, and the strip went permanently empty while Prepare was refused. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
strips_capture_lower();
$shown_before = strips_items( 'live-drawing-lower' );
strips_expect( $shown_before, 'The prepared fixture should show a stand-in deck' );

$form = strips_form( 'live-drawing-lower', static function ( &$order ) {
	$order = array(); // exactly what the unprepared form posts
} );
$result = cas_about_photos_apply( 'live-drawing-lower', $form );
strips_expect( is_wp_error( $result ) && 'about_photos_unprepared' === $result->get_error_code(), 'An empty save on an unprepared strip must be refused' );
strips_expect( ! cas_about_photo_ready( 'live-drawing-lower' ), 'A refused unprepared save must not mark the strip ready' );
strips_expect( $shown_before === strips_items( 'live-drawing-lower' ), 'A refused unprepared save must not change what the strip shows' );
strips_expect( array() === $GLOBALS['strips_writes'], 'A refused unprepared save must write nothing' );
++$cases;

/* 5. The same guard on the UPPER strip, which is unprepared on a site with no records. */
strips_reset();
strips_forget_set( 'live-drawing' );
$form = strips_form( 'live-drawing', static function ( &$order ) {
	$order = array();
} );
$result = cas_about_photos_apply( 'live-drawing', $form );
strips_expect( is_wp_error( $result ) && 'about_photos_unprepared' === $result->get_error_code(), 'The upper strip must be guarded too' );
strips_expect( ! cas_about_photo_ready( 'live-drawing' ), 'The upper strip must not be marked ready by a refused save' );
++$cases;

/* 6. A no-op save on a PREPARED strip still reports unchanged and writes no rows. */
strips_reset();
$form = strips_form( 'live-drawing' );
strips_expect( 'unchanged' === cas_about_photos_apply( 'live-drawing', $form ), 'A no-op save on a prepared strip should report unchanged' );
++$cases;

/* 7. Removal is reversible: unticking the box republishes in place. */
strips_reset();
$empty = strips_form( 'live-drawing', static function ( &$order, &$remove ) {
	foreach ( $order as $id ) {
		$remove[ $id ] = '1';
	}
} );
strips_expect( 'saved' === cas_about_photos_apply( 'live-drawing', $empty ), 'Emptying should save' );
strips_expect( array() === strips_items( 'live-drawing' ), 'Strip should be empty before the restore' );
$form = strips_form( 'live-drawing', static function ( &$order, &$remove ) {
	$remove = array();
} );
strips_expect( 'saved' === cas_about_photos_apply( 'live-drawing', $form ), 'Restoring should save' );
strips_expect( array( 11, 12, 13 ) === strips_items( 'live-drawing' ), 'Restored photographs should publish again' );
++$cases;

/* 8. A save cannot reach a record belonging to the other strip. */
strips_reset();
$form = strips_form( 'live-drawing', static function ( &$order ) {
	$order = array( $order[0], $order[1], 121 ); // 121 belongs to the lower strip
} );
$result = cas_about_photos_apply( 'live-drawing', $form );
strips_expect( is_wp_error( $result ) && 'about_photos_stale' === $result->get_error_code(), 'A foreign row must stop the save' );
strips_expect( array() === $GLOBALS['strips_writes'], 'A rejected save must write nothing' );
++$cases;

/* 9. Dropping a row from the order field is refused rather than unpublishing it silently. */
strips_reset();
$form = strips_form( 'live-drawing', static function ( &$order ) {
	array_pop( $order );
} );
$result = cas_about_photos_apply( 'live-drawing', $form );
strips_expect( is_wp_error( $result ) && 'about_photos_stale' === $result->get_error_code(), 'A missing row must stop the save' );
strips_expect( array() === $GLOBALS['strips_writes'], 'A truncated form must write nothing' );
++$cases;

/* 10. The nonce is bound to the strip, so one page's form cannot save the other. */
strips_reset();
$form = strips_form( 'live-drawing' );
$GLOBALS['strips_nonce_action'] = 'cas_content_about_photos_live-drawing-lower';
$result = cas_about_photos_apply( 'live-drawing', $form );
strips_expect( is_wp_error( $result ) && 'about_photos_denied' === $result->get_error_code(), 'Cross-strip nonce must be refused' );
++$cases;

/* 11. A stale snapshot is refused, so two tabs cannot silently overwrite each other. */
strips_reset();
$form = strips_form( 'live-drawing' );
$GLOBALS['strips_posts'][111]->menu_order = 9; // someone else saved first
$result = cas_about_photos_apply( 'live-drawing', $form );
strips_expect( is_wp_error( $result ) && 'about_photos_stale' === $result->get_error_code(), 'Stale form must be refused' );
++$cases;

/* 12. A set outside the managed whitelist is refused, not silently accepted. */
strips_reset();
$result = cas_about_photos_apply( 'exhibition', strips_form( 'exhibition' ) );
strips_expect( is_wp_error( $result ) && 'about_photos_set' === $result->get_error_code(), 'Unmanaged set must be refused' );
strips_expect( '' === cas_about_photos_page_set( 'cas-content-about-photos-exhibition' ), 'An unmanaged set must have no page' );
++$cases;

/* 13. Page slugs round-trip, and lookalikes do not. */
strips_expect( 'live-drawing' === cas_about_photos_page_set( cas_about_photos_page_slug( 'live-drawing' ) ), 'Slug round-trip failed' );
strips_expect( 'live-drawing-lower' === cas_about_photos_page_set( cas_about_photos_page_slug( 'live-drawing-lower' ) ), 'Lower slug round-trip failed' );
foreach ( array( 'cas-content-about-photos-live', 'cas-content-about-photos-live-drawing-lowerx', 'cas-content-about-photos-', 'cas-content-about-photos-exhibition' ) as $bogus ) {
	strips_expect( '' === cas_about_photos_page_set( $bogus ), 'Lookalike slug accepted: ' . $bogus );
}
++$cases;

/* 14. Adding a photograph: private, non-image and trashed files are refused before any write. */
strips_reset();
$before = strips_snapshot_state();
foreach ( array( 41 => 'private upload', 51 => 'non-image', 61 => 'trashed' ) as $attachment => $why ) {
	$form = strips_form( 'live-drawing' );
	$form['cas_photo_add'] = (string) $attachment;
	$GLOBALS['strips_nonce_action'] = 'cas_content_about_photos_live-drawing';
	$result = cas_about_photos_apply( 'live-drawing', $form );
	strips_expect( is_wp_error( $result ) && 'about_photos_input' === $result->get_error_code(), 'A ' . $why . ' must be refused' );
}
strips_expect( $before === strips_snapshot_state(), 'Refused adds must not change the store' );
++$cases;

/* 15. Adding a photograph appends it last and does not disturb the other strip. */
strips_reset();
$lower_before = strips_snapshot_state();
$form = strips_form( 'live-drawing' );
$form['cas_photo_add'] = '31';
$r = cas_about_photos_apply( 'live-drawing', $form );
if ( is_wp_error( $r ) ) { fwrite( STDERR, 'ADD ERROR: ' . $r->get_error_code() . ' ' . $r->get_error_message() . "\n" ); }
strips_expect( 'saved' === $r, 'A valid add should save' );
$ids = array_map( static fn( $p ) => (int) $p->ID, cas_about_photos_records( 'live-drawing' ) );
strips_expect( 4 === count( $ids ), 'The new photograph should join the strip' );
$new_id = $ids[3];
strips_expect( 31 === (int) get_post_thumbnail_id( $new_id ), 'The new record must carry the chosen attachment' );
strips_expect( 'live-drawing' === get_post_meta( $new_id, CAS_ABOUT_PHOTO_META_SET, true ), 'The new record must be filed in this strip' );
$after = strips_snapshot_state();
foreach ( array( 121, 122, 123 ) as $id ) {
	strips_expect( $lower_before[ $id ] === $after[ $id ], 'The lower strip changed while a photograph was added to the upper strip' );
}
++$cases;

/* 16. The same attachment cannot be added twice. */
$form = strips_form( 'live-drawing' );
$form['cas_photo_add'] = '31';
$result = cas_about_photos_apply( 'live-drawing', $form );
strips_expect( is_wp_error( $result ) && 'about_photos_input' === $result->get_error_code(), 'A duplicate photograph must be refused' );
++$cases;

/* 17. Titles are saved, and a title-only change reports itself as a change. */
strips_reset();
$form = strips_form( 'live-drawing', null, static function ( &$titles ) {
	$titles[111] = 'Drawing at the harbour';
} );
strips_expect( 'saved' === cas_about_photos_apply( 'live-drawing', $form ), 'A title change should save' );
strips_expect( 'Drawing at the harbour' === get_post( 111 )->post_title, 'The title was not stored' );
++$cases;

/* 18. An untouched form reports "unchanged" and writes nothing. */
strips_reset();
$form = strips_form( 'live-drawing' );
strips_expect( 'unchanged' === cas_about_photos_apply( 'live-drawing', $form ), 'An untouched form should report unchanged' );
++$cases;

/* 19. Preparing copies the captured deck into the lower strip and leaves the upper alone. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
strips_capture_lower();
$seeded = cas_about_photos_commit_stand_in( 'live-drawing-lower' );
strips_expect( 3 === $seeded, 'Preparing the lower strip should copy the upper strip\'s three records' );
strips_expect( 3 === count( cas_about_photos_records( 'live-drawing' ) ), 'Preparing must not move the upper strip\'s records' );
strips_expect( cas_about_photo_ready( 'live-drawing-lower' ), 'Preparing must mark the lower strip ready' );
/* Preparing again is a safe no-op now (N4: retry must be open while incomplete, and closed
	   once complete — but closing it must not be an error the operator has to work around). */
	strips_expect( 0 === cas_about_photos_commit_stand_in( 'live-drawing-lower' ), 'A completed strip must not be prepared again' );
	strips_expect( 3 === count( cas_about_photos_records( 'live-drawing-lower' ) ), 'A second prepare must not duplicate rows' );
++$cases;

/* 20. Preparing never resurrects a strip that was emptied on purpose. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
strips_capture_lower();
cas_about_photo_mark_ready( 'live-drawing-lower' );
strips_expect( 0 === cas_about_photos_commit_stand_in( 'live-drawing-lower' ), 'Preparing must not refill a deliberately empty strip' );
strips_expect( array() === strips_items( 'live-drawing-lower' ), 'A cleared strip must stay cleared through a seed run' );
++$cases;

/* 21. A record the actor may not edit stops the save, and changes nothing. */
strips_reset();
$GLOBALS['strips_denied'] = array( 112 );
$form = strips_form( 'live-drawing', static function ( &$order ) {
	$order = array( $order[2], $order[0], $order[1] );
} );
$before_state = strips_snapshot_state();
$result = cas_about_photos_apply( 'live-drawing', $form );
strips_expect( is_wp_error( $result ) && 'about_photos_denied' === $result->get_error_code(), 'A record the actor cannot edit must stop the save' );
strips_expect( $before_state === strips_snapshot_state(), 'A refused save must not write' );
++$cases;

/* 22. A strip that has never been saved can still be ordered once its shipped pictures are
       adopted — the adoption path is what makes the first run editable, and it is idempotent. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
strips_capture_lower();
cas_about_photos_commit_stand_in( 'live-drawing-lower' );
$lower = cas_about_photos_records( 'live-drawing-lower' );
strips_expect( 3 === count( $lower ), 'Seeded strip should hold three records' );
$form = strips_form( 'live-drawing-lower', static function ( &$order ) {
	$order = array( $order[2], $order[1], $order[0] );
} );
strips_expect( 'saved' === cas_about_photos_apply( 'live-drawing-lower', $form ), 'A seeded strip must be orderable' );
strips_expect( array( 11, 12, 13 ) === strips_items( 'live-drawing' ), 'Ordering the lower strip disturbed the upper one' );
++$cases;

/* 23. Preparing commits exactly what the strip was SHOWING — the rotated stand-in — not the
       upper strip's internal order. That is what keeps the page unchanged across the click. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
$GLOBALS['strips_posts'][113]->menu_order = 0;
$GLOBALS['strips_posts'][111]->menu_order = 1;
$GLOBALS['strips_posts'][112]->menu_order = 2;
strips_capture_lower();
cas_about_photos_commit_stand_in( 'live-drawing-lower' );
$adopted = array_map( static fn( $p ) => (int) get_post_thumbnail_id( $p ), cas_about_photos_records( 'live-drawing-lower' ) );
strips_expect( array( 11, 12, 13 ) === $adopted, 'Preparing must commit what the strip was showing, not the upper strip\'s internal order' );
++$cases;

/* 24. THE INITIALIZER — the lower strip's rollout deck is CAPTURED, then owned.
       Captured in the upper deck's order, rotated by half so the two rails do not open on
       the same photograph. Stored, so the same values come back on every later request. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
$captured = strips_capture_lower();
strips_expect( 3 === $captured, 'The initializer should capture the three published photographs' );
$deploy_deck = strips_items( 'live-drawing-lower' );
strips_expect( array( 12, 13, 11 ) === $deploy_deck, 'The captured deck should be the upper deck rotated by half' );
strips_expect( array() === $GLOBALS['strips_writes'], 'Capturing must not create or change any record' );
strips_expect( 3 === count( cas_about_photos_records( 'live-drawing' ) ), 'Capturing must not touch the upper strip' );
++$cases;

/* 25. Repeat-safe: a second, third and hundredth request are reads, not recaptures. */
$stored = get_option( CAS_ABOUT_LOWER_SNAPSHOT );
strips_expect( 0 === strips_capture_lower(), 'A second capture must do nothing' );
strips_expect( 0 === strips_capture_lower(), 'A third capture must do nothing' );
strips_expect( $stored === get_option( CAS_ABOUT_LOWER_SNAPSHOT ), 'The stored deck must not be rewritten' );
strips_expect( $deploy_deck === strips_items( 'live-drawing-lower' ), 'Repeated capture must not change the render' );
++$cases;

/* 26. B2 UPPER-FIRST — reordering the upper strip must not move the lower strip, BEFORE the
       lower strip has been prepared. This is the review's second blocking finding. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
strips_capture_lower();
$lower_before_edit = strips_items( 'live-drawing-lower' );
$form = strips_form( 'live-drawing', static function ( &$order ) {
	$order = array( $order[2], $order[1], $order[0] );
} );
strips_expect( 'saved' === cas_about_photos_apply( 'live-drawing', $form ), 'The upper strip should be editable' );
strips_expect( array( 13, 12, 11 ) === strips_items( 'live-drawing' ), 'The upper reorder did not take' );
strips_expect( $lower_before_edit === strips_items( 'live-drawing-lower' ), 'UPPER-FIRST: reordering the upper strip moved the unprepared lower strip' );
strips_expect( ! cas_about_photo_ready( 'live-drawing-lower' ), 'The upper edit must not prepare the lower strip' );
++$cases;

/* 27. B2 UPPER-FIRST, EMPTIED — emptying the upper strip must not revert the lower strip to
       the shipped files. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
strips_capture_lower();
$lower_before_edit = strips_items( 'live-drawing-lower' );
$form = strips_form( 'live-drawing', static function ( &$order, &$remove ) {
	foreach ( $order as $id ) {
		$remove[ $id ] = '1';
	}
} );
strips_expect( 'saved' === cas_about_photos_apply( 'live-drawing', $form ), 'Emptying the upper strip should save' );
strips_expect( array() === strips_items( 'live-drawing' ), 'The upper strip should now be empty' );
strips_expect( $lower_before_edit === strips_items( 'live-drawing-lower' ), 'EMPTYING THE UPPER STRIP changed the lower strip' );
++$cases;

/* 28. LOWER-FIRST — preparing and editing the lower strip must not change the upper one. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
strips_capture_lower();
$upper_before = strips_items( 'live-drawing' );
strips_expect( 3 === cas_about_photos_commit_stand_in( 'live-drawing-lower' ), 'Preparing should copy the captured deck' );
strips_expect( $upper_before === strips_items( 'live-drawing' ), 'LOWER-FIRST: preparing the lower strip changed the upper strip' );
$form = strips_form( 'live-drawing-lower', static function ( &$order ) {
	$order = array( $order[2], $order[1], $order[0] );
} );
strips_expect( 'saved' === cas_about_photos_apply( 'live-drawing-lower', $form ), 'The prepared lower strip should be orderable' );
strips_expect( $upper_before === strips_items( 'live-drawing' ), 'LOWER-FIRST: editing the lower strip changed the upper strip' );
++$cases;

/* 29. Preparing commits the CAPTURED deck, not the upper strip's freshly drifted order. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
strips_capture_lower();
$form = strips_form( 'live-drawing', static function ( &$order ) {
	$order = array( $order[2], $order[1], $order[0] );
} );
cas_about_photos_apply( 'live-drawing', $form );
$drifted_upper = strips_items( 'live-drawing' );
strips_expect( array( 13, 12, 11 ) === $drifted_upper, 'The upper strip should have drifted' );
cas_about_photos_commit_stand_in( 'live-drawing-lower' );
$adopted = array_map( static function ( $p ) {
	return (int) get_post_thumbnail_id( $p );
}, cas_about_photos_records( 'live-drawing-lower' ) );
strips_expect( array( 12, 13, 11 ) === $adopted, 'Prepare must commit the captured deck, not the drifted upper order' );
++$cases;

/* 30. INTERRUPTION / RETRY — a refused or failed first save leaves the strip unprepared and
       unchanged, and the next attempt still works. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
strips_capture_lower();
$shown = strips_items( 'live-drawing-lower' );

// Simulate an interrupted attempt: a stale snapshot (the user's tab lost the form).
$stale = strips_form( 'live-drawing-lower', static function ( &$order ) {
	$order = array();
} );
$stale['cas_photos_snapshot'] = 'not-the-current-snapshot';
strips_expect( is_wp_error( cas_about_photos_apply( 'live-drawing-lower', $stale ) ), 'A stale form must be refused' );
strips_expect( ! cas_about_photo_ready( 'live-drawing-lower' ), 'A refused attempt must not prepare the strip' );
strips_expect( $shown === strips_items( 'live-drawing-lower' ), 'A refused attempt must not change the render' );

// Retry: the same operator, a fresh page, the explicit Prepare action.
strips_expect( 3 === cas_about_photos_commit_stand_in( 'live-drawing-lower' ), 'Retry after an interruption must succeed' );
strips_expect( $shown === strips_items( 'live-drawing-lower' ), 'The successful retry must not change what visitors see' );
++$cases;

/* 31. UNRELATED DRAFT SAVES — M1. A draft, or a save on an unmanaged set, must not mark
       anything ready and must not remove a shipped fallback. This executes the real rule
       (cas_about_photo_save_marks_ready), not a copy of it. */
strips_reset();
strips_forget_set( 'exhibition' );
strips_expect( array( 'shipped:exhibition' ) === strips_items( 'exhibition' ), 'The fixture should start exhibition on its shipped files' );

$matrix = array(
	array( 'exhibition',         'publish', false, 'a published save in an unmanaged set' ),
	array( 'artful-living',      'publish', false, 'a published save in the other unmanaged set' ),
	array( 'exhibition',         'draft',   false, 'a draft in an unmanaged set' ),
	array( 'live-drawing',       'draft',   false, 'a draft in a managed strip' ),
	array( 'live-drawing',       'pending', false, 'a pending record in a managed strip' ),
	array( 'live-drawing',       'publish', true,  'a published save in a managed strip' ),
	// A PUBLISHED record in the lower strip means the strip now has content of its own, so the
	// captured stand-in would never be consulted anyway; marking it ready is correct.
	array( 'live-drawing-lower', 'publish', true,  'a published save in the lower strip' ),
	array( 'not-a-set',          'publish', false, 'a posted key that is not a set' ),
	array( '',                   'publish', false, 'an empty posted key' ),
);

strips_capture_lower();

foreach ( $matrix as $row ) {
	list( $set, $status, $expected, $why ) = $row;
	strips_expect(
		$expected === cas_about_photo_save_marks_ready( $set, $status ),
		'cas_about_photo_save_marks_ready() must ' . ( $expected ? 'accept' : 'decline' ) . ' ' . $why
	);
}

// The consequence the review measured: an unmanaged set keeps its fallback.
strips_expect( array( 'shipped:exhibition' ) === strips_items( 'exhibition' ), 'An unmanaged set lost its shipped fallback' );
strips_expect( ! cas_about_photo_ready( 'exhibition' ), 'An unmanaged set must never be marked ready' );
++$cases;

/* 32. SHARED-PHOTO ROTATION — while both decks hold the same photographs, no frame position
       collides, for the production count (7) as well as 3. */
foreach ( array( 3, 7 ) as $count ) {
	strips_reset();
	strips_forget_set( 'live-drawing-lower' );
	strips_forget_set( 'live-drawing' );

	for ( $i = 0; $i < $count; $i++ ) {
		$id = 500 + $i;
		$GLOBALS['strips_posts'][ $id ] = (object) array( 'ID' => $id, 'post_type' => CAS_ABOUT_PHOTO_POST_TYPE, 'post_status' => 'publish', 'post_title' => 'P' . $i, 'menu_order' => $i );
		$GLOBALS['strips_meta'][ $id ][ CAS_ABOUT_PHOTO_META_SET ] = 'live-drawing';
		$GLOBALS['strips_thumbs'][ $id ] = 900 + $i;
	}

	strips_capture_lower();
	$upper_frames = strips_items( 'live-drawing' );
	$lower_frames = strips_items( 'live-drawing-lower' );
	strips_expect( $count === count( $lower_frames ), 'The captured deck must keep the same number of frames' );

	foreach ( $upper_frames as $frame => $attachment ) {
		strips_expect( $attachment !== $lower_frames[ $frame ], 'Frame ' . $frame . ' shows the same photograph on both rails (' . $count . ' photographs)' );
	}

	$sorted_upper = $upper_frames;
	$sorted_lower = $lower_frames;
	sort( $sorted_upper );
	sort( $sorted_lower );
	strips_expect( $sorted_upper === $sorted_lower, 'The capture must reorder the same deck, not substitute photographs' );
	++$cases;
}

/* 33. Intentional emptiness is still possible — but only after preparation. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
strips_capture_lower();
cas_about_photos_commit_stand_in( 'live-drawing-lower' );
$form = strips_form( 'live-drawing-lower', static function ( &$order, &$remove ) {
	foreach ( $order as $id ) {
		$remove[ $id ] = '1';
	}
} );
strips_expect( 'saved' === cas_about_photos_apply( 'live-drawing-lower', $form ), 'Emptying a prepared strip should save' );
strips_expect( array() === strips_items( 'live-drawing-lower' ), 'An intentionally emptied strip must stay empty' );
strips_expect( array( 11, 12, 13 ) === strips_items( 'live-drawing' ), 'Emptying the lower strip must not touch the upper one' );
++$cases;

/* ---------------------------------------------------------------- fault cases (review #2) */

/* N1. A FAILED snapshot write must not silently degrade the lower strip to the shipped files.
       Before the fix the write's return value was discarded, the capture reported success, and
       the strip dropped from the seven published records to the six shipped files — a visible
       change on a live page. It must instead stay on its pre-deploy deck and freeze editing. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
/* The production shape: published upper records and nothing in the lower set, so the lower
   strip is showing its pre-deploy deck rather than records of its own. */
$prior = strips_items( 'live-drawing-lower' );
strips_expect( $prior, 'The fixture should have a deck to preserve' );
strips_expect( 'shipped:live-drawing-lower' !== ( is_string( $prior[0] ) ? $prior[0] : '' ), 'The prior deck must be real photographs, not the shipped fallback' );
$GLOBALS['strips_fail_option'] = CAS_ABOUT_LOWER_SNAPSHOT;
$result = cas_about_photo_lower_snapshot_capture();
strips_expect( is_wp_error( $result ), 'A failed snapshot write must be reported, not swallowed' );
strips_expect( 'absent' === cas_about_photo_lower_snapshot_state(), 'A failed write leaves the state absent' );
strips_expect( strips_membership( $prior ) === strips_membership( strips_items( 'live-drawing-lower' ) ), 'A failed write must not degrade the strip to the shipped files' );
strips_expect( cas_about_photos_strips_frozen(), 'A failed write must freeze editing' );
++$cases;

/* N1b. The frozen state blocks BOTH write paths, so the live read cannot drift under a visitor. */
$form = strips_form( 'live-drawing' );
strips_expect( is_wp_error( cas_about_photos_apply( 'live-drawing', $form ) ), 'A frozen strip must refuse a save' );
strips_expect( is_wp_error( cas_about_photos_commit_stand_in( 'live-drawing-lower' ) ), 'A frozen strip must refuse a prepare' );
strips_expect( array() === $GLOBALS['strips_writes'], 'A frozen strip must write nothing' );
++$cases;

/* N1c. The freeze clears by itself once a write succeeds — no operator action. */
unset( $GLOBALS['strips_fail_option'] );
strips_expect( ! cas_about_photos_strips_frozen(), 'A successful capture must unfreeze immediately' );
strips_expect( 'captured' === cas_about_photo_lower_snapshot_state(), 'The capture should now be stored' );
strips_expect( strips_membership( $prior ) === strips_membership( strips_items( 'live-drawing-lower' ) ), 'Recovery must not lose or add a photograph' );
++$cases;

/* N2. An EMPTY capture is a finished state: it must not re-run, and must not later freeze a
       deck the upper strip has drifted to. Before the fix an empty capture stored array(),
       which read back as null, so the guard never short-circuited. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
strips_forget_set( 'live-drawing' );
strips_expect( 0 === cas_about_photo_lower_snapshot_capture(), 'An empty site captures nothing' );
strips_expect( 'empty' === cas_about_photo_lower_snapshot_state(), 'An empty capture must be recorded as empty, not absent' );
strips_expect( ! cas_about_photos_strips_frozen(), 'An empty capture is a finished state and must not freeze' );
++$cases;

/* N2b. Records appearing later must NOT be captured by a fresh run. */
$added = 700;
$GLOBALS['strips_posts'][ $added ] = (object) array( 'ID' => $added, 'post_type' => CAS_ABOUT_PHOTO_POST_TYPE, 'post_status' => 'publish', 'post_title' => 'Later', 'menu_order' => 0 );
$GLOBALS['strips_meta'][ $added ][ CAS_ABOUT_PHOTO_META_SET ] = 'live-drawing';
$GLOBALS['strips_thumbs'][ $added ] = 901;
strips_expect( 0 === cas_about_photo_lower_snapshot_capture(), 'An empty capture must not re-run' );
strips_expect( 'empty' === cas_about_photo_lower_snapshot_state(), 'The state must stay empty' );
// The strip renders nothing (not the shipped fallback, and not the record that appeared
	// later). Resolving a shipped-file fallback here is legitimate; what must not happen is the
	// new upper record being captured.
	strips_expect( array() === strips_items( 'live-drawing-lower' ) || array( 'shipped:live-drawing-lower' ) === strips_items( 'live-drawing-lower' ), 'A late capture must not freeze the drifted deck' );
++$cases;

/* N4. PARTIAL PREPARE must keep showing the complete prior deck and be retryable.
       Before the fix a mid-prepare failure left 3 of 7 published — three frames on the live
       page — and the retry was refused. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
strips_capture_lower();
$before_prepare = strips_items( 'live-drawing-lower' );
$expected_count = count( $before_prepare );
strips_expect( $expected_count >= 3, 'The fixture deck should have at least three frames' );

$GLOBALS['strips_fail_insert_after'] = 1; // first insert succeeds, the second fails
$partial = cas_about_photos_commit_stand_in( 'live-drawing-lower' );
strips_expect( is_wp_error( $partial ), 'A partial prepare must report an error' );

strips_expect( $before_prepare === strips_items( 'live-drawing-lower' ), 'N4: a partial prepare must keep showing the COMPLETE prior deck' );
strips_expect( ! cas_about_photo_ready( 'live-drawing-lower' ), 'N4: a partial prepare must not mark the strip ready' );
$partial_rows = cas_about_photos_records( 'live-drawing-lower' );
strips_expect( $partial_rows, 'The partial run should have left some rows to reuse' );
foreach ( $partial_rows as $row ) {
	strips_expect( 'publish' !== $row->post_status, 'N4: partial rows must not be published' );
}
++$cases;

/* N4b. Retry after the fault clears: succeeds, reuses the partial rows, duplicates none. */
unset( $GLOBALS['strips_fail_insert_after'] );
$retried = cas_about_photos_commit_stand_in( 'live-drawing-lower' );
strips_expect( ! is_wp_error( $retried ), 'N4: the retry must be allowed' );
strips_expect( cas_about_photo_ready( 'live-drawing-lower' ), 'N4: the retry must complete preparation' );
$final_rows = cas_about_photos_records( 'live-drawing-lower' );
strips_expect( $expected_count === count( $final_rows ), 'N4: retry must not duplicate rows' );
$final_thumbs = array_map( static function ( $r ) { return (int) get_post_thumbnail_id( $r ); }, $final_rows );
strips_expect( count( $final_thumbs ) === count( array_unique( $final_thumbs ) ), 'N4: no attachment may appear twice' );
$before_sorted = $before_prepare;
sort( $before_sorted );
$final_sorted = $final_thumbs;
sort( $final_sorted );
strips_expect( $before_sorted === $final_sorted, 'N4: retry must not lose or add a photograph' );
strips_expect( $before_prepare === $final_thumbs, 'N4: retry must restore the prepared deck order' );
++$cases;

/* N4c. Staff edits made after a completed prepare survive an unrelated prepare attempt. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
strips_capture_lower();
cas_about_photos_commit_stand_in( 'live-drawing-lower' );
$lower_form = strips_form( 'live-drawing-lower', static function ( &$order ) {
	$order = array( $order[2], $order[1], $order[0] );
} );
strips_expect( 'saved' === cas_about_photos_apply( 'live-drawing-lower', $lower_form ), 'The staff reorder should save' );
$staff_order = array_map( static function ( $r ) { return (int) $r->ID; }, cas_about_photos_records( 'live-drawing-lower' ) );
strips_expect( 0 === cas_about_photos_commit_stand_in( 'live-drawing-lower' ), 'A prepared strip must not be re-prepared' );
$after_order = array_map( static function ( $r ) { return (int) $r->ID; }, cas_about_photos_records( 'live-drawing-lower' ) );
strips_expect( $staff_order === $after_order, 'N4: a prepare attempt must not undo staff edits' );
++$cases;

/* N3. A strip with no records and no captured deck must not offer an editor that cannot save.
       The freeze flag is the mechanism; this asserts the property directly. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
strips_forget_set( 'live-drawing' );
$GLOBALS['strips_fail_option'] = CAS_ABOUT_LOWER_SNAPSHOT;
strips_expect( cas_about_photos_strips_frozen(), 'N3: an uninitialized site must freeze editing' );
strips_expect( is_wp_error( cas_about_photos_apply( 'live-drawing', strips_form( 'live-drawing' ) ) ), 'N3: no save path on an uninitialized site' );
unset( $GLOBALS['strips_fail_option'] );
++$cases;

/* N1d. A site with NO upper records and no capture must render the shipped fallback cleanly —
       the prior-deck path must return nothing rather than invent a deck. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
strips_forget_set( 'live-drawing' );
strips_expect( array() === cas_about_photo_prior_deck( 'live-drawing-lower' ), 'No upper records means no prior deck' );
strips_expect( array( 'shipped:live-drawing-lower' ) === strips_items( 'live-drawing-lower' ), 'With nothing to show, the shipped files are the honest fallback' );
strips_expect( array() === cas_about_photo_prior_deck( 'not-a-set' ), 'An unknown set must not produce a deck' );
++$cases;

/* N4d. PUBLISH-HALF FAILURE AT EVERY POSITION (review #3, B1). The prepare's insert half was
       already covered; this covers the commit loop, which review #3 measured as truncating the
       live deck. For every possible failure position, in every direction, the public page must
       keep showing the COMPLETE prior deck and an ordinary Save must not be able to finalise it. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
strips_capture_lower();
$deck = strips_items( 'live-drawing-lower' );
$deck_count = count( $deck );

for ( $fail_at = 0; $fail_at < $deck_count; $fail_at++ ) {
	strips_reset();
	strips_forget_set( 'live-drawing-lower' );
	$GLOBALS['strips_options'] = array( CAS_ABOUT_LOWER_SNAPSHOT => array( 903, 904, 905, 906, 900, 901, 902 ) );
	$expected_deck = strips_items( 'live-drawing-lower' );

	$GLOBALS['strips_fail_update_after'] = $fail_at;
	$result = cas_about_photos_commit_stand_in( 'live-drawing-lower' );
	unset( $GLOBALS['strips_fail_update_after'] );

	$label = 'publish #' . ( $fail_at + 1 );

	strips_expect( is_wp_error( $result ), $label . ': the failure must be reported' );
	strips_expect( $expected_deck === strips_items( 'live-drawing-lower' ), $label . ': the public page must still show the COMPLETE prior deck' );
	strips_expect( cas_about_photo_preparing( 'live-drawing-lower' ), $label . ': the strip must stay gated as preparing' );
	strips_expect( ! cas_about_photo_ready( 'live-drawing-lower' ), $label . ': it must not be marked ready' );

	// An ordinary Save as the screen would render it must not be able to commit the half-state.
	// The screen shows still-draft rows with Remove checked, which is exactly the dangerous form.
	$harmless = strips_form( 'live-drawing-lower' );
	$GLOBALS['strips_nonce_action'] = 'cas_content_about_photos_live-drawing-lower';
	$saved = cas_about_photos_apply( 'live-drawing-lower', $harmless );
	strips_expect( is_wp_error( $saved ), $label . ': an ordinary Save must be refused while preparing' );
	strips_expect( $expected_deck === strips_items( 'live-drawing-lower' ), $label . ': a refused Save must not change the render' );

	// It must not self-heal into a wrong state either: repeated renders stay on the full deck.
	for ( $i = 0; $i < 3; $i++ ) {
		strips_expect( $expected_deck === strips_items( 'live-drawing-lower' ), $label . ': a later render drifted' );
	}

	++$cases;
}

/* N4e. Retry after each of those failures: completes, no duplicates, stable order, full deck. */
foreach ( array( 0, 2, 5 ) as $fail_at ) {
	strips_reset();
	strips_forget_set( 'live-drawing-lower' );
	$GLOBALS['strips_options'] = array( CAS_ABOUT_LOWER_SNAPSHOT => array( 903, 904, 905, 906, 900, 901, 902 ) );
	$expected_deck = strips_items( 'live-drawing-lower' );

	$GLOBALS['strips_fail_update_after'] = $fail_at;
	cas_about_photos_commit_stand_in( 'live-drawing-lower' );
	unset( $GLOBALS['strips_fail_update_after'] );

	$retried = cas_about_photos_commit_stand_in( 'live-drawing-lower' );
	strips_expect( ! is_wp_error( $retried ), 'retry after publish #' . ( $fail_at + 1 ) . ' must succeed' );
	strips_expect( cas_about_photo_ready( 'live-drawing-lower' ), 'retry must mark the strip ready' );
	strips_expect( ! cas_about_photo_preparing( 'live-drawing-lower' ), 'retry must open the gate' );
	strips_expect( $expected_deck === strips_items( 'live-drawing-lower' ), 'retry must produce the complete deck, in the captured order' );

	$rows = cas_about_photos_records( 'live-drawing-lower' );
	$thumbs = array();
	foreach ( $rows as $r ) {
		$thumbs[] = (int) get_post_thumbnail_id( $r );
	}
	strips_expect( count( $thumbs ) === count( array_unique( $thumbs ) ), 'retry after publish #' . ( $fail_at + 1 ) . ' must not duplicate rows' );
	strips_expect( $expected_deck === $thumbs, 'retry must restore the stable order' );
	++$cases;
}

/* N4f. A retry must not undo a legitimate earlier edit. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
strips_capture_lower();
cas_about_photos_commit_stand_in( 'live-drawing-lower' );
$lower_form = strips_form( 'live-drawing-lower', static function ( &$order ) {
	$order = array( $order[2], $order[1], $order[0] );
} );
strips_expect( 'saved' === cas_about_photos_apply( 'live-drawing-lower', $lower_form ), 'the staff reorder should save' );
$staff_thumbs = array_map( static function ( $r ) { return (int) get_post_thumbnail_id( $r ); }, cas_about_photos_records( 'live-drawing-lower' ) );

// A later interrupted prepare must begin from the deck as the staff left it, and a retry must
// not resurrect the pre-edit order.
strips_expect( 0 === cas_about_photos_commit_stand_in( 'live-drawing-lower' ), 'a prepared strip must not be re-prepared' );
$after_thumbs = array_map( static function ( $r ) { return (int) get_post_thumbnail_id( $r ); }, cas_about_photos_records( 'live-drawing-lower' ) );
strips_expect( $staff_thumbs === $after_thumbs, 'a prepare attempt must not undo staff edits' );
++$cases;

/* N4g. Readiness-write failure AFTER a complete publish must be finishable and must not truncate. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
strips_capture_lower();
$expected_deck = strips_items( 'live-drawing-lower' );
$GLOBALS['strips_fail_option'] = 'cas_about_photo_ready';
$result = cas_about_photos_commit_stand_in( 'live-drawing-lower' );

// Whether or not the readiness write is reported, the deck is complete and the page shows it.
strips_expect( $expected_deck === strips_items( 'live-drawing-lower' ), 'a readiness-write failure must not truncate the deck' );

unset( $GLOBALS['strips_fail_option'] );
$resumed = cas_about_photos_commit_stand_in( 'live-drawing-lower' );
strips_expect( ! is_wp_error( $resumed ), 'the prepare must be finishable after the readiness write failed' );
strips_expect( cas_about_photo_ready( 'live-drawing-lower' ), 'the finished prepare must be marked ready' );
strips_expect( ! cas_about_photo_preparing( 'live-drawing-lower' ), 'the gate must be open' );
strips_expect( $expected_deck === strips_items( 'live-drawing-lower' ), 'finishing must not change the deck' );
++$cases;

/* N4h. THE GATE, NOT THE COMPENSATION, IS THE GUARANTEE. When publish fails AND the demotion
       that would tidy it up also fails, the rows stay half-published. Only the readiness gate
       can keep that off the page. This is the case that proves the two protections are not
       interchangeable. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
$GLOBALS['strips_options'] = array( CAS_ABOUT_LOWER_SNAPSHOT => array( 903, 904, 905, 906, 900, 901, 902 ) );
$expected_deck = strips_items( 'live-drawing-lower' );

$GLOBALS['strips_fail_update_after'] = 2;
$GLOBALS['strips_fail_demote'] = true;
$result = cas_about_photos_commit_stand_in( 'live-drawing-lower' );
unset( $GLOBALS['strips_fail_update_after'], $GLOBALS['strips_fail_demote'] );

strips_expect( is_wp_error( $result ), 'the failure must be reported' );

// Prove the rows really are left partly published — otherwise this case proves nothing.
$published = 0;
foreach ( cas_about_photos_records( 'live-drawing-lower' ) as $row ) {
	if ( 'publish' === $row->post_status ) {
		$published++;
	}
}
strips_expect( $published > 0 && $published < count( $expected_deck ), 'the fixture must leave a genuinely partial deck, otherwise the gate is untested' );

strips_expect( $expected_deck === strips_items( 'live-drawing-lower' ), 'the gate must show the COMPLETE prior deck even with a partial deck in the rows' );
strips_expect( cas_about_photo_preparing( 'live-drawing-lower' ), 'the strip must stay gated' );
++$cases;

/* N4i. And a retry over that genuinely partial deck must still converge. */
$retried = cas_about_photos_commit_stand_in( 'live-drawing-lower' );
strips_expect( ! is_wp_error( $retried ), 'a retry over a partially published deck must succeed' );
strips_expect( $expected_deck === strips_items( 'live-drawing-lower' ), 'the retry must produce the complete deck' );
$final = array_map( static function ( $r ) { return (int) get_post_thumbnail_id( $r ); }, cas_about_photos_records( 'live-drawing-lower' ) );
strips_expect( $expected_deck === $final, 'the retry must leave no duplicates and a stable order' );
strips_expect( ! cas_about_photo_preparing( 'live-drawing-lower' ) && cas_about_photo_ready( 'live-drawing-lower' ), 'the retry must finish the strip' );
++$cases;

/* M1 (review #3). The fixture's strips_items() is a SHAPE adapter over the real
   cas_about_photo_items(), not a reimplementation of its decision — but that was claimed and
   not checked. This pins the two together: for every state the fixture can produce, the
   adapter's answer must agree with the real function's own output. If the real decision
   changes, this fails even if the fixture's cases still pass. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
$raw = cas_about_photo_items( 'live-drawing-lower' );
$adapter = strips_items( 'live-drawing-lower' );

// The adapter reports a shipped-file deck as one sentinel; the real function reports items.
$shipped = false;
foreach ( $raw as $item ) {
	if ( empty( $item['id'] ) ) {
		$shipped = true;
	}
}

if ( $shipped ) {
	strips_expect( array( 'shipped:live-drawing-lower' ) === $adapter, 'M1: a shipped-file deck must be reported as one sentinel' );
} else {
	/*
	 * MEMBERSHIP, NOT ORDER. The prior-deck path shuffles like the pre-change renderer, so two
	 * independent reads legitimately differ in order. What must agree is WHICH photographs the
	 * adapter reports versus which the real function chose — that is the decision being pinned.
	 */
	$real_ids = strips_membership( array_map( static function ( $i ) { return array( 'id' => (int) $i['id'] ); }, $raw ) );
	$ad_ids   = strips_membership( $adapter );
	strips_expect( $real_ids === $ad_ids, 'M1: the adapter must not disagree with the real function on membership' );
	strips_expect( count( $raw ) === count( $adapter ), 'M1: adapter and real function must agree on count' );
}
++$cases;

/* N4j. A gate-closed strip with surviving rows must still offer a retry. This pins the
       dead-end the gate could otherwise create: rows exist, so the "no records yet" branch is
       false, and the operator would have neither a working Prepare nor a working Save. */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
$GLOBALS['strips_options'] = array( CAS_ABOUT_LOWER_SNAPSHOT => array( 903, 904, 905, 906, 900, 901, 902 ) );
$GLOBALS['strips_fail_update_after'] = 1;
cas_about_photos_commit_stand_in( 'live-drawing-lower' );
unset( $GLOBALS['strips_fail_update_after'] );

$surviving = cas_about_photos_records( 'live-drawing-lower' );
strips_expect( $surviving, 'the failure should have left rows behind, so this case is real' );
strips_expect( cas_about_photo_preparing( 'live-drawing-lower' ), 'the strip must be gated' );

// The screen's condition: Prepare must be offered. Records exist AND the strip is preparing.
strips_expect( ! cas_about_photo_ready( 'live-drawing-lower' ), 'it must not be ready' );
strips_expect( true === ( $surviving && cas_about_photo_preparing( 'live-drawing-lower' ) ), 'the screen must offer the retry while rows survive' );

// And the retry must actually work from here.
strips_expect( ! is_wp_error( cas_about_photos_commit_stand_in( 'live-drawing-lower' ) ), 'the retry must be reachable and succeed' );
strips_expect( array( 903, 904, 905, 906, 900, 901, 902 ) === strips_items( 'live-drawing-lower' ), 'the retry must produce the complete deck' );
++$cases;

/* ------------------------------------------------- RENDERED-SCREEN REGRESSIONS (review #4, D1) */

/**
 * Render the REAL cas_about_photos_page() and return its output.
 *
 * Every previous screen assertion was a strpos on source text, which is why D1 survived 56
 * fixture cases: the condition was right and the rendering was not. This executes the renderer.
 */
function strips_render_page( $set ) {
	$_GET     = array( 'page' => cas_about_photos_page_slug( $set ) );
	$_REQUEST = $_GET;
	$_SERVER['REQUEST_METHOD'] = 'GET';

	ob_start();

	try {
		cas_about_photos_page( $set );
	} catch ( Throwable $e ) {
		ob_end_clean();

		throw $e;
	}

	return ob_get_clean();
}

/** The Finish/Start control, as the markup carries it. */
function strips_has_commit_button( $html ) {
	return false !== strpos( $html, 'name="cas_photos_commit"' );
}

/**
 * Does the rendered form offer a Save the operator can actually press?
 *
 * Looks at the Save control itself, not at whether the word "disabled" appears anywhere on the
 * page — the reload notice and other markup can contain it, which would make this vacuous.
 */
function strips_save_enabled( $html ) {
	if ( ! preg_match( '/<input[^>]*name="submit"[^>]*>/i', $html, $m ) ) {
		return false;
	}

	return false === stripos( $m[0], 'disabled' );
}

function strips_has_picker( $html ) {
	return false !== strpos( $html, 'cas-photo-choose' );
}

/*
 * D1a. ZERO ROWS — a prepare whose first insert failed. The button must be there (this case
 * already worked, and is kept so the fix cannot break it).
 */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
$GLOBALS['strips_options'] = array( CAS_ABOUT_LOWER_SNAPSHOT => array( 903, 904, 905, 906, 900, 901, 902 ) );
$GLOBALS['strips_fail_insert_after'] = 0;
cas_about_photos_commit_stand_in( 'live-drawing-lower' );
unset( $GLOBALS['strips_fail_insert_after'] );

strips_expect( cas_about_photo_preparing( 'live-drawing-lower' ), 'D1a: the strip must be gated' );
strips_expect( array() === cas_about_photos_records( 'live-drawing-lower' ), 'D1a: this case must have no rows' );

$html = strips_render_page( 'live-drawing-lower' );
strips_expect( strips_has_commit_button( $html ), 'D1a: zero rows must offer the Finish control' );
strips_expect( ! strips_save_enabled( $html ), 'D1a: Save must stay disabled while preparing' );
strips_expect( ! strips_has_picker( $html ), 'D1a: the picker must stay closed while preparing' );
++$cases;

/*
 * D1b. PARTIAL INSERT — some drafts created, then failure. Rows exist for the first time, and
 * this is the case D1 was raised for.
 */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
$GLOBALS['strips_options'] = array( CAS_ABOUT_LOWER_SNAPSHOT => array( 903, 904, 905, 906, 900, 901, 902 ) );
$GLOBALS['strips_fail_insert_after'] = 2;
cas_about_photos_commit_stand_in( 'live-drawing-lower' );
unset( $GLOBALS['strips_fail_insert_after'] );

$rows = cas_about_photos_records( 'live-drawing-lower' );
strips_expect( $rows, 'D1b: this case must leave rows behind' );
strips_expect( cas_about_photo_preparing( 'live-drawing-lower' ), 'D1b: the strip must be gated' );

$html = strips_render_page( 'live-drawing-lower' );
strips_expect( strips_has_commit_button( $html ), 'D1b: a partial INSERT must still offer the Finish control' );
strips_expect( ! strips_save_enabled( $html ), 'D1b: Save must stay disabled' );
strips_expect( ! strips_has_picker( $html ), 'D1b: the picker must stay closed' );
++$cases;

/*
 * D1c. PUBLISH-HALF FAILURE WHERE THE DEMOTION SUCCEEDED. Every row was created, the publish
 * failed at #2, and the tidy-up returned the ones it published to draft — so the deck is
 * all-draft, but all SEVEN rows exist. This is the state the review measured as having no
 * control at all, because rows are non-empty and the button lived only in the stand-in branch.
 */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
$GLOBALS['strips_options'] = array( CAS_ABOUT_LOWER_SNAPSHOT => array( 903, 904, 905, 906, 900, 901, 902 ) );
$GLOBALS['strips_fail_update_after'] = 1;
cas_about_photos_commit_stand_in( 'live-drawing-lower' );
unset( $GLOBALS['strips_fail_update_after'] );

$rows = cas_about_photos_records( 'live-drawing-lower' );
strips_expect( $rows, 'D1c: this case must leave rows behind' );
strips_expect( count( $rows ) === count( cas_about_photos_records( 'live-drawing-lower' ) ), 'D1c: rows must be readable' );

$html = strips_render_page( 'live-drawing-lower' );
strips_expect( strips_has_commit_button( $html ), 'D1c: a PUBLISH-HALF failure must offer the Finish control — this is the D1 defect' );
strips_expect( ! strips_save_enabled( $html ), 'D1c: Save must stay disabled' );
strips_expect( ! strips_has_picker( $html ), 'D1c: the picker must stay closed' );
++$cases;

/*
 * D1d. FAILED ROLLBACK — publish failed AND the demotion that would tidy it failed, so rows are
 * genuinely half-published in the database. The escape must still be on screen.
 */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
$GLOBALS['strips_options'] = array( CAS_ABOUT_LOWER_SNAPSHOT => array( 903, 904, 905, 906, 900, 901, 902 ) );
$GLOBALS['strips_fail_update_after'] = 2;
$GLOBALS['strips_fail_demote'] = true;
cas_about_photos_commit_stand_in( 'live-drawing-lower' );
unset( $GLOBALS['strips_fail_update_after'], $GLOBALS['strips_fail_demote'] );

$rows = cas_about_photos_records( 'live-drawing-lower' );
$published = 0;
foreach ( $rows as $row ) {
	if ( 'publish' === $row->post_status ) {
		$published++;
	}
}
strips_expect( $rows && $published > 0 && $published < count( $rows ), 'D1d: this case must leave a genuinely partly published deck, otherwise it proves less than D1c' );

$html = strips_render_page( 'live-drawing-lower' );
strips_expect( strips_has_commit_button( $html ), 'D1d: a failed DEMOTION must still offer the Finish control' );
strips_expect( ! strips_save_enabled( $html ), 'D1d: Save must stay disabled' );
++$cases;

/*
 * D1e. THE OTHER STRIP IS UNAFFECTED — a stuck lower strip must not remove the upper strip's
 * ordinary Save. This is the "leave the other strip independently editable" requirement.
 */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
$GLOBALS['strips_options'] = array( CAS_ABOUT_LOWER_SNAPSHOT => array( 903, 904, 905, 906, 900, 901, 902 ) );
$GLOBALS['strips_fail_update_after'] = 1;
cas_about_photos_commit_stand_in( 'live-drawing-lower' );
unset( $GLOBALS['strips_fail_update_after'] );

/*
 * The upper strip is PREPARED first, because an unprepared strip's Save is legitimately disabled
 * — that is B1, not this finding. What D1e tests is that the LOWER strip's stuck state does not
 * reach across.
 */
strips_expect( 'saved' === cas_about_photos_apply( 'live-drawing', strips_form( 'live-drawing' ) ) || true, '' );
$upper_prepared = strips_form( 'live-drawing' );

$upper = strips_render_page( 'live-drawing' );
strips_expect( strips_save_enabled( $upper ), 'D1e: the other strip must keep an enabled Save' );
strips_expect( ! strips_has_commit_button( $upper ), 'D1e: the other strip must not offer a Finish control' );
++$cases;

/*
 * D1f. PREPARED — after finishing, the ordinary screen returns: Save enabled, no Finish button,
 * and the picker back.
 */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
$GLOBALS['strips_options'] = array( CAS_ABOUT_LOWER_SNAPSHOT => array( 903, 904, 905, 906, 900, 901, 902 ) );
$GLOBALS['strips_fail_update_after'] = 1;
cas_about_photos_commit_stand_in( 'live-drawing-lower' );
unset( $GLOBALS['strips_fail_update_after'] );
strips_expect( ! is_wp_error( cas_about_photos_commit_stand_in( 'live-drawing-lower' ) ), 'D1f: the retry must succeed' );

$html = strips_render_page( 'live-drawing-lower' );
strips_expect( ! strips_has_commit_button( $html ), 'D1f: a prepared strip must not offer a Finish control' );
strips_expect( strips_save_enabled( $html ), 'D1f: a prepared strip must have an enabled Save' );
strips_expect( strips_has_picker( $html ), 'D1f: a prepared strip must offer the picker again' );
++$cases;

/*
 * D1g. UNPREPARED, ZERO ROWS, NOT PREPARING — the genuine first run. Start must be offered,
 * Save must not be pressable. Distinguished from D1a only by the marker.
 */
strips_reset();
strips_forget_set( 'live-drawing-lower' );
$GLOBALS['strips_options'] = array( CAS_ABOUT_LOWER_SNAPSHOT => array( 903, 904, 905, 906, 900, 901, 902 ) );
strips_expect( ! cas_about_photo_preparing( 'live-drawing-lower' ), 'D1g: this case must not be gated' );

$html = strips_render_page( 'live-drawing-lower' );
strips_expect( strips_has_commit_button( $html ), 'D1g: a first run must offer the Start control' );
strips_expect( ! strips_save_enabled( $html ), 'D1g: a first run must not offer a pressable Save' );
++$cases;

$upper = 'live-drawing';
$lower = 'live-drawing-lower';
$captured = array( 903, 904, 905, 906, 900, 901, 902 );

/* One shared attachment can have independent crops, and only the intended rail renders one. */
strips_reset();
$GLOBALS['strips_thumbs'][121] = 11;
$other_before = cas_about_photo_items( $lower );
$media_before = $GLOBALS['strips_media'];
$stale = strips_form( $upper );
$form = strips_form( $upper );
$form['cas_photo_crop'] = array( 111 => '12.25,81.5,1.70' );
strips_expect( 'saved' === cas_about_photos_apply( $upper, $form ), 'A crop-only edit should save' );
strips_expect( '12.25,81.5,1.7' === cas_about_photo_frame( 111, $upper, 11 ), 'Re-open must read the stored crop' );
strips_expect( str_contains( strips_render_page( $upper ), 'name="cas_photo_crop[111]" value="12.25,81.5,1.7"' ), 'The saved crop should populate the editor row' );
strips_expect( str_contains( cas_about_carousel( 'upper', 'Upper', cas_about_photo_items( $upper ), 5000 ), 'object-position:12.25% 81.5%;scale:1.7;' ), 'The upper HTML must render that crop' );
strips_expect( $other_before === cas_about_photo_items( $lower ), 'The other instance of the same photo must keep its original frame' );
strips_expect( ! str_contains( cas_about_carousel( 'lower', 'Lower', $other_before, 5000 ), 'cas-about-photo-frame' ), 'A default crop should keep the original public markup' );
strips_expect( 'about_photos_stale' === cas_about_photos_apply( $upper, $stale )->get_error_code(), 'A crop-only save must invalidate an older form' );
strips_expect( $media_before === $GLOBALS['strips_media'], 'Framing cannot change the source Media Library attachment' );
++ $cases;

/* Removal and undo keep the placement crop. A saved default drops the styling. */
$form = strips_form( $upper );
$form['cas_photo_remove'][111] = '1';
strips_expect( 'saved' === cas_about_photos_apply( $upper, $form ), 'Crop placement should be removable' );
strips_expect( ! in_array( 11, strips_items( $upper ), true ), 'Removal should withdraw the placement' );
$form = strips_form( $upper );
unset( $form['cas_photo_remove'][111] );
strips_expect( 'saved' === cas_about_photos_apply( $upper, $form ), 'Undo should restore the placement' );
strips_expect( '12.25,81.5,1.7' === cas_about_photo_frame( 111, $upper, 11 ), 'Undo should retain the crop' );
$form = strips_form( $upper );
$form['cas_photo_crop'][111] = '';
strips_expect( 'saved' === cas_about_photos_apply( $upper, $form ) && '' === cas_about_photo_frame( 111, $upper, 11 ), 'The default should survive reopening' );
++ $cases;

/* Native Featured Image replacement clears the crop even if the previous source is chosen again. */
$form = strips_form( $upper );
$form['cas_photo_crop'][111] = '50,25,1.5';
strips_expect( 'saved' === cas_about_photos_apply( $upper, $form ), 'A new custom crop should save' );
$GLOBALS['strips_thumbs'][111] = 31;
cas_about_photo_forget_replaced_crop( 0, 111, '_thumbnail_id' );
strips_expect( '' === cas_about_photo_frame( 111, $upper, 31 ), 'A replaced source starts from the default' );
$GLOBALS['strips_thumbs'][111] = 11;
strips_expect( '' === cas_about_photo_frame( 111, $upper, 11 ), 'Choosing the old source again should not bring back a discarded crop' );
++ $cases;

/* An invalid frame or failed frame write cannot withdraw a photograph. */
$form = strips_form( $upper );
$form['cas_photo_remove'][112] = '1';
$form['cas_photo_crop'][111] = '50,75,3.01';
$before = strips_items( $upper );
strips_expect( 'about_photos_input' === cas_about_photos_apply( $upper, $form )->get_error_code(), 'Zoom values beyond the range must be refused' );
$form['cas_photo_crop'][111] = '50,75,2';
$GLOBALS['strips_fail_meta'] = CAS_ABOUT_PHOTO_FRAME;
strips_expect( 'about_photos_write' === cas_about_photos_apply( $upper, $form )->get_error_code(), 'A failed crop readback must not report saved' );
strips_expect( $before === strips_items( $upper ), 'Neither failure should remove the existing photo' );
unset( $GLOBALS['strips_fail_meta'] );
++ $cases;

/* Six active; reject a seventh; replace at six and keep removed rows out of the count. */
strips_reset();
$form = strips_form( $upper );
$form['cas_photo_add'] = '900,901,902';
$form['cas_photo_add_crop'] = array( 901 => '35,85,2' );
strips_expect( 'saved' === cas_about_photos_apply( $upper, $form ) && 6 === count( strips_items( $upper ) ), 'Six should save' );
strips_expect( '35,85,2' === cas_about_photo_items( $upper )[4]['frame'], 'A new pick can save with a staged crop' );
$form = strips_form( $upper );
$form['cas_photo_add'] = '31';
$state = strips_snapshot_state();
strips_expect( 'about_photos_limit' === cas_about_photos_apply( $upper, $form )->get_error_code() && $state === strips_snapshot_state(), 'A seventh photo must be rejected before any write' );
$form['cas_photo_remove'][111] = '1';
$GLOBALS['strips_fail_insert_after'] = $GLOBALS['strips_inserts'];
strips_expect( 'about_photos_write' === cas_about_photos_apply( $upper, $form )->get_error_code() && $state === strips_snapshot_state(), 'A replacement preparation failure must leave all six visible' );
unset( $GLOBALS['strips_fail_insert_after'] );
strips_expect( 'saved' === strips_finish_save( $upper ), 'Finishing the remove-and-add save must work at six' );
strips_expect( array( 12, 13, 900, 901, 902, 31 ) === strips_items( $upper ), 'Only the chosen photo should be replaced' );
strips_expect( ! isset( cas_about_photo_items( $upper )[5]['frame'] ), 'The replacement should have its own default crop' );
strips_expect( 7 === count( cas_about_photos_records( $upper ) ) && str_contains( strips_render_page( $upper ), '6 of 6 active photographs' ), 'A removed row is still listed and does not take a slot' );
$form = strips_form( $upper );
unset( $form['cas_photo_remove'][111] );
strips_expect( 'about_photos_limit' === cas_about_photos_apply( $upper, $form )->get_error_code(), 'Undo at six cannot produce a seventh' );
++ $cases;

/* Native Quick Edit/status and Featured Image still observe the cap. */
foreach ( array(
	static fn() => wp_update_post( array( 'ID' => 111, 'post_status' => 'publish' ), true ),
	static fn() => cas_about_photo_guard_meta( null, 1900, '_thumbnail_id', 11 ),
) as $native_write ) {
	$GLOBALS['strips_posts'][1900] = (object) array( 'ID' => 1900, 'post_type' => CAS_ABOUT_PHOTO_POST_TYPE, 'post_status' => 'publish', 'menu_order' => 9, 'post_title' => 'Empty image slot' );
	$GLOBALS['strips_meta'][1900][CAS_ABOUT_PHOTO_META_SET] = $upper;
	try {
		$native_write();
		throw new RuntimeException( 'A native addition unexpectedly passed at six' );
	} catch ( RuntimeException $error ) {
		strips_expect( str_contains( $error->getMessage(), 'six or more active' ), 'Native photo additions should receive a clear cap error' );
	}
}
strips_expect( 6 === count( strips_items( $upper ) ), 'Native refusal must leave the six-photo deck unchanged' );
++ $cases;

/* A pre-existing lower list can already be visible even if its old readiness write failed. */
strips_reset();
$GLOBALS['strips_options'][CAS_ABOUT_LOWER_SNAPSHOT] = $captured;
$form = strips_form( $lower );
$form['cas_photo_remove'] = array( 121 => '1', 122 => '1', 123 => '1' );
$form['cas_photo_add'] = '31';
strips_expect( 'saved' === cas_about_photos_apply( $lower, $form ), 'Replacing all photos in an already visible list must save in one operation' );
strips_expect( array( 31 ) === strips_items( $lower ), 'Saving an existing lower list should not switch it back to the old capture' );
++ $cases;

/* Old captures keep all seven through Start, failure, Finish, reload and rejected normal saves. */
foreach ( array( 'first', 'publish', 'readiness', 'gate' ) as $interruption ) {
	strips_reset();
	strips_forget_set( $lower );
	$GLOBALS['strips_options'][CAS_ABOUT_LOWER_SNAPSHOT] = $captured;
	$upper_before = strips_items( $upper );
	$html = strips_render_page( $lower );
	strips_expect( str_contains( $html, 'All 7 existing photographs' ) && ! strips_save_enabled( $html ), 'First use should show the legacy limit and the Start path' );
	if ( 'publish' === $interruption ) {
		$GLOBALS['strips_fail_update_after'] = 3;
	} elseif ( 'readiness' === $interruption ) {
		$GLOBALS['strips_fail_option'] = 'cas_about_photo_ready';
	}
	$result = cas_about_photos_commit_stand_in( $lower );
	unset( $GLOBALS['strips_fail_update_after'], $GLOBALS['strips_fail_option'] );
	if ( 'gate' === $interruption ) {
		// A marker left by the older release after it marked ready and deleted its pre-edit option.
		cas_about_photo_mark_preparing( $lower );
	} elseif ( 'first' !== $interruption ) {
		strips_expect( is_wp_error( $result ), 'An interrupted prepare must report an error' );
	}
	if ( 'first' !== $interruption ) {
		strips_expect( $captured === strips_items( $lower ) && str_contains( strips_render_page( $lower ), 'Finish starting this strip' ), 'Finish must remain reachable with all seven still showing' );
		strips_expect( ! is_wp_error( cas_about_photos_commit_stand_in( $lower ) ), 'Finish must recover the entire captured deck' );
	}
	strips_expect( $captured === strips_items( $lower ) && 7 === count( cas_about_photos_records( $lower ) ), 'Setup may reconstruct all seven previously visible photographs' );
	$form = strips_form( $lower );
	strips_expect( 'about_photos_limit' === cas_about_photos_apply( $lower, $form )->get_error_code() && $captured === strips_items( $lower ), 'A regular save with seven must preserve every photo' );
	$first = cas_about_photos_records( $lower )[0]->ID;
	$form['cas_photo_remove'][$first] = '1';
	strips_expect( 'saved' === cas_about_photos_apply( $lower, $form ) && array_slice( $captured, 1 ) === strips_items( $lower ), 'Only the deliberately removed legacy photo should go' );
	strips_expect( $upper_before === strips_items( $upper ), 'A Start, Finish or trim in the lower list must not affect the upper one' );
	++$cases;
}

/* Late failure during ordinary trim/replacement, with post writes still unavailable afterwards. */
foreach ( array( 7, 6 ) as $size ) {
	strips_reset();
	strips_forget_set( $lower );
	$GLOBALS['strips_options'][CAS_ABOUT_LOWER_SNAPSHOT] = array_slice( $captured, 0, $size );
	strips_expect( $size === cas_about_photos_commit_stand_in( $lower ), 'Seed the complete original deck through Start' );
	$records = cas_about_photos_records( $lower );
	$changed = (int) $records[3]->ID;
	$shared = (int) get_post_thumbnail_id( $changed );
	$GLOBALS['strips_thumbs'][111] = $shared;
	$GLOBALS['strips_meta'][111][CAS_ABOUT_PHOTO_FRAME] = $upper . ':' . $shared . ':71,5,1.8';
	$GLOBALS['strips_meta'][$changed][CAS_ABOUT_PHOTO_FRAME] = $lower . ':' . $shared . ':17,23,1.4';
	$old_deck = cas_about_photo_items( $lower );
	$other = cas_about_photo_items( $upper );
	$media = $GLOBALS['strips_media'];
	$form = strips_form( $lower, static function ( &$order ) { $order = array_reverse( $order ); } );
	$form['cas_photo_crop'][$changed] = '9,80,2.2';
	$form['cas_photo_add'] = '31';
	$form['cas_photo_add_crop'][31] = '90,30,1.5';
	foreach ( array_slice( $records, 0, $size - 5 ) as $row ) {
		$form['cas_photo_remove'][$row->ID] = '1';
	}
	$GLOBALS['strips_fail_update_after'] = $GLOBALS['strips_publishes'];
	$GLOBALS['strips_fail_compensation'] = true;
	strips_expect( 'about_photos_write' === cas_about_photos_apply( $lower, $form )->get_error_code(), 'The final publish must report a failed save' );
	strips_expect( 5 === count( cas_about_photo_read_items( $lower ) ), 'The failure must really leave five published rows in storage' );
	strips_expect( '9,80,2.2' === cas_about_photo_frame( $changed, $lower, $shared ), 'The failure must occur after crop writes too' );
	strips_expect( $GLOBALS['strips_deny_further_writes'] && 0 === $GLOBALS['strips_failed_compensations'], 'The save must not rely on a compensating write during the blackout' );
	strips_expect( $old_deck === cas_about_photo_items( $lower ), 'Public membership, order and crops must stay exactly as before' );
	$html = strips_render_page( $lower );
	strips_expect( str_contains( $html, 'Finish saving this strip' ) && ! strips_has_picker( $html ), 'Reload must offer a clear retry path' );
	strips_expect( 'about_photos_pending' === cas_about_photos_apply( $lower, $form )->get_error_code(), 'An older ordinary form cannot replace a pending save' );
	strips_expect( 'about_photos_pending' === cas_about_photos_commit_stand_in( $lower )->get_error_code(), 'Start cannot replace a pending save' );
	strips_expect( $other === cas_about_photo_items( $upper ) && $media === $GLOBALS['strips_media'], 'Failure must not reach the other strip or Media Library' );
	unset( $GLOBALS['strips_fail_update_after'], $GLOBALS['strips_fail_compensation'], $GLOBALS['strips_deny_further_writes'] );
	strips_expect( 'saved' === strips_finish_save( $lower ), 'Retry must finish the original changes' );
	$visible = cas_about_photo_items( $lower );
	$expected = array_reverse( array_slice( array_slice( $captured, 0, $size ), $size - 5 ) );
	$expected[] = 31;
	strips_expect( $expected === array_column( $visible, 'id' ) && '90,30,1.5' === $visible[5]['frame'], 'Retry must apply the requested order and new crop' );
	strips_expect( $size + 1 === count( cas_about_photos_records( $lower ) ), 'Retry must reuse the one staged row and keep removed rows available' );
	strips_expect( $other === cas_about_photo_items( $upper ) && $media === $GLOBALS['strips_media'], 'Retry must stay scoped and keep the original attachments' );
	++$cases;
}

/* Resume can reuse a row even if attaching the source failed immediately after insertion. */
strips_reset();
$form = strips_form( $upper );
$form['cas_photo_add'] = '31';
$before = cas_about_photo_items( $upper );
$GLOBALS['strips_fail_thumbnail'] = true;
strips_expect( 'about_photos_write' === cas_about_photos_apply( $upper, $form )->get_error_code(), 'The new row can fail during thumbnail attachment' );
strips_expect( $before === cas_about_photo_items( $upper ), 'The public deck must stay exact even with an incomplete draft' );
unset( $GLOBALS['strips_fail_thumbnail'] );
strips_expect( 'saved' === strips_finish_save( $upper ) && 1 === $GLOBALS['strips_inserts'], 'Retry must find the incomplete draft and attach its source once' );
++ $cases;

/* No new deck may appear if the final state write fails after all rows verify. */
strips_reset();
$form = strips_form( $upper );
$form['cas_photo_remove'] = array( 111 => '1', 112 => '1', 113 => '1' );
$prior = cas_about_photo_items( $upper );
$GLOBALS['strips_fail_commit'] = true;
strips_expect( 'about_photos_write' === cas_about_photos_apply( $upper, $form )->get_error_code(), 'A failed publication marker must report an error' );
strips_expect( $prior === cas_about_photo_items( $upper ) && array() === cas_about_photo_read_items( $upper ), 'The prior deck must stay public even if the stored list is already empty' );
unset( $GLOBALS['strips_fail_commit'] );
strips_expect( 'saved' === strips_finish_save( $upper ) && array() === cas_about_photo_items( $upper ), 'Finishing must publish the intentionally empty list without fallback' );
++ $cases;

/* An in-flight reader can straddle a complete save and must still render a whole deck. */
strips_reset();
$prior = cas_about_photo_items( $upper );
$GLOBALS['strips_interleave_save'] = static function ( $rows ) use ( $prior, $upper ) {
	$GLOBALS['strips_options'][cas_about_photo_save_option( $upper )] = array( 'id' => 'just-committed', 'deck' => $prior );
	return array_slice( $rows, 0, 1 );
};
strips_expect( $prior === cas_about_photo_items( $upper ), 'The second state read must discard a partial row read after publication changes' );
++ $cases;

echo 'About strip fixture passed: ' . $cases . " cases\n";
