<?php
/**
 * Offline unit tests for cas-private-files.php deleted-attachment save bug fixes:
 *  1. delete_attachment cleanup removes deleted ID from _tutor_attachments and _cas_private_author_refs
 *  2. cas_private_editor_attachments() filters nonexistent/deleted attachment IDs
 *  3. cas_private_guard_metadata() returns structured JSON {status_code, message} during wp_doing_ajax()
 *
 * Run: php tests/test_private_deleted_attachment.php
 */

declare(strict_types=1);

$tmp = sys_get_temp_dir() . '/cas-private-deleted-' . getmypid() . '-' . bin2hex(random_bytes(4));
mkdir($tmp . '/cas-private/623', 0700, true);
file_put_contents($tmp . '/cas-private/623/sheet.pdf', 'private pdf');
mkdir($tmp . '/cas-private/624', 0700, true);
file_put_contents($tmp . '/cas-private/624/keep.pdf', 'keep pdf');
mkdir($tmp . '/uploads/626', 0700, true);
file_put_contents($tmp . '/uploads/626/public.pdf', 'public pdf');

register_shutdown_function(static function () use ($tmp): void {
	if (!is_dir($tmp)) {
		return;
	}
	$it = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($tmp, RecursiveDirectoryIterator::SKIP_DOTS),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ($it as $entry) {
		if ($entry->isDir()) {
			@rmdir($entry->getPathname());
		} else {
			@unlink($entry->getPathname());
		}
	}
	@rmdir($tmp);
});

define('ABSPATH', $tmp . '/wp/');
define('DB_NAME', 'cas_test');
define('CAS_PRIVATE_DIR', $tmp . '/cas-private');

class CasGuardAbort extends RuntimeException {
	public string $kind;
	public int $statusCode;
	public $payload;
	public function __construct(string $kind, int $statusCode, $payload) {
		parent::__construct($kind . ':' . $statusCode);
		$this->kind = $kind;
		$this->statusCode = $statusCode;
		$this->payload = $payload;
	}
}

$GLOBALS['test_posts'] = array(
	100 => (object) array('ID' => 100, 'post_type' => 'courses', 'post_parent' => 0, 'post_author' => 5, 'post_status' => 'publish'),
	200 => (object) array('ID' => 200, 'post_type' => 'topics', 'post_parent' => 100, 'post_author' => 5, 'post_status' => 'publish'),
	622 => (object) array('ID' => 622, 'post_type' => 'lesson', 'post_parent' => 200, 'post_author' => 5, 'post_status' => 'publish'),
	630 => (object) array('ID' => 630, 'post_type' => 'lesson', 'post_parent' => 200, 'post_author' => 5, 'post_status' => 'publish'),
	623 => (object) array('ID' => 623, 'post_type' => 'attachment', 'post_parent' => 0, 'post_author' => 5, 'post_status' => 'inherit'),
	624 => (object) array('ID' => 624, 'post_type' => 'attachment', 'post_parent' => 0, 'post_author' => 5, 'post_status' => 'inherit'),
	625 => (object) array('ID' => 625, 'post_type' => 'attachment', 'post_parent' => 0, 'post_author' => 5, 'post_status' => 'inherit'),
	626 => (object) array('ID' => 626, 'post_type' => 'attachment', 'post_parent' => 0, 'post_author' => 5, 'post_status' => 'inherit'),
	627 => (object) array('ID' => 627, 'post_type' => 'attachment', 'post_parent' => 0, 'post_author' => 9, 'post_status' => 'inherit'),
	628 => (object) array('ID' => 628, 'post_type' => 'attachment', 'post_parent' => 0, 'post_author' => 5, 'post_status' => 'inherit'),
);
$GLOBALS['test_meta'] = array();
$GLOBALS['test_user'] = array('id' => 5, 'logged_in' => true, 'admin' => false, 'content_user' => true, 'manage_cas_content' => true);
$GLOBALS['test_doing_ajax'] = false;
$GLOBALS['test_current_filter'] = '';
$GLOBALS['test_lock_fail'] = false;
$GLOBALS['test_hooks'] = array();

