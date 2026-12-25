<?php
/**
 * Offline unit & regression tests for Wave 1+2 PR A — Track 1 (Media Safety, ! Help & Nonce Refresh).
 *
 * Covers:
 *  - H2: Deleted course photo attachment deadlock fix (details response, delete_attachment cleanup across all 6 keys)
 *  - H3: Sibling private-file read tolerance in cas_private_can_download() and cas_private_author_can_download()
 *  - M1: _cas_home_course_image protected in CAS_PRIVATE_PUBLIC_IMAGE_KEYS
 *  - M2: PHP ternary precedence fix so Homepage — Custom Image renders course-home (16:9, 1280 x 720) ! help
 *  - M4: media-new.php included in CAS_CONTENT_SCREENS
 *  - M6: Graceful frontend fallbacks for deleted theme_mods uploads, Hub image-slot reset without weakening
 *        cas_content_hero_image_allowed(), cas_about_photo_lower_snapshot delete_attachment pruning, and
 *        commit_stand_in() skipping missing attachment IDs
 *  - Item 16 (U8 + Heartbeat): cas_content_hero_heartbeat_refresh() nonce refresh + public filter wiring
 *
 * Run: php tests/test_media_safety.php
 */

declare(strict_types=1);

namespace Tutor\Models {
	class EnrollmentModel {
		public static array $enrolled = array();
		public static function is_enrolled($course_id, $user_id = 0): bool {
			$uid = $user_id ?: \get_current_user_id();
			return !empty(self::$enrolled[$uid][(int) $course_id]);
		}
	}
}

