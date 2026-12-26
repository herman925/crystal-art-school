<?php
/**
 * Offline unit & integration tests for Item 381 safe Bunny video association controls:
 * - Assign unassociated Ready video -> Lesson (exact Tutor _video meta shape, runtime, purge timer cleared,
 *   cache cleared, audit log, course total duration updated via cas-course-duration.php)
 * - Assign unassociated Ready video -> Course Highlights (requires public_approved === true, preserves cover poster)
 * - Move Lesson A (Course 1) -> Lesson B (Course 2): 1-to-1 unlink on A, duration recalculated on BOTH courses
 * - Replace existing video on target: displaced GUID unlinked + 7-day purge timer started immediately
 * - Disassociate linked video: _video cleared, course duration recalculated, 7-day purge timer started
 * - Authorization: cas_owner allowed (through CAS_Bunny_Uploader::guard_meta), cas_dev allowed,
 *   per-object edit_post enforced on BOTH target AND vacated source, subscriber (403) & unauthenticated (401) denied,
 *   invalid/missing X-WP-Nonce denied (403 rest_cookie_invalid_nonce)
 * - Guards: wrong post_type, trashed/auto-draft target, orphan lesson, non-ready video (status/progress/length/res),
 *   external refs (_cas_free_video_url, post_content, _elementor_data), active _edit_lock,
 *   stale expected_target_guid & expected_source_slots (409), purge lock contention (409), Heartbeat nonce refresh.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DB_NAME', 'unit_test_assoc' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'OBJECT', 'OBJECT' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'CAS_BUNNY_TOKEN_KEY', 'unit-test-assoc-signing-key-never-leak' );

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

class Fake_REST_Request {
	private $headers;
	private $params;
	public function __construct( array $params = array(), array $headers = array() ) {
		$this->params  = $params;
		$this->headers = $headers;
	}
	public function get_header( $name ) {
		foreach ( $this->headers as $k => $v ) {
			if ( 0 === strcasecmp( $k, $name ) ) {
				return $v;
			}
		}
		return '';
	}
	public function get_json_params() { return $this->params; }
	public function get_params() { return $this->params; }
}

function is_wp_error( $v ) { return $v instanceof WP_Error; }
function wp_json_encode( $data ) { return json_encode( $data ); }
function wp_installing() { return false; }
function wp_get_environment_type() { return 'production'; }
function wp_slash( $v ) { return is_array( $v ) ? array_map( 'wp_slash', $v ) : ( is_string( $v ) ? addslashes( $v ) : $v ); }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : ( is_string( $v ) ? stripslashes( $v ) : $v ); }
function maybe_serialize( $data ) { return ( is_array( $data ) || is_object( $data ) ) ? serialize( $data ) : $data; }
function is_serialized( $data ) {
	if ( ! is_string( $data ) ) { return false; }
	$data = trim( $data );
	return 'N;' === $data || (bool) preg_match( '/^(a|O|s|i|d|b):/', $data );
}
function add_action( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['test_actions'][ $hook ][] = $cb; }
function do_action( $hook, ...$args ) {
	$GLOBALS['test_action_log'][] = array( 'hook' => $hook, 'args' => $args );
	foreach ( $GLOBALS['test_actions'][ $hook ] ?? array() as $cb ) {
		$cb( ...$args );
	}
}
function add_filter( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['test_filters'][ $hook ][ $prio ][] = $cb; }
function apply_filters( $hook, $value, ...$args ) {
	$prios = $GLOBALS['test_filters'][ $hook ] ?? array();
	ksort( $prios, SORT_NUMERIC );
	foreach ( $prios as $callbacks ) {
		foreach ( $callbacks as $cb ) {
			$value = $cb( $value, ...$args );
		}
	}
	return $value;
}
function register_rest_route( $ns, $route, $args ) { $GLOBALS['test_rest_routes'][ $ns . $route ] = $args; }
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
function get_option( $k, $default = false ) { return array_key_exists( $k, $GLOBALS['test_options'] ) ? $GLOBALS['test_options'][ $k ] : $default; }
function update_option( $k, $v, $autoload = null ) { $GLOBALS['test_options'][ $k ] = $v; return true; }
function get_transient( $k ) { return $GLOBALS['test_transients'][ $k ] ?? false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['test_transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['test_transients'][ $k ] ); return true; }
function wp_next_scheduled( $hook ) { return $GLOBALS['test_cron'][ $hook ] ?? false; }
function wp_schedule_event( $ts, $rec, $hook ) { $GLOBALS['test_cron'][ $hook ] = $ts; return true; }
function wp_create_nonce( $action ) { return 'valid-nonce-' . $action . '-u' . get_current_user_id(); }
function wp_verify_nonce( $nonce, $action ) { return is_string( $nonce ) && $nonce === wp_create_nonce( $action ) ? 1 : false; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $s ) { return trim( (string) $s ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function clean_post_cache( $id ) { $GLOBALS['test_cache_clears'][] = (int) $id; }
function wp_cache_delete( $id, $group = '' ) { $GLOBALS['test_cache_clears'][] = $group . ':' . (int) $id; return true; }
function wp_cache_get( $id, $group = '' ) { return false; }
function update_meta_cache( $type, $ids ) { return array(); }
function wp_die( $msg = '', $title = '', $args = array() ) {
	throw new RuntimeException( 'WP_DIE:' . ( is_array( $args ) ? (int) ( $args['response'] ?? 500 ) : 500 ) . ':' . $msg );
}
function cas_audit_log( $event, $detail = '' ) {
	$GLOBALS['test_audit'][] = array( 'event' => $event, 'detail' => $detail );
	return true;
}
function cas_video_token_key() { return CAS_BUNNY_TOKEN_KEY; }
function cas_video_sign_url( $url ) {
	return add_query_arg( array( 'token' => 'sig123', 'expires' => 1800000000 ), $url );
}
function get_current_user_id() { return (int) $GLOBALS['test_user']['id']; }
function current_user_can( $cap, ...$args ) {
	$u = $GLOBALS['test_user'];
	if ( ! $u['id'] ) { return false; }
	if ( 'manage_options' === $cap ) { return ! empty( $u['is_admin'] ); }
	if ( 'manage_cas_content' === $cap ) { return ! empty( $u['is_content'] ) || ! empty( $u['is_admin'] ); }
	if ( 'edit_post' === $cap ) {
		$pid = (int) ( $args[0] ?? 0 );
		if ( ! empty( $u['is_admin'] ) ) { return true; }
		if ( isset( $u['denied_posts'][ $pid ] ) ) { return false; }
		return ! empty( $u['is_content'] ) && isset( $GLOBALS['test_posts'][ $pid ] );
	}
	return false;
}
function get_post( $id ) { return $GLOBALS['test_posts'][ (int) $id ] ?? null; }
function get_post_type( $id ) { $p = get_post( $id ); return $p ? $p->post_type : false; }
function get_post_status( $id ) { $p = get_post( $id ); return $p ? $p->post_status : false; }
function get_posts( array $args = array() ) {
	$out = array();
	$pt       = $args['post_type'] ?? 'post';
	$statuses = (array) ( $args['post_status'] ?? array( 'publish' ) );
	foreach ( $GLOBALS['test_posts'] as $p ) {
		if ( $p->post_type !== $pt ) { continue; }
		if ( ! in_array( $p->post_status, $statuses, true ) ) { continue; }
		if ( isset( $args['post_parent'] ) && (int) $p->post_parent !== (int) $args['post_parent'] ) { continue; }
		if ( isset( $args['post_parent__in'] ) && ! in_array( (int) $p->post_parent, array_map( 'intval', (array) $args['post_parent__in'] ), true ) ) { continue; }
		$out[] = $p;
	}
	usort( $out, static function ( $a, $b ) {
		$ma = (int) ( $a->menu_order ?? 0 );
		$mb = (int) ( $b->menu_order ?? 0 );
		return $ma !== $mb ? ( $ma <=> $mb ) : ( (int) $a->ID <=> (int) $b->ID );
	} );
	return $out;
}
function get_post_meta( $id, $key = '', $single = false ) {
	$id = (int) $id;
	$filtered = apply_filters( 'get_post_metadata', null, $id, $key, $single );
	if ( null !== $filtered ) {
		return $single && is_array( $filtered ) ? ( $filtered[0] ?? '' ) : $filtered;
	}
	if ( '' === $key ) {
		return $GLOBALS['test_postmeta'][ $id ] ?? array();
	}
	$exists = isset( $GLOBALS['test_postmeta'][ $id ] ) && array_key_exists( $key, $GLOBALS['test_postmeta'][ $id ] );
	if ( ! $exists ) {
		return $single ? '' : array();
	}
	$val = $GLOBALS['test_postmeta'][ $id ][ $key ];
	return $single ? $val : array( $val );
}
function update_post_meta( $id, $key, $value ) {
	$id    = (int) $id;
	$value = wp_unslash( $value );
	$check = apply_filters( 'update_post_metadata', null, $id, $key, $value, null );
	if ( null !== $check ) { return (bool) $check; }
	$GLOBALS['test_postmeta'][ $id ][ $key ] = $value;
	return true;
}
function delete_post_meta( $id, $key ) {
	$id    = (int) $id;
	$check = apply_filters( 'delete_post_metadata', null, $id, $key, null, null );
	if ( null !== $check ) { return (bool) $check; }
	unset( $GLOBALS['test_postmeta'][ $id ][ $key ] );
	return true;
}

// Secure temp Bunny config file outside ABSPATH.
$cfg_file = tempnam( sys_get_temp_dir(), 'cas_bunny_assoc_cfg_' );
chmod( $cfg_file, 0600 );
file_put_contents( $cfg_file, "<?php return array('enabled'=>true,'library_id'=>'734616','library_key'=>'secret-bunny-key-assoc-test');\n" );
register_shutdown_function( static function () use ( $cfg_file ) { @unlink( $cfg_file ); } );
define( 'CAS_BUNNY_UPLOAD_CONFIG', $cfg_file );

/**
 * In-memory WPDB backed directly by $GLOBALS['test_posts'] and $GLOBALS['test_postmeta']
 * so CAS_Bunny_Inventory::collect_wp_references(), CAS_Bunny_Uploader::lesson_course(),
 * CAS_Bunny_Association::build_catalog(), and lock queries reflect live mutations automatically.
 */