function add_action($hook, $cb, $priority = 10, $args = 1) { $GLOBALS['test_hooks'][$hook][] = $cb; }
function add_filter($hook, $cb, $priority = 10, $args = 1) { $GLOBALS['test_hooks'][$hook][] = $cb; }
function doing_action($hook) { return false; }
function current_filter() { return $GLOBALS['test_current_filter']; }
function wp_doing_ajax() { return (bool) $GLOBALS['test_doing_ajax']; }
function wp_send_json($response, $status_code = null) {
	throw new CasGuardAbort('json', (int) ($status_code ?? 200), $response);
}
function wp_die($message = '', $title = '', $args = array()) {
	throw new CasGuardAbort('wp_die', (int) ($args['response'] ?? 500), $message);
}
function is_serialized($data) {
	if (!is_string($data)) { return false; }
	$data = trim($data);
	return 'N;' === $data || (bool) preg_match('/^[aOsibd]:/', $data);
}
function cas_content_is_user($uid) { return !empty($GLOBALS['test_user']['content_user']); }
function get_current_user_id() { return (int) ($GLOBALS['test_user']['id'] ?? 0); }
function is_user_logged_in() { return !empty($GLOBALS['test_user']['logged_in']); }
function current_user_can($cap, ...$args) {
	if ('manage_options' === $cap) { return !empty($GLOBALS['test_user']['admin']); }
	if ('manage_cas_content' === $cap) { return !empty($GLOBALS['test_user']['manage_cas_content']); }
	if ('edit_post' === $cap) {
		$id = (int) ($args[0] ?? 0);
		$p = $GLOBALS['test_posts'][$id] ?? null;
		return $p && (!empty($GLOBALS['test_user']['admin']) || (int) $p->post_author === get_current_user_id());
	}
	return false;
}
function get_post($id) { return $GLOBALS['test_posts'][(int) $id] ?? null; }
function get_post_type($id) { return isset($GLOBALS['test_posts'][(int) $id]) ? $GLOBALS['test_posts'][(int) $id]->post_type : false; }
function get_post_meta($id, $key = '', $single = false) {
	$val = $GLOBALS['test_meta'][(int) $id][$key] ?? null;
	if (null === $val) { return $single ? '' : array(); }
	return $single ? $val : array($val);
}
function metadata_exists($type, $id, $key) { return array_key_exists($key, $GLOBALS['test_meta'][(int) $id] ?? array()); }
function update_post_meta($id, $key, $value) {
	$prev = $GLOBALS['test_current_filter'];
	$GLOBALS['test_current_filter'] = 'update_post_metadata';
	try {
		$check = cas_private_guard_metadata(null, (int) $id, $key, $value);
		if (null !== $check) { return (bool) $check; }
	} finally {
		$GLOBALS['test_current_filter'] = $prev;
	}
	$GLOBALS['test_meta'][(int) $id][$key] = $value;
	return true;
}
function delete_post_meta($id, $key, $value = '') {
	$prev = $GLOBALS['test_current_filter'];
	$GLOBALS['test_current_filter'] = 'delete_post_metadata';
	try {
		$check = cas_private_guard_metadata(null, (int) $id, $key, $value);
		if (null !== $check) { return (bool) $check; }
	} finally {
		$GLOBALS['test_current_filter'] = $prev;
	}
	unset($GLOBALS['test_meta'][(int) $id][$key]);
	return true;
}
function wp_attachment_is_image($id) { return (int) $id === 628; }
function get_attached_file($id) { return ''; }
function wp_get_attachment_url($id) { return ''; }
function get_theme_mods() { return array(); }
function untrailingslashit($v) { return rtrim($v, '/\\'); }
function home_url($path = '') { return 'http://example.test' . $path; }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }

class TestWPDB {
	public string $posts = 'wp_posts';
	public string $postmeta = 'wp_postmeta';

	public function prepare($sql, ...$args) {
		if (count($args) === 1 && is_array($args[0])) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback('/%[ds]/', static function ($m) use ($args, &$i) {
			$v = $args[$i++] ?? '';
			return '%d' === $m[0] ? (string) (int) $v : "'" . str_replace("'", "\\'", (string) $v) . "'";
		}, $sql);
	}

	public function esc_like($v) { return addcslashes((string) $v, '_%\\'); }

	public function get_var($sql) {
		if (str_contains($sql, 'GET_LOCK')) {
			return $GLOBALS['test_lock_fail'] ? 0 : 1;
		}
		if (str_contains($sql, 'IS_USED_LOCK')) {
			return 1;
		}
		return null;
	}

	public function get_col($sql) { return array(); }

	public function get_row($sql) {
		if (preg_match('/WHERE ID=(\d+)/', $sql, $m)) {
			return $GLOBALS['test_posts'][(int) $m[1]] ?? null;
		}
		return null;
	}

