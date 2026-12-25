<?php
/**
 * Offline unit & regression tests for Wave 1+2 PR A — Track 3 (Access Control, Paywall Caching & Private Files).
 *
 * Covers:
 *  - H-1: cas_owner REST/Elementor/wp_block bypasses (rest_pre_dispatch, publish_posts cap, decoded URI/rest_route, wp_insert_post guards)
 *  - M-1: Non-cacheable headers on all singular lessons + bounded caching on single courses with Bunny highlights
 *  - M-2: Private attachment hiding from /wp/v2/media, is_attachment(), and public course attachment shelf
 *  - L-1: realpath() confinement, symlink rejection, and Content-Disposition filename sanitization
 *  - L-2: Authorization-gated Bunny _video token signing for lessons (without modifying protected cas-video-token.php)
 *  - L-3: Student-only Testimonial meta box without user emails + save validation
 *  - L-4: tutor_send_mail_test non-admin AJAX block, cas_locked_template_ids delete_post guard, object-level auth_callback
 *  - UX-1: cas_courses_intro / cas_trial_text / cas_trial_photo in Customizer allowlist
 *
 * Run: php tests/test_access_hardening.php
 */

declare(strict_types=1);

// Minimal Tutor stubs for L-2 and M-2 testing.
namespace Tutor\Models {
	class EnrollmentModel {
		public static array $enrolled = array();
		public static function is_enrolled($course_id, $user_id = 0): bool {
			$uid = $user_id ?: \get_current_user_id();
			return !empty(self::$enrolled[$uid][(int) $course_id]);
		}
	}
	class CourseModel {
		public static function has_course_content_access($args): bool {
			return !empty($args['is_enrolled']) || !empty($args['is_public']);
		}
	}
}
namespace TUTOR {
	class Course_List {
		public static array $public = array();
		public static function is_public($course_id): bool {
			return !empty(self::$public[(int) $course_id]);
		}
	}
}