class Assoc_Fake_WPDB {
	public $prefix      = 'cas_';
	public $posts       = 'cas_posts';
	public $postmeta    = 'cas_postmeta';
	public $options     = 'cas_options';
	public $last_error  = '';
	public $lock_return = 1;
	public $lock_log    = array();
	public $jobs_by_id  = array();
	public $count_video_all    = 0;
	public $count_video_valid  = 0;
	public $count_video_active = 0;
	public $active_video_rows  = array();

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
		if ( str_contains( $sql, 'SHOW TABLES LIKE' ) ) { return null; }
		if ( str_contains( $sql, 'SELECT id FROM' ) && str_contains( $sql, 'request_key=' ) ) {
			if ( preg_match( "/request_key='([^']+)'/", $sql, $m ) ) {
				foreach ( $this->jobs_by_id as $jid => $jrow ) {
					if ( ( $jrow['request_key'] ?? '' ) === $m[1] ) { return $jid; }
				}
			}
			return null;
		}
		if ( str_contains( $sql, 'SELECT COUNT(*)' ) ) {
			if ( str_contains( $sql, "state IN ('creating','uploading','processing')" ) ) { return $this->count_video_active; }
			if ( str_contains( $sql, "state NOT IN ('failed','cancelled')" ) ) { return $this->count_video_valid; }
			return $this->count_video_all;
		}
		if ( str_contains( $sql, 'GET_LOCK' ) ) {
			$this->lock_log[] = $sql;
			if ( str_contains( $sql, 'cas-bunny-purge-' ) ) {
				return $this->lock_return;
			}
			return 1;
		}
		if ( str_contains( $sql, 'RELEASE_LOCK' ) ) {
			$this->lock_log[] = $sql;
			return 1;
		}
		// CAS_Bunny_Uploader::lesson_course() query
		if ( preg_match( '/WHERE l\.ID=(\d+)/', $sql, $m ) ) {
			$lid    = (int) $m[1];
			$lesson = $GLOBALS['test_posts'][ $lid ] ?? null;
			if ( ! $lesson || 'lesson' !== $lesson->post_type || 'trash' === $lesson->post_status ) { return 0; }
			$topic = $GLOBALS['test_posts'][ (int) $lesson->post_parent ] ?? null;
			if ( ! $topic || 'topics' !== $topic->post_type || 'trash' === $topic->post_status ) { return 0; }
			$course = $GLOBALS['test_posts'][ (int) $topic->post_parent ] ?? null;
			if ( ! $course || 'courses' !== $course->post_type || 'trash' === $course->post_status ) { return 0; }
			return (int) $course->ID;
		}
		return null;
	}
	public function get_row( $sql, $output = OBJECT ) {
		if ( preg_match( "/WHERE id='([a-f0-9]{32})'/", $sql, $m ) ) {
			return $this->jobs_by_id[ $m[1] ] ?? null;
		}
		return null;
	}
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
			return 1;
		}
		if ( preg_match( "/SET state='cancelled' WHERE id='([a-f0-9]{32})'/", $sql, $m ) && isset( $this->jobs_by_id[ $m[1] ] ) ) {
			if ( in_array( $this->jobs_by_id[ $m[1] ]['state'], array( 'creating', 'uploading', 'processing', 'failed', 'unknown' ), true ) ) {
				$this->jobs_by_id[ $m[1] ]['state'] = 'cancelled';
				return 1;
			}
			return 0;
		}
		if ( preg_match( "/SET state='([^']+)',data='(.*)' WHERE id='([a-f0-9]{32})'/s", $sql, $m ) && isset( $this->jobs_by_id[ $m[3] ] ) ) {
			if ( ! in_array( $this->jobs_by_id[ $m[3] ]['state'], array( 'cancelled', 'unknown' ), true ) ) {
				$this->jobs_by_id[ $m[3] ]['state'] = $m[1];
				$this->jobs_by_id[ $m[3] ]['data']  = stripslashes( $m[2] );
				return 1;
			}
			return 0;
		}
		return 1;
	}
	public function get_col( $sql ) {
		if ( preg_match( "/WHERE post_id = (\d+) AND meta_key = '_video'/", $sql, $m ) ) {
			$pid = (int) $m[1];
			if ( isset( $GLOBALS['test_postmeta'][ $pid ]['_video'] ) ) {
				return array( maybe_serialize( $GLOBALS['test_postmeta'][ $pid ]['_video'] ) );
			}
			return array();
		}
		return array();
	}
	public function get_results( $sql, $output = OBJECT ) {
		if ( str_contains( $sql, 'SELECT target,course_id,lesson_id,state,data FROM' ) ) {
			return $this->active_video_rows;
		}
		$rows = array();
		// 1. _video scan for collect_wp_references()
		if ( str_contains( $sql, "pm.meta_key = '_video'" ) && str_contains( $sql, 'LEFT JOIN' ) ) {
			foreach ( $GLOBALS['test_postmeta'] as $pid => $meta ) {
				if ( ! isset( $meta['_video'] ) || ! isset( $GLOBALS['test_posts'][ $pid ] ) ) { continue; }
				$p = $GLOBALS['test_posts'][ $pid ];
				if ( 'revision' === $p->post_type ) { continue; }
				$topic  = 'lesson' === $p->post_type ? ( $GLOBALS['test_posts'][ (int) $p->post_parent ] ?? null ) : null;
				$course = ( $topic && 'topics' === $topic->post_type ) ? ( $GLOBALS['test_posts'][ (int) $topic->post_parent ] ?? null ) : null;
				$rows[] = (object) array(
					'ID'            => (int) $p->ID,
					'post_type'     => $p->post_type,
					'post_status'   => $p->post_status,
					'post_title'    => $p->post_title,
					'meta_value'    => maybe_serialize( $meta['_video'] ),
					'topic_id'      => $topic ? (int) $topic->ID : null,
					'topic_status'  => $topic ? $topic->post_status : null,
					'course_id'     => $course ? (int) $course->ID : null,
					'course_status' => $course ? $course->post_status : null,
					'course_title'  => $course ? $course->post_title : null,
				);
			}
			return $rows;
		}
		// 2. _cas_free_video_url scan
		if ( str_contains( $sql, "pm.meta_key = '_cas_free_video_url'" ) ) {
			foreach ( $GLOBALS['test_postmeta'] as $pid => $meta ) {
				if ( ! isset( $meta['_cas_free_video_url'] ) || ! isset( $GLOBALS['test_posts'][ $pid ] ) ) { continue; }
				$p      = $GLOBALS['test_posts'][ $pid ];
				$rows[] = (object) array(
					'ID' => (int) $p->ID, 'post_type' => $p->post_type, 'post_status' => $p->post_status,
					'post_title' => $p->post_title, 'meta_value' => (string) $meta['_cas_free_video_url'],
				);
			}
			return $rows;
		}
		// 3. post_content scan
		if ( str_contains( $sql, 'post_content LIKE' ) ) {
			foreach ( $GLOBALS['test_posts'] as $p ) {
				if ( 'revision' === $p->post_type || empty( $p->post_content ) ) { continue; }
				$rows[] = (object) array(
					'ID' => (int) $p->ID, 'post_type' => $p->post_type, 'post_status' => $p->post_status,
					'post_title' => $p->post_title, 'post_content' => (string) $p->post_content,
				);
			}
			return $rows;
		}
		// 4. _elementor_data scan
		if ( str_contains( $sql, "pm.meta_key = '_elementor_data'" ) ) {
			foreach ( $GLOBALS['test_postmeta'] as $pid => $meta ) {
				if ( ! isset( $meta['_elementor_data'] ) || ! isset( $GLOBALS['test_posts'][ $pid ] ) ) { continue; }
				$p      = $GLOBALS['test_posts'][ $pid ];
				$rows[] = (object) array(
					'ID' => (int) $p->ID, 'post_type' => $p->post_type, 'post_status' => $p->post_status,
					'post_title' => $p->post_title, 'meta_value' => (string) $meta['_elementor_data'],
				);
			}
			return $rows;
		}
		// 5. Catalog queries (courses / topics / lessons / batch _video)
		if ( str_contains( $sql, "WHERE post_type = 'courses'" ) ) {
			foreach ( $GLOBALS['test_posts'] as $p ) {
				if ( 'courses' === $p->post_type && in_array( $p->post_status, array( 'publish', 'draft', 'pending', 'private', 'future' ), true ) ) {
					$rows[] = $p;
				}
			}
			return $rows;
		}
		if ( str_contains( $sql, "WHERE post_type = 'topics'" ) ) {
			foreach ( $GLOBALS['test_posts'] as $p ) {
				if ( 'topics' === $p->post_type && ! in_array( $p->post_status, array( 'trash', 'auto-draft' ), true ) ) {
					$rows[] = $p;
				}
			}
			return $rows;
		}
		if ( str_contains( $sql, "WHERE post_type = 'lesson'" ) ) {
			foreach ( $GLOBALS['test_posts'] as $p ) {
				if ( 'lesson' === $p->post_type && in_array( $p->post_status, array( 'publish', 'draft', 'pending', 'private', 'future' ), true ) ) {
					$rows[] = $p;
				}
			}
			return $rows;
		}
		if ( str_contains( $sql, "WHERE meta_key = '_video'" ) && str_contains( $sql, 'post_id IN' ) ) {
			foreach ( $GLOBALS['test_postmeta'] as $pid => $meta ) {
				if ( isset( $meta['_video'] ) ) {
					$rows[] = (object) array( 'post_id' => $pid, 'meta_value' => maybe_serialize( $meta['_video'] ) );
				}
			}
			return $rows;
		}
		return array();
	}
}