	public function get_results($sql) {
		$rows = array();
		if (str_contains($sql, 'AS binding')) {
			foreach ($GLOBALS['test_meta'] as $postId => $meta) {
				$post = $GLOBALS['test_posts'][$postId] ?? null;
				if (!$post || !in_array($post->post_type, array('courses', 'lesson'), true)) { continue; }
				if (!array_key_exists('_tutor_attachments', $meta) || !array_key_exists('_cas_private_author_refs', $meta)) { continue; }
				$rows[] = (object) array(
					'post_id' => $postId,
					'meta_value' => serialize($meta['_tutor_attachments']),
					'binding' => serialize($meta['_cas_private_author_refs']),
				);
			}
			return $rows;
		}
		$key = null;
		if (preg_match("/r\.meta_key='([^']+)'/", $sql, $m)) {
			$key = $m[1];
		}
		if (null === $key) { return array(); }
		foreach ($GLOBALS['test_meta'] as $postId => $meta) {
			$post = $GLOBALS['test_posts'][$postId] ?? null;
			if (!$post || !in_array($post->post_type, array('courses', 'lesson'), true)) { continue; }
			if (!array_key_exists($key, $meta)) { continue; }
			$rows[] = (object) array(
				'post_id' => $postId,
				'meta_value' => serialize($meta[$key]),
			);
		}
		return $rows;
	}
}
$wpdb = new TestWPDB();

require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-private-files.php';

function assert_eq($actual, $expected, string $msg): void {
	if ($actual !== $expected) {
		fwrite(STDERR, "FAIL: {$msg}\nExpected: " . var_export($expected, true) . "\nActual:   " . var_export($actual, true) . "\n");
		exit(1);
	}
}

// ---------------------------------------------------------------------------
// 1. delete_attachment removes deleted ID from _tutor_attachments & _cas_private_author_refs
//    (both sole-item deletion -> meta deleted, and multi-item -> remaining items preserved)
// ---------------------------------------------------------------------------
$GLOBALS['test_meta'] = array(
	623 => array('_cas_private' => 1),
	624 => array('_cas_private' => 1),
	625 => array('_cas_private' => 1),
	626 => array(), // non-private attachment
	627 => array('_cas_private' => 1),
	628 => array(), // public image
	622 => array(
		'_tutor_attachments' => array('623', '624'),
		'_cas_private_author_refs' => array('source' => 622, 'course' => 100, 'ids' => array(623, 624)),
	),
	100 => array(
		'_tutor_attachments' => array(623),
		'_cas_private_author_refs' => array('source' => 100, 'course' => 100, 'ids' => array(623)),
	),
	630 => array(
		'_tutor_attachments' => array(624),
		'_cas_private_author_refs' => array('source' => 630, 'course' => 100, 'ids' => array(624)),
	),
);

// Non-admin content author deletes attachment 623: guards must not block internal cleanup.
cas_private_on_delete(623);

assert_eq(get_post_meta(622, '_tutor_attachments', true), array('624'), 'Lesson 622 keeps remaining attachment 624');
assert_eq(
	get_post_meta(622, '_cas_private_author_refs', true),
	array('source' => 622, 'course' => 100, 'ids' => array(624)),
	'Lesson 622 author refs binding updated to [624]'
);
assert_eq(metadata_exists('post', 100, '_tutor_attachments'), false, 'Course 100 _tutor_attachments deleted when empty');
assert_eq(metadata_exists('post', 100, '_cas_private_author_refs'), false, 'Course 100 _cas_private_author_refs deleted when empty');
assert_eq(get_post_meta(630, '_tutor_attachments', true), array(624), 'Unrelated Lesson 630 untouched');
assert_eq(is_dir($tmp . '/cas-private/623'), false, 'Deleted private attachment 623 folder removed');
assert_eq(is_file($tmp . '/cas-private/624/keep.pdf'), true, 'Remaining private attachment 624 folder preserved');

// Non-private attachment 626 deletion also cleans up _tutor_attachments without touching public uploads folder.
$GLOBALS['test_meta'][622]['_tutor_attachments'] = array('626');
$GLOBALS['test_meta'][622]['_cas_private_author_refs'] = array('source' => 622, 'course' => 100, 'ids' => array(626));
cas_private_on_delete(626);
assert_eq(metadata_exists('post', 622, '_tutor_attachments'), false, 'Non-private deleted attachment removed from _tutor_attachments');
assert_eq(metadata_exists('post', 622, '_cas_private_author_refs'), false, 'Non-private deleted attachment removed from _cas_private_author_refs');
assert_eq(is_file($tmp . '/uploads/626/public.pdf'), true, 'Non-private uploads folder left untouched by private cleanup');

// ---------------------------------------------------------------------------
// 2. cas_private_editor_attachments() filters nonexistent/deleted attachment IDs
// ---------------------------------------------------------------------------
// Simulate attachment 623 permanently deleted from wp_posts.
unset($GLOBALS['test_posts'][623]);
$GLOBALS['test_meta'][630] = array(
	'_tutor_attachments' => array(624),
	'_cas_private_author_refs' => array('source' => 630, 'course' => 100, 'ids' => array(624)),
);