namespace {

$tmp = sys_get_temp_dir() . '/cas-access-hardening-' . getmypid() . '-' . bin2hex(random_bytes(4));
mkdir($tmp . '/cas-private/553', 0700, true);
file_put_contents($tmp . '/cas-private/553/ref-sheet.pdf', 'private reference sheet');
mkdir($tmp . '/outside', 0700, true);
file_put_contents($tmp . '/outside/secret.txt', 'outside secret');
symlink($tmp . '/outside/secret.txt', $tmp . '/cas-private/553/evil-link.pdf');

register_shutdown_function(static function () use ($tmp): void {
	if (!is_dir($tmp)) {
		return;
	}
	$it = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($tmp, RecursiveDirectoryIterator::SKIP_DOTS),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ($it as $entry) {
		if ($entry->isLink() || $entry->isFile()) {
			@unlink($entry->getPathname());
		} elseif ($entry->isDir()) {
			@rmdir($entry->getPathname());
		}
	}
	@rmdir($tmp);
});

define('ABSPATH', $tmp . '/wp/');
define('DB_NAME', 'cas_access_test');
define('CAS_PRIVATE_DIR', $tmp . '/cas-private');
define('CAS_BUNNY_TOKEN_KEY', 'unit-test-signing-key-never-real');
define('EMPTY_TRASH_DAYS', 30);

class TestAbort extends RuntimeException {
	public string $kind;
	public int $codeNum;
	public $payload;
	public function __construct(string $kind, int $codeNum, $payload = null) {
		parent::__construct("{$kind}:{$codeNum}");
		$this->kind = $kind;
		$this->codeNum = $codeNum;
		$this->payload = $payload;
	}
}

class WP_Error {
	public string $code;
	public string $message;
	public $data;
	public function __construct(string $code = '', string $message = '', $data = '') {
		$this->code = $code;
		$this->message = $message;
		$this->data = $data;
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}
class WP_Post {
	public int $ID;
	public string $post_type;
	public int $post_parent;
	public int $post_author;
	public string $post_status;
	public string $post_content;
	public string $post_title;
	public function __construct(array $props) {
		$this->ID = (int) ($props['ID'] ?? 0);
		$this->post_type = (string) ($props['post_type'] ?? 'post');
		$this->post_parent = (int) ($props['post_parent'] ?? 0);
		$this->post_author = (int) ($props['post_author'] ?? 0);
		$this->post_status = (string) ($props['post_status'] ?? 'publish');
		$this->post_content = (string) ($props['post_content'] ?? '');
		$this->post_title = (string) ($props['post_title'] ?? '');
	}
}
class WP_User {
	public int $ID;
	public string $user_login;
	public array $roles;
	public function __construct(int $id, string $login, array $roles) {
		$this->ID = $id;
		$this->user_login = $login;
		$this->roles = $roles;
	}
}
class WP_REST_Request {
	private string $route;
	public function __construct(string $route) { $this->route = $route; }
	public function get_route(): string { return $this->route; }
}

function is_wp_error($v): bool { return $v instanceof WP_Error; }

$GLOBALS['t_hooks'] = array();
$GLOBALS['t_actions'] = array();
$GLOBALS['t_users'] = array(
	1  => new WP_User(1, 'cas_owner', array('cas_content')),
	2  => new WP_User(2, 'cas_dev', array('administrator')),
	10 => new WP_User(10, 'student_a', array('subscriber')),
	11 => new WP_User(11, 'student_b', array('tutor_student')),
	12 => new WP_User(12, 'other_admin', array('administrator')),
);
$GLOBALS['t_uid'] = 0;
$GLOBALS['t_posts'] = array(
	100 => new WP_Post(array('ID' => 100, 'post_type' => 'courses', 'post_author' => 1, 'post_status' => 'publish', 'post_title' => 'Paid Course')),
	101 => new WP_Post(array('ID' => 101, 'post_type' => 'courses', 'post_author' => 2, 'post_status' => 'publish', 'post_title' => 'Public Course')),
	200 => new WP_Post(array('ID' => 200, 'post_type' => 'topics', 'post_parent' => 100, 'post_author' => 1, 'post_status' => 'publish')),
	201 => new WP_Post(array('ID' => 201, 'post_type' => 'topics', 'post_parent' => 101, 'post_author' => 2, 'post_status' => 'publish')),
	300 => new WP_Post(array('ID' => 300, 'post_type' => 'lesson', 'post_parent' => 200, 'post_author' => 1, 'post_status' => 'publish')),
	301 => new WP_Post(array('ID' => 301, 'post_type' => 'lesson', 'post_parent' => 200, 'post_author' => 1, 'post_status' => 'publish')),
	302 => new WP_Post(array('ID' => 302, 'post_type' => 'lesson', 'post_parent' => 201, 'post_author' => 2, 'post_status' => 'publish')),
	400 => new WP_Post(array('ID' => 400, 'post_type' => 'customize_changeset', 'post_author' => 1, 'post_status' => 'auto-draft')),
	401 => new WP_Post(array('ID' => 401, 'post_type' => 'customize_changeset', 'post_author' => 2, 'post_status' => 'auto-draft')),
	553 => new WP_Post(array('ID' => 553, 'post_type' => 'attachment', 'post_author' => 1, 'post_status' => 'inherit')),
	554 => new WP_Post(array('ID' => 554, 'post_type' => 'attachment', 'post_author' => 1, 'post_status' => 'inherit')),
	700 => new WP_Post(array('ID' => 700, 'post_type' => 'cas_testimonial', 'post_author' => 1, 'post_status' => 'publish')),
);
$GLOBALS['t_meta'] = array();
$GLOBALS['t_options'] = array();
$GLOBALS['t_attached'] = array(
	553 => $tmp . '/cas-private/553/ref-sheet.pdf',
);
$GLOBALS['t_headers'] = array();
$GLOBALS['t_nocache'] = 0;
$GLOBALS['t_status'] = 200;
$GLOBALS['t_audit'] = array();
$GLOBALS['t_singular'] = '';
$GLOBALS['t_queried_id'] = 0;
$GLOBALS['t_is_attachment'] = false;
$GLOBALS['t_doing_ajax'] = false;
$GLOBALS['t_blog_el_allow'] = false;
$GLOBALS['t_meta_boxes'] = array();
$GLOBALS['t_registered_meta'] = array();
$GLOBALS['t_get_users_last_args'] = null;
$GLOBALS['t_template_calls'] = 0;

function add_action($hook, $cb, $priority = 10, $args = 1) {
	$GLOBALS['t_hooks'][$hook][$priority][] = $cb;
}
function add_filter($hook, $cb, $priority = 10, $args = 1) {
	add_action($hook, $cb, $priority, $args);
}
function add_shortcode(...$args) {}
function do_action($hook, ...$args) {
	$GLOBALS['t_actions'][] = array($hook, $args);
}
function apply_filters($hook, $value, ...$args) {
	$byPrio = $GLOBALS['t_hooks'][$hook] ?? array();
	ksort($byPrio, SORT_NUMERIC);
	foreach ($byPrio as $cbs) {
		foreach ($cbs as $cb) {
			$value = $cb($value, ...$args);
		}
	}
	return $value;
}
function cas_audit_log($event, $detail = '') { $GLOBALS['t_audit'][] = array($event, $detail); }
function get_current_user_id(): int { return (int) $GLOBALS['t_uid']; }
function is_user_logged_in(): bool { return $GLOBALS['t_uid'] > 0; }
function get_userdata($uid) { return $GLOBALS['t_users'][(int) $uid] ?? false; }
function user_can($uid, $cap, ...$args): bool {
	$u = get_userdata($uid);
	if (!$u) { return false; }
	if (in_array('administrator', $u->roles, true)) { return true; }
	if (in_array('cas_content', $u->roles, true)) {
		if ('manage_options' === $cap) { return false; }
		if ('manage_cas_content' === $cap) { return true; }
		if ('edit_post' === $cap) {
			$p = get_post((int) ($args[0] ?? 0));
			return $p && (int) $p->post_author === (int) $uid;
		}
		return in_array($cap, array('read', 'edit_posts', 'publish_posts', 'upload_files'), true);
	}
	return 'read' === $cap;
}
function current_user_can($cap, ...$args): bool {
	return user_can(get_current_user_id(), $cap, ...$args);
}
function get_post($id) { return $GLOBALS['t_posts'][(int) $id] ?? null; }
function get_post_type($id) {
	$p = get_post($id);
	return $p ? $p->post_type : false;
}
function get_post_status($id) {
	$p = get_post($id);
	return $p ? $p->post_status : false;
}
function get_post_types($args = array(), $output = 'names') {
	$types = array(
		'post'                => (object) array('name' => 'post', 'rest_base' => 'posts'),
		'page'                => (object) array('name' => 'page', 'rest_base' => 'pages'),
		'attachment'          => (object) array('name' => 'attachment', 'rest_base' => 'media'),
		'wp_block'            => (object) array('name' => 'wp_block', 'rest_base' => 'blocks'),
		'elementor_library'   => (object) array('name' => 'elementor_library', 'rest_base' => 'elementor_library'),
		'e-floating-buttons'  => (object) array('name' => 'e-floating-buttons', 'rest_base' => 'e-floating-buttons'),
		'wp_navigation'       => (object) array('name' => 'wp_navigation', 'rest_base' => 'navigation'),
		'courses'             => (object) array('name' => 'courses', 'rest_base' => 'courses'),
	);
	return 'objects' === $output ? $types : array_keys($types);
}
function get_option($key, $default = false) { return $GLOBALS['t_options'][$key] ?? $default; }
function get_post_meta($id, $key = '', $single = false) {
	$check = apply_filters('get_post_metadata', null, (int) $id, $key, $single);
	if (null !== $check) {
		return $single && is_array($check) ? ($check[0] ?? '') : $check;
	}
	$val = $GLOBALS['t_meta'][(int) $id][$key] ?? null;
	if (null === $val) { return $single ? '' : array(); }
	return $single ? $val : array($val);
}
function wp_cache_get($id, $group = '') {
	if ('post_meta' !== $group) { return false; }
	$raw = $GLOBALS['t_meta'][(int) $id] ?? array();
	$out = array();
	foreach ($raw as $k => $v) {
		$out[$k] = array(is_array($v) ? serialize($v) : $v);
	}
	return $out;
}
function update_meta_cache($type, $ids) { return array(); }
function maybe_unserialize($v) { return is_string($v) && preg_match('/^[aOsibd]:/', $v) ? unserialize($v) : $v; }
function update_post_meta($id, $key, $value) { $GLOBALS['t_meta'][(int) $id][$key] = $value; return true; }
function delete_post_meta($id, $key, $value = '') { unset($GLOBALS['t_meta'][(int) $id][$key]); return true; }
function metadata_exists($type, $id, $key) { return array_key_exists($key, $GLOBALS['t_meta'][(int) $id] ?? array()); }
function get_attached_file($id) { return $GLOBALS['t_attached'][(int) $id] ?? ''; }
function wp_get_attachment_metadata($id) { return $GLOBALS['t_meta'][(int) $id]['_wp_attachment_metadata'] ?? array(); }
function wp_attachment_is_image($id) { return false; }
function is_serialized($data) { return is_string($data) && ('N;' === trim($data) || (bool) preg_match('/^[aOsibd]:/', trim($data))); }
function untrailingslashit($v) { return rtrim((string) $v, '/\\'); }
function home_url($path = '') { return 'https://example.test' . $path; }
function admin_url($path = '') { return 'https://example.test/wp-admin/' . ltrim($path, '/'); }
function add_query_arg($args, $url) {
	$sep = str_contains($url, '?') ? '&' : '?';
	return $url . $sep . http_build_query($args);
}
function remove_query_arg($keys, $url) {
	$parts = parse_url($url);
	parse_str($parts['query'] ?? '', $q);
	foreach ((array) $keys as $k) { unset($q[$k]); }
	$base = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . ($parts['path'] ?? '');
	return $q ? $base . '?' . http_build_query($q) : $base;
}
function wp_unslash($v) { return is_array($v) ? array_map('wp_unslash', $v) : (is_string($v) ? stripslashes($v) : $v); }
function sanitize_key($v) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $v)); }
function sanitize_text_field($v) { return trim(strip_tags((string) $v)); }
function sanitize_textarea_field($v) { return trim(strip_tags((string) $v)); }
function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function esc_attr($v) { return esc_html($v); }
function esc_url($v) { return esc_html($v); }
function wp_doing_ajax(): bool { return (bool) $GLOBALS['t_doing_ajax']; }
function wp_send_json_error($data = null, $status = 403) { throw new TestAbort('json_error', (int) $status, $data); }
function wp_send_json($data = null, $status = 200) { throw new TestAbort('json', (int) $status, $data); }
function wp_die($msg = '', $title = '', $args = array()) { throw new TestAbort('wp_die', (int) ($args['response'] ?? 500), $msg); }
function is_singular($type = ''): bool { return '' !== $GLOBALS['t_singular'] && ($type === '' || $GLOBALS['t_singular'] === $type); }
function get_queried_object_id(): int { return (int) $GLOBALS['t_queried_id']; }
function is_attachment(): bool { return (bool) $GLOBALS['t_is_attachment']; }
function nocache_headers() { $GLOBALS['t_nocache']++; }
function status_header($code) { $GLOBALS['t_status'] = (int) $code; }
function cas_elementor_blog_allows_request($uid) { return (bool) $GLOBALS['t_blog_el_allow']; }
function wp_nonce_field($action, $name) { echo '<input type="hidden" name="' . esc_attr($name) . '" value="ok">'; }
function wp_verify_nonce($nonce, $action) { return 'ok' === $nonce; }
function selected($selected, $current, $echo = true) { return ((string) $selected === (string) $current) ? 'selected="selected"' : ''; }
function add_meta_box($id, $title, $cb, $screen, $context = 'advanced') { $GLOBALS['t_meta_boxes'][$id] = $cb; }
function register_post_type(...$args) {}
function register_post_meta($type, $key, $args) { $GLOBALS['t_registered_meta'][$type][$key] = $args; }
function get_users($args = array()) {
	$GLOBALS['t_get_users_last_args'] = $args;
	$role_in = (array) ($args['role__in'] ?? array());
	$role_not = (array) ($args['role__not_in'] ?? array());
	$out = array();
	foreach ($GLOBALS['t_users'] as $u) {
		if ($role_in && !array_intersect($role_in, $u->roles)) { continue; }
		if ($role_not && array_intersect($role_not, $u->roles)) { continue; }
		$out[] = (object) array('ID' => $u->ID, 'display_name' => ucfirst($u->user_login));
	}
	return $out;
}
function tutor_utils() {
	return new class {
		public function get_course_id_by_subcontent($lesson_id) {
			$l = get_post($lesson_id);
			if (!$l || !$l->post_parent) { return 0; }
			$t = get_post($l->post_parent);
			return $t ? (int) $t->post_parent : 0;
		}
		public function get_attachments($course_id) {
			$ids = get_post_meta($course_id, '_tutor_attachments', true);
			if (!is_array($ids)) { return array(); }
			return array_map(static fn($id) => (object) array('id' => (int) $id, 'url' => 'https://example.test/?cas_private_file=' . (int) $id), $ids);
		}
	};
}
function tutor_load_template($tpl) {
	$GLOBALS['t_template_calls']++;
	$atts = tutor_utils()->get_attachments(100);
	echo 'RENDERED:' . implode(',', array_map(static fn($a) => $a->id, $atts));
}

