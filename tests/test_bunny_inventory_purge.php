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
define( 'DB_NAME', 'unit_test' );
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
function get_post_type( $id ) {
	$p = get_post( $id );
	return $p ? $p->post_type : false;
}
function sanitize_text_field( $s ) { return trim( (string) $s ); }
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
	public $lock_return    = 1;
	public $lock_error     = '';
	public $lock_log       = array();
	public $on_get_results = null;
	public $count_video_all = 0;
	public $count_video_valid = 0;
	public $count_video_active = 0;
	public $active_video_rows = array();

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
		if ( str_contains( $sql, 'GET_LOCK' ) ) {
			$this->lock_log[] = $sql;
			if ( '' !== $this->lock_error ) { $this->last_error = $this->lock_error; }
			return $this->lock_return;
		}
		if ( str_contains( $sql, 'RELEASE_LOCK' ) ) {
			$this->lock_log[] = $sql;
			return 1;
		}
		if ( str_contains( $sql, 'SELECT id FROM' ) && str_contains( $sql, 'request_key=' ) ) { return null; }
		if ( str_contains( $sql, 'SELECT COUNT(*)' ) ) {
			if ( str_contains( $sql, "state IN ('creating','uploading','processing')" ) ) { return $this->count_video_active; }
			if ( str_contains( $sql, "state NOT IN ('failed','cancelled')" ) ) { return $this->count_video_valid; }
			return $this->count_video_all;
		}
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
		if ( is_callable( $this->on_get_results ) ) {
			( $this->on_get_results )( $sql );
		}
		if ( $this->fail_db ) { $this->last_error = 'Simulated DB failure'; return null; }
		if ( str_contains( $sql, 'SELECT target,course_id,lesson_id,state,data FROM' ) ) { return $this->active_video_rows; }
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
	public function insert( $table, $data ) {
		$this->jobs_by_id[ $data['id'] ] = array_merge( array( 'revision' => 0, 'selection' => 'keep', 'selected_id' => '', 'video_id' => '', 'context_id' => '' ), $data );
		return 1;
	}
	public function update( $table, $data, $where ) {
		if ( isset( $where['id'], $this->jobs_by_id[ $where['id'] ] ) ) {
			$this->jobs_by_id[ $where['id'] ] = array_merge( $this->jobs_by_id[ $where['id'] ], $data );
		}
		return 1;
	}
	public function query( $sql ) {
		if ( preg_match( "/SET state='(uploading|unknown)' WHERE id='([a-f0-9]{32})'/", $sql, $m ) && isset( $this->jobs_by_id[ $m[2] ] ) ) {
			$this->jobs_by_id[ $m[2] ]['state'] = $m[1];
		}
		return 1;
	}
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

// Matches the real Bunny Stream List Videos (`GET /library/{id}/videos`) payload shape,
// where `outputCodecs` is `null` even on finished playable videos and `containerFormat` is omitted.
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
		'availableResolutions' => 4 === $status ? '360p,480p,720p,240p,1080p' : null,
		'outputCodecs'         => null,
		'hasMP4Fallback'       => false,
		'transcodingMessages'  => array(),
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

// 2a. Build inventory across 2 pages & verify classification (M5: trashed items are protected until emptied).
$inv = CAS_Bunny_Inventory::build_inventory( array( 'bypass_cache' => true, 'now' => $t0 ) );
assert_true( ! is_wp_error( $inv ), 'Inventory build must succeed across 2 pages' );
assert_true( 11 === $inv['summary']['total_count'], 'Must fetch all 11 videos across 2 pages' );
assert_true( 9 === $inv['summary']['in_use_count'], '9 videos (including trashed course lesson) must be protected/in use' );
assert_true( 2 === $inv['summary']['unassociated_count'], '2 videos (orphan_new, orphan_old) must be unassociated' );
assert_true( 1 === $inv['summary']['processing_failed_count'], '1 video is processing' );