$GLOBALS['test_actions']      = array();
$GLOBALS['test_action_log']   = array();
$GLOBALS['test_filters']      = array();
$GLOBALS['test_rest_routes']  = array();
$GLOBALS['test_options']      = array();
$GLOBALS['test_transients']   = array();
$GLOBALS['test_cron']         = array();
$GLOBALS['test_audit']        = array();
$GLOBALS['test_cache_clears'] = array();
$GLOBALS['test_user']         = array( 'id' => 10, 'is_admin' => false, 'is_content' => true, 'denied_posts' => array() );
$GLOBALS['test_posts']        = array();
$GLOBALS['test_postmeta']     = array();

$wpdb = new Assoc_Fake_WPDB();

require __DIR__ . '/../wp-content/plugins/cas-bunny-uploader/includes.php';
require __DIR__ . '/../wp-content/plugins/cas-bunny-uploader/inventory.php';
require __DIR__ . '/../wp-content/plugins/cas-bunny-uploader/dashboard.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-course-duration.php';

// Boot uploader (including guard_meta!) and dashboard.
CAS_Bunny_Uploader::boot();
CAS_Bunny_Dashboard::boot();
CAS_Bunny_Dashboard::register_routes();

function assert_true( $cond, $msg ) {
	if ( ! $cond ) {
		throw new RuntimeException( 'FAIL: ' . $msg );
	}
}

