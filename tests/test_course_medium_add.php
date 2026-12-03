<?php
function cas_content_is_owner( $id ) { return false; }
/**
 * Item 41 (e1445): project-owned Add Medium action.
 *
 * Standalone synthetic harness. Drives the REAL registered wp_ajax handler with realistic
 * $_POST input and stubs, asserting authorization, course scoping, core duplicate behaviour
 * and audit. No WordPress, no network, no service.
 *
 * Run: php tests/test_course_medium_add.php
 */

define( 'ABSPATH', __DIR__ );

/* ---- WordPress surface --------------------------------------------------------------- */

$GLOBALS['hooks']     = array();
$GLOBALS['response']  = null;
$GLOBALS['exit']      = null;
$GLOBALS['inserted']  = array();
$GLOBALS['terms']     = array();
$GLOBALS['audit']     = array();
$GLOBALS['enqueued']  = array();

function add_action( $name, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['hooks'][ $name ][ $priority ][] = array( 'fn' => $callback, 'args' => $args );
}
function add_filter( $name, $callback, $priority = 10, $args = 1 ) {
	add_action( $name, $callback, $priority, $args );
}
function run_hook( $name, ...$payload ) {
	if ( empty( $GLOBALS['hooks'][ $name ] ) ) {
		return $payload[0] ?? null;
	}
	ksort( $GLOBALS['hooks'][ $name ] );
	foreach ( $GLOBALS['hooks'][ $name ] as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$payload[0] = call_user_func_array( $entry['fn'], array_slice( $payload, 0, $entry['args'] ) );
		}
	}
	return $payload[0];
}
function hook_present( $name ) { return ! empty( $GLOBALS['hooks'][ $name ] ); }

class WP_Error {
	public $code;
	public $data;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; $this->data = $data; }
	public function get_error_message() { return ''; }
	public function get_error_data( $key = '' ) { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }

class WPDie extends Exception {}

function wp_send_json_success( $data = null ) {
	$GLOBALS['response'] = array( 'success' => true, 'data' => $data );
	throw new WPDie();
}
function wp_send_json_error( $data = null, $status = null ) {
	$GLOBALS['response'] = array( 'success' => false, 'data' => $data, 'status' => (int) $status );
	throw new WPDie();
}

/* Identity and permissions. */
$GLOBALS['user_id']    = 5;
$GLOBALS['roles']      = array( 'cas_content' );
$GLOBALS['has_cap']    = true;   // manage_cas_content
$GLOBALS['edit_post']  = array( 34 => true, 50 => true, 99 => false );
$GLOBALS['nonce_ok']   = true;
$GLOBALS['authors']    = array( 34 => 5, 50 => 7, 99 => 5 );
$GLOBALS['statuses']   = array();