$by_guid = array();
foreach ( $inv['videos'] as $v ) { $by_guid[ $v['guid'] ] = $v; }

foreach ( array( $g_lesson_pub, $g_lesson_dft, $g_highlights, $g_free_video, $g_post_embed, $g_elementor, $g_option, $g_active_job, $g_trashed ) as $protected_guid ) {
	assert_true( $by_guid[ $protected_guid ]['protected'], "Video {$protected_guid} must be protected" );
	assert_true( null === $by_guid[ $protected_guid ]['estimated_purge_at'], "Protected video {$protected_guid} must have null estimated_purge_at" );
	assert_true( '' === $by_guid[ $protected_guid ]['estimated_purge_uk'], "Protected video {$protected_guid} must have empty estimated_purge_uk" );
}

// Verify trashed-course lesson is protected while in WP Trash (M5), labeled clearly, and NOT on the 7-day purge clock.
assert_true( ! empty( $by_guid[ $g_trashed ]['in_trash'] ), 'Trashed course lesson video must be flagged in_trash=true' );
assert_true( null === $by_guid[ $g_trashed ]['unassociated_since'], 'Trashed video must not start 7-day unassociated clock' );
assert_true( 'trash' === $by_guid[ $g_trashed ]['course_status'], 'Trashed video carries course_status=trash' );
assert_true( 'In Trash (protected until emptied)' === $by_guid[ $g_trashed ]['course_status_label'], 'Trashed video labeled In Trash (protected until emptied)' );
assert_true( str_contains( $by_guid[ $g_trashed ]['placement_label'], 'In Trash (protected until emptied)' ), 'Placement label clearly indicates trash protection' );
assert_true( str_contains( $by_guid[ $g_trashed ]['trash_note'], 'In Trash (protected until emptied)' ), 'Trash note indicates protection until emptied' );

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
assert_true( isset( $tracker_after[ $g_orphan_new ] ) && ! isset( $tracker_after[ $g_trashed ] ), 'Under-7-day orphan retained; trashed video protected and not in unassociated tracker' );
assert_true( in_array( 'bunny_video_purged', array_column( $GLOBALS['test_audit'], 'event' ), true ), 'Audit log recorded bunny_video_purged' );
// Even 30 days later, the video still in WP Trash must NOT be eligible for purge!
$dry_30d = cas_bunny_run_purge( true, $t0 + ( 30 * DAY_IN_SECONDS ) );
assert_true( ! is_wp_error( $dry_30d ) && ! in_array( $g_trashed, $dry_30d['candidates'], true ), 'Trashed course lesson must NEVER be purged while still in WP Trash' );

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

// =========================================================================
// PART 3: Wave 1+2 Hardening Regressions (M5 lock + pre-delete re-check, L2 ready alignment, U6/U7/U8)
// =========================================================================

// 3a. Item 379 / L2: classify_status() against real Bunny Stream List Videos payload shapes.
// Real List Videos returns outputCodecs: null on finished playable videos (unlike Get Video which populates "x264").
$live_list_finished = array(
	'videoLibraryId'       => 734616,
	'guid'                 => '50a79b27-a32b-4a0f-9d53-81bbc065c7c3',
	'title'                => 'Introduction to Sketching Tools',
	'status'               => 4,
	'encodeProgress'       => 100,
	'length'               => 166,
	'availableResolutions' => '360p,480p,720p,240p,1080p',
	'outputCodecs'         => null,
	'storageSize'          => 305974599,
	'width'                => 1920,
	'height'               => 1080,
	'framerate'            => 25,
	'hasMP4Fallback'       => false,
	'transcodingMessages'  => array(),
	'views'                => 1,
	'dateUploaded'         => '2026-12-24T08:58:33.493',
);
assert_true( 'ready' === CAS_Bunny_Inventory::classify_status( $live_list_finished )['key'], 'Item 379: real List Videos finished payload with outputCodecs=null must classify as ready' );
assert_true( 'Ready' === CAS_Bunny_Inventory::classify_status( $live_list_finished )['label'], 'Item 379: real List Videos finished payload label must be Ready' );
assert_true( 'ready' === CAS_Bunny_Inventory::classify_status( array_merge( $live_list_finished, array( 'outputCodecs' => '' ) ) )['key'], 'Item 379: finished video with empty string outputCodecs must classify as ready' );
$live_list_no_codecs_key = $live_list_finished;
unset( $live_list_no_codecs_key['outputCodecs'] );
assert_true( 'ready' === CAS_Bunny_Inventory::classify_status( $live_list_no_codecs_key )['key'], 'Item 379: finished video with omitted outputCodecs must classify as ready' );
assert_true( 'ready' === CAS_Bunny_Inventory::classify_status( array_merge( $live_list_finished, array( 'outputCodecs' => 'x264' ) ) )['key'], 'Item 379: Get Video finished payload with outputCodecs=x264 must classify as ready' );