// Seed courses, topics, lessons, and non-Tutor posts.
$GLOBALS['test_posts'] = array(
	34  => (object) array( 'ID' => 34, 'post_type' => 'courses', 'post_status' => 'publish', 'post_parent' => 0, 'post_title' => 'Watercolour Trees', 'post_content' => '', 'menu_order' => 0 ),
	35  => (object) array( 'ID' => 35, 'post_type' => 'courses', 'post_status' => 'publish', 'post_parent' => 0, 'post_title' => 'Autumn Landscapes', 'post_content' => '', 'menu_order' => 0 ),
	36  => (object) array( 'ID' => 36, 'post_type' => 'courses', 'post_status' => 'trash', 'post_parent' => 0, 'post_title' => 'Trashed Course', 'post_content' => '', 'menu_order' => 0 ),
	37  => (object) array( 'ID' => 37, 'post_type' => 'courses', 'post_status' => 'auto-draft', 'post_parent' => 0, 'post_title' => 'Auto Draft Course', 'post_content' => '', 'menu_order' => 0 ),
	201 => (object) array( 'ID' => 201, 'post_type' => 'topics', 'post_status' => 'publish', 'post_parent' => 34, 'post_title' => 'Foundations', 'post_content' => '', 'menu_order' => 1 ),
	202 => (object) array( 'ID' => 202, 'post_type' => 'topics', 'post_status' => 'publish', 'post_parent' => 35, 'post_title' => 'Skies', 'post_content' => '', 'menu_order' => 1 ),
	101 => (object) array( 'ID' => 101, 'post_type' => 'lesson', 'post_status' => 'publish', 'post_parent' => 201, 'post_title' => 'Lesson A', 'post_content' => '', 'menu_order' => 1 ),
	102 => (object) array( 'ID' => 102, 'post_type' => 'lesson', 'post_status' => 'publish', 'post_parent' => 202, 'post_title' => 'Lesson B', 'post_content' => '', 'menu_order' => 1 ),
	103 => (object) array( 'ID' => 103, 'post_type' => 'lesson', 'post_status' => 'trash', 'post_parent' => 201, 'post_title' => 'Trashed Lesson', 'post_content' => '', 'menu_order' => 2 ),
	104 => (object) array( 'ID' => 104, 'post_type' => 'lesson', 'post_status' => 'publish', 'post_parent' => 9999, 'post_title' => 'Orphan Lesson', 'post_content' => '', 'menu_order' => 3 ),
	401 => (object) array( 'ID' => 401, 'post_type' => 'cas_free_video', 'post_status' => 'publish', 'post_parent' => 0, 'post_title' => 'Free Tip', 'post_content' => '', 'menu_order' => 0 ),
	402 => (object) array( 'ID' => 402, 'post_type' => 'page', 'post_status' => 'publish', 'post_parent' => 0, 'post_title' => 'Public Page', 'post_content' => '', 'menu_order' => 0 ),
	403 => (object) array( 'ID' => 403, 'post_type' => 'page', 'post_status' => 'publish', 'post_parent' => 0, 'post_title' => 'Elementor Page', 'post_content' => '', 'menu_order' => 0 ),
);

$g_unassoc = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa1';
$g_hl      = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa2';
$g_old     = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa3';
$g_proc    = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa4';
$g_ext1    = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa5';
$g_ext2    = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa6';
$g_ext3    = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa7';

$remote_videos = array(
	$g_unassoc => array( 'guid' => $g_unassoc, 'videoLibraryId' => 734616, 'title' => 'Trees Demo', 'status' => 4, 'encodeProgress' => 100, 'length' => 3725, 'availableResolutions' => '720p,1080p', 'outputCodecs' => null ),
	$g_hl      => array( 'guid' => $g_hl, 'videoLibraryId' => 734616, 'title' => 'Course Trailer', 'status' => 4, 'encodeProgress' => 100, 'length' => 95, 'availableResolutions' => '720p,1080p', 'outputCodecs' => 'x264' ),
	$g_old     => array( 'guid' => $g_old, 'videoLibraryId' => 734616, 'title' => 'Old Lesson Film', 'status' => 4, 'encodeProgress' => 100, 'length' => 600, 'availableResolutions' => '720p', 'outputCodecs' => null ),
	$g_proc    => array( 'guid' => $g_proc, 'videoLibraryId' => 734616, 'title' => 'Half Encoded', 'status' => 3, 'encodeProgress' => 65, 'length' => 120, 'availableResolutions' => '720p', 'outputCodecs' => null ),
	$g_ext1    => array( 'guid' => $g_ext1, 'videoLibraryId' => 734616, 'title' => 'Free Video Film', 'status' => 4, 'encodeProgress' => 100, 'length' => 180, 'availableResolutions' => '720p', 'outputCodecs' => null ),
	$g_ext2    => array( 'guid' => $g_ext2, 'videoLibraryId' => 734616, 'title' => 'Content Embed Film', 'status' => 4, 'encodeProgress' => 100, 'length' => 180, 'availableResolutions' => '720p', 'outputCodecs' => null ),
	$g_ext3    => array( 'guid' => $g_ext3, 'videoLibraryId' => 734616, 'title' => 'Elementor Film', 'status' => 4, 'encodeProgress' => 100, 'length' => 180, 'availableResolutions' => '720p', 'outputCodecs' => null ),
);

add_filter( 'cas_bunny_inventory_http', static function ( $prev, $method, $path, $query ) use ( &$remote_videos ) {
	if ( 'GET' === $method && '' !== $path ) {
		$g = ltrim( $path, '/' );
		if ( isset( $remote_videos[ $g ] ) ) {
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $remote_videos[ $g ] ) );
		}
		return array( 'response' => array( 'code' => 404 ), 'body' => '{}' );
	}
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => json_encode( array( 'totalItems' => count( $remote_videos ), 'items' => array_values( $remote_videos ) ) ),
	);
}, 10, 4 );

$t0 = strtotime( '2026-12-26 12:00:00 UTC' );

// =========================================================================
// 1. REST permission & authentication checks (cas_owner, cas_dev, subscriber, unauthenticated, bad nonce)
// =========================================================================
assert_true( isset( $GLOBALS['test_rest_routes']['cas-bunny/v1/associate'] ), 'POST /cas-bunny/v1/associate route registered' );
assert_true( isset( $GLOBALS['test_rest_routes']['cas-bunny/v1/inventory'] ), 'GET /cas-bunny/v1/inventory route registered' );

// Unauthenticated -> 401
$GLOBALS['test_user'] = array( 'id' => 0, 'is_admin' => false, 'is_content' => false, 'denied_posts' => array() );
$perm_unauth          = CAS_Bunny_Dashboard::rest_permission( new Fake_REST_Request( array(), array( 'X-WP-Nonce' => 'anything' ) ) );
assert_true( is_wp_error( $perm_unauth ) && 401 === (int) $perm_unauth->get_error_data()['status'], 'Unauthenticated caller denied with 401' );

// Subscriber -> 403
$GLOBALS['test_user'] = array( 'id' => 99, 'is_admin' => false, 'is_content' => false, 'denied_posts' => array() );
$perm_sub             = CAS_Bunny_Dashboard::rest_permission( new Fake_REST_Request( array(), array( 'X-WP-Nonce' => wp_create_nonce( 'wp_rest' ) ) ) );
assert_true( is_wp_error( $perm_sub ) && 403 === (int) $perm_sub->get_error_data()['status'], 'Subscriber denied with 403' );

// Invalid nonce for cas_owner -> 403 rest_cookie_invalid_nonce
$GLOBALS['test_user'] = array( 'id' => 10, 'is_admin' => false, 'is_content' => true, 'denied_posts' => array() );
$perm_bad_nonce       = CAS_Bunny_Dashboard::rest_permission( new Fake_REST_Request( array(), array( 'X-WP-Nonce' => 'stale-nonce' ) ) );
assert_true( is_wp_error( $perm_bad_nonce ) && 'rest_cookie_invalid_nonce' === $perm_bad_nonce->get_error_code() && 403 === (int) $perm_bad_nonce->get_error_data()['status'], 'Invalid nonce denied with 403 rest_cookie_invalid_nonce' );

// Valid cas_owner -> true
$perm_owner = CAS_Bunny_Dashboard::rest_permission( new Fake_REST_Request( array(), array( 'X-WP-Nonce' => wp_create_nonce( 'wp_rest' ) ) ) );
assert_true( true === $perm_owner, 'cas_owner with valid nonce allowed' );