class AccessTestWPDB {
	public string $posts = 'wp_posts';
	public string $postmeta = 'wp_postmeta';
	public string $prefix = 'wp_';
	public function prepare($sql, ...$args) {
		if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
		$i = 0;
		return preg_replace_callback('/%[ds]/', static function ($m) use ($args, &$i) {
			$v = $args[$i++] ?? '';
			return '%d' === $m[0] ? (string) (int) $v : "'" . str_replace("'", "\\'", (string) $v) . "'";
		}, $sql);
	}
	public function get_row($sql) {
		if (preg_match('/WHERE l\.ID=(\d+)/', $sql, $m)) {
			$l = get_post((int) $m[1]);
			if (!$l || 'lesson' !== $l->post_type) { return null; }
			$t = get_post($l->post_parent);
			if (!$t || 'topics' !== $t->post_type) { return null; }
			$c = get_post($t->post_parent);
			if (!$c || 'courses' !== $c->post_type) { return null; }
			return (object) array('ID' => $c->ID, 'post_author' => $c->post_author);
		}
		if (preg_match('/WHERE ID=(\d+)/', $sql, $m)) {
			return get_post((int) $m[1]);
		}
		return null;
	}
	public function get_results($sql) {
		$rows = array();
		if (str_contains($sql, 'AS binding')) {
			foreach ($GLOBALS['t_meta'] as $pid => $meta) {
				$p = get_post($pid);
				if (!$p || !in_array($p->post_type, array('courses', 'lesson'), true)) { continue; }
				if (!isset($meta['_tutor_attachments'], $meta['_cas_private_author_refs'])) { continue; }
				$rows[] = (object) array(
					'post_id' => $pid,
					'meta_value' => serialize($meta['_tutor_attachments']),
					'binding' => serialize($meta['_cas_private_author_refs']),
				);
			}
			return $rows;
		}
		if (str_contains($sql, "r.meta_key='_tutor_attachments'")) {
			foreach ($GLOBALS['t_meta'] as $pid => $meta) {
				$p = get_post($pid);
				if (!$p || !in_array($p->post_type, array('courses', 'lesson'), true)) { continue; }
				if (!isset($meta['_tutor_attachments'])) { continue; }
				$rows[] = (object) array('post_id' => $pid, 'meta_value' => serialize($meta['_tutor_attachments']));
			}
		}
		return $rows;
	}
}
$wpdb = new AccessTestWPDB();