// Negative cases: missing resolutions, zero length, encodeProgress < 100, missing encodeProgress, active/failed statuses.
assert_true( 'processing' === CAS_Bunny_Inventory::classify_status( array_merge( $live_list_finished, array( 'availableResolutions' => '' ) ) )['key'], 'status=4 with empty availableResolutions must remain processing' );
assert_true( 'processing' === CAS_Bunny_Inventory::classify_status( array_merge( $live_list_finished, array( 'availableResolutions' => null ) ) )['key'], 'status=4 with null availableResolutions must remain processing' );
assert_true( 'processing' === CAS_Bunny_Inventory::classify_status( array_merge( $live_list_finished, array( 'availableResolutions' => '   ' ) ) )['key'], 'status=4 with whitespace availableResolutions must remain processing' );
assert_true( 'processing' === CAS_Bunny_Inventory::classify_status( array_merge( $live_list_finished, array( 'length' => 0 ) ) )['key'], 'status=4 with zero length must remain processing' );
$half_encoded = CAS_Bunny_Inventory::classify_status( array_merge( $live_list_finished, array( 'encodeProgress' => 65 ) ) );
assert_true( 'processing' === $half_encoded['key'] && 'Processing (65%)' === $half_encoded['label'], 'status=4 with encodeProgress < 100 must remain processing with percentage' );
assert_true( 'processing' === CAS_Bunny_Inventory::classify_status( array_merge( $live_list_finished, array( 'encodeProgress' => 0 ) ) )['key'], 'status=4 with encodeProgress=0 must remain processing' );
$missing_progress = $live_list_finished;
unset( $missing_progress['encodeProgress'] );
assert_true( 'processing' === CAS_Bunny_Inventory::classify_status( $missing_progress )['key'], 'status=4 with omitted encodeProgress must fail closed to processing' );
$uploading = CAS_Bunny_Inventory::classify_status( array_merge( $live_list_finished, array( 'status' => 0, 'encodeProgress' => 0, 'length' => 0, 'availableResolutions' => null ) ) );
assert_true( 'processing' === $uploading['key'] && 'Uploading' === $uploading['label'], 'status=0 must classify as Uploading' );
$transcoding = CAS_Bunny_Inventory::classify_status( array_merge( $live_list_finished, array( 'status' => 3, 'encodeProgress' => 42, 'availableResolutions' => '360p' ) ) );
assert_true( 'processing' === $transcoding['key'] && 'Processing (42%)' === $transcoding['label'], 'status=3 transcoding must classify as Processing (42%)' );
assert_true( 'failed' === CAS_Bunny_Inventory::classify_status( array_merge( $live_list_finished, array( 'status' => 5 ) ) )['key'], 'status=5 Error must classify as failed' );
assert_true( 'failed' === CAS_Bunny_Inventory::classify_status( array_merge( $live_list_finished, array( 'status' => 6 ) ) )['key'], 'status=6 UploadFailed must classify as failed' );