function get_current_user_id() { return (int) $GLOBALS['user_id']; }
function get_userdata( $id ) {
	return $id ? (object) array( 'ID' => (int) $id, 'roles' => $GLOBALS['roles'] ) : false;
}
/** Mirrors inc/cas-content-role.php. */
function cas_content_is_user( $id ) {
	return $id && in_array( 'cas_content', (array) $GLOBALS['roles'], true ) && ! in_array( 'administrator', (array) $GLOBALS['roles'], true );
}
function current_user_can( $cap, ...$rest ) {
	if ( 'manage_cas_content' === $cap ) { return (bool) $GLOBALS['has_cap']; }
	if ( 'edit_post' === $cap ) { return ! empty( $GLOBALS['edit_post'][ (int) ( $rest[0] ?? 0 ) ] ); }
	return false; // notably: manage_categories is never true for this role
}
function user_can( $user_id, $cap, $object_id = 0 ) {
	if ( 'edit_post' === $cap ) { return ! empty( $GLOBALS['edit_post'][ (int) $object_id ] ); }
	return false;
}
function wp_verify_nonce( $nonce, $action ) {
	if ( ! is_string( $nonce ) || '' === $nonce ) { return false; }
	return $GLOBALS['nonce_ok'] && 'cas_medium_add' === $action ? 1 : false;
}
function wp_unslash( $value ) { return $value; }
function sanitize_text_field( $value ) { return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $value ) ) ); }
function absint( $value ) { return abs( (int) $value ); }
function get_post( $id ) {
	static $map = array(
		34 => array( 'ID' => 34, 'post_type' => 'courses', 'post_status' => 'draft', 'post_author' => 5 ),
		50 => array( 'ID' => 50, 'post_type' => 'courses', 'post_status' => 'draft', 'post_author' => 7 ),
		60 => array( 'ID' => 60, 'post_type' => 'lesson', 'post_status' => 'publish', 'post_author' => 5 ),
		70 => array( 'ID' => 70, 'post_type' => 'courses', 'post_status' => 'trash', 'post_author' => 5 ),
		99 => array( 'ID' => 99, 'post_type' => 'courses', 'post_status' => 'draft', 'post_author' => 5 ),
	);
	if ( ! isset( $map[ (int) $id ] ) ) { return null; }
	return (object) $map[ (int) $id ];
}
function get_term( $id, $taxonomy ) {
	return $GLOBALS['terms'][ (int) $id ] ?? null;
}
function wp_insert_term( $name, $taxonomy, $args = array() ) {
	$GLOBALS['inserted'][] = array( 'name' => $name, 'taxonomy' => $taxonomy, 'args' => $args );
	foreach ( $GLOBALS['terms'] as $term ) {
		if ( strtolower( $term->name ) === strtolower( $name ) ) {
			return new WP_Error( 'term_exists', 'A term with the name provided already exists.', $term->term_id );
		}
	}
	$id = 100 + count( $GLOBALS['terms'] );
	$GLOBALS['terms'][ $id ] = (object) array( 'term_id' => $id, 'name' => $name, 'slug' => strtolower( str_replace( ' ', '-', $name ) ) );
	return array( 'term_id' => $id, 'term_taxonomy_id' => $id );
}
function cas_audit_log( $event, $detail = '' ) { $GLOBALS['audit'][] = array( $event, $detail ); return true; }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . ltrim( $path, '/' ); }
function esc_url( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_attr( $value ) { return esc_url( $value ); }
function wp_create_nonce( $action ) { return 'nonce-' . $action; }
function wp_enqueue_script( ...$rest ) { $GLOBALS['enqueued'][] = $rest[0]; }
function wp_enqueue_style( ...$rest ) { $GLOBALS['enqueued'][] = $rest[0]; }
function get_stylesheet_directory() { return __DIR__; }
function get_stylesheet_directory_uri() { return ''; }
function get_posts( ...$rest ) { return array(); }
function wp_get_object_terms( ...$rest ) { return array(); }
function get_taxonomy( ...$rest ) { return false; }
function wp_script_is( ...$rest ) { return false; }
function get_post_type( ...$rest ) { return ''; }
function get_post_meta( ...$rest ) { return ''; }
function metadata_exists( ...$rest ) { return false; }
function add_shortcode( ...$rest ) {}
function cas_content_term_config() { return array(); }
function get_option( $key ) { return 'x'; }

require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-course-medium.php';

/* ---- Helpers ------------------------------------------------------------------------ */

function check( $passed, $message ) {
	if ( ! $passed ) {
		throw new RuntimeException( $message );
	}
}
function reset_state() {
	$GLOBALS['user_id']   = 5;
	$GLOBALS['roles']     = array( 'cas_content' );
	$GLOBALS['has_cap']   = true;
	$GLOBALS['nonce_ok']  = true;
	$GLOBALS['response']  = null;
	$GLOBALS['inserted']  = array();
	$GLOBALS['terms']     = array();
	$GLOBALS['audit']     = array();
	$_SERVER['REQUEST_METHOD'] = 'POST';
}
/** Invoke the real ajax handler and return its recorded response. */
function call_handler( array $post ) {
	$_POST = $post;
	$_REQUEST = $post;
	try {
		run_hook( 'wp_ajax_cas_medium_add' );
	} catch ( WPDie $e ) {
		// wp_send_json_* ends the request in WordPress.
	}
	return $GLOBALS['response'];
}
function post_for( $course_id, $name, $nonce = 'ok' ) {
	return array( 'action' => 'cas_medium_add', '_wpnonce' => $nonce, 'course_id' => (string) $course_id, 'name' => $name );
}

/* ---- 1. Authorized add succeeds, through core's own insert ------------------------- */

reset_state();
$r = call_handler( post_for( 34, 'Pencil' ) );
check( true === $r['success'], 'An editable own course must allow adding a Medium.' );
check( 1 === count( $GLOBALS['inserted'] ), 'Exactly one term insert must occur.' );
check( 'Pencil' === $GLOBALS['inserted'][0]['name'], 'The submitted name must reach core.' );
check( 'course-category' === $GLOBALS['inserted'][0]['taxonomy'], 'Only the Medium taxonomy may be used.' );
check( 'Pencil' === $r['data']['name'], 'The response must return the created name for the UI.' );
check( 1 === count( $GLOBALS['audit'] ) && 'medium-created' === $GLOBALS['audit'][0][0], 'Creation must be audited.' );
check( false !== strpos( $GLOBALS['audit'][0][1], 'course=34' ), 'The audit line must record the course.' );

/* ---- 2. Duplicate returns core's term_exists, and changes nothing ------------------ */

reset_state();
$GLOBALS['terms'] = array( 100 => (object) array( 'term_id' => 100, 'name' => 'Watercolour', 'slug' => 'watercolour' ) );
$before = $GLOBALS['terms'];
$r = call_handler( post_for( 34, 'watercolour' ) );
check( false === $r['success'], 'A duplicate must be refused.' );
check( 409 === $r['status'], 'A duplicate must report a conflict.' );
check( false !== stripos( $r['data']['message'], 'already exists' ), 'The duplicate message must be clear.' );
check( 'Watercolour' === $r['data']['existing'], 'The existing Medium must be named for the UI.' );
check( $before === $GLOBALS['terms'], 'A duplicate must not rename, merge or alter the existing term.' );
check( array() === $GLOBALS['audit'], 'A refused duplicate must not be audited as a creation.' );

/* ---- 3. Choosing an existing value and saving the course keeps working ------------- */

// Selection/save is Tutor's own path and is untouched here; this pins that the new action
// creates selectable vocabulary rather than writing course relationships itself.
reset_state();
$r = call_handler( post_for( 34, 'Ink Wash' ) );
check( true === $r['success'], 'A new Medium is created and ready to select.' );
check( 'ink-wash' === $r['data']['slug'], 'The slug comes from core, so the builder can select it.' );
foreach ( $GLOBALS['inserted'] as $insert ) {
	check( 'course-category' === $insert['taxonomy'], 'The action must never touch course relationships directly.' );
}

/* ---- 4. Course boundary: only a course this user may edit ------------------------- */

$denied_courses = array(
	'another author\'s course' => 50,
	'not a course'             => 60,
	'trashed course'           => 70,
	'course without edit cap'  => 99,
	'missing course'           => 12345,
);
foreach ( $denied_courses as $label => $course_id ) {
	reset_state();
	$r = call_handler( post_for( $course_id, 'Pencil' ) );
	check( false === $r['success'], 'Must refuse: ' . $label );
	check( 403 === $r['status'], 'Must report forbidden for: ' . $label );
	check( array() === $GLOBALS['inserted'], 'Must create nothing for: ' . $label );
}

/* ---- 5. An indeterminate course is refused clearly, never guessed ----------------- */

foreach ( array( '', '0', 'abc', '-4', '3.5', null ) as $bad ) {
	reset_state();
	$r = call_handler( array( 'action' => 'cas_medium_add', '_wpnonce' => 'ok', 'course_id' => $bad, 'name' => 'Pencil' ) );
	check( false === $r['success'], 'A missing or malformed course must be refused: ' . var_export( $bad, true ) );
	check( 422 === $r['status'], 'It must be reported as unprocessable, not forbidden: ' . var_export( $bad, true ) );
	check( false !== strpos( $r['data']['message'], 'which course' ), 'The message must say the course could not be determined.' );
	check( array() === $GLOBALS['inserted'], 'Nothing may be created without a known course.' );
}
reset_state();
$r = call_handler( array( 'action' => 'cas_medium_add', '_wpnonce' => 'ok', 'name' => 'Pencil' ) );
check( false === $r['success'] && 422 === $r['status'], 'An absent course_id must be refused, not defaulted.' );
check( array() === $GLOBALS['inserted'], 'Nothing may be created when course_id is absent.' );

/* ---- 6. Authentication and nonce --------------------------------------------------- */

reset_state();
$GLOBALS['nonce_ok'] = false;
$r = call_handler( post_for( 34, 'Pencil' ) );
check( false === $r['success'] && 403 === $r['status'], 'A stale nonce must be refused.' );
check( array() === $GLOBALS['inserted'], 'A stale nonce must create nothing.' );

foreach ( array( 'empty' => '', 'missing' => null ) as $label => $nonce ) {
	reset_state();
	$r = call_handler( array( 'action' => 'cas_medium_add', '_wpnonce' => $nonce, 'course_id' => '34', 'name' => 'Pencil' ) );
	check( false === $r['success'] && 403 === $r['status'], 'Must refuse a ' . $label . ' nonce.' );
}

reset_state();
$GLOBALS['roles'] = array( 'administrator' );
$r = call_handler( post_for( 34, 'Pencil' ) );
check( false === $r['success'] && 403 === $r['status'], 'This action is for the restricted role only.' );

reset_state();
$GLOBALS['user_id'] = 0;
$r = call_handler( post_for( 34, 'Pencil' ) );
check( false === $r['success'] && 403 === $r['status'], 'A logged-out request must be refused.' );

reset_state();
$GLOBALS['has_cap'] = false;
$r = call_handler( post_for( 34, 'Pencil' ) );
check( false === $r['success'] && 403 === $r['status'], 'The role capability is required.' );

reset_state();
$_SERVER['REQUEST_METHOD'] = 'GET';
$r = call_handler( post_for( 34, 'Pencil' ) );
check( false === $r['success'] && 405 === $r['status'], 'A non-POST request must be refused.' );
check( array() === $GLOBALS['inserted'], 'A GET must create nothing.' );

/* ---- 7. Empty or whitespace name --------------------------------------------------- */

foreach ( array( '', '   ', "\t\n" ) as $blank ) {
	reset_state();
	$r = call_handler( post_for( 34, $blank ) );
	check( false === $r['success'] && 422 === $r['status'], 'A blank name must be refused.' );
	check( array() === $GLOBALS['inserted'], 'A blank name must create nothing.' );
}

/* ---- 7b. An over-long name is refused, not silently cut short ---------------------- */

reset_state();
$r = call_handler( post_for( 34, str_repeat( 'a', 201 ) ) );
check( false === $r['success'] && 422 === $r['status'], 'An over-long name must be refused.' );
check( array() === $GLOBALS['inserted'], 'An over-long name must create nothing.' );

/* ---- 8. Name is normalised but not silently rewritten ------------------------------ */

reset_state();
$r = call_handler( post_for( 34, '  Ink   Wash  ' ) );
check( true === $r['success'], 'Surrounding and repeated whitespace must be normalised, not rejected.' );
check( 'Ink Wash' === $GLOBALS['inserted'][0]['name'], 'Whitespace is collapsed before core sees the name.' );
check( 'Pencil' !== $GLOBALS['inserted'][0]['name'], 'The name must not be replaced with a default.' );

/* ---- 9. No general capability, no interception, core route untouched --------------- */

check( ! hook_present( 'user_has_cap' ), 'No user_has_cap filter may be installed by this module.' );
check( ! hook_present( 'rest_request_before_callbacks' ), 'Core REST must not be intercepted.' );
check( ! hook_present( 'map_meta_cap' ), 'No map_meta_cap grant may exist.' );
check( false === current_user_can( 'manage_categories' ), 'The restricted role must still lack manage_categories.' );
check( true === cas_medium_add_can_edit_course( 34, 5 ), 'The own-course check must pass for the owner.' );
check( false === cas_medium_add_can_edit_course( 34, 7 ), 'The own-course check must fail for another user.' );
check( false === cas_medium_add_can_edit_course( 0, 5 ), 'No course means no authority.' );

echo "Course Medium add checks passed.\n";