// Load real theme modules under test.
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-content-role.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-customizer-allowlist.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-video-token.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-lesson.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-private-files.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-course-single.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-editable.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-showcase.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-free-videos.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-about.php';

function ok($cond, string $msg): void {
	if (!$cond) {
		fwrite(STDERR, "FAIL: {$msg}\n");
		exit(1);
	}
}

// =========================================================================
// H-1: cas_owner REST/Elementor/wp_block bypasses + insert guards
// =========================================================================
$GLOBALS['t_uid'] = 1; // cas_owner (cas_content)
foreach (array(
	'/elementor/v1/template-library/templates',
	'/elementor/v1/site-navigation/add-new-post',
	'/elementor/v1/design-system-sync/stylesheet',
	'/elementor-pro/v1/forms',
	'/wp/v2/blocks',
	'/wp/v2/blocks/12',
	'/wp/v2/elementor_library',
	'/wp/v2/e-floating-buttons',
	'/wp/v2/navigation',
) as $blocked_route) {
	$res = cas_content_rest_pre_dispatch(null, null, new WP_REST_Request($blocked_route));
	ok(is_wp_error($res) && 403 === ($res->get_error_data()['status'] ?? 0), "H-1 rest_pre_dispatch must 403 {$blocked_route}");
}
foreach (array('/wp/v2/posts', '/wp/v2/media', '/wp/v2/courses') as $allowed_route) {
	$res = cas_content_rest_pre_dispatch(null, null, new WP_REST_Request($allowed_route));
	ok(null === $res, "H-1 rest_pre_dispatch must allow {$allowed_route}");
}
// Admin is unaffected.
$GLOBALS['t_uid'] = 2;
ok(null === cas_content_rest_pre_dispatch(null, null, new WP_REST_Request('/elementor/v1/template-library/templates')), 'Admin allowed on Elementor REST');
ok(null === cas_content_rest_pre_dispatch(null, null, new WP_REST_Request('/wp/v2/blocks')), 'Admin allowed on /wp/v2/blocks');