// Verify inventory build gives finished List Videos (outputCodecs=null) Ready status and signed preview_url.
assert_true( 'ready' === $dedup_map[ $g_saved_with_job ]['status_key'] && 'Ready' === $dedup_map[ $g_saved_with_job ]['status_label'], 'Inventory build must mark List Videos finished item (outputCodecs=null) as Ready' );
assert_true( str_contains( $dedup_map[ $g_saved_with_job ]['preview_url'], 'iframe.mediadelivery.net/embed/734616/' . $g_saved_with_job ), 'Inventory build must attach signed preview_url for Ready List Videos item' );
assert_true( '1080p · 1920×1080 · 25 fps' === $dedup_map[ $g_saved_with_job ]['resolution_label'], 'Resolution label falls back cleanly to framerate when outputCodecs is null' );
assert_true( 'HLS Stream' === $dedup_map[ $g_saved_with_job ]['format_label'], 'Format label renders HLS Stream when containerFormat is omitted and hasMP4Fallback is false' );

// 3b. M5: MySQL GET_LOCK() / RELEASE_LOCK() serialization & SQLite transient fallback.
$wpdb->lock_log    = array();
$wpdb->lock_return = 0; // Simulate another sweep holding the MySQL lock.
$locked_res        = cas_bunny_run_purge( false, $t0 );
assert_true( is_wp_error( $locked_res ) && 'cas_bunny_purge_locked' === $locked_res->get_error_code(), 'M5: GET_LOCK returning 0 must abort with cas_bunny_purge_locked' );
assert_true( ! empty( $wpdb->lock_log ) && str_contains( $wpdb->lock_log[0], 'GET_LOCK' ) && str_contains( $wpdb->lock_log[0], 'cas-bunny-purge-' ), 'M5: Must acquire MySQL cas-bunny-purge-* lock' );
$wpdb->lock_return = 1;
$wpdb->lock_log    = array();
$ok_lock_res       = cas_bunny_run_purge( true, $t0 );
assert_true( ! is_wp_error( $ok_lock_res ), 'M5: GET_LOCK returning 1 allows sweep to proceed' );
assert_true( count( $wpdb->lock_log ) >= 2 && str_contains( $wpdb->lock_log[0], 'GET_LOCK' ) && str_contains( $wpdb->lock_log[1], 'RELEASE_LOCK' ), 'M5: Must call RELEASE_LOCK in finally' );

// SQLite / non-MySQL fallback when GET_LOCK returns null with "no such function".
$wpdb->lock_return = null;
$wpdb->lock_error  = 'no such function: GET_LOCK';
$sqlite_res        = cas_bunny_run_purge( true, $t0 );
assert_true( ! is_wp_error( $sqlite_res ), 'M5: SQLite GET_LOCK fallback must succeed via transient lock' );
assert_true( false === get_transient( CAS_Bunny_Inventory::TRANSIENT_LOCK ), 'M5: SQLite transient lock must be released after sweep' );
$wpdb->lock_return = 1;
$wpdb->lock_error  = '';
$wpdb->last_error  = '';

