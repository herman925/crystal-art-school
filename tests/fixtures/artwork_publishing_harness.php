<?php
/**
 * Standalone synthetic harness for inc/cas-artwork-publishing.php.
 *
 * No WordPress, database, HTTP, browser or persistent state: WordPress functions are
 * replaced below, and the module's registered filters are called directly. The status
 * conversion that core performs before wp_insert_post_data (wp-includes/post.php,
 * "if ( 'publish' === $post_status )" / "elseif ( 'future' === $post_status )") is
 * mirrored here so the module sees the same array core would hand it.
 *
 * Usage: php artwork_publishing_harness.php <module.php>  (JSON on stdin)
 */
if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) ) {
	throw new RuntimeException( 'Standalone synthetic CLI fixture only; never load inside WordPress.' );
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'CAS_ARTWORK_POST_TYPE', 'cas_artwork' );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['hooks']   = array();
$GLOBALS['now']     = '2026-12-02 10:00:00';
$GLOBALS['now_gmt'] = '2026-12-02 10:00:00';

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['hooks'][ $hook ][ $priority ][] = $callback;
}
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	add_action( $hook, $callback, $priority, $accepted_args );
}
function apply_hook( $hook, $args ) {
	if ( empty( $GLOBALS['hooks'][ $hook ] ) ) {
		throw new RuntimeException( "no callback registered for {$hook}" );
	}
	ksort( $GLOBALS['hooks'][ $hook ] );
	$value = $args[0];
	foreach ( $GLOBALS['hooks'][ $hook ] as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			$value = $callback( $value, $args[1] ?? null, $args[2] ?? null, $args[3] ?? null );
		}
	}
	return $value;
}

class WP_Error {
	public function __construct( public $code, public $message, public $data = array() ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }

class WpDie extends RuntimeException {
	public function __construct( public $message, public $response ) {
		parent::__construct( $message );
	}
}
function wp_die( $message = '', $title = '', $args = array() ) {
	throw new WpDie( (string) $message, (int) ( $args['response'] ?? 500 ) );
}

function absint( $value ) { return abs( (int) $value ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function current_time( $type, $gmt = false ) { return $gmt ? $GLOBALS['now_gmt'] : $GLOBALS['now']; }
function get_post_status( $post ) {
	$id = absint( is_object( $post ) ? ( $post->ID ?? 0 ) : $post );
	return $GLOBALS['existing'][ (string) $id ] ?? false;
}

$module = $argv[1] ?? '';
if ( '' === $module || ! is_readable( $module ) ) {
	fwrite( STDERR, "module not readable\n" );
	exit( 2 );
}

$input = json_decode( stream_get_contents( STDIN ), true, 512, JSON_THROW_ON_ERROR );
$GLOBALS['now']     = $input['now'] ?? $GLOBALS['now'];
$GLOBALS['now_gmt'] = $input['now_gmt'] ?? $GLOBALS['now'];
$GLOBALS['existing'] = $input['existing'] ?? array();

require $module;

/** Core's pre-filter status conversion, mirrored from wp-includes/post.php. */
function core_status_conversion( array $data ) {
	if ( 'attachment' === ( $data['post_type'] ?? '' ) ) {
		return $data;
	}
	$now = gmdate( 'Y-m-d H:i:s', strtotime( $GLOBALS['now_gmt'] ) );
	$gmt = (string) ( $data['post_date_gmt'] ?? '' );
	if ( 'publish' === ( $data['post_status'] ?? '' ) ) {
		if ( strtotime( $gmt ) - strtotime( $now ) >= MINUTE_IN_SECONDS ) {
			$data['post_status'] = 'future';
		}
	} elseif ( 'future' === ( $data['post_status'] ?? '' ) ) {
		if ( strtotime( $gmt ) - strtotime( $now ) < MINUTE_IN_SECONDS ) {
			$data['post_status'] = 'publish';
		}
	}
	return $data;
}

$out = array( 'insert' => array(), 'rest' => array(), 'quick_edit' => array() );

/** The inline-save marker core's Quick Edit actually sends, when a case asks for it. */
function harness_set_request( $quick_edit ) {
	$_POST = array();
	if ( $quick_edit ) {
		$_POST['_inline_edit'] = 'harness';
		$_POST['action']       = 'inline-save';
	}
}

foreach ( $input['insert_cases'] ?? array() as $case ) {
	$data = core_status_conversion( $case['data'] );
	harness_set_request( ! empty( $case['quick_edit'] ) );
	$result = array( 'name' => $case['name'], 'before_filter_status' => $data['post_status'] );
	try {
		$result['outcome'] = 'saved';
		$result['data']    = apply_hook( 'wp_insert_post_data', array( $data, $case['postarr'] ?? array() ) );
	} catch ( WpDie $stop ) {
		$result['outcome']  = 'refused';
		$result['message']  = $stop->message;
		$result['response'] = $stop->response;
	}
	$out['insert'][] = $result;
}

foreach ( $input['rest_cases'] ?? array() as $case ) {
	$prepared = (object) ( $case['prepared'] ?? array() );
	$request  = $case['request'] ?? array();
	$value    = apply_hook( 'rest_pre_insert_cas_artwork', array( $prepared, $request ) );
	$out['rest'][] = array(
		'name'    => $case['name'],
		'outcome' => is_wp_error( $value ) ? 'error' : 'prepared',
		'code'    => is_wp_error( $value ) ? $value->get_error_code() : null,
		'message' => is_wp_error( $value ) ? $value->get_error_message() : null,
		'status'  => is_wp_error( $value ) ? ( $value->get_error_data()['status'] ?? null ) : ( $value->post_status ?? null ),
	);
}

foreach ( $input['quick_edit_cases'] ?? array() as $case ) {
	$out['quick_edit'][] = array(
		'name'     => $case['name'],
		'statuses' => apply_hook( 'quick_edit_statuses', array( $case['statuses'], $case['post_type'] ?? 'cas_artwork', false, true ) ),
	);
}

echo json_encode( $out, JSON_UNESCAPED_SLASHES ), "\n";