// publish_posts stripped on closed REST types + percent-encoded rest_route + Elementor REST
$GLOBALS['t_uid'] = 1;
$owner = $GLOBALS['t_users'][1];
$base_caps = array('create_posts' => true, 'edit_posts' => true, 'publish_posts' => true);
foreach (array(
	array('REQUEST_URI' => '/wp-json/wp/v2/blocks', 'GET' => array()),
	array('REQUEST_URI' => '/?rest_route=%2Fwp%2Fv2%2Felementor_library', 'GET' => array('rest_route' => '/wp/v2/elementor_library')),
	array('REQUEST_URI' => '/wp-json/elementor/v1/template-library/templates', 'GET' => array()),
) as $case) {
	$_SERVER['REQUEST_URI'] = $case['REQUEST_URI'];
	$_GET = $case['GET'];
	$_REQUEST = array();
	foreach (array('create_posts', 'edit_posts', 'publish_posts') as $cap) {
		$out = cas_content_user_has_cap($base_caps, array($cap), array($cap), $owner);
		ok(false === $out[$cap], "H-1 must strip {$cap} for {$case['REQUEST_URI']}");
	}
}
// wp_ajax_elementor_ajax blog exception stays intact on non-REST admin-ajax
$_SERVER['REQUEST_URI'] = '/wp-admin/admin-ajax.php';
$_GET = array();
$_REQUEST = array('action' => 'elementor_ajax');
$GLOBALS['t_blog_el_allow'] = true;
ok(false === cas_content_request_targets_closed_type(1), 'H-1 preserves wp_ajax_elementor_ajax blog editing');
$GLOBALS['t_blog_el_allow'] = false;
ok(true === cas_content_request_targets_closed_type(1), 'H-1 blocks non-blog Elementor AJAX');
$_SERVER['REQUEST_URI'] = '/';
$_REQUEST = array();

// wp_insert_post_empty_content & wp_insert_post_data guards
ok(true === cas_content_guard_empty_insert(false, array('post_type' => 'elementor_library')), 'H-1 blocks inserting elementor_library');
ok(true === cas_content_guard_empty_insert(false, array('post_type' => 'wp_block')), 'H-1 blocks inserting wp_block');
ok(true === cas_content_guard_empty_insert(false, array('post_type' => 'e-floating-buttons')), 'H-1 blocks inserting e-floating-buttons');
ok(false === cas_content_guard_empty_insert(false, array('post_type' => 'post')), 'H-1 allows inserting post');
ok(false === cas_content_guard_empty_insert(false, array('post_type' => 'customize_changeset')), 'H-1 allows new customize_changeset');
ok(false === cas_content_guard_empty_insert(false, array('ID' => 400, 'post_type' => 'customize_changeset')), 'H-1 allows own customize_changeset');
ok(true === cas_content_guard_empty_insert(false, array('ID' => 401, 'post_type' => 'customize_changeset')), 'H-1 blocks other user customize_changeset');
ok(false === cas_content_guard_empty_insert(false, array('post_type' => 'topics', 'post_parent' => 100)), 'H-1 allows topics inside editable course');
ok(true === cas_content_guard_empty_insert(false, array('post_type' => 'topics', 'post_parent' => 101)), 'H-1 blocks topics inside uneditable course');
ok(false === cas_content_guard_empty_insert(false, array('post_type' => 'revision', 'post_parent' => 100)), 'H-1 allows revision of editable post type');
ok(false === cas_content_guard_empty_insert(false, array('post_type' => 'tutor_enrolled', 'post_parent' => 100)), 'H-1 allows tutor_enrolled on real course');
$died = false;
try { cas_content_guard_insert_post_data(array('post_type' => 'wp_block'), array()); } catch (TestAbort $e) { $died = ('wp_die' === $e->kind && 403 === $e->codeNum); }
ok($died, 'H-1 wp_insert_post_data dies 403 on disallowed post_type');