// 3c. M5: Pre-delete DB re-check stops deletion when a concurrent save attaches the video mid-sweep!
$g_race = '40000000-0000-4000-8000-000000000001';
$g_gone = '40000000-0000-4000-8000-000000000002';
$all_mock_pages = array(
	1 => array(
		$make_video( $g_race, 'Concurrently Saved Video' ),
		$make_video( $g_gone, 'Truly Orphaned Video' ),
	),
);
$wpdb->video_rows = $wpdb->free_rows = $wpdb->content_rows = $wpdb->elementor_rows = $wpdb->option_rows = $wpdb->job_rows = $wpdb->ctx_rows = array();
$GLOBALS['test_options'][ CAS_Bunny_Inventory::OPTION_UNASSOCIATED ] = array(
	$g_race => $t0 - ( 9 * DAY_IN_SECONDS ),
	$g_gone => $t0 - ( 8 * DAY_IN_SECONDS ),
);
$deleted_guids = array();
$video_scans   = 0;
$wpdb->on_get_results = static function ( $sql ) use ( &$video_scans, $wpdb, $g_race ) {
	if ( str_contains( $sql, "pm.meta_key = '_video'" ) ) {
		$video_scans++;
		// On the 2nd scan (the pre-delete re-check for $g_race), simulate a concurrent lesson save!
		if ( 2 === $video_scans ) {
			$wpdb->video_rows[] = (object) array(
				'ID' => 999, 'post_type' => 'lesson', 'post_status' => 'publish', 'post_title' => 'Just Saved Lesson',
				'meta_value' => 'https://iframe.mediadelivery.net/embed/734616/' . $g_race,
				'topic_id' => 998, 'topic_status' => 'publish', 'course_id' => 34, 'course_status' => 'publish', 'course_title' => 'Clouds Course',
			);
		}
	}
};
$race_res = cas_bunny_run_purge( false, $t0 );
$wpdb->on_get_results = null;
assert_true( ! is_wp_error( $race_res ), 'M5: Race-protected purge must succeed' );
assert_true( array( $g_gone ) === $deleted_guids, 'M5: Pre-delete DB re-check must skip concurrently saved video and only delete truly orphaned video' );
assert_true( 1 === (int) ( $race_res['skipped_referenced'] ?? 0 ), 'M5: Summary reports 1 skipped_referenced video' );
assert_true( ! isset( get_option( CAS_Bunny_Inventory::OPTION_UNASSOCIATED )[ $g_race ] ), 'M5: Concurrently saved video removed from unassociated tracker' );
assert_true( in_array( 'bunny_purge_skipped_referenced', array_column( $GLOBALS['test_audit'], 'event' ), true ), 'M5: Audit log records bunny_purge_skipped_referenced' );

// 3d. U6: /authorisation returns server timestamp `now`.
$ctx_auth = array( 'id' => str_repeat( 'c', 32 ), 'kind' => 'context', 'target' => 'course', 'user_id' => 10, 'course_id' => 34, 'lesson_id' => 0, 'state' => 'editing', 'revision' => 0, 'expires' => time() + 3600, 'data' => '{}' );
$job_auth = array( 'id' => str_repeat( 'd', 32 ), 'kind' => 'video', 'target' => 'course', 'user_id' => 10, 'course_id' => 34, 'lesson_id' => 0, 'context_id' => $ctx_auth['id'], 'state' => 'uploading', 'video_id' => '66666666-6666-4666-8666-666666666666', 'expires' => time() + 86400, 'data' => '{}' );
$wpdb->jobs_by_id = array( $ctx_auth['id'] => $ctx_auth, $job_auth['id'] => $job_auth );
$auth_res = CAS_Bunny_Uploader::api( 'uploads/(?P<id>[a-f0-9]{32})/authorisation', array( 'course' => 34, 'id' => $job_auth['id'], 'context' => $ctx_auth['id'] ) );
assert_true( isset( $auth_res['now'] ) && is_int( $auth_res['now'] ) && abs( $auth_res['now'] - time() ) <= 5, 'U6: /authorisation must return server timestamp now' );
assert_true( $auth_res['expires'] <= $auth_res['now'] + ( 2 * HOUR_IN_SECONDS ), 'U6: expires bounded relative to server now' );