// Valid cas_dev (admin) -> true
$GLOBALS['test_user'] = array( 'id' => 1, 'is_admin' => true, 'is_content' => false, 'denied_posts' => array() );
$perm_admin           = CAS_Bunny_Dashboard::rest_permission( new Fake_REST_Request( array(), array( 'X-WP-Nonce' => wp_create_nonce( 'wp_rest' ) ) ) );
assert_true( true === $perm_admin, 'cas_dev (manage_options) with valid nonce allowed' );

// Switch back to cas_owner (non-admin!) to prove CAS_Bunny_Uploader::guard_meta allows scoped dashboard updates.
$GLOBALS['test_user'] = array( 'id' => 10, 'is_admin' => false, 'is_content' => true, 'denied_posts' => array() );

// =========================================================================
// 2. Assign unassociated Ready video -> Lesson A (Course 34)
// =========================================================================
$GLOBALS['test_options'][ CAS_Bunny_Inventory::OPTION_UNASSOCIATED ] = array( $g_unassoc => $t0 - 86400 );
set_transient( CAS_Bunny_Inventory::TRANSIENT_CACHE, array( 'cached' => true ), 60 );
$GLOBALS['test_audit'] = array();

$res_assign = CAS_Bunny_Association::execute(
	array(
		'guid'                  => $g_unassoc,
		'mode'                  => 'lesson',
		'target_post_id'        => 101,
		'public_approved'       => false,
		'expected_target_guid'  => '',
		'expected_source_slots' => array(),
	),
	$t0
);
assert_true( ! is_wp_error( $res_assign ) && true === $res_assign['ok'], 'cas_owner assigns unassociated Ready video to Lesson A cleanly through guard_meta' );
assert_true( 'assign' === $res_assign['action'], 'Action recorded as assign' );

$meta_101 = get_post_meta( 101, '_video', true );
assert_true( is_array( $meta_101 ) && 'embedded' === $meta_101['source'], 'Lesson _video has exact embedded source' );
assert_true( str_contains( $meta_101['source_embedded'], 'https://iframe.mediadelivery.net/embed/734616/' . $g_unassoc . '?autoplay=false&amp;preload=false' ), 'Lesson _video has exact canonical Bunny embed iframe' );
assert_true( array( 'hours' => 1, 'minutes' => 2, 'seconds' => 5 ) === $meta_101['runtime'], 'Runtime derived accurately from Bunny length 3725s (1:02:05)' );
assert_true( 3725 === cas_course_total_seconds( 34 ), 'Course 34 total duration updated to 3725s' );
assert_true( array( 'hours' => 1, 'minutes' => 2, 'seconds' => 5 ) === get_post_meta( 34, '_course_duration', true ), 'Course 34 _course_duration meta reflects 1h 2m 5s' );
assert_true( ! isset( get_option( CAS_Bunny_Inventory::OPTION_UNASSOCIATED )[ $g_unassoc ] ), 'Newly linked GUID removed from cas_bunny_unassociated_since immediately' );
assert_true( false === get_transient( CAS_Bunny_Inventory::TRANSIENT_CACHE ), 'cas_bunny_inventory_cache_v1 deleted immediately' );
assert_true( 1 === count( $GLOBALS['test_audit'] ) && 'bunny_video_assigned' === $GLOBALS['test_audit'][0]['event'], 'Audit log recorded bunny_video_assigned' );
assert_true( ! str_contains( $GLOBALS['test_audit'][0]['detail'], '@' ) && ! str_contains( $GLOBALS['test_audit'][0]['detail'], 'secret' ), 'Audit log contains zero emails or secrets' );

// =========================================================================
// 3. Assign unassociated Ready video -> Course Highlights (requires public_approved === true, preserves cover poster)
// =========================================================================
$GLOBALS['test_postmeta'][34]['_video'] = array( 'poster' => 777 );
$res_hl_no_consent = CAS_Bunny_Association::execute(
	array(
		'guid'                  => $g_hl,
		'mode'                  => 'highlights',
		'target_post_id'        => 34,
		'public_approved'       => false,
		'expected_target_guid'  => '',
		'expected_source_slots' => array(),
	),
	$t0
);
assert_true( is_wp_error( $res_hl_no_consent ) && 'cas_bunny_public_approval_required' === $res_hl_no_consent->get_error_code(), 'Course Highlights rejected without public_approved === true' );

$res_hl_ok = CAS_Bunny_Association::execute(
	array(
		'guid'                  => $g_hl,
		'mode'                  => 'highlights',
		'target_post_id'        => 34,
		'public_approved'       => true,
		'expected_target_guid'  => '',
		'expected_source_slots' => array(),
	),
	$t0
);
assert_true( ! is_wp_error( $res_hl_ok ) && true === $res_hl_ok['ok'], 'Course Highlights succeeds with public_approved === true' );
$meta_34 = get_post_meta( 34, '_video', true );
assert_true( 777 === (int) ( $meta_34['poster'] ?? 0 ), 'Existing Course Highlights cover poster preserved when assigning Highlights video' );
assert_true( array( 'hours' => 0, 'minutes' => 1, 'seconds' => 35 ) === $meta_34['runtime'], 'Course Highlights runtime set to 0:01:35' );

// =========================================================================
// 4. Move Lesson A (Course 34) -> Lesson B (Course 35) while replacing $g_old on Lesson B!
//    Verifies 1-to-1 unlink on A, duration recalculated on BOTH Course 34 & Course 35,
//    and displaced $g_old immediately starts 7-day purge timer!
// =========================================================================
$GLOBALS['test_postmeta'][102]['_video'] = CAS_Bunny_Uploader::build_video_meta( $g_old, 600 );
assert_true( 600 === cas_course_total_seconds( 35 ), 'Pre-condition: Course 35 duration is 600s' );
$GLOBALS['test_audit'] = array();

$res_move = CAS_Bunny_Association::execute(
	array(
		'guid'                  => $g_unassoc,
		'mode'                  => 'lesson',
		'target_post_id'        => 102,
		'public_approved'       => false,
		'expected_target_guid'  => $g_old,
		'expected_source_slots' => array( 'lesson:101' ),
	),
	$t0 + 100
);
assert_true( ! is_wp_error( $res_move ) && true === $res_move['ok'], 'Move + replace Lesson A -> Lesson B succeeds' );
assert_true( '' === get_post_meta( 101, '_video', true ), '1-to-1 enforcement: Lesson A _video cleared' );
assert_true( $g_unassoc === CAS_Bunny_Uploader::reference( get_post_meta( 102, '_video', true ) )['video'], 'Lesson B now holds moved video' );
assert_true( 0 === cas_course_total_seconds( 34 ), 'Vacated Course 34 duration recalculated to 0s' );
assert_true( 3725 === cas_course_total_seconds( 35 ), 'Target Course 35 duration recalculated to 3725s' );
assert_true( array( 34 => 0, 35 => 3725 ) === $res_move['course_durations'], 'Response reports recalculated durations for BOTH courses' );
assert_true( $g_old === $res_move['displaced_guid'], 'Response names displaced GUID' );
assert_true( ( $t0 + 100 ) === (int) ( get_option( CAS_Bunny_Inventory::OPTION_UNASSOCIATED )[ $g_old ] ?? 0 ), 'Displaced video immediately starts 7-day purge timer' );
assert_true( str_contains( $GLOBALS['test_audit'][0]['detail'], 'vacated=lesson:101' ) && str_contains( $GLOBALS['test_audit'][0]['detail'], 'displaced=' . $g_old ), 'Audit log records both vacated slot and displaced GUID' );