// =========================================================================
// M-1: Non-cacheable headers on ALL lessons + bounded cache on courses with highlights
// =========================================================================
$GLOBALS['t_uid'] = 10; // enrolled/regular student (NOT course author)
$GLOBALS['t_singular'] = 'lesson';
$GLOBALS['t_queried_id'] = 300;
$GLOBALS['t_nocache'] = 0;
$GLOBALS['t_actions'] = array();
cas_lesson_send_nocache_headers();
ok(defined('DONOTCACHEPAGE') && true === DONOTCACHEPAGE, 'M-1 defines DONOTCACHEPAGE on student lesson view');
ok(1 === $GLOBALS['t_nocache'], 'M-1 calls nocache_headers() on student lesson view');
ok(
	in_array(array('litespeed_control_set_nocache', array('Lesson signed video URLs')), $GLOBALS['t_actions'], true),
	'M-1 fires litespeed_control_set_nocache on student lesson view'
);

// Single course with signed highlight URL
$GLOBALS['t_meta'][100]['_video'] = array(
	'source' => 'embedded',
	'source_embedded' => '<iframe src="https://iframe.mediadelivery.net/embed/734616/11111111-2222-3333-4444-555555555555"></iframe>',
);
ok(cas_course_has_signed_highlight(100), 'M-1 detects Bunny highlight embed');
ok(!cas_course_has_signed_highlight(101), 'M-1 ignores courses without Bunny highlight embed');
$GLOBALS['t_singular'] = 'courses';
$GLOBALS['t_queried_id'] = 100;
$GLOBALS['t_uid'] = 10;
$GLOBALS['t_nocache'] = 0;
$GLOBALS['t_actions'] = array();
cas_course_single_cache_headers();
ok(1 === $GLOBALS['t_nocache'], 'M-1 logged-in course page with highlight calls nocache_headers()');
ok(in_array(array('litespeed_control_set_nocache', array('Logged-in course page with signed highlights')), $GLOBALS['t_actions'], true), 'M-1 logged-in course fires litespeed nocache');

$GLOBALS['t_uid'] = 0; // logged out
$GLOBALS['t_nocache'] = 0;
$GLOBALS['t_actions'] = array();
cas_course_single_cache_headers();
ok(0 === $GLOBALS['t_nocache'], 'M-1 logged-out course page does not emit nocache_headers()');
ok(in_array(array('litespeed_control_set_ttl', array(300, 'Course signed highlight video URL')), $GLOBALS['t_actions'], true), 'M-1 logged-out course sets 300s TTL');

// =========================================================================
// M-2: Private attachment hiding in REST, is_attachment(), and course page
// =========================================================================
$GLOBALS['t_meta'][553]['_cas_private'] = 1;
$GLOBALS['t_meta'][553]['_cas_private_courses'] = array(100);
$GLOBALS['t_meta'][100]['_tutor_attachments'] = array(553);
\Tutor\Models\EnrollmentModel::$enrolled = array(10 => array(100 => true));

// rest_attachment_query
$GLOBALS['t_uid'] = 0;
$q_guest = cas_private_rest_attachment_query(array('post_status' => 'inherit'));
ok(isset($q_guest['meta_query'][0]['key']) && '_cas_private' === $q_guest['meta_query'][0]['key'] && 'NOT EXISTS' === $q_guest['meta_query'][0]['compare'], 'M-2 guest REST attachment query excludes _cas_private');
$GLOBALS['t_uid'] = 2; // admin
$q_admin = cas_private_rest_attachment_query(array('post_status' => 'inherit'));
ok(!isset($q_admin['meta_query']), 'M-2 admin REST attachment query is unfiltered');

// rest_pre_dispatch & rest_prepare_attachment for /wp/v2/media/553
$GLOBALS['t_uid'] = 0;
ok(is_wp_error(cas_private_rest_pre_dispatch(null, null, new WP_REST_Request('/wp/v2/media/553'))), 'M-2 guest blocked on /wp/v2/media/553');
ok(is_wp_error(cas_private_rest_prepare_attachment('ok', $GLOBALS['t_posts'][553])), 'M-2 guest blocked in rest_prepare_attachment');
ok(null === cas_private_rest_pre_dispatch(null, null, new WP_REST_Request('/wp/v2/media/554')), 'M-2 guest allowed on public /wp/v2/media/554');
$GLOBALS['t_uid'] = 11; // non-enrolled student
ok(is_wp_error(cas_private_rest_pre_dispatch(null, null, new WP_REST_Request('/wp/v2/media/553'))), 'M-2 non-enrolled student blocked on /wp/v2/media/553');
$GLOBALS['t_uid'] = 10; // enrolled student
ok(null === cas_private_rest_pre_dispatch(null, null, new WP_REST_Request('/wp/v2/media/553')), 'M-2 enrolled student allowed on /wp/v2/media/553');
ok('ok' === cas_private_rest_prepare_attachment('ok', $GLOBALS['t_posts'][553]), 'M-2 enrolled student allowed in rest_prepare_attachment');

