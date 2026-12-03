<?php
/** Stream to PHP in the retained, populated item 61 synthetic fixture. */
if ( PHP_SAPI !== 'cli' ) { http_response_code( 404 ); exit; }
function expect_same( $expected, $actual, $label ) {
	if ( $expected !== $actual ) {
		throw new RuntimeException( "$label: expected " . json_encode( $expected ) . ', found ' . json_encode( $actual ) );
	}
}

define( 'WP_ADMIN', true );
$completed = false;
register_shutdown_function( function () use ( &$completed ) {
	if ( ! $completed ) {
		fwrite( STDERR, "Duration integration stopped before both seeded courses passed. Check the PHP error output and fixture setup.\n" );
		exit( 1 );
	}
} );
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = 'localhost:18261';
$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=create-course';
$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'] = '/wp-admin/admin.php';
$_GET = $_REQUEST = array( 'page' => 'create-course' );

// Same pre-bootstrap read-only session as release acceptance. Even a regressed save cannot persist.
$GLOBALS['wp_filter']['enable_loading_advanced_cache_dropin'][PHP_INT_MIN][] = array( 'function' => fn() => false, 'accepted_args' => 0 );
$GLOBALS['wp_filter']['enable_loading_object_cache_dropin'][PHP_INT_MIN][] = array( 'accepted_args' => 1, 'function' => function () {
	global $wpdb;
	$wpdb->suppress_errors( true );
	$wpdb->query( 'SET SESSION TRANSACTION READ ONLY' );
	expect_same( '1', $wpdb->get_var( 'SELECT @@session.tx_read_only' ), 'Read-only DB session' );
	return false;
} );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MIN][] = array( 'function' => fn() => new WP_Error( 'offline' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MIN][] = array( 'function' => fn() => false, 'accepted_args' => 0 );
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
expect_same( 'localhost', wp_parse_url( home_url(), PHP_URL_HOST ), 'Retained localhost duration fixture' );
expect_same( '1', $wpdb->get_var( 'SELECT @@session.tx_read_only' ), 'Read-only after bootstrap' );
$owner = get_user_by( 'login', 'cas_owner' );
$shopper = get_user_by( 'login', 'fixture_shopper' );
expect_same( true, $owner && $shopper, 'Seeded restricted owner and shopper with populated cart' );
wp_set_current_user( $owner->ID );
expect_same( true, cas_content_is_user( $owner->ID ), 'Restricted owner' );

class DurationJsonComplete extends RuntimeException {}
define( 'DOING_AJAX', true );
add_filter( 'wp_die_ajax_handler', fn() => function () { throw new DurationJsonComplete(); } );
function step_two( $id, $subtotals, $grand ) {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST = $_REQUEST = array( 'course_id' => $id, 'nonce' => wp_create_nonce( 'cas_course_video_times_' . $id ) );
	ob_start();
	try { do_action( 'wp_ajax_cas_course_video_times' ); } catch ( DurationJsonComplete $done ) {}
	$response = json_decode( ob_get_clean(), true, 512, JSON_THROW_ON_ERROR );
	expect_same( true, $response['success'], "Step 2 callback for $id" );
	$html = $response['data'];
	preg_match_all( '~class="cas-duration-subtotal"[^>]*>.*?<td>([^<]+)</td>~s', $html, $matches );
	expect_same( $subtotals, $matches[1], 'Step 2 topic subtotals' );
	expect_same( true, str_contains( $html, "Grand total</th><td>$grand</td>" ), "Step 2 grand total $grand" );
	expect_same( false, str_contains( $html, '<input' ), 'Read-only table' );
}

function check_basket( $id, $label ) {
	ob_start();
	require get_stylesheet_directory() . '/tutor/ecommerce/cart.php';
	$dom = new DOMDocument();
	@$dom->loadHTML( ob_get_clean() );
	$xpath = new DOMXPath( $dom );
	$title = get_the_title( $id ); // These two synthetic titles contain no quotes.
	$rows = $xpath->query( '(//div[@class="tutor-cart-course-item"][.//h5/a[normalize-space()="' . $title . '"]])[1]//ul[@class="tutor-cart-course-info"]/li' );
	expect_same( $label ? 2 : 1, $rows->length, "Populated native basket rows for $title" );
	if ( $label ) { expect_same( $label, trim( $rows[0]->textContent ), 'Basket duration' ); }
}

// Observe the native update at the metadata boundary, including the actual stale payload.
$observed = array();
add_filter( 'update_post_metadata', function ( $check, $id, $key, $value ) use ( &$observed ) {
	if ( '_course_duration' === $key ) { $observed[] = array( $id, $value, $check ); }
	return $check;
}, PHP_INT_MAX, 4 );

$cases = array(
	'watercolour-foundations' => array( 1863, '31m', 'short', array( '0:31:03', '0:00:58', '0:00:00' ), '0:32:01' ),
	'untimed-studio-course' => array( 0, '', '', array( '0:00:00', '0:00:00' ), '0:00:00' ),
);
foreach ( $cases as $slug => list( $seconds, $label, $bucket, $subtotals, $grand ) ) {
	$course = get_page_by_path( $slug, OBJECT, 'courses' );
	expect_same( true, (bool) $course, "Seeded course $slug" );
	$id = $course->ID;
	wp_set_current_user( $owner->ID );
	expect_same( true, cas_builder_can_edit_course( $id ), "Restricted ownership of $slug" );
	$_GET['course_id'] = $id;
	do_action( 'tutor_course_builder_footer' );
	expect_same( true, wp_script_is( 'cas-course-duration', 'enqueued' ), 'Step 2 script enqueued' );
	$config = apply_filters( 'tutor_localize_data', ( new TUTOR\Assets( false ) )->get_default_localized_data() );
	foreach ( array( 'admin', 'instructor' ) as $role ) {
		expect_same( 'off', $config['visibility_control']['course_builder'][ "additional_total_course_duration_$role" ], 'Manual input visibility' );
	}
	$stale = array( 'hours' => '888', 'minutes' => '0' );
	$observed = array();
	( new TUTOR\Course( false ) )->prepare_update_post_meta( array(
		'ID' => $id, 'additional_content' => array( 'course_duration' => $stale ),
		'course_level' => get_post_meta( $id, '_tutor_course_level', true ),
		'enable_qna' => get_post_meta( $id, '_tutor_enable_qa', true ),
		'is_public_course' => get_post_meta( $id, '_tutor_is_public_course', true ),
	) );
	expect_same( array( array( $id, $stale, true ) ), $observed, 'Tutor stale submission short-circuited by registered filter' );
	$history = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='_course_duration'", $id ) );
	expect_same( array( serialize( array( 'hours' => '9', 'minutes' => '13', 'seconds' => '19' ) ) ), $history, 'Archived raw row after stale submission' );
	step_two( $id, $subtotals, $grand );

	wp_set_current_user( $shopper->ID );
	$tuple = array( 'hours' => 0, 'minutes' => intdiv( $seconds, 60 ), 'seconds' => $seconds % 60 );
	expect_same( $tuple, get_post_meta( $id, '_course_duration', true ), 'Single keyed read' );
	expect_same( array( $tuple ), get_post_meta( $id, '_course_duration', false ), 'Multiple keyed read' );
	expect_same( array( serialize( $tuple ) ), get_post_meta( $id )['_course_duration'], 'Serialized export rows' );
	expect_same( array( $tuple ), ( new TUTOR\REST_Course() )->course_additional_info( $id )['course_duration'], 'Native REST representation' );
	expect_same( $seconds, Tutor\Models\CourseModel::get_course_duration_in_seconds( $id ), 'Native published seconds' );
	expect_same( $bucket, cas_course_facets( $id )['duration'], 'Published Length facet' );
	expect_same( $label, cas_course_runtime( $id ), 'Published duration label' );
	check_basket( $id, $label );
	echo "PASS $slug: builder=$grand, published=$seconds, basket=" . json_encode( $label ) . ', Length=' . json_encode( $bucket ) . ", REST=" . json_encode( array( $tuple ) ) . ", stale=888h, archived=9:13:19\n";
}
expect_same( '1', $wpdb->get_var( 'SELECT @@session.tx_read_only' ), 'Read-only after checks' );
$completed = true;