// 3e. U7: Active-job 429 names active course/lesson titles; failed/cancelled excluded from 20-daily quota; 40 raw safety cap enforced.
$GLOBALS['test_posts'][34]  = (object) array( 'ID' => 34, 'post_type' => 'courses', 'post_status' => 'publish', 'post_author' => 10, 'post_title' => 'Watercolour Trees' );
$GLOBALS['test_posts'][101] = (object) array( 'ID' => 101, 'post_type' => 'lesson', 'post_status' => 'publish', 'post_author' => 10, 'post_title' => 'Brush Strokes' );
$wpdb->count_video_all    = 2;
$wpdb->count_video_valid  = 2;
$wpdb->count_video_active = 2;
$wpdb->active_video_rows  = array(
	array( 'target' => 'lesson', 'course_id' => 34, 'lesson_id' => 101, 'state' => 'uploading', 'data' => json_encode( array( 'title' => 'Brush Strokes' ) ) ),
	array( 'target' => 'course', 'course_id' => 34, 'lesson_id' => 0, 'state' => 'processing', 'data' => json_encode( array( 'title' => 'Course Trailer' ) ) ),
);
$active_msg = '';
try {
	CAS_Bunny_Uploader::api( 'uploads', array( 'course' => 34, 'id' => '', 'context' => $ctx_auth['id'], 'title' => 'New Clip', 'request' => str_repeat( '1', 32 ) ) );
} catch ( RuntimeException $e ) {
	$d = json_decode( $e->getMessage(), true );
	assert_true( 'active' === $d[0] && 429 === (int) $d[2], 'U7: 2 active jobs must return 429 active' );
	$active_msg = (string) $d[1];
}
assert_true( str_contains( $active_msg, 'Watercolour Trees — Brush Strokes' ) && str_contains( $active_msg, 'Watercolour Trees (Course Highlights)' ), 'U7: 429 active message must list active course/lesson titles (got: ' . $active_msg . ')' );

// 20 failed/cancelled jobs (raw=20, valid=0, active=0) -> allowed!
$wpdb->count_video_all    = 20;
$wpdb->count_video_valid  = 0;
$wpdb->count_video_active = 0;
add_filter( 'cas_bunny_provider_response', static function ( $prev, $method ) {
	if ( 'POST' === $method ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'guid' => '77777777-7777-4777-8777-777777777771', 'videoLibraryId' => 734616 ) ) );
	}
	return $prev;
}, 10, 2 );
$created_after_failed = CAS_Bunny_Uploader::api( 'uploads', array( 'course' => 34, 'id' => '', 'context' => $ctx_auth['id'], 'title' => 'Retry Clip', 'request' => str_repeat( '2', 32 ) ) );
assert_true( 'uploading' === $created_after_failed['state'], 'U7: 20 failed/cancelled jobs must not exhaust 20-per-day valid quota' );

// 20 valid jobs -> 429 quota.
$wpdb->count_video_all   = 20;
$wpdb->count_video_valid = 20;
$valid_quota_blocked     = false;
try {
	CAS_Bunny_Uploader::api( 'uploads', array( 'course' => 34, 'id' => '', 'context' => $ctx_auth['id'], 'title' => 'Over 20', 'request' => str_repeat( '3', 32 ) ) );
} catch ( RuntimeException $e ) {
	$d = json_decode( $e->getMessage(), true );
	$valid_quota_blocked = ( 'quota' === $d[0] && 429 === (int) $d[2] );
}
assert_true( $valid_quota_blocked, 'U7: 20 completed/in-progress jobs must return 429 quota' );

// 40 raw jobs (even if all failed/cancelled) -> 429 raw safety cap.
$wpdb->count_video_all   = 40;
$wpdb->count_video_valid = 0;
$raw_quota_blocked       = false;
try {
	CAS_Bunny_Uploader::api( 'uploads', array( 'course' => 34, 'id' => '', 'context' => $ctx_auth['id'], 'title' => 'Over 40 Raw', 'request' => str_repeat( '4', 32 ) ) );
} catch ( RuntimeException $e ) {
	$d = json_decode( $e->getMessage(), true );
	$raw_quota_blocked = ( 'quota' === $d[0] && 429 === (int) $d[2] && str_contains( (string) $d[1], '40' ) );
}
assert_true( $raw_quota_blocked, 'U7: 40 raw creation attempts must hit 429 safety cap' );