$rawResponse = array(
	'attachments' => array(
		(object) array('id' => 623, 'title' => 'Ghost deleted file'),
		(object) array('id' => 622, 'title' => 'Not an attachment'),
		(object) array('id' => 624, 'title' => 'Authorized private file'),
		(object) array('id' => 627, 'title' => 'Foreign private file'),
		(object) array('id' => 628, 'title' => 'Public file'),
	),
	'course_attachments' => array(
		array('id' => 623, 'title' => 'Ghost deleted file'),
		array('id' => 624, 'title' => 'Authorized private file'),
	),
);

// Content user: ghosts, non-attachments, and unauthorized private files are all filtered out.
$GLOBALS['test_user'] = array('id' => 5, 'logged_in' => true, 'admin' => false, 'content_user' => true, 'manage_cas_content' => true);
$filteredContent = cas_private_editor_attachments($rawResponse);
assert_eq(
	array_map(static fn($a) => (int) ((array) $a)['id'], $filteredContent['attachments']),
	array(624, 628),
	'Content editor response keeps only existing authorized attachments'
);
assert_eq(
	array_map(static fn($a) => (int) ((array) $a)['id'], $filteredContent['course_attachments']),
	array(624),
	'Content editor course_attachments strips ghost ID 623'
);

// Administrator: ghosts and non-attachments are STILL filtered out; real attachments remain.
$GLOBALS['test_user'] = array('id' => 1, 'logged_in' => true, 'admin' => true, 'content_user' => false, 'manage_cas_content' => false);
$filteredAdmin = cas_private_editor_attachments($rawResponse);
assert_eq(
	array_map(static fn($a) => (int) ((array) $a)['id'], $filteredAdmin['attachments']),
	array(624, 627, 628),
	'Admin editor response still strips ghost ID 623 and non-attachment 622'
);

// ---------------------------------------------------------------------------
// 3. cas_private_guard_metadata() returns structured JSON during wp_doing_ajax(),
//    and preserves wp_die() when not doing AJAX.
// ---------------------------------------------------------------------------
$GLOBALS['test_user'] = array('id' => 5, 'logged_in' => true, 'admin' => false, 'content_user' => true, 'manage_cas_content' => true);

// 3a. AJAX denial on nonexistent attachment ID 623 -> JSON {status_code: 403, message: ...}
$GLOBALS['test_doing_ajax'] = true;
$GLOBALS['test_current_filter'] = 'update_post_metadata';
$caught = null;
try {
	cas_private_guard_metadata(null, 622, '_tutor_attachments', array('623'));
} catch (CasGuardAbort $e) {
	$caught = $e;
}
assert_eq($caught !== null, true, 'AJAX guard denial must abort execution');
assert_eq($caught->kind, 'json', 'AJAX guard denial must call wp_send_json');
assert_eq($caught->statusCode, 403, 'AJAX guard denial HTTP status is 403');
assert_eq(
	$caught->payload,
	array('status_code' => 403, 'message' => 'You may only assign files to your own real course or lesson.'),
	'AJAX guard denial returns Tutor-compatible {status_code, message}'
);

// 3b. AJAX 409 lock contention -> JSON {status_code: 409, message: ...}
$GLOBALS['test_lock_fail'] = true;
$caught409 = null;
try {
	cas_private_guard_metadata(null, 622, '_tutor_attachments', array('628'));
} catch (CasGuardAbort $e) {
	$caught409 = $e;
}
$GLOBALS['test_lock_fail'] = false;
assert_eq($caught409 !== null, true, 'AJAX 409 lock contention must abort');
assert_eq($caught409->kind, 'json', 'AJAX 409 lock contention returns JSON');
assert_eq($caught409->statusCode, 409, 'AJAX 409 lock contention HTTP status is 409');
assert_eq(
	$caught409->payload,
	array('status_code' => 409, 'message' => 'An image is being saved elsewhere. Please try again.'),
	'AJAX 409 payload matches Tutor format'
);

// 3c. Non-AJAX denial -> preserves plain wp_die() with HTTP 403
$GLOBALS['test_doing_ajax'] = false;
$caughtDie = null;
try {
	cas_private_guard_metadata(null, 622, '_tutor_attachments', array('623'));
} catch (CasGuardAbort $e) {
	$caughtDie = $e;
}
assert_eq($caughtDie !== null, true, 'Non-AJAX guard denial must abort');
assert_eq($caughtDie->kind, 'wp_die', 'Non-AJAX guard denial preserves wp_die');
assert_eq($caughtDie->statusCode, 403, 'Non-AJAX guard denial HTTP status is 403');
assert_eq($caughtDie->payload, 'You may only assign files to your own real course or lesson.', 'Non-AJAX wp_die message preserved');

echo "PASS: deleted-attachment cleanup, ghost-ID editor filtering, and AJAX JSON guard responses\n";