// cas_render_course_attachments hides unauthorized private attachments
$GLOBALS['t_uid'] = 0;
$GLOBALS['t_template_calls'] = 0;
ok('' === cas_render_course_attachments(100), 'M-2 guest receives empty attachment shelf for private-only course');
ok(0 === $GLOBALS['t_template_calls'], 'M-2 guest does not render Tutor attachment template');
// Mixed public (554) + private (553): guest sees ONLY public 554
$GLOBALS['t_meta'][100]['_tutor_attachments'] = array(553, 554);
$guest_mixed = cas_render_course_attachments(100);
ok('RENDERED:554' === $guest_mixed, 'M-2 guest sees only public attachment in mixed list');
$GLOBALS['t_uid'] = 10; // enrolled student sees both
$enrolled_mixed = cas_render_course_attachments(100);
ok('RENDERED:553,554' === $enrolled_mixed, 'M-2 enrolled student sees both attachments');

// =========================================================================
// L-1: realpath() confinement, symlink rejection, and filename sanitization
// =========================================================================
ok(realpath($tmp . '/cas-private/553/ref-sheet.pdf') === cas_private_resolve_safe_path(553, ''), 'L-1 resolves real file inside cas_private_dir');
$GLOBALS['t_meta'][553]['_wp_attachment_metadata'] = array('sizes' => array(
	'evil_link' => array('file' => 'evil-link.pdf'),
	'traversal' => array('file' => '../../outside/secret.txt'),
));
ok('' === cas_private_resolve_safe_path(553, 'evil_link'), 'L-1 rejects symlink inside private dir');
ok('' === cas_private_resolve_safe_path(553, 'traversal'), 'L-1 rejects path traversal in size metadata');
$GLOBALS['t_attached'][553] = $tmp . '/outside/secret.txt';
ok('' === cas_private_resolve_safe_path(553, ''), 'L-1 rejects attached file outside cas_private_dir');
$GLOBALS['t_attached'][553] = $tmp . '/cas-private/553/ref-sheet.pdf';
ok('notes_v2.pdf' === cas_private_safe_filename("/tmp/\"notes\\_\r\nv2.pdf"), 'L-1 strips quotes, backslashes, CR and LF from Content-Disposition filename');

// =========================================================================
// L-2: Authorization-gated Bunny _video token signing for lessons
// =========================================================================
$raw_embed = '<iframe src="https://iframe.mediadelivery.net/embed/734616/aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee"></iframe>';
$GLOBALS['t_meta'][300]['_video'] = array('source' => 'embedded', 'source_embedded' => $raw_embed);
$GLOBALS['t_meta'][301]['_video'] = array('source' => 'embedded', 'source_embedded' => $raw_embed);
$GLOBALS['t_meta'][301]['_is_preview'] = '1';
$GLOBALS['t_meta'][302]['_video'] = array('source' => 'embedded', 'source_embedded' => $raw_embed);
\TUTOR\Course_List::$public = array(101 => true);

// Unauthenticated guest on paid lesson 300 -> UNSIGNED
$GLOBALS['t_uid'] = 0;
$v_guest = get_post_meta(300, '_video', true);
ok(is_array($v_guest) && !str_contains($v_guest['source_embedded'], 'token='), 'L-2 guest must NOT receive signed Bunny token on paid lesson');
// Non-enrolled student 11 on paid lesson 300 -> UNSIGNED
$GLOBALS['t_uid'] = 11;
$v_outsider = get_post_meta(300, '_video', true);
ok(is_array($v_outsider) && !str_contains($v_outsider['source_embedded'], 'token='), 'L-2 non-enrolled student must NOT receive signed Bunny token on paid lesson');
// Enrolled student 10 on paid lesson 300 -> SIGNED
$GLOBALS['t_uid'] = 10;
$v_enrolled = get_post_meta(300, '_video', true);
ok(is_array($v_enrolled) && str_contains($v_enrolled['source_embedded'], 'token='), 'L-2 enrolled student receives signed Bunny token');
// Guest on preview lesson 301 -> SIGNED
$GLOBALS['t_uid'] = 0;
$v_preview = get_post_meta(301, '_video', true);
ok(is_array($v_preview) && str_contains($v_preview['source_embedded'], 'token='), 'L-2 preview lesson still signs for guest');
// Guest on public course lesson 302 -> SIGNED
$v_public = get_post_meta(302, '_video', true);
ok(is_array($v_public) && str_contains($v_public['source_embedded'], 'token='), 'L-2 public course lesson still signs for guest');
// Admin on paid lesson 300 -> SIGNED
$GLOBALS['t_uid'] = 2;
$v_admin = get_post_meta(300, '_video', true);
ok(is_array($v_admin) && str_contains($v_admin['source_embedded'], 'token='), 'L-2 admin receives signed Bunny token');
// Course author (cas_owner) on own paid lesson 300 -> SIGNED
$GLOBALS['t_uid'] = 1;
$v_author = get_post_meta(300, '_video', true);
ok(is_array($v_author) && str_contains($v_author['source_embedded'], 'token='), 'L-2 course author receives signed Bunny token');
// Guest on public Course 100 highlights -> SIGNED
$GLOBALS['t_uid'] = 0;
$v_course = get_post_meta(100, '_video', true);
ok(is_array($v_course) && str_contains($v_course['source_embedded'], 'token='), 'L-2 course highlights remain signed for guest');