// 3f. U8: courseMode error wording says "course" (not "lesson").
$wpdb->count_video_all = $wpdb->count_video_valid = $wpdb->count_video_active = 0;
try {
	CAS_Bunny_Uploader::api( 'uploads', array( 'course' => 34, 'id' => '', 'context' => $ctx_auth['id'], 'title' => '', 'request' => str_repeat( '5', 32 ) ) );
	assert_true( false, 'Empty course title must fail' );
} catch ( RuntimeException $e ) {
	$d = json_decode( $e->getMessage(), true );
	assert_true( 'Enter a course name before uploading.' === $d[1], 'U8: course upload missing title must say course (got: ' . $d[1] . ')' );
}
$ctx_expired_course = array_merge( $ctx_auth, array( 'id' => str_repeat( 'e', 32 ), 'expires' => time() - 10 ) );
$wpdb->jobs_by_id[ $ctx_expired_course['id'] ] = $ctx_expired_course;
try {
	CAS_Bunny_Uploader::api( 'uploads', array( 'course' => 34, 'id' => '', 'context' => $ctx_expired_course['id'], 'title' => 'Hi', 'request' => str_repeat( '6', 32 ) ) );
	assert_true( false, 'Expired course context must fail' );
} catch ( RuntimeException $e ) {
	$d = json_decode( $e->getMessage(), true );
	assert_true( 'Reopen the course before uploading.' === $d[1], 'U8: expired course context must say course (got: ' . $d[1] . ')' );
}
try {
	CAS_Bunny_Uploader::api( 'contexts/(?P<id>[a-f0-9]{32})/selection', array( 'course' => 34, 'id' => $ctx_expired_course['id'], 'selection' => 'keep' ) );
	assert_true( false, 'Expired course selection must fail' );
} catch ( RuntimeException $e ) {
	$d = json_decode( $e->getMessage(), true );
	assert_true( 'Reopen the course before choosing another video.' === $d[1], 'U8: expired course selection must say course (got: ' . $d[1] . ')' );
}

// 4. Item 381: Shared public purge lock helper & immediate unassociated-tracker sync.
$wpdb->lock_log    = array();
$wpdb->lock_return = 1;
$shared_lock       = CAS_Bunny_Inventory::acquire_purge_lock( $t0, 5 );
assert_true( is_array( $shared_lock ) && 'mysql' === $shared_lock['type'], 'Item 381: Public acquire_purge_lock returns mysql lock descriptor' );
assert_true( str_contains( $wpdb->lock_log[0] ?? '', ', 5)' ), 'Item 381: acquire_purge_lock forwards wait seconds' );
CAS_Bunny_Inventory::release_purge_lock( $shared_lock );
assert_true( str_contains( end( $wpdb->lock_log ), 'RELEASE_LOCK' ), 'Item 381: Public release_purge_lock releases MySQL lock' );

$g_now_linked   = '55555555-5555-4555-8555-555555555551';
$g_now_unlinked = '55555555-5555-4555-8555-555555555552';
$GLOBALS['test_options'][ CAS_Bunny_Inventory::OPTION_UNASSOCIATED ] = array( $g_now_linked => $t0 - 3600 );
set_transient( CAS_Bunny_Inventory::TRANSIENT_CACHE, array( 'stale' => true ), 60 );
$wpdb->video_rows = array(
	(object) array(
		'ID' => 501, 'post_type' => 'lesson', 'post_status' => 'publish', 'post_title' => 'Linked Lesson',
		'meta_value' => 'https://iframe.mediadelivery.net/embed/734616/' . $g_now_linked,
		'topic_id' => 500, 'topic_status' => 'publish', 'course_id' => 34, 'course_status' => 'publish', 'course_title' => 'Watercolour Trees',
	),
);
$wpdb->free_rows = $wpdb->content_rows = $wpdb->elementor_rows = $wpdb->option_rows = $wpdb->job_rows = $wpdb->ctx_rows = array();
$synced_tracker  = CAS_Bunny_Inventory::sync_unassociated_tracker_for_guids( array( $g_now_linked, $g_now_unlinked ), $t0 );
assert_true( ! is_wp_error( $synced_tracker ), 'Item 381: sync_unassociated_tracker_for_guids succeeds' );
assert_true( ! isset( $synced_tracker[ $g_now_linked ] ), 'Item 381: Newly linked GUID immediately removed from tracker' );
assert_true( $t0 === (int) ( $synced_tracker[ $g_now_unlinked ] ?? 0 ), 'Item 381: Newly unlinked GUID immediately starts 7-day grace window' );
assert_true( false === get_transient( CAS_Bunny_Inventory::TRANSIENT_CACHE ), 'Item 381: Inventory cache transient immediately cleared' );