// =========================================================================
// 5. Disassociate linked video (Lesson B -> unlinked)
// =========================================================================
$GLOBALS['test_audit'] = array();
$res_unlink = CAS_Bunny_Association::execute(
	array(
		'guid'                  => $g_unassoc,
		'mode'                  => 'disassociate',
		'target_post_id'        => 0,
		'expected_source_slots' => array( 'lesson:102' ),
	),
	$t0 + 200
);
assert_true( ! is_wp_error( $res_unlink ) && 'disassociate' === $res_unlink['action'], 'Disassociate succeeds' );
assert_true( '' === get_post_meta( 102, '_video', true ), 'Lesson B _video cleared on disassociate' );
assert_true( 0 === cas_course_total_seconds( 35 ), 'Course 35 duration recalculated to 0s after disassociate' );
assert_true( ( $t0 + 200 ) === (int) ( get_option( CAS_Bunny_Inventory::OPTION_UNASSOCIATED )[ $g_unassoc ] ?? 0 ), 'Unlinked video immediately starts 7-day purge timer' );
assert_true( 'bunny_video_disassociated' === $GLOBALS['test_audit'][0]['event'], 'Audit log records bunny_video_disassociated' );

// =========================================================================
// 6. Per-object edit_post checks on target AND vacated source
// =========================================================================
$GLOBALS['test_postmeta'][101]['_video'] = CAS_Bunny_Uploader::build_video_meta( $g_unassoc, 3725 );
// Deny edit_post on target lesson 102
$GLOBALS['test_user']['denied_posts'] = array( 102 => true );
$err_no_target_cap = CAS_Bunny_Association::execute(
	array( 'guid' => $g_unassoc, 'mode' => 'lesson', 'target_post_id' => 102, 'expected_target_guid' => '', 'expected_source_slots' => array( 'lesson:101' ) ),
	$t0
);
assert_true( is_wp_error( $err_no_target_cap ) && 403 === (int) $err_no_target_cap->get_error_data()['status'], 'Denied 403 when lacking edit_post on target' );

// Deny edit_post on vacated source lesson 101
$GLOBALS['test_user']['denied_posts'] = array( 101 => true );
$err_no_source_cap = CAS_Bunny_Association::execute(
	array( 'guid' => $g_unassoc, 'mode' => 'lesson', 'target_post_id' => 102, 'expected_target_guid' => '', 'expected_source_slots' => array( 'lesson:101' ) ),
	$t0
);
assert_true( is_wp_error( $err_no_source_cap ) && 403 === (int) $err_no_source_cap->get_error_data()['status'], 'Denied 403 when lacking edit_post on vacated source' );
$GLOBALS['test_user']['denied_posts'] = array();

// =========================================================================
// 7. Target validation guards (wrong post_type, trash, auto-draft, orphan lesson)
// =========================================================================
$err_wrong_type = CAS_Bunny_Association::execute(
	array( 'guid' => $g_unassoc, 'mode' => 'lesson', 'target_post_id' => 34, 'expected_target_guid' => '', 'expected_source_slots' => array( 'lesson:101' ) ),
	$t0
);
assert_true( is_wp_error( $err_wrong_type ) && 400 === (int) $err_wrong_type->get_error_data()['status'], 'Wrong post_type (courses for lesson mode) rejected 400' );

$err_trash = CAS_Bunny_Association::execute(
	array( 'guid' => $g_unassoc, 'mode' => 'lesson', 'target_post_id' => 103, 'expected_target_guid' => '', 'expected_source_slots' => array( 'lesson:101' ) ),
	$t0
);
assert_true( is_wp_error( $err_trash ) && 400 === (int) $err_trash->get_error_data()['status'], 'Trashed lesson target rejected 400' );

$err_autodraft = CAS_Bunny_Association::execute(
	array( 'guid' => $g_unassoc, 'mode' => 'highlights', 'target_post_id' => 37, 'public_approved' => true, 'expected_target_guid' => '', 'expected_source_slots' => array( 'lesson:101' ) ),
	$t0
);
assert_true( is_wp_error( $err_autodraft ) && 400 === (int) $err_autodraft->get_error_data()['status'], 'Auto-draft course target rejected 400' );

$err_orphan = CAS_Bunny_Association::execute(
	array( 'guid' => $g_unassoc, 'mode' => 'lesson', 'target_post_id' => 104, 'expected_target_guid' => '', 'expected_source_slots' => array( 'lesson:101' ) ),
	$t0
);
assert_true( is_wp_error( $err_orphan ) && 'cas_bunny_orphan_lesson' === $err_orphan->get_error_code(), 'Orphan lesson without valid topic/course rejected 400' );

// =========================================================================
// 8. Ready-only gate (non-ready video refused 409)
// =========================================================================
$err_not_ready = CAS_Bunny_Association::execute(
	array( 'guid' => $g_proc, 'mode' => 'lesson', 'target_post_id' => 102, 'expected_target_guid' => '', 'expected_source_slots' => array() ),
	$t0
);
assert_true( is_wp_error( $err_not_ready ) && 409 === (int) $err_not_ready->get_error_data()['status'] && 'cas_bunny_video_not_ready' === $err_not_ready->get_error_code(), 'Non-ready video refused with 409' );

// =========================================================================
// 9. External reference protection (_cas_free_video_url, post_content, _elementor_data -> 409)
// =========================================================================
$GLOBALS['test_postmeta'][401]['_cas_free_video_url'] = 'https://iframe.mediadelivery.net/embed/734616/' . $g_ext1;
$err_ext1 = CAS_Bunny_Association::execute(
	array( 'guid' => $g_ext1, 'mode' => 'lesson', 'target_post_id' => 102, 'expected_target_guid' => '', 'expected_source_slots' => array() ),
	$t0
);
assert_true( is_wp_error( $err_ext1 ) && 409 === (int) $err_ext1->get_error_data()['status'] && 'cas_bunny_external_reference' === $err_ext1->get_error_code(), '_cas_free_video_url reference refused 409' );

$GLOBALS['test_posts'][402]->post_content = '<iframe src="https://iframe.mediadelivery.net/embed/734616/' . $g_ext2 . '"></iframe>';
$err_ext2 = CAS_Bunny_Association::execute(
	array( 'guid' => $g_ext2, 'mode' => 'lesson', 'target_post_id' => 102, 'expected_target_guid' => '', 'expected_source_slots' => array() ),
	$t0
);
assert_true( is_wp_error( $err_ext2 ) && 409 === (int) $err_ext2->get_error_data()['status'] && 'cas_bunny_external_reference' === $err_ext2->get_error_code(), 'post_content reference refused 409' );

$GLOBALS['test_postmeta'][403]['_elementor_data'] = '[{"widget":"video","url":"https://iframe.mediadelivery.net/embed/734616/' . $g_ext3 . '"}]';
$err_ext3 = CAS_Bunny_Association::execute(
	array( 'guid' => $g_ext3, 'mode' => 'disassociate', 'target_post_id' => 0, 'expected_source_slots' => array() ),
	$t0
);
assert_true( is_wp_error( $err_ext3 ) && 409 === (int) $err_ext3->get_error_data()['status'] && 'cas_bunny_external_reference' === $err_ext3->get_error_code(), '_elementor_data reference refused 409' );