// =========================================================================
// L-3: Testimonial meta box excludes emails & admin roles + validates save
// =========================================================================
foreach ($GLOBALS['t_hooks']['add_meta_boxes'][10] ?? array() as $cb) { $cb('cas_testimonial'); }
ob_start();
$GLOBALS['t_meta_boxes']['cas_testimonial_user']($GLOBALS['t_posts'][700]);
$box_html = ob_get_clean();
ok(!str_contains($box_html, '@'), 'L-3 Testimonial meta box must not render email addresses');
ok(str_contains($box_html, 'Student_a (#10)') && str_contains($box_html, 'Student_b (#11)'), 'L-3 Testimonial meta box lists students');
ok(!str_contains($box_html, 'Cas_dev') && !str_contains($box_html, 'Cas_owner'), 'L-3 Testimonial meta box excludes admin and cas_owner');
ok(array('ID', 'display_name') === ($GLOBALS['t_get_users_last_args']['fields'] ?? null), 'L-3 get_users requests only ID and display_name');

$save_testim = $GLOBALS['t_hooks']['save_post_cas_testimonial'][10][0];
$GLOBALS['t_uid'] = 1;
$_POST = array('cas_testimonial_nonce' => 'ok', 'cas_user_id' => '2'); // admin ID
$save_testim(700);
ok('' === get_post_meta(700, '_cas_user_id', true), 'L-3 rejects assigning administrator ID on testimonial save');
$_POST = array('cas_testimonial_nonce' => 'ok', 'cas_user_id' => '10'); // student ID
$save_testim(700);
ok(10 === get_post_meta(700, '_cas_user_id', true), 'L-3 accepts assigning valid student ID');

// =========================================================================
// L-4: tutor_send_mail_test block, hero lock delete_post, object-level auth_callback
// =========================================================================
$GLOBALS['t_doing_ajax'] = true;
$_REQUEST = array('action' => 'tutor_send_mail_test');
$GLOBALS['t_uid'] = 10; // student
$GLOBALS['t_audit'] = array();
$blocked = false;
try { cas_content_block_tutor_debug_ajax(); } catch (TestAbort $e) { $blocked = ('json_error' === $e->kind && 403 === $e->codeNum); }
ok($blocked, 'L-4 blocks tutor_send_mail_test with 403 JSON for student');
ok(in_array(array('ajax_denied', 'tutor_send_mail_test'), $GLOBALS['t_audit'], true), 'L-4 logs ajax_denied audit event');
$GLOBALS['t_uid'] = 2; // admin
cas_content_block_tutor_debug_ajax(); // must not throw
$GLOBALS['t_doing_ajax'] = false;
$_REQUEST = array();

$GLOBALS['t_options']['cas_locked_template_ids'] = array(999);
ok(array('do_not_allow') === cas_content_hero_lock_delete_guard(array('delete_posts'), 'delete_post', 1, array(999)), 'L-4 denies cas_owner delete_post on locked hero template');
ok(array('do_not_allow') === cas_content_hero_lock_delete_guard(array('delete_posts'), 'delete_post', 12, array(999)), 'L-4 denies non-cas_dev admin delete_post on locked hero template');
ok(array('delete_posts') === cas_content_hero_lock_delete_guard(array('delete_posts'), 'delete_post', 2, array(999)), 'L-4 allows cas_dev delete_post on locked hero template');
ok(array('delete_posts') === cas_content_hero_lock_delete_guard(array('delete_posts'), 'delete_post', 1, array(100)), 'L-4 leaves unlocked post IDs unaffected');

// Verify register_post_meta auth_callbacks check object-level edit_post
foreach ($GLOBALS['t_hooks']['init'][10] ?? array() as $cb) { $cb(); }
$GLOBALS['t_uid'] = 1; // owns 100, does NOT own 101
foreach (array(
	array('courses', '_cas_course_photo_large'),
	array('cas_showcase', '_cas_showcase_user_id'),
	array('cas_free_video', '_cas_free_video_url'),
	array('cas_about_photo', '_cas_about_photo_set'),
) as [$ptype, $mkey]) {
	$auth = $GLOBALS['t_registered_meta'][$ptype][$mkey]['auth_callback'] ?? null;
	ok(is_callable($auth), "L-4 registered auth_callback exists for {$ptype}:{$mkey}");
	ok(true === $auth(false, $mkey, 100), "L-4 auth_callback allows own object for {$ptype}:{$mkey}");
	ok(false === $auth(false, $mkey, 101), "L-4 auth_callback denies foreign object for {$ptype}:{$mkey}");
}

// =========================================================================
// UX-1: Customizer allowlist opens Courses intro & Free Trial settings
// =========================================================================
foreach (array('cas_courses_intro', 'cas_trial_text', 'cas_trial_photo') as $setting) {
	ok(cas_customizer_allowed_setting($setting), "UX-1 Customizer allowlist must allow {$setting}");
}

echo "PASS: all Track 3 access hardening, caching, private-file, video-token, testimonial, and allowlist tests\n";
}