namespace {

define('ABSPATH', __DIR__ . '/');
define('DB_NAME', 'cas_media_safety_test');

class WP_Error {
	public string $code;
	public string $message;
	public function __construct(string $code = '', string $message = '') {
		$this->code = $code;
		$this->message = $message;
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}
class MediaAbort extends RuntimeException {
	public int $status;
	public function __construct(int $status, string $msg) {
		parent::__construct($msg);
		$this->status = $status;
	}
}

$GLOBALS['m_hooks'] = array();
$GLOBALS['m_posts'] = array(
	474 => (object) array('ID' => 474, 'post_type' => 'courses', 'post_parent' => 0, 'post_author' => 5, 'post_status' => 'publish', 'post_title' => 'Course 474', 'menu_order' => 0),
	200 => (object) array('ID' => 200, 'post_type' => 'topics', 'post_parent' => 474, 'post_author' => 5, 'post_status' => 'publish', 'post_title' => 'Topic', 'menu_order' => 0),
	622 => (object) array('ID' => 622, 'post_type' => 'lesson', 'post_parent' => 200, 'post_author' => 5, 'post_status' => 'publish', 'post_title' => 'Lesson 622', 'menu_order' => 0),
	115 => (object) array('ID' => 115, 'post_type' => 'attachment', 'post_parent' => 0, 'post_author' => 5, 'post_status' => 'inherit'),
	118 => (object) array('ID' => 118, 'post_type' => 'attachment', 'post_parent' => 0, 'post_author' => 5, 'post_status' => 'trash'),
	119 => (object) array('ID' => 119, 'post_type' => 'attachment', 'post_parent' => 0, 'post_author' => 5, 'post_status' => 'inherit'),
	229 => (object) array('ID' => 229, 'post_type' => 'attachment', 'post_parent' => 0, 'post_author' => 1, 'post_status' => 'inherit'),
	234 => (object) array('ID' => 234, 'post_type' => 'attachment', 'post_parent' => 0, 'post_author' => 1, 'post_status' => 'inherit'),
	624 => (object) array('ID' => 624, 'post_type' => 'attachment', 'post_parent' => 0, 'post_author' => 5, 'post_status' => 'inherit'),
	901 => (object) array('ID' => 901, 'post_type' => 'attachment', 'post_parent' => 0, 'post_author' => 5, 'post_status' => 'inherit'),
	902 => (object) array('ID' => 902, 'post_type' => 'attachment', 'post_parent' => 0, 'post_author' => 5, 'post_status' => 'inherit'),
);
$GLOBALS['m_meta'] = array(
	119 => array('_cas_private' => 1),
	624 => array('_cas_private' => 1, '_cas_private_courses' => array(474)),
);
$GLOBALS['m_deleted_metadata'] = array();
$GLOBALS['m_mods'] = array();
$GLOBALS['m_options'] = array();
$GLOBALS['m_user'] = array('id' => 5, 'logged_in' => true, 'admin' => false, 'content_user' => true, 'manage_cas_content' => true, 'upload_files' => true);
$GLOBALS['m_url_to_id'] = array(
	'https://example.test/wp-content/uploads/2026/12/live-photo.jpg' => 115,
	'https://example.test/wp-content/uploads/2026/08/trial-default.jpg' => 229,
	'https://example.test/wp-content/uploads/2026/08/home-free-videos.jpg' => 234,
);
$GLOBALS['m_next_post_id'] = 1000;

function is_wp_error($v): bool { return $v instanceof WP_Error; }
function add_action($hook, $cb, $priority = 10, $args = 1) { $GLOBALS['m_hooks'][$hook][$priority][] = $cb; }
function add_filter($hook, $cb, $priority = 10, $args = 1) { add_action($hook, $cb, $priority, $args); }
function add_shortcode(...$args) {}
function do_action(...$args) {}
function doing_action($hook) { return false; }
function current_filter() { return $GLOBALS['m_filter'] ?? ''; }
function wp_doing_ajax() { return false; }
function wp_die($msg = '', $title = '', $args = array()) { throw new MediaAbort((int) ($args['response'] ?? 500), (string) $msg); }
function get_current_user_id(): int { return (int) $GLOBALS['m_user']['id']; }
function is_user_logged_in(): bool { return !empty($GLOBALS['m_user']['logged_in']); }
function get_userdata($uid) {
	if ((int) $uid !== (int) $GLOBALS['m_user']['id']) { return false; }
	$roles = !empty($GLOBALS['m_user']['admin'])
		? array('administrator')
		: (!empty($GLOBALS['m_user']['content_user']) ? array('cas_content') : array('subscriber'));
	return (object) array('ID' => (int) $uid, 'user_login' => 'user_' . (int) $uid, 'roles' => $roles);
}
function current_user_can($cap, ...$args): bool {
	if ('manage_options' === $cap) { return !empty($GLOBALS['m_user']['admin']); }
	if ('manage_cas_content' === $cap) { return !empty($GLOBALS['m_user']['manage_cas_content']); }
	if ('upload_files' === $cap) { return !empty($GLOBALS['m_user']['upload_files']); }
	if ('edit_post' === $cap) {
		$p = $GLOBALS['m_posts'][(int) ($args[0] ?? 0)] ?? null;
		return $p && (!empty($GLOBALS['m_user']['admin']) || (int) $p->post_author === get_current_user_id());
	}
	return true;
}
function get_post($id) { return $GLOBALS['m_posts'][(int) $id] ?? null; }
function get_post_type($id) { return isset($GLOBALS['m_posts'][(int) $id]) ? $GLOBALS['m_posts'][(int) $id]->post_type : false; }
function get_post_status($id) { return isset($GLOBALS['m_posts'][(int) $id]) ? $GLOBALS['m_posts'][(int) $id]->post_status : false; }
function wp_attachment_is_image($id): bool {
	return in_array((int) $id, array(115, 118, 119, 229, 234, 901, 902), true);
}
function wp_get_attachment_image_url($id, $size = 'full') {
	if (229 === (int) $id) { return 'https://example.test/wp-content/uploads/2026/08/trial-default.jpg'; }
	if (234 === (int) $id) { return 'https://example.test/wp-content/uploads/2026/08/home-free-videos.jpg'; }
	return isset($GLOBALS['m_posts'][(int) $id]) ? 'https://example.test/wp-content/uploads/att-' . (int) $id . '.jpg' : false;
}
function attachment_url_to_postid($url): int { return (int) ($GLOBALS['m_url_to_id'][(string) $url] ?? 0); }
function wp_get_upload_dir(): array { return array('baseurl' => 'https://example.test/wp-content/uploads'); }
function home_url($path = ''): string { return 'https://example.test' . $path; }
function get_stylesheet_directory(): string { return sys_get_temp_dir(); }
function get_stylesheet_directory_uri(): string { return 'https://example.test/wp-content/themes/hello-elementor-child'; }
function trailingslashit($s): string { return rtrim((string) $s, '/\\') . '/'; }
function untrailingslashit($s): string { return rtrim((string) $s, '/\\'); }
function wp_parse_url($url, $component = -1) { return parse_url((string) $url, $component); }
function wp_parse_str($str, &$arr) { parse_str((string) $str, $arr); }
function wp_json_encode($v) { return json_encode($v); }
function esc_html($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_attr($s): string { return esc_html($s); }
function esc_url($s): string { return esc_html($s); }
function sanitize_key($s): string { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $s)); }
function wp_unslash($v) { return is_array($v) ? array_map('wp_unslash', $v) : (is_string($v) ? stripslashes($v) : $v); }
function wp_create_nonce($action): string { return 'nonce:' . $action; }
function get_theme_mod($name, $default = false) { return array_key_exists($name, $GLOBALS['m_mods']) ? $GLOBALS['m_mods'][$name] : $default; }
function get_post_meta($id, $key = '', $single = false) {
	$val = $GLOBALS['m_meta'][(int) $id][$key] ?? null;
	if (null === $val) { return $single ? '' : array(); }
	return $single ? $val : array($val);
}
function update_post_meta($id, $key, $value) { $GLOBALS['m_meta'][(int) $id][$key] = $value; return true; }
function delete_post_meta($id, $key, $value = '') { unset($GLOBALS['m_meta'][(int) $id][$key]); return true; }
function delete_metadata($meta_type, $object_id, $meta_key, $meta_value = '', $delete_all = false) {
	$GLOBALS['m_deleted_metadata'][] = array($meta_type, $object_id, $meta_key, $meta_value, $delete_all);
	if ($delete_all) {
		foreach ($GLOBALS['m_meta'] as $pid => $meta) {
			if (isset($meta[$meta_key]) && (string) $meta[$meta_key] === (string) $meta_value) {
				unset($GLOBALS['m_meta'][$pid][$meta_key]);
			}
		}
	}
	return true;
}
function get_option($name, $default = false) { return array_key_exists($name, $GLOBALS['m_options']) ? $GLOBALS['m_options'][$name] : $default; }
function update_option($name, $value, $autoload = null) { $GLOBALS['m_options'][$name] = $value; return true; }
function delete_option($name) { unset($GLOBALS['m_options'][$name]); return true; }
function is_serialized($data) { return is_string($data) && ('N;' === trim($data) || (bool) preg_match('/^[aOsibd]:/', trim($data))); }
function maybe_unserialize($v) { return is_serialized($v) ? unserialize($v) : $v; }
function wp_get_post_terms(...$args) { return array('Watercolour'); }
function get_post_thumbnail_id($post): int {
	$id = is_object($post) ? (int) $post->ID : (int) $post;
	return (int) ($GLOBALS['m_meta'][$id]['_thumbnail_id'] ?? 0);
}
function set_post_thumbnail($post_id, $att_id): bool {
	$GLOBALS['m_meta'][(int) $post_id]['_thumbnail_id'] = (int) $att_id;
	return true;
}
function get_posts($args = array()) {
	$types = (array) ($args['post_type'] ?? array());
	$statuses = (array) ($args['post_status'] ?? array('publish'));
	$mkey = $args['meta_key'] ?? '';
	$mval = $args['meta_value'] ?? '';
	$out = array();
	foreach ($GLOBALS['m_posts'] as $p) {
		if ($types && !in_array($p->post_type, $types, true)) { continue; }
		if ($statuses !== array('any') && !in_array($p->post_status, $statuses, true)) { continue; }
		if ($mkey && (string) ($GLOBALS['m_meta'][$p->ID][$mkey] ?? '') !== (string) $mval) { continue; }
		$out[] = $p;
	}
	usort($out, static fn($a, $b) => ($a->menu_order <=> $b->menu_order) ?: ($a->ID <=> $b->ID));
	return $out;
}
function wp_insert_post($arr, $wp_error = false) {
	$id = $GLOBALS['m_next_post_id']++;
	$GLOBALS['m_posts'][$id] = (object) array(
		'ID' => $id,
		'post_type' => $arr['post_type'] ?? 'post',
		'post_parent' => (int) ($arr['post_parent'] ?? 0),
		'post_author' => get_current_user_id(),
		'post_status' => $arr['post_status'] ?? 'draft',
		'post_title' => $arr['post_title'] ?? '',
		'menu_order' => (int) ($arr['menu_order'] ?? 0),
	);
	return $id;
}
function wp_update_post($arr, $wp_error = false) {
	$id = (int) ($arr['ID'] ?? 0);
	if (!isset($GLOBALS['m_posts'][$id])) { return 0; }
	foreach (array('post_status', 'menu_order', 'post_title') as $k) {
		if (isset($arr[$k])) { $GLOBALS['m_posts'][$id]->$k = $arr[$k]; }
	}
	return $id;
}
function wp_kses_post($s) { return (string) $s; }
function tutor() { return (object) array('lesson_post_type' => 'lesson', 'course_post_type' => 'courses'); }
function tutor_utils() { return new class { public function get_course_id_by_subcontent($id) { return 474; } }; }
function get_permalink($id) { return 'https://example.test/post/' . (int) $id; }
function get_theme_mods() { return $GLOBALS['m_mods']; }
function wp_get_attachment_url($id) { return wp_get_attachment_image_url($id, 'full'); }

class MediaTestWPDB {
	public string $posts = 'wp_posts';
	public string $postmeta = 'wp_postmeta';
	public string $options = 'wp_options';
	public function prepare($sql, ...$args) {
		if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
		$i = 0;
		return preg_replace_callback('/%[ds]/', static function ($m) use ($args, &$i) {
			$v = $args[$i++] ?? '';
			return '%d' === $m[0] ? (string) (int) $v : "'" . str_replace("'", "\\'", (string) $v) . "'";
		}, $sql);
	}
	public function get_var($sql) {
		if (str_contains($sql, 'GET_LOCK') || str_contains($sql, 'IS_USED_LOCK')) { return 1; }
		if (preg_match("/WHERE option_name = '([^']+)'/", $sql, $m)) {
			$val = get_option($m[1], null);
			return null === $val ? null : serialize($val);
		}
		return null;
	}
	public function get_row($sql) {
		if (preg_match('/WHERE ID=(\d+)/', $sql, $m)) { return get_post((int) $m[1]); }
		return null;
	}
	public function get_results($sql) {
		$rows = array();
		if (str_contains($sql, 'AS binding')) {
			foreach ($GLOBALS['m_meta'] as $pid => $meta) {
				$p = get_post($pid);
				if (!$p || !in_array($p->post_type, array('courses', 'lesson'), true)) { continue; }
				if (!isset($meta['_tutor_attachments'], $meta['_cas_private_author_refs'])) { continue; }
				$rows[] = (object) array('post_id' => $pid, 'meta_value' => serialize($meta['_tutor_attachments']), 'binding' => serialize($meta['_cas_private_author_refs']));
			}
			return $rows;
		}
		if (str_contains($sql, "r.meta_key='_tutor_attachments'")) {
			foreach ($GLOBALS['m_meta'] as $pid => $meta) {
				$p = get_post($pid);
				if (!$p || !in_array($p->post_type, array('courses', 'lesson'), true)) { continue; }
				if (!isset($meta['_tutor_attachments'])) { continue; }
				$rows[] = (object) array('post_id' => $pid, 'meta_value' => serialize($meta['_tutor_attachments']));
			}
		}
		return $rows;
	}
}
$wpdb = new MediaTestWPDB();

// Load real modules under test.
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-content-role.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-image-help.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-private-files.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-course-single.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-hero.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-brand.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-home-about.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-home-free-videos.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-courses.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-about.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-content-about-photos.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-content-media.php';

function ok($cond, string $msg): void {
	if (!$cond) {
		fwrite(STDERR, "FAIL: {$msg}\n");
		exit(1);
	}
}

// =========================================================================
// H2: Deleted course photo attachment deadlock fix
// =========================================================================
$GLOBALS['m_meta'][474] = array(
	'_cas_course_photo_large' => 478, // deleted
	'_cas_course_photo_1'     => 118, // trashed
	'_cas_course_photo_2'     => 119, // private
	'_cas_course_photo_3'     => 115, // valid public image
	'_cas_course_photo_4'     => 480, // deleted
	'_cas_home_course_image'  => 476, // deleted
);
$details = array('ID' => 474);
foreach ($GLOBALS['m_hooks']['tutor_course_details_response'][10] as $cb) {
	$details = $cb($details);
}
ok(array('id' => 0, 'url' => '') === $details['_cas_course_photo_large'], 'H2 deleted photo hydrates as id=0');
ok(array('id' => 0, 'url' => '') === $details['_cas_course_photo_1'], 'H2 trashed photo hydrates as id=0');
ok(array('id' => 0, 'url' => '') === $details['_cas_course_photo_2'], 'H2 private photo hydrates as id=0');
ok(115 === $details['_cas_course_photo_3']['id'] && '' !== $details['_cas_course_photo_3']['url'], 'H2 valid public photo hydrates normally');
ok(array('id' => 0, 'url' => '') === $details['_cas_home_course_image'], 'H2 deleted homepage override hydrates as id=0');

// delete_attachment cleans all 6 keys
$GLOBALS['m_meta'][474]['_cas_course_photo_large'] = 115;
$GLOBALS['m_meta'][474]['_cas_home_course_image'] = 115;
cas_course_cleanup_deleted_photo(115);
ok(!isset($GLOBALS['m_meta'][474]['_cas_course_photo_large']), 'H2 delete_attachment cleans _cas_course_photo_large');
ok(!isset($GLOBALS['m_meta'][474]['_cas_course_photo_3']), 'H2 delete_attachment cleans _cas_course_photo_3');
ok(!isset($GLOBALS['m_meta'][474]['_cas_home_course_image']), 'H2 delete_attachment cleans _cas_home_course_image');
ok(6 === count($GLOBALS['m_deleted_metadata']), 'H2 delete_attachment sweeps all 6 keys in cas_course_image_fields()');

// =========================================================================
// H3: Sibling private-file read tolerance (deleted 623 next to valid 624)
// =========================================================================
$GLOBALS['m_meta'][622] = array(
	'_tutor_attachments'       => array(623, 624), // 623 does NOT exist in m_posts!
	'_cas_private_author_refs' => array('source' => 622, 'course' => 474, 'ids' => array(623, 624)),
);
// Course author (user 5) can still download valid sibling 624
$GLOBALS['m_user'] = array('id' => 5, 'logged_in' => true, 'admin' => false, 'content_user' => true, 'manage_cas_content' => true, 'upload_files' => true);
ok(true === cas_private_author_can_download(624), 'H3 author can download valid sibling 624 despite stale deleted 623');
// Enrolled student (user 20) can still download valid sibling 624
$GLOBALS['m_user'] = array('id' => 20, 'logged_in' => true, 'admin' => false, 'content_user' => false, 'manage_cas_content' => false, 'upload_files' => false);
\Tutor\Models\EnrollmentModel::$enrolled = array(20 => array(474 => true));
ok(true === cas_private_can_download(624), 'H3 enrolled student can download valid sibling 624 despite stale deleted 623');
// Non-enrolled student (user 21) is still denied
$GLOBALS['m_user']['id'] = 21;
ok(false === cas_private_can_download(624), 'H3 non-enrolled student remains denied');
// Strict validation on writes still rejects deleted 623
$GLOBALS['m_user'] = array('id' => 5, 'logged_in' => true, 'admin' => false, 'content_user' => true, 'manage_cas_content' => true, 'upload_files' => true);
$GLOBALS['m_filter'] = 'update_post_metadata';
$write_denied = false;
try { cas_private_guard_metadata(null, 622, '_tutor_attachments', array(623, 624)); } catch (MediaAbort $e) { $write_denied = (403 === $e->status); }
ok($write_denied, 'H3 write guard still rejects deleted attachment ID 623');

// =========================================================================
// M1: _cas_home_course_image in CAS_PRIVATE_PUBLIC_IMAGE_KEYS
// =========================================================================
ok(in_array('_cas_home_course_image', CAS_PRIVATE_PUBLIC_IMAGE_KEYS, true), 'M1 _cas_home_course_image is in CAS_PRIVATE_PUBLIC_IMAGE_KEYS');
$priv_denied = false;
try { cas_private_guard_metadata(null, 474, '_cas_home_course_image', 119); } catch (MediaAbort $e) { $priv_denied = (403 === $e->status); }
ok($priv_denied, 'M1 blocks assigning private attachment 119 to _cas_home_course_image');

// =========================================================================
// M2: PHP ternary precedence fix on Homepage — Custom Image ! help
// =========================================================================
$home_help = cas_course_image_field_help_text('_cas_home_course_image');
ok(str_contains($home_help, '16:9') && str_contains($home_help, '1280'), 'M2 Homepage — Custom Image helpText includes course-home 16:9 / 1280 x 720 tip');
$gallery_help = cas_course_image_field_help_text('_cas_course_photo_large');
ok(str_contains($gallery_help, '3:2'), 'M2 Gallery photo helpText includes course-gallery tip');

// =========================================================================
// M4: media-new.php in CAS_CONTENT_SCREENS
// =========================================================================
ok(in_array('media-new.php', CAS_CONTENT_SCREENS, true), 'M4 media-new.php is allowed in CAS_CONTENT_SCREENS');

// =========================================================================
// M6: Graceful fallbacks for deleted theme_mods & cas_about_photo_lower_snapshot
// =========================================================================
$deleted_upload = 'https://example.test/wp-content/uploads/2026/12/deleted-photo.jpg';
$deleted_with_crop = $deleted_upload . '#cas-crop=50,50,1.2';
$live_upload = 'https://example.test/wp-content/uploads/2026/12/live-photo.jpg';

ok(true === cas_content_is_missing_local_upload($deleted_upload), 'M6 detects missing local upload');
ok(true === cas_content_is_missing_local_upload($deleted_with_crop), 'M6 detects missing local upload with #cas-crop');
ok(false === cas_content_is_missing_local_upload($live_upload), 'M6 keeps existing local upload');
ok(false === cas_content_is_missing_local_upload('https://example.test/?cas_private_file=624'), 'M6 does not misclassify private file URL');
ok(false === cas_content_is_missing_local_upload('https://external.example/pic.jpg'), 'M6 does not misclassify external URL');

// Frontend fallbacks across all 6 modules
$GLOBALS['m_mods'] = array(
	'cas_home_about_image'       => $deleted_with_crop,
	'cas_home_free_videos_photo' => $deleted_upload,
	'cas_about_portrait'         => $deleted_upload,
	'cas_hero_1_large'           => $deleted_with_crop,
	'cas_hero_2_large'           => '', // explicitly cleared stays empty
	'cas_logo'                   => $deleted_upload,
	'cas_trial_photo'            => $deleted_upload,
);
ok(cas_home_about_default_image() === cas_home_about_image_url(), 'M6 cas_home_about_image_url falls back to shipped default');
ok(cas_home_free_videos_photo_default() === cas_home_free_videos_photo(), 'M6 cas_home_free_videos_photo falls back to shipped default');
ok(get_stylesheet_directory_uri() . '/img/ProfilePic.jpg' === cas_about_value('cas_about_portrait'), 'M6 cas_about_value(cas_about_portrait) falls back to shipped default');
ok(cas_hero_default(1, 'large') === cas_hero_value(1, 'large'), 'M6 cas_hero_value falls back to slide default on deleted upload');
ok('' === cas_hero_value(2, 'large'), 'M6 cas_hero_value preserves explicitly cleared empty slot');
ok('' === cas_hero_img($deleted_upload, '100vw'), 'M6 cas_hero_img refuses to emit 404 img tag for deleted local upload');
ok(get_stylesheet_directory_uri() . '/img/lau-logo.png' === cas_brand_image('cas_logo'), 'M6 cas_brand_image falls back to shipped asset');
$trial_html = cas_render_free_trial();
ok(str_contains($trial_html, 'trial-default.jpg') && !str_contains($trial_html, 'deleted-photo.jpg'), 'M6 cas_render_free_trial falls back to default trial photo');

// Hub prose form image slot resets deleted local upload to '' so unrelated text edits can save,
// while cas_content_hero_image_allowed() stays strictly fail-closed!
ok(false === cas_content_hero_image_allowed($deleted_upload), 'M6 security: cas_content_hero_image_allowed STILL rejects deleted local upload');
ok(false === cas_content_hero_image_allowed('https://example.test/?cas_private_file=624'), 'M6 security: cas_content_hero_image_allowed STILL rejects private file URL');
ob_start();
cas_content_image_slot('cas_about_portrait', 'cas_page_fields[cas_about_portrait]', $deleted_upload, array(
	'label' => 'Portrait photograph',
	'default' => get_stylesheet_directory_uri() . '/img/ProfilePic.jpg',
	'restore' => true,
), true);
$slot_html = ob_get_clean();
ok(str_contains($slot_html, 'name="cas_page_fields[cas_about_portrait]" value=""'), 'M6 image slot clears deleted local upload input to empty string');
ok(str_contains($slot_html, 'cas-hero-media-missing'), 'M6 image slot shows non-blocking missing-image notice');

// Snapshot pruning on delete_attachment + commit_stand_in() skips missing IDs
$GLOBALS['m_options'][CAS_ABOUT_LOWER_SNAPSHOT] = array(901, 99999, 902);
cas_about_photo_prune_deleted_attachment(99999);
ok(array(901, 902) === $GLOBALS['m_options'][CAS_ABOUT_LOWER_SNAPSHOT], 'M6 delete_attachment prunes deleted ID from cas_about_photo_lower_snapshot');

// Pre-existing missing ID in snapshot (deleted before hook ran) is skipped cleanly during commit_stand_in()
$GLOBALS['m_options'] = array(CAS_ABOUT_LOWER_SNAPSHOT => array(901, 88888, 902));
$committed = cas_about_photos_commit_stand_in('live-drawing-lower');
ok(2 === $committed, 'M6 commit_stand_in skips missing attachment 88888 and prepares remaining 2 valid photos');
// Existing private attachment in snapshot is STILL rejected
$GLOBALS['m_options'] = array(CAS_ABOUT_LOWER_SNAPSHOT => array(901, 119));
$bad_commit = cas_about_photos_commit_stand_in('live-drawing-lower');
// Reset posts/ready first so commit runs fresh
$GLOBALS['m_posts'] = array_filter($GLOBALS['m_posts'], static fn($p) => $p->post_type !== CAS_ABOUT_PHOTO_POST_TYPE);
$GLOBALS['m_options'] = array(CAS_ABOUT_LOWER_SNAPSHOT => array(901, 119));
$bad_commit = cas_about_photos_commit_stand_in('live-drawing-lower');
ok(is_wp_error($bad_commit), 'M6 commit_stand_in STILL rejects existing private attachment 119');

// =========================================================================
// Item 16: casHeroMedia Heartbeat nonce refresh
// =========================================================================
$GLOBALS['m_user'] = array('id' => 5, 'logged_in' => true, 'admin' => false, 'content_user' => true, 'manage_cas_content' => true, 'upload_files' => true);
$hb = cas_content_hero_heartbeat_refresh(array(), array('cas_hero_media_refresh' => 1));
ok('nonce:cas_hero_media' === ($hb['cas_hero_media_nonce'] ?? ''), 'Item 16 heartbeat_received refreshes cas_hero_media_nonce for authorized editor');
$hb_noop = cas_content_hero_heartbeat_refresh(array('other' => 1), array());
ok(!isset($hb_noop['cas_hero_media_nonce']), 'Item 16 heartbeat_received ignores unrelated ticks');
$GLOBALS['m_user']['upload_files'] = false;
$hb_denied = cas_content_hero_heartbeat_refresh(array(), array('cas_hero_media_refresh' => 1));
ok(!isset($hb_denied['cas_hero_media_nonce']), 'Item 16 heartbeat_received omits nonce without upload_files');

echo "PASS: all Track 1 media safety, course-photo deadlock, sibling-file, ! help, fallback, snapshot, and heartbeat tests\n";
}