// =========================================================================
// 10. Edit-lock guard (_edit_lock held by another user -> 409; self or expired allowed)
// =========================================================================
$GLOBALS['test_postmeta'][35]['_edit_lock'] = ( $t0 - 10 ) . ':1'; // user 1 editing Course 35
$err_locked = CAS_Bunny_Association::execute(
	array( 'guid' => $g_unassoc, 'mode' => 'lesson', 'target_post_id' => 102, 'expected_target_guid' => '', 'expected_source_slots' => array( 'lesson:101' ) ),
	$t0
);
assert_true( is_wp_error( $err_locked ) && 409 === (int) $err_locked->get_error_data()['status'] && 'cas_bunny_edit_locked' === $err_locked->get_error_code(), 'Active _edit_lock by another user refused 409' );
unset( $GLOBALS['test_postmeta'][35]['_edit_lock'] );

// =========================================================================
// 11. Optimistic concurrency guards (stale expected_source_slots & stale expected_target_guid -> 409)
// =========================================================================
$err_stale_src = CAS_Bunny_Association::execute(
	array( 'guid' => $g_unassoc, 'mode' => 'lesson', 'target_post_id' => 102, 'expected_target_guid' => '', 'expected_source_slots' => array() ),
	$t0
);
assert_true( is_wp_error( $err_stale_src ) && 409 === (int) $err_stale_src->get_error_data()['status'] && ! empty( $err_stale_src->get_error_data()['refresh_required'] ), 'Stale expected_source_slots rejected 409 with refresh_required' );

$err_stale_dst = CAS_Bunny_Association::execute(
	array( 'guid' => $g_unassoc, 'mode' => 'lesson', 'target_post_id' => 102, 'expected_target_guid' => $g_old, 'expected_source_slots' => array( 'lesson:101' ) ),
	$t0
);
assert_true( is_wp_error( $err_stale_dst ) && 409 === (int) $err_stale_dst->get_error_data()['status'] && ! empty( $err_stale_dst->get_error_data()['refresh_required'] ), 'Stale expected_target_guid rejected 409 with refresh_required' );

// =========================================================================
// 12. Shared MySQL purge lock contention (GET_LOCK returns 0 -> 409 busy)
// =========================================================================
$wpdb->lock_return = 0;
$err_busy = CAS_Bunny_Association::execute(
	array( 'guid' => $g_unassoc, 'mode' => 'lesson', 'target_post_id' => 102, 'expected_target_guid' => '', 'expected_source_slots' => array( 'lesson:101' ) ),
	$t0
);
assert_true( is_wp_error( $err_busy ) && 409 === (int) $err_busy->get_error_data()['status'] && 'cas_bunny_busy' === $err_busy->get_error_code(), 'Contended purge lock returns 409 busy' );
$wpdb->lock_return = 1;

// =========================================================================
// 13. Heartbeat nonce refresh & editable catalog builder
// =========================================================================
$hb = CAS_Bunny_Dashboard::heartbeat_received( array(), array( 'cas_bunny_dashboard' => 1 ) );
assert_true( ! empty( $hb['cas_bunny_rest_nonce'] ), 'Heartbeat refreshes wp_rest nonce for authorized dashboard user' );
$catalog = CAS_Bunny_Association::build_catalog();
assert_true( 2 === count( $catalog['courses'] ), 'Catalog lists editable non-trashed non-auto-draft courses (34, 35)' );

// =========================================================================
// 14. Item 387: Dashboard Library Upload REST routes (/cas-bunny/v1/uploads*)
// =========================================================================
assert_true( isset( $GLOBALS['test_rest_routes']['cas-bunny/v1/uploads'] ), 'POST /cas-bunny/v1/uploads route registered' );
assert_true( isset( $GLOBALS['test_rest_routes']['cas-bunny/v1/uploads/(?P<id>[a-f0-9]{32})'] ), 'GET /cas-bunny/v1/uploads/{id} route registered' );
assert_true( isset( $GLOBALS['test_rest_routes']['cas-bunny/v1/uploads/(?P<id>[a-f0-9]{32})/authorisation'] ), 'POST /cas-bunny/v1/uploads/{id}/authorisation route registered' );
assert_true( isset( $GLOBALS['test_rest_routes']['cas-bunny/v1/uploads/(?P<id>[a-f0-9]{32})/received'] ), 'POST /cas-bunny/v1/uploads/{id}/received route registered' );
assert_true( isset( $GLOBALS['test_rest_routes']['cas-bunny/v1/uploads/(?P<id>[a-f0-9]{32})/cancel'] ), 'POST /cas-bunny/v1/uploads/{id}/cancel route registered' );

// Authz on library_create: unauthenticated 401, subscriber 403, cas_owner & cas_dev allowed.
$GLOBALS['test_user'] = array( 'id' => 0, 'is_admin' => false, 'is_content' => false, 'denied_posts' => array() );
$lib_unauth = CAS_Bunny_Dashboard::rest_create_upload( new Fake_REST_Request( array( 'target_type' => 'library', 'post_id' => 0, 'title' => 'Clip' ) ) );
assert_true( is_wp_error( $lib_unauth ) && 401 === (int) $lib_unauth->get_error_data()['status'], 'Item 387: Unauthenticated upload denied 401' );

$GLOBALS['test_user'] = array( 'id' => 99, 'is_admin' => false, 'is_content' => false, 'denied_posts' => array() );
$lib_sub = CAS_Bunny_Dashboard::rest_create_upload( new Fake_REST_Request( array( 'target_type' => 'library', 'post_id' => 0, 'title' => 'Clip' ) ) );
assert_true( is_wp_error( $lib_sub ) && 403 === (int) $lib_sub->get_error_data()['status'], 'Item 387: Subscriber upload denied 403' );

// Switch to cas_owner (manage_cas_content).
$GLOBALS['test_user'] = array( 'id' => 10, 'is_admin' => false, 'is_content' => true, 'denied_posts' => array() );

// Title sanitization, clamping, and empty fallback.
assert_true( 'Untitled Video' === CAS_Bunny_Uploader::sanitize_library_title( "   \n\t  " ), 'Empty library title falls back to Untitled Video' );
assert_true( 200 === strlen( CAS_Bunny_Uploader::sanitize_library_title( str_repeat( 'A', 260 ) ) ), 'Library title clamped to 200 characters' );
assert_true( 'Watercolour Demo' === CAS_Bunny_Uploader::sanitize_library_title( "Watercolour\x00\n   Demo" ), 'Library title strips control chars and collapses spaces' );

// Reject non-library target_type or non-zero post_id on dashboard endpoint.
$lib_bad_target = CAS_Bunny_Dashboard::rest_create_upload( new Fake_REST_Request( array( 'target_type' => 'lesson', 'post_id' => 101, 'title' => 'Bad' ) ) );
assert_true( is_wp_error( $lib_bad_target ) && 400 === (int) $lib_bad_target->get_error_data()['status'], 'Non-library target_type rejected 400' );