// 5. Item 387: Active in-flight library upload job (post_id=0) protected from 7-day purge until Ready;
//    once Ready and still unlinked, normal 7-day grace window applies and Assign action is unlocked.
$g_lib_uploading = '66666666-6666-4666-8666-666666666601';
$g_lib_ready     = '66666666-6666-4666-8666-666666666602';
$all_mock_pages  = array(
	1 => array(
		$make_video( $g_lib_uploading, 'In-Flight Library Clip', 2, 0, 50000000 ),
		$make_video( $g_lib_ready, 'Finished Unlinked Library Clip', 4, 240, 220000000 ),
	),
);
$wpdb->video_rows = $wpdb->free_rows = $wpdb->content_rows = $wpdb->elementor_rows = $wpdb->option_rows = $wpdb->ctx_rows = array();
$wpdb->job_rows   = array(
	(object) array( 'id' => str_repeat( 'a', 32 ), 'video_id' => $g_lib_uploading, 'state' => 'processing', 'target' => 'library', 'course_id' => 0, 'lesson_id' => 0, 'course_title' => null, 'course_status' => null, 'lesson_title' => null ),
	(object) array( 'id' => str_repeat( 'b', 32 ), 'video_id' => $g_lib_ready, 'state' => 'ready', 'target' => 'library', 'course_id' => 0, 'lesson_id' => 0, 'course_title' => null, 'course_status' => null, 'lesson_title' => null ),
);
// Simulate both GUIDs having stale >7d tracker entries to verify in-flight library upload is protected while ready unlinked is eligible!
$GLOBALS['test_options'][ CAS_Bunny_Inventory::OPTION_UNASSOCIATED ] = array(
	$g_lib_uploading => $t0 - ( 9 * DAY_IN_SECONDS ),
	$g_lib_ready     => $t0 - ( 8 * DAY_IN_SECONDS ),
);
$lib_inv = CAS_Bunny_Inventory::build_inventory( array( 'bypass_cache' => true, 'now' => $t0 ) );
assert_true( ! is_wp_error( $lib_inv ), 'Item 387: Library job inventory build succeeds' );
$lib_map = array();
foreach ( $lib_inv['videos'] as $v ) { $lib_map[ $v['guid'] ] = $v; }
assert_true( true === $lib_map[ $g_lib_uploading ]['protected'] && true === $lib_map[ $g_lib_uploading ]['active_job'], 'Item 387: In-flight library upload (post_id=0) must be protected from purge' );
assert_true( null === $lib_map[ $g_lib_uploading ]['estimated_purge_at'], 'Item 387: In-flight library upload must have no purge countdown' );
assert_true( false === $lib_map[ $g_lib_ready ]['protected'] && 'assign' === $lib_map[ $g_lib_ready ]['action_state'], 'Item 387: Ready unlinked library upload follows normal 7-day grace window and allows Assign' );
$lib_dry = cas_bunny_run_purge( true, $t0 );
assert_true( ! is_wp_error( $lib_dry ) && array( $g_lib_ready ) === $lib_dry['candidates'], 'Item 387: Purge sweep protects in-flight library upload and only selects expired unlinked Ready video' );

echo "PASS: server-side Choose existing denial + Bunny inventory classifier, M5/L2/U6/U7/U8 hardening, Item 381 shared lock/tracker sync, Item 387 library upload protection & fail-closed 7-day auto-purge\n";
