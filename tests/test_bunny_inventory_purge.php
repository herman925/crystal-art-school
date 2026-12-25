<?php
/**
 * Offline unit tests for:
 * 1. Server-side enforcement blocking Choose existing (/library & cross-lesson selection='use')
 *    while preserving same-lesson leave-and-return recovery.
 * 2. Shared CAS_Bunny_Inventory classifier & fail-closed 7-day auto-purge (pagination,
 *    all WP reference sources, trash vs active statuses, grace window, dry-run vs live purge,
 *    safety cap, fail-closed on Bunny API & DB errors, UK/HK timezone formatting).
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'OBJECT', 'OBJECT' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'CAS_BUNNY_TOKEN_KEY', 'unit-test-signing-key-never-leak-999' );

// Minimal WordPress test harness.
class WP_Error {
	public $code;
	public $message;
	public $data;
	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
function wp_json_encode( $data ) { return json_encode( $data ); }
function wp_installing() { return false; }
function wp_get_environment_type() { return 'production'; }
function add_action( ...$args ) {}
function add_filter( $hook, $cb, $prio = 10, $args = 1 ) {
	$GLOBALS['test_filters'][ $hook ][] = $cb;
}
function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['test_filters'][ $hook ] ?? array() as $cb ) {
		$value = $cb( $value, ...$args );
	}
	return $value;
}
function add_query_arg( $args, $url ) {
	$sep = str_contains( $url, '?' ) ? '&' : '?';
	return $url . $sep . http_build_query( $args );
}
function remove_query_arg( $keys, $url ) {
	$parts = parse_url( $url );
	parse_str( $parts['query'] ?? '', $q );
	foreach ( (array) $keys as $k ) { unset( $q[ $k ] ); }
	$base = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . ( $parts['path'] ?? '' );
	return $q ? $base . '?' . http_build_query( $q ) : $base;
}
function wp_remote_retrieve_response_code( $res ) { return (int) ( $res['response']['code'] ?? 0 ); }
function wp_remote_retrieve_body( $res ) { return (string) ( $res['body'] ?? '' ); }
function get_option( $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['test_options'] ) ? $GLOBALS['test_options'][ $key ] : $default;
}
function update_option( $key, $val, $autoload = null ) {
	$GLOBALS['test_options'][ $key ] = $val;
	return true;
}
function get_transient( $key ) {
	return $GLOBALS['test_transients'][ $key ] ?? false;
}
function set_transient( $key, $val, $ttl = 0 ) {
	$GLOBALS['test_transients'][ $key ] = $val;
	return true;
}
function delete_transient( $key ) {
	unset( $GLOBALS['test_transients'][ $key ] );
	return true;
}
function wp_next_scheduled( $hook ) {
	return $GLOBALS['test_cron'][ $hook ] ?? false;
}
function wp_schedule_event( $ts, $rec, $hook ) {
	$GLOBALS['test_cron'][ $hook ] = $ts;
	return true;
}
function get_current_user_id() { return $GLOBALS['test_uid']; }
function current_user_can( $cap, ...$args ) {
	if ( 'manage_options' === $cap ) { return (bool) $GLOBALS['test_is_admin']; }
	if ( in_array( $cap, array( 'manage_cas_content', 'upload_files', 'edit_post' ), true ) ) { return true; }
	return false;
}
function get_post( $id ) {
	return $GLOBALS['test_posts'][ (int) $id ] ?? null;
}
function absint( $v ) { return abs( (int) $v ); }
function cas_audit_log( $event, $detail = '' ) {
	$GLOBALS['test_audit'][] = array( 'event' => $event, 'detail' => $detail );
	return true;
}
function cas_video_token_key() { return CAS_BUNNY_TOKEN_KEY; }
function cas_video_sign_url( $url ) {
	$exp = 1800000000;
	return add_query_arg( array( 'token' => hash( 'sha256', CAS_BUNNY_TOKEN_KEY . $url . $exp ), 'expires' => $exp ), $url );
}

// Create a secure temp config file outside ABSPATH (sys_get_temp_dir) with mode 0600.
$cfg_file = tempnam( sys_get_temp_dir(), 'cas_bunny_cfg_' );
chmod( $cfg_file, 0600 );
file_put_contents( $cfg_file, "<?php return array('enabled'=>true,'library_id'=>'734616','library_key'=>'secret-bunny-api-key-do-not-leak');\n" );
register_shutdown_function( static function () use ( $cfg_file ) { @unlink( $cfg_file ); } );
define( 'CAS_BUNNY_UPLOAD_CONFIG', $cfg_file );

class Fake_WPDB {
	public $prefix     = 'cas_';
	public $posts      = 'cas_posts';
	public $postmeta   = 'cas_postmeta';
	public $options    = 'cas_options';
	public $last_error = '';
	public $fail_db    = false;

	public $video_rows     = array();
	public $free_rows      = array();
	public $content_rows   = array();
	public $elementor_rows = array();
	public $option_rows    = array();
	public $job_rows       = array();
	public $ctx_rows       = array();
	public $jobs_by_id     = array();
	public $lesson_courses = array();

	public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) { $args = $args[0]; }
		$i = 0;
		return preg_replace_callback( '/%[sd]/', static function ( $m ) use ( $args, &$i ) {
			$v = $args[ $i++ ] ?? '';
			return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
		}, $query );
	}
	public function get_var( $sql ) {
		if ( $this->fail_db ) { $this->last_error = 'Simulated DB failure'; return null; }
		if ( str_contains( $sql, 'SHOW TABLES LIKE' ) ) { return 'cas_cas_video_jobs'; }
		if ( str_contains( $sql, 'GET_LOCK' ) || str_contains( $sql, 'RELEASE_LOCK' ) ) { return 1; }
		if ( preg_match( '/WHERE l\.ID=(\d+)/', $sql, $m ) ) { return $this->lesson_courses[ (int) $m[1] ] ?? 0; }
		return null;
	}
	public function get_row( $sql, $output = OBJECT ) {
		if ( preg_match( "/WHERE id='([a-f0-9]{32})'/", $sql, $m ) ) {
			return $this->jobs_by_id[ $m[1] ] ?? null;
		}
		return null;
	}
	public function get_results( $sql, $output = OBJECT ) {
		if ( $this->fail_db ) { $this->last_error = 'Simulated DB failure'; return null; }
		if ( str_contains( $sql, "pm.meta_key = '_video'" ) ) { return $this->video_rows; }
		if ( str_contains( $sql, "pm.meta_key = '_cas_free_video_url'" ) ) { return $this->free_rows; }
		if ( str_contains( $sql, 'post_content LIKE' ) ) { return $this->content_rows; }
		if ( str_contains( $sql, "pm.meta_key = '_elementor_data'" ) ) { return $this->elementor_rows; }
		if ( str_contains( $sql, "FROM {$this->options}" ) ) { return $this->option_rows; }
		if ( str_contains( $sql, "WHERE j.kind = 'video'" ) ) { return $this->job_rows; }
		if ( str_contains( $sql, "WHERE ctx.kind = 'context'" ) ) { return $this->ctx_rows; }
		return array();
	}
	public function get_col( $sql ) { return array(); }
	public function update( $table, $data, $where ) {
		if ( isset( $where['id'], $this->jobs_by_id[ $where['id'] ] ) ) {
			$this->jobs_by_id[ $where['id'] ] = array_merge( $this->jobs_by_id[ $where['id'] ], $data );
		}
		return 1;
	}
	public function query( $sql ) { return 1; }
}

$GLOBALS['test_filters']    = array();
$GLOBALS['test_options']    = array();
$GLOBALS['test_transients'] = array();
$GLOBALS['test_cron']       = array();
$GLOBALS['test_audit']      = array();
$GLOBALS['test_uid']        = 10;
$GLOBALS['test_is_admin']   = false;
$GLOBALS['test_posts']      = array(
	34 => (object) array( 'ID' => 34, 'post_type' => 'courses', 'post_status' => 'publish', 'post_author' => 10 ),
);
$wpdb = new Fake_WPDB();
$wpdb->lesson_courses = array( 101 => 34, 102 => 34 );

require __DIR__ . '/../wp-content/plugins/cas-bunny-uploader/includes.php';
require __DIR__ . '/../wp-content/plugins/cas-bunny-uploader/inventory.php';

function assert_true( $cond, $msg ) {
	if ( ! $cond ) {
		throw new RuntimeException( 'FAIL: ' . $msg );
	}
}

// =========================================================================
// PART 1: Server-side denial of Choose existing (/library & cross-lesson selection='use')
// =========================================================================

// 1a. GET /library must fail closed with 403 for cas_owner.
$library_blocked = false;
try {
	CAS_Bunny_Uploader::api( 'library', array( 'course' => 34, 'id' => '', 'target' => 'lesson' ) );
} catch ( RuntimeException $e ) {
	$decoded = json_decode( $e->getMessage(), true );
	$library_blocked = is_array( $decoded ) && 'forbidden' === $decoded[0] && 403 === (int) $decoded[2];
}
assert_true( $library_blocked, 'GET /library must be denied with 403' );

// 1b. same_destination() rules:
$ctx_lesson_101 = array( 'id' => str_repeat( 'a', 32 ), 'kind' => 'context', 'target' => 'lesson', 'user_id' => 10, 'course_id' => 34, 'lesson_id' => 101, 'state' => 'editing', 'revision' => 0, 'expires' => time() + 3600, 'data' => '{}' );
$job_same_lesson = array( 'id' => str_repeat( '1', 32 ), 'kind' => 'video', 'target' => 'lesson', 'user_id' => 10, 'course_id' => 34, 'lesson_id' => 101, 'context_id' => str_repeat( 'f', 32 ), 'state' => 'ready', 'video_id' => '11111111-1111-4111-8111-111111111111', 'data' => '{}' );
$job_other_lesson = array( 'id' => str_repeat( '2', 32 ), 'kind' => 'video', 'target' => 'lesson', 'user_id' => 10, 'course_id' => 34, 'lesson_id' => 102, 'context_id' => str_repeat( 'e', 32 ), 'state' => 'ready', 'video_id' => '22222222-2222-4222-8222-222222222222', 'data' => '{}' );
$job_catalog = array( 'id' => str_repeat( '3', 32 ), 'kind' => 'catalog', 'target' => 'lesson', 'user_id' => 10, 'course_id' => 34, 'lesson_id' => 101, 'context_id' => '', 'state' => 'ready', 'video_id' => '33333333-3333-4333-8333-333333333333', 'data' => '{}' );
$ctx_new_lesson = array( 'id' => str_repeat( 'b', 32 ), 'kind' => 'context', 'target' => 'lesson', 'user_id' => 10, 'course_id' => 34, 'lesson_id' => 0, 'state' => 'editing', 'revision' => 0, 'expires' => time() + 3600, 'data' => '{}' );
$job_same_new_ctx = array( 'id' => str_repeat( '4', 32 ), 'kind' => 'video', 'target' => 'lesson', 'user_id' => 10, 'course_id' => 34, 'lesson_id' => 0, 'context_id' => str_repeat( 'b', 32 ), 'state' => 'ready', 'video_id' => '44444444-4444-4444-8444-444444444444', 'data' => '{}' );
$job_other_new_ctx = array( 'id' => str_repeat( '5', 32 ), 'kind' => 'video', 'target' => 'lesson', 'user_id' => 10, 'course_id' => 34, 'lesson_id' => 0, 'context_id' => str_repeat( '9', 32 ), 'state' => 'ready', 'video_id' => '55555555-5555-4555-8555-555555555555', 'data' => '{}' );

assert_true( CAS_Bunny_Uploader::same_destination( $ctx_lesson_101, $job_same_lesson ), 'Same-lesson leave-and-return recovery job must be allowed' );
assert_true( ! CAS_Bunny_Uploader::same_destination( $ctx_lesson_101, $job_other_lesson ), 'Cross-lesson Choose existing video job must be denied' );
assert_true( ! CAS_Bunny_Uploader::same_destination( $ctx_lesson_101, $job_catalog ), 'Catalog job must be denied' );
assert_true( CAS_Bunny_Uploader::same_destination( $ctx_new_lesson, $job_same_new_ctx ), 'New-lesson upload in same context must be allowed' );
assert_true( ! CAS_Bunny_Uploader::same_destination( $ctx_new_lesson, $job_other_new_ctx ), 'New-lesson upload from another context must be denied' );

// 1c. POST contexts/<id>/selection with selection='use' rejects cross-lesson job on server (403).
$wpdb->jobs_by_id = array(
	$ctx_lesson_101['id']  => $ctx_lesson_101,
	$job_other_lesson['id'] => $job_other_lesson,
	$job_catalog['id']      => $job_catalog,
);
$cross_blocked = false;
try {
	CAS_Bunny_Uploader::api(
		'contexts/(?P<id>[a-f0-9]{32})/selection',
		array( 'course' => 34, 'id' => $ctx_lesson_101['id'], 'selection' => 'use', 'video' => $job_other_lesson['id'] )
	);
} catch ( RuntimeException $e ) {
	$d = json_decode( $e->getMessage(), true );
	$cross_blocked = is_array( $d ) && 'destination' === $d[0] && 403 === (int) $d[2];
}
assert_true( $cross_blocked, 'Server must deny cross-lesson selection=use with 403' );

// =========================================================================
// PART 2: Shared Inventory, Reference Classification & Fail-Closed 7-Day Auto-Purge
// =========================================================================

$g_lesson_pub  = '10000000-0000-4000-8000-000000000001';
$g_lesson_dft  = '10000000-0000-4000-8000-000000000002';
$g_highlights  = '10000000-0000-4000-8000-000000000003';
$g_free_video  = '10000000-0000-4000-8000-000000000004';
$g_post_embed  = '10000000-0000-4000-8000-000000000005';
$g_elementor   = '10000000-0000-4000-8000-000000000006';
$g_option      = '10000000-0000-4000-8000-000000000007';
$g_active_job  = '10000000-0000-4000-8000-000000000008';
$g_trashed     = '10000000-0000-4000-8000-000000000009';
$g_orphan_new  = '10000000-0000-4000-8000-000000000010';
$g_orphan_old  = '10000000-0000-4000-8000-000000000011';

$make_video = static function ( $guid, $title, $status = 4, $length = 300, $size = 500000000, $date = '2026-12-20T12:00:00.000' ) {
	return array(
		'videoLibraryId'       => 734616,
		'guid'                 => $guid,
		'title'                => $title,
		'status'               => $status,
		'encodeProgress'       => 4 === $status ? 100 : 45,
		'length'               => $length,
		'storageSize'          => $size,
		'width'                => 1920,
		'height'               => 1080,
		'framerate'            => 25,
		'availableResolutions' => '360p,480p,720p,1080p',
		'outputCodecs'         => 'x264',
		'hasMP4Fallback'       => true,
		'views'                => 12,
		'dateUploaded'         => $date,
		'thumbnailUrl'         => 'https://vz-test.b-cdn.net/' . $guid . '/thumbnail.jpg',
	);
};

$page1_videos = array(
	$make_video( $g_lesson_pub, 'Published Lesson Video' ),
	$make_video( $g_lesson_dft, 'Draft Course Lesson Video' ),
	$make_video( $g_highlights, 'Course Highlights Film' ),
	$make_video( $g_free_video, 'Free Video Item' ),
	$make_video( $g_post_embed, 'Blog Post Embedded Video' ),
	$make_video( $g_elementor, 'Elementor Page Video' ),
);
$page2_videos = array(
	$make_video( $g_option, 'Site Option Video' ),
	$make_video( $g_active_job, 'Uploading Now Video', 2, 0, 10000000 ),
	$make_video( $g_trashed, 'Trashed Course Lesson Video' ),
	$make_video( $g_orphan_new, 'Newly Unassociated Video' ),
	$make_video( $g_orphan_old, 'Old Unassociated Video' ),
);

$mock_mode      = 'normal';
$deleted_guids  = array();
$all_mock_pages = array( 1 => $page1_videos, 2 => $page2_videos );

add_filter( 'cas_bunny_inventory_http', static function ( $prev, $method, $path, $query ) use ( &$mock_mode, &$deleted_guids, &$all_mock_pages ) {
	if ( 'api_error' === $mock_mode ) {
		return new WP_Error( 'http_request_failed', 'Timeout connecting to Bunny' );
	}
	if ( 'malformed' === $mock_mode ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => '{"unexpected":true}' );
	}
	if ( 'truncated' === $mock_mode ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'totalItems' => 50, 'items' => array() ) ) );
	}
	if ( 'GET' === $method ) {
		$page  = (int) ( $query['page'] ?? 1 );
		$total = 0;
		foreach ( $all_mock_pages as $p_items ) { $total += count( $p_items ); }
		$items = $all_mock_pages[ $page ] ?? array();
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array( 'totalItems' => $total, 'currentPage' => $page, 'itemsPerPage' => 100, 'items' => $items ) ),
		);
	}
	if ( 'DELETE' === $method ) {
		$guid = ltrim( (string) $path, '/' );
		$deleted_guids[] = $guid;
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'success' => true ) ) );
	}
	return null;
}, 10, 4 );

$t0 = strtotime( '2026-12-25 10:00:00 UTC' );

// Seed WP references covering every single protected category + one trashed course lesson.
$wpdb->video_rows = array(
	(object) array( 'ID' => 37, 'post_type' => 'lesson', 'post_status' => 'publish', 'post_title' => 'Intro Lesson', 'meta_value' => 'https://iframe.mediadelivery.net/embed/734616/' . $g_lesson_pub, 'topic_id' => 36, 'topic_status' => 'publish', 'course_id' => 34, 'course_status' => 'publish', 'course_title' => 'Clouds Course' ),
	(object) array( 'ID' => 580, 'post_type' => 'lesson', 'post_status' => 'draft', 'post_title' => 'Draft Lesson', 'meta_value' => 'https://iframe.mediadelivery.net/embed/734616/' . $g_lesson_dft, 'topic_id' => 579, 'topic_status' => 'draft', 'course_id' => 573, 'course_status' => 'draft', 'course_title' => 'Trees Draft' ),
	(object) array( 'ID' => 34, 'post_type' => 'courses', 'post_status' => 'publish', 'post_title' => 'Clouds Course', 'meta_value' => 'https://iframe.mediadelivery.net/embed/734616/' . $g_highlights, 'topic_id' => null, 'topic_status' => null, 'course_id' => null, 'course_status' => null, 'course_title' => null ),
	// Lesson is publish, but its parent course is in 'trash' -> must NOT protect!
	(object) array( 'ID' => 271, 'post_type' => 'lesson', 'post_status' => 'publish', 'post_title' => 'Demo Lesson', 'meta_value' => 'https://iframe.mediadelivery.net/embed/734616/' . $g_trashed, 'topic_id' => 270, 'topic_status' => 'publish', 'course_id' => 269, 'course_status' => 'trash', 'course_title' => 'Demo 269' ),
);
$wpdb->free_rows = array(
	(object) array( 'ID' => 700, 'post_type' => 'cas_free_video', 'post_status' => 'publish', 'post_title' => 'Free Brush Demo', 'meta_value' => 'https://iframe.mediadelivery.net/embed/734616/' . $g_free_video ),
);
$wpdb->content_rows = array(
	(object) array( 'ID' => 800, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Studio Article', 'post_content' => 'Watch ' . $g_post_embed ),
);
$wpdb->elementor_rows = array(
	(object) array( 'ID' => 900, 'post_type' => 'page', 'post_status' => 'private', 'post_title' => 'About Layout', 'meta_value' => '{"video":"' . $g_elementor . '"}' ),
);
$wpdb->option_rows = array(
	(object) array( 'option_name' => 'cas_home_hero_video', 'option_value' => $g_option ),
);
$wpdb->job_rows = array(
	(object) array( 'id' => str_repeat( '7', 32 ), 'video_id' => $g_active_job, 'state' => 'processing', 'target' => 'lesson', 'course_id' => 34, 'lesson_id' => 37, 'course_title' => 'Clouds Course', 'course_status' => 'publish', 'lesson_title' => 'Intro Lesson' ),
);

// Pre-seed unassociated_since for $g_orphan_old (8 days ago -> eligible now) and $g_orphan_new (3 days ago -> NOT eligible yet).
$GLOBALS['test_options'][ CAS_Bunny_Inventory::OPTION_UNASSOCIATED ] = array(
	$g_orphan_old => $t0 - ( 8 * DAY_IN_SECONDS ),
	$g_orphan_new => $t0 - ( 3 * DAY_IN_SECONDS ),
);

// 2a. Build inventory across 2 pages & verify classification.
$inv = CAS_Bunny_Inventory::build_inventory( array( 'bypass_cache' => true, 'now' => $t0 ) );
assert_true( ! is_wp_error( $inv ), 'Inventory build must succeed across 2 pages' );
assert_true( 11 === $inv['summary']['total_count'], 'Must fetch all 11 videos across 2 pages' );
assert_true( 8 === $inv['summary']['in_use_count'], '8 videos must be protected/in use' );
assert_true( 3 === $inv['summary']['unassociated_count'], '3 videos (trashed, orphan_new, orphan_old) must be unassociated' );
assert_true( 1 === $inv['summary']['processing_failed_count'], '1 video is processing' );

$by_guid = array();
foreach ( $inv['videos'] as $v ) { $by_guid[ $v['guid'] ] = $v; }

foreach ( array( $g_lesson_pub, $g_lesson_dft, $g_highlights, $g_free_video, $g_post_embed, $g_elementor, $g_option, $g_active_job ) as $protected_guid ) {
	assert_true( $by_guid[ $protected_guid ]['protected'], "Video {$protected_guid} must be protected" );
	assert_true( null === $by_guid[ $protected_guid ]['estimated_purge_at'], "Protected video {$protected_guid} must have null estimated_purge_at" );
	assert_true( '' === $by_guid[ $protected_guid ]['estimated_purge_uk'], "Protected video {$protected_guid} must have empty estimated_purge_uk" );
}

// Verify trashed-course lesson is unassociated, gets full 7-day grace from first observation ($t0), and carries trash note.
assert_true( ! $by_guid[ $g_trashed ]['protected'], 'Trashed course lesson video must be unassociated' );
assert_true( $t0 === $by_guid[ $g_trashed ]['unassociated_since'], 'Newly observed unassociated video gets unassociated_since = now' );
assert_true( ( $t0 + 7 * DAY_IN_SECONDS ) === $by_guid[ $g_trashed ]['estimated_purge_at'], 'Grace window must be exact 7 days from first observation' );
assert_true( str_contains( $by_guid[ $g_trashed ]['trash_note'], 'In Trash' ), 'Trash note must be populated' );

// Verify UK & HK timezone formatting (both winter GMT and summer BST).
$winter = CAS_Bunny_Inventory::format_uk_hk( strtotime( '2026-12-24 13:28:00 UTC' ) );
assert_true( '24 Dec 2026, 13:28 GMT' === $winter['uk'], 'Winter UK time must format as GMT: ' . $winter['uk'] );
assert_true( '24 Dec 2026, 21:28 HKT' === $winter['hk'], 'Winter HK time must format as HKT: ' . $winter['hk'] );
$summer = CAS_Bunny_Inventory::format_uk_hk( strtotime( '2026-07-15 13:28:00 UTC' ) );
assert_true( '15 Jul 2026, 14:28 BST' === $summer['uk'], 'Summer UK time must format as BST: ' . $summer['uk'] );
assert_true( '15 Jul 2026, 21:28 HKT' === $summer['hk'], 'Summer HK time must format as HKT: ' . $summer['hk'] );

// 2b. Dry-run purge selects ONLY $g_orphan_old (>= 7 days), deletes 0 videos on Bunny.
$dry = cas_bunny_run_purge( true, $t0 );
assert_true( ! is_wp_error( $dry ), 'Dry-run purge must succeed' );
assert_true( 'dry_run' === $dry['mode'], 'Dry-run mode reported' );
assert_true( array( $g_orphan_old ) === $dry['candidates'], 'Only >= 7-day unassociated video selected in dry-run' );
assert_true( 0 === $dry['purged'] && empty( $deleted_guids ), 'Dry-run must perform 0 Bunny deletions' );

// 2c. Live purge deletes ONLY $g_orphan_old, logs audit event, removes from unassociated_since tracker.
$live = cas_bunny_run_purge( false, $t0 );
assert_true( ! is_wp_error( $live ), 'Live purge must succeed' );
assert_true( 1 === $live['purged'] && array( $g_orphan_old ) === $live['purged_ids'], 'Live purge deletes exact 1 expired video' );
assert_true( array( $g_orphan_old ) === $deleted_guids, 'Exactly 1 DELETE sent to Bunny API' );
$tracker_after = get_option( CAS_Bunny_Inventory::OPTION_UNASSOCIATED );
assert_true( ! isset( $tracker_after[ $g_orphan_old ] ), 'Purged video removed from tracker' );
assert_true( isset( $tracker_after[ $g_orphan_new ], $tracker_after[ $g_trashed ] ), 'Under-7-day videos retained in tracker' );
assert_true( in_array( 'bunny_video_purged', array_column( $GLOBALS['test_audit'], 'event' ), true ), 'Audit log recorded bunny_video_purged' );

// 2d. Re-associating $g_orphan_new clears its unassociated_since entry.
$wpdb->content_rows[] = (object) array( 'ID' => 801, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Relinked', 'post_content' => $g_orphan_new );
$inv_relink = CAS_Bunny_Inventory::build_inventory( array( 'bypass_cache' => true, 'now' => $t0 + 60 ) );
$tracker_relink = get_option( CAS_Bunny_Inventory::OPTION_UNASSOCIATED );
assert_true( ! isset( $tracker_relink[ $g_orphan_new ] ), 'Re-associated video must be cleared from unassociated_since' );

// 2e. Fail-closed on Bunny API error, malformed response, truncated response, and WP DB error: 0 deletions & tracker preserved!
$snapshot_tracker = get_option( CAS_Bunny_Inventory::OPTION_UNASSOCIATED );
$deleted_guids    = array();
foreach ( array( 'api_error', 'malformed', 'truncated' ) as $fault ) {
	$mock_mode = $fault;
	$res = cas_bunny_run_purge( false, $t0 + ( 10 * DAY_IN_SECONDS ) );
	assert_true( is_wp_error( $res ), "Purge must fail closed on {$fault}" );
	assert_true( empty( $deleted_guids ), "0 deletions allowed on {$fault}" );
	assert_true( $snapshot_tracker === get_option( CAS_Bunny_Inventory::OPTION_UNASSOCIATED ), "Tracker must remain untouched on {$fault}" );
}
$mock_mode     = 'normal';
$wpdb->fail_db = true;
$db_res        = cas_bunny_run_purge( false, $t0 + ( 10 * DAY_IN_SECONDS ) );
assert_true( is_wp_error( $db_res ), 'Purge must fail closed on WP DB error' );
assert_true( empty( $deleted_guids ), '0 deletions allowed on WP DB error' );
$wpdb->fail_db    = false;
$wpdb->last_error = '';

// 2f. Per-run safety cap (20 deletions max when 25 unassociated videos are >= 7 days old).
$bulk_items = array();
$bulk_track = array();
for ( $i = 1; $i <= 25; $i++ ) {
	$guid = sprintf( '20000000-0000-4000-8000-%012d', $i );
	$bulk_items[] = $make_video( $guid, 'Bulk Orphan ' . $i );
	$bulk_track[ $guid ] = $t0 - ( ( 7 + $i ) * DAY_IN_SECONDS );
}
$all_mock_pages = array( 1 => $bulk_items );
$GLOBALS['test_options'][ CAS_Bunny_Inventory::OPTION_UNASSOCIATED ] = $bulk_track;
$deleted_guids = array();
$cap_res = cas_bunny_run_purge( false, $t0 );
assert_true( ! is_wp_error( $cap_res ), 'Capped purge must succeed' );
assert_true( 25 === $cap_res['eligible'], 'All 25 bulk orphans eligible' );
assert_true( 20 === $cap_res['purged'], 'Safety cap limits deletions to 20 per run' );
assert_true( 5 === $cap_res['skipped_cap'], '5 remaining videos deferred to next sweep' );
assert_true( 20 === count( $deleted_guids ), 'Exactly 20 DELETE requests executed' );

// 2g. Thumbnail URL filter blocks unsigned *.b-cdn.net URLs (403 on token-auth pull zones) and allows signed/other HTTPS URLs.
assert_true( ! CAS_Bunny_Inventory::is_displayable_thumbnail_url( 'https://vz-28830ea5-513.b-cdn.net/50a79b27-a32b-4a0f-9d53-81bbc065c7c3/thumbnail.jpg' ), 'Unsigned b-cdn.net thumbnail must not be rendered' );
assert_true( CAS_Bunny_Inventory::is_displayable_thumbnail_url( 'https://vz-28830ea5-513.b-cdn.net/bcdn_token=abc&expires=123/50a79b27/thumbnail.jpg' ), 'Signed b-cdn.net thumbnail is displayable' );
assert_true( CAS_Bunny_Inventory::is_displayable_thumbnail_url( 'https://crystalau.com/wp-content/uploads/poster.jpg' ), 'Regular HTTPS thumbnail is displayable' );

// 2h. Redundant "Upload ready (awaiting lesson save...)" / "Staged in editor" text is suppressed once saved in _video;
//     unsaved staged+ready video collapses to one clean "Staged in editor" label.
$g_saved_with_job   = '30000000-0000-4000-8000-000000000001';
$g_unsaved_staged   = '30000000-0000-4000-8000-000000000002';
$all_mock_pages     = array(
	1 => array(
		$make_video( $g_saved_with_job, 'Already Saved Lesson' ),
		$make_video( $g_unsaved_staged, 'Unsaved Staged Lesson' ),
	),
);
$wpdb->video_rows = array(
	(object) array( 'ID' => 620, 'post_type' => 'lesson', 'post_status' => 'publish', 'post_title' => 'Intro Sketching', 'meta_value' => 'https://iframe.mediadelivery.net/embed/734616/' . $g_saved_with_job, 'topic_id' => 555, 'topic_status' => 'publish', 'course_id' => 549, 'course_status' => 'publish', 'course_title' => 'Trees Course' ),
);
$wpdb->free_rows = $wpdb->content_rows = $wpdb->elementor_rows = $wpdb->option_rows = array();
$wpdb->job_rows = array(
	(object) array( 'id' => str_repeat( '1', 32 ), 'video_id' => $g_saved_with_job, 'state' => 'ready', 'target' => 'lesson', 'course_id' => 549, 'lesson_id' => 620, 'course_title' => 'Trees Course', 'course_status' => 'publish', 'lesson_title' => 'Intro Sketching' ),
	(object) array( 'id' => str_repeat( '2', 32 ), 'video_id' => $g_unsaved_staged, 'state' => 'ready', 'target' => 'lesson', 'course_id' => 549, 'lesson_id' => 621, 'course_title' => 'Trees Course', 'course_status' => 'publish', 'lesson_title' => 'Pencil Hatching' ),
);
$wpdb->ctx_rows = array(
	(object) array( 'video_id' => $g_saved_with_job, 'target' => 'lesson', 'course_id' => 549, 'lesson_id' => 620, 'course_title' => 'Trees Course', 'course_status' => 'publish', 'lesson_title' => 'Intro Sketching' ),
	(object) array( 'video_id' => $g_unsaved_staged, 'target' => 'lesson', 'course_id' => 549, 'lesson_id' => 621, 'course_title' => 'Trees Course', 'course_status' => 'publish', 'lesson_title' => 'Pencil Hatching' ),
);
$dedup_inv = CAS_Bunny_Inventory::build_inventory( array( 'bypass_cache' => true, 'now' => $t0 ) );
$dedup_map = array();
foreach ( $dedup_inv['videos'] as $v ) { $dedup_map[ $v['guid'] ] = $v; }
assert_true( 'Lesson: Intro Sketching' === $dedup_map[ $g_saved_with_job ]['placement_label'], 'Saved lesson must not append redundant Upload ready/Staged note (got: ' . $dedup_map[ $g_saved_with_job ]['placement_label'] . ')' );
assert_true( 'Staged in editor: Pencil Hatching' === $dedup_map[ $g_unsaved_staged ]['placement_label'], 'Unsaved staged+ready video must show single Staged in editor label (got: ' . $dedup_map[ $g_unsaved_staged ]['placement_label'] . ')' );
assert_true( '' === $dedup_map[ $g_saved_with_job ]['thumbnail_url'], 'Unsigned b-cdn.net thumbnail_url must be cleared in inventory output' );

echo "PASS: server-side Choose existing denial + Bunny inventory classifier & fail-closed 7-day auto-purge\n";