// Mock Bunny provider responses for create & status refresh.
$g_lib_new    = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbb1';
$g_lib_cancel = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbb2';
$lib_provider_seq = 0;
$lib_provider_ready = false;
add_filter( 'cas_bunny_provider_response', static function ( $prev, $method, $video, $body ) use ( $g_lib_new, $g_lib_cancel, &$lib_provider_seq, &$lib_provider_ready ) {
	if ( 'POST' === $method && '' === $video ) {
		$lib_provider_seq++;
		$guid = 1 === $lib_provider_seq ? $g_lib_new : $g_lib_cancel;
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'guid' => $guid, 'videoLibraryId' => 734616 ) ) );
	}
	if ( 'GET' === $method && $video === $g_lib_new ) {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array(
				'guid'                 => $g_lib_new,
				'videoLibraryId'       => 734616,
				'status'               => $lib_provider_ready ? 4 : 3,
				'encodeProgress'       => $lib_provider_ready ? 100 : 55,
				'length'               => $lib_provider_ready ? 185 : 0,
				'availableResolutions' => $lib_provider_ready ? '720p,1080p' : '',
				'outputCodecs'         => null,
			) ),
		);
	}
	return $prev;
}, 10, 4 );

// Quota enforcement: 2 active jobs -> 429; 20 daily valid -> 429; 40 raw -> 429.
$wpdb->count_video_active = 2;
$wpdb->active_video_rows  = array( array( 'target' => 'library', 'course_id' => 0, 'lesson_id' => 0, 'state' => 'uploading', 'data' => json_encode( array( 'title' => 'Existing Clip' ) ) ) );
$q_active = CAS_Bunny_Dashboard::rest_create_upload( new Fake_REST_Request( array( 'target_type' => 'library', 'post_id' => 0, 'title' => 'Blocked' ) ) );
assert_true( is_wp_error( $q_active ) && 429 === (int) $q_active->get_error_data()['status'] && str_contains( $q_active->get_error_message(), 'Existing Clip (Library upload)' ), 'Active quota 429 names library upload' );
$wpdb->count_video_active = 0;

$wpdb->count_video_valid = 20;
$q_daily = CAS_Bunny_Dashboard::rest_create_upload( new Fake_REST_Request( array( 'target_type' => 'library', 'post_id' => 0, 'title' => 'Blocked Daily' ) ) );
assert_true( is_wp_error( $q_daily ) && 429 === (int) $q_daily->get_error_data()['status'], 'Daily 20 valid quota enforced 429' );
$wpdb->count_video_valid = 0;

$wpdb->count_video_all = 40;
$q_raw = CAS_Bunny_Dashboard::rest_create_upload( new Fake_REST_Request( array( 'target_type' => 'library', 'post_id' => 0, 'title' => 'Blocked Raw' ) ) );
assert_true( is_wp_error( $q_raw ) && 429 === (int) $q_raw->get_error_data()['status'], 'Daily 40 raw safety cap enforced 429' );
$wpdb->count_video_all = 0;

// Full lifecycle: create -> authorisation (with server now) -> received -> status (processing -> ready) -> cancel.
$GLOBALS['test_audit'] = array();
$created = CAS_Bunny_Dashboard::rest_create_upload( new Fake_REST_Request( array( 'target_type' => 'library', 'post_id' => 0, 'title' => 'Wet on Wet Wash', 'request' => str_repeat( 'a', 32 ) ) ) );
assert_true( ! is_wp_error( $created ) && 'uploading' === $created['state'] && $g_lib_new === $created['guid'] && 'library' === $created['target_type'] && 0 === $created['post_id'], 'cas_owner creates library upload job' );
assert_true( 'bunny_library_upload_created' === $GLOBALS['test_audit'][0]['event'], 'Audit log records bunny_library_upload_created' );

// Idempotent retry with same request key returns existing job without calling Bunny twice.
$created_again = CAS_Bunny_Dashboard::rest_create_upload( new Fake_REST_Request( array( 'target_type' => 'library', 'post_id' => 0, 'title' => 'Wet on Wet Wash', 'request' => str_repeat( 'a', 32 ) ) ) );
assert_true( ! is_wp_error( $created_again ) && $created_again['id'] === $created['id'] && 1 === $lib_provider_seq, 'Idempotent request key returns existing library upload job' );

// Authorisation returns endpoint, server now, expires, signature.
$auth = CAS_Bunny_Dashboard::rest_upload_authorisation( new Fake_REST_Request( array( 'id' => $created['id'] ) ) );
assert_true( ! is_wp_error( $auth ) && ! empty( $auth['signature'] ) && is_int( $auth['now'] ) && $auth['video'] === $g_lib_new, 'Library /authorisation returns TUS signature and server now' );

// Received records durable timestamp.
$rcvd = CAS_Bunny_Dashboard::rest_upload_received( new Fake_REST_Request( array( 'id' => $created['id'] ) ) );
assert_true( ! is_wp_error( $rcvd ) && $rcvd['received'] > 0, 'Library /received records durable receipt timestamp' );

// Status refresh while encoding (55%).
$st_enc = CAS_Bunny_Dashboard::rest_get_upload( new Fake_REST_Request( array( 'id' => $created['id'] ) ) );
assert_true( ! is_wp_error( $st_enc ) && 'processing' === $st_enc['state'] && 55 === $st_enc['progress'], 'Library status refresh reports encoding progress 55%' );

// Status refresh once Ready clears inventory cache and reports ready + duration.
set_transient( CAS_Bunny_Inventory::TRANSIENT_CACHE, array( 'stale' => true ), 60 );
$lib_provider_ready = true;
$st_ready = CAS_Bunny_Dashboard::rest_get_upload( new Fake_REST_Request( array( 'id' => $created['id'] ) ) );
assert_true( ! is_wp_error( $st_ready ) && 'ready' === $st_ready['state'] && 185 === $st_ready['duration'], 'Library status refresh transitions to ready with duration' );
assert_true( false === get_transient( CAS_Bunny_Inventory::TRANSIENT_CACHE ), 'Inventory cache cleared when library upload reaches ready' );

// Cancel a second in-flight upload (as cas_dev admin to also verify cas_dev access!).
$GLOBALS['test_user'] = array( 'id' => 1, 'is_admin' => true, 'is_content' => false, 'denied_posts' => array() );
$created2 = CAS_Bunny_Dashboard::rest_create_upload( new Fake_REST_Request( array( 'target_type' => 'library', 'post_id' => 0, 'title' => 'Admin Cancel Test', 'request' => str_repeat( 'b', 32 ) ) ) );
assert_true( ! is_wp_error( $created2 ) && 'uploading' === $created2['state'], 'cas_dev creates library upload job' );
$cancelled = CAS_Bunny_Dashboard::rest_upload_cancel( new Fake_REST_Request( array( 'id' => $created2['id'] ) ) );
assert_true( ! is_wp_error( $cancelled ) && 'cancelled' === $cancelled['state'], 'Library /cancel marks job cancelled' );
assert_true( in_array( 'bunny_library_upload_cancelled', array_column( $GLOBALS['test_audit'], 'event' ), true ), 'Audit log records bunny_library_upload_cancelled' );

// Cross-user isolation: cas_owner cannot access cas_dev's library upload job (403).
$GLOBALS['test_user'] = array( 'id' => 10, 'is_admin' => false, 'is_content' => true, 'denied_posts' => array() );
$cross_user_err = CAS_Bunny_Dashboard::rest_get_upload( new Fake_REST_Request( array( 'id' => $created2['id'] ) ) );
assert_true( is_wp_error( $cross_user_err ) && 403 === (int) $cross_user_err->get_error_data()['status'], 'Cross-user library upload access denied 403' );

echo "PASS: Bunny video association + Item 387 dashboard library upload REST controls (assign, highlights consent, move+replace 1-to-1, dual course duration sync, disassociate, authz, guard_meta, external refs, edit_lock, optimistic concurrency, purge lock, Heartbeat, library upload lifecycle & quotas)\n";
