<?php
/**
 * Offline unit tests for the Bunny Video Dashboard & Courses Hub entry point:
 * - Access control: cas_owner (manage_cas_content) & admin allowed; subscriber/logged-out denied (403)
 * - cas_content_allowed_pages includes 'cas-bunny-dashboard'
 * - Decluttered table markup: zero Published pill, single role badge in Associated Course,
 *   clean Associated Lesson (no "Lesson:" prefix), plain Est. Purge & dot-text Status (no pills),
 *   Action states (Assign / Change / Managed on page / Not ready / In Trash)
 * - Accessible Change Association modal & ASSET_VERSION 1.4.0
 * - Zero delete/purge/rename/upload controls or secrets in HTML output
 * - Ready videos get server-signed preview URLs; Processing/Failed videos have no preview trigger
 * - Content Hub Courses card links directly to View Bunny Video Dashboard
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'CAS_BUNNY_TOKEN_KEY', 'super-secret-signing-key-never-in-html' );

class WP_Error {
	public $code;
	public $message;
	public $data;
	public function __construct( $c = '', $m = '', $d = '' ) { $this->code = $c; $this->message = $m; $this->data = $d; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function add_action( ...$a ) {}
function add_filter( $h, $cb, $p = 10, $n = 1 ) { $GLOBALS['test_filters'][ $h ][] = $cb; }
function apply_filters( $h, $v, ...$a ) {
	foreach ( $GLOBALS['test_filters'][ $h ] ?? array() as $cb ) { $v = $cb( $v, ...$a ); }
	return $v;
}
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $s, $d = '' ) { return esc_html( $s ); }
function __( $s, $d = '' ) { return $s; }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function admin_url( $p = '' ) { return 'https://crystalau.com/wp-admin/' . ltrim( $p, '/' ); }
function home_url( $p = '' ) { return 'https://crystalau.com/' . ltrim( $p, '/' ); }
function wp_nonce_url( $u, $a ) { return $u . '&_wpnonce=testnonce'; }
function get_page_by_path( $s ) { return null; }
function get_permalink( $p ) { return ''; }
function get_post_type_object( $t ) {
	return (object) array( 'cap' => (object) array( 'edit_posts' => 'edit_posts' ) );
}
function get_current_user_id() { return 5; }
function cas_about_photos_page_slug( $s ) { return 'cas-about-' . $s; }
define( 'CAS_ABOUT_PHOTO_POST_TYPE', 'cas_about_photo' );

$GLOBALS['test_caps'] = array();
function current_user_can( $cap ) { return ! empty( $GLOBALS['test_caps'][ $cap ] ); }

class WP_Die_Exception extends RuntimeException {
	public $status;
	public function __construct( $msg, $status = 403 ) {
		parent::__construct( $msg );
		$this->status = $status;
	}
}
function wp_die( $msg = '', $title = '', $args = array() ) {
	$status = is_array( $args ) ? (int) ( $args['response'] ?? 500 ) : (int) $args;
	throw new WP_Die_Exception( (string) $msg, $status );
}

require __DIR__ . '/../wp-content/plugins/cas-bunny-uploader/inventory.php';
require __DIR__ . '/../wp-content/plugins/cas-bunny-uploader/dashboard.php';
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-content-hub.php';
define( 'CAS_CONTENT_CAP', 'manage_cas_content' );
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-content-ui.php';

CAS_Bunny_Dashboard::boot();

function assert_true( $cond, $msg ) {
	if ( ! $cond ) {
		throw new RuntimeException( 'FAIL: ' . $msg );
	}
}

// 1. Access control checks.
$GLOBALS['test_caps'] = array(); // logged out / subscriber
assert_true( ! CAS_Bunny_Dashboard::can_view(), 'Subscriber/logged-out must not view dashboard' );
$denied_403 = false;
try {
	CAS_Bunny_Dashboard::render_page();
} catch ( WP_Die_Exception $e ) {
	$denied_403 = ( 403 === $e->status );
}
assert_true( $denied_403, 'Unauthorized render_page() must abort with HTTP 403' );

$GLOBALS['test_caps'] = array( 'manage_cas_content' => true ); // cas_owner
assert_true( CAS_Bunny_Dashboard::can_view(), 'cas_owner (manage_cas_content) must have dashboard access' );

$GLOBALS['test_caps'] = array( 'manage_options' => true ); // admin
assert_true( CAS_Bunny_Dashboard::can_view(), 'Administrator (manage_options) must have access' );

// 2. Allowed admin pages filter includes cas-bunny-dashboard.
$allowed = apply_filters( 'cas_content_allowed_pages', array( 'cas-content-hub' ) );
assert_true( in_array( 'cas-bunny-dashboard', $allowed, true ), 'cas_content_allowed_pages must include cas-bunny-dashboard' );

// 3. Render dashboard markup covering Lesson, Highlights, Unassociated, Processing, External (Free Video), and Trashed rows.
$t0 = strtotime( '2026-12-25 10:00:00 UTC' );
$up = CAS_Bunny_Inventory::format_uk_hk( strtotime( '2026-12-24 13:28:00 UTC' ) );
$pg = CAS_Bunny_Inventory::format_uk_hk( $t0 + 6 * DAY_IN_SECONDS );
$sw = CAS_Bunny_Inventory::format_uk_hk( $t0 + 12 * HOUR_IN_SECONDS );
$gn = CAS_Bunny_Inventory::format_uk_hk( $t0 );

$inventory = array(
	'summary' => array(
		'total_count'             => 6,
		'in_use_count'            => 5,
		'unassociated_count'      => 1,
		'processing_failed_count' => 1,
		'total_storage_bytes'     => 2500000000,
		'total_storage_formatted' => '2.33 GB',
		'grace_days'              => 7,
		'next_sweep_ts'           => $t0 + 12 * HOUR_IN_SECONDS,
		'next_sweep_uk'           => $sw['uk'],
		'next_sweep_hk'           => $sw['hk'],
		'generated_at'            => $t0,
		'generated_uk'            => $gn['uk'],
		'generated_hk'            => $gn['hk'],
	),
	'videos'  => array(
		array(
			'guid'                     => '50a79b27-a32b-4a0f-9d53-81bbc065c7c3',
			'title'                    => 'Introduction to Sketching Tools',
			'status_key'               => 'ready',
			'status_label'             => 'Ready',
			'duration_formatted'       => '2:46',
			'storage_formatted'        => '291.8 MB',
			'resolution_label'         => '1080p · 1920×1080 · 25 fps',
			'format_label'             => 'HLS Stream',
			'views'                    => 14,
			'thumbnail_url'            => 'https://vz-test.b-cdn.net/50a79b27-a32b-4a0f-9d53-81bbc065c7c3/thumbnail.jpg',
			'uploaded_uk'              => $up['uk'],
			'uploaded_hk'              => $up['hk'],
			'associated'               => true,
			'in_trash'                 => false,
			'protected'                => true,
			'course_id'                => 34,
			'course_title'             => 'Watercolour Trees',
			'course_status'            => 'publish',
			'course_status_label'      => 'Published',
			'course_status_short'      => '',
			'role_type'                => 'lesson',
			'role_label'               => 'Lesson',
			'lesson_id'                => 101,
			'lesson_title'             => 'Introduction to Sketching Tools',
			'lesson_status'            => 'publish',
			'lesson_status_short'      => '',
			'external_source_label'    => '',
			'has_external_refs'        => false,
			'tutor_slots'              => array(
				array( 'key' => 'lesson:101', 'post_type' => 'lesson', 'post_id' => 101, 'role' => 'lesson', 'course_id' => 34, 'course_title' => 'Watercolour Trees', 'lesson_title' => 'Introduction to Sketching Tools' ),
			),
			'action_state'             => 'change',
			'placement_label'          => 'Lesson: Introduction to Sketching Tools',
			'trash_note'               => '',
			'estimated_purge_at'       => null,
			'estimated_purge_uk'       => '',
			'estimated_purge_hk'       => '',
			'estimated_purge_relative' => '',
			'preview_url'              => 'https://iframe.mediadelivery.net/embed/734616/50a79b27-a32b-4a0f-9d53-81bbc065c7c3?autoplay=false&preload=false&token=signedtok123&expires=1800000000',
		),
		array(
			'guid'                     => '11111111-1111-4111-8111-111111111111',
			'title'                    => 'Watercolour Trees Trailer',
			'status_key'               => 'ready',
			'status_label'             => 'Ready',
			'duration_formatted'       => '1:18',
			'storage_formatted'        => '88.4 MB',
			'resolution_label'         => '1080p · 1920×1080 · x264',
			'format_label'             => 'HLS Stream',
			'views'                    => 45,
			'thumbnail_url'            => '',
			'uploaded_uk'              => $up['uk'],
			'uploaded_hk'              => $up['hk'],
			'associated'               => true,
			'in_trash'                 => false,
			'protected'                => true,
			'course_id'                => 34,
			'course_title'             => 'Watercolour Trees',
			'course_status'            => 'publish',
			'course_status_label'      => 'Published',
			'course_status_short'      => '',
			'role_type'                => 'highlights',
			'role_label'               => 'Highlights',
			'lesson_id'                => 0,
			'lesson_title'             => '',
			'lesson_status'            => '',
			'lesson_status_short'      => '',
			'external_source_label'    => '',
			'has_external_refs'        => false,
			'tutor_slots'              => array(
				array( 'key' => 'courses:34', 'post_type' => 'courses', 'post_id' => 34, 'role' => 'highlights', 'course_id' => 34, 'course_title' => 'Watercolour Trees', 'lesson_title' => '' ),
			),
			'action_state'             => 'change',
			'placement_label'          => 'Course Highlights',
			'trash_note'               => '',
			'estimated_purge_at'       => null,
			'estimated_purge_uk'       => '',
			'estimated_purge_hk'       => '',
			'estimated_purge_relative' => '',
			'preview_url'              => 'https://iframe.mediadelivery.net/embed/734616/11111111-1111-4111-8111-111111111111?autoplay=false&preload=false&token=signedtok111&expires=1800000000',
		),
		array(
			'guid'                     => '9846596e-5f9c-47cc-8f4a-acd37762e75e',
			'title'                    => 'Unused Test Recording',
			'status_key'               => 'ready',
			'status_label'             => 'Ready',
			'duration_formatted'       => '15:59',
			'storage_formatted'        => '1.37 GB',
			'resolution_label'         => '1080p · 1920×1080 · x264',
			'format_label'             => 'HLS / .mp4',
			'views'                    => 0,
			'thumbnail_url'            => '',
			'uploaded_uk'              => $up['uk'],
			'uploaded_hk'              => $up['hk'],
			'associated'               => false,
			'in_trash'                 => false,
			'protected'                => false,
			'course_id'                => 0,
			'course_title'             => '',
			'course_status'            => '',
			'course_status_label'      => '',
			'course_status_short'      => '',
			'role_type'                => 'unassociated',
			'role_label'               => '',
			'lesson_id'                => 0,
			'lesson_title'             => '',
			'lesson_status'            => '',
			'lesson_status_short'      => '',
			'external_source_label'    => '',
			'has_external_refs'        => false,
			'tutor_slots'              => array(),
			'action_state'             => 'assign',
			'placement_label'          => 'Not linked on site',
			'trash_note'               => '',
			'estimated_purge_at'       => $t0 + 6 * DAY_IN_SECONDS,
			'estimated_purge_uk'       => $pg['uk'],
			'estimated_purge_hk'       => $pg['hk'],
			'estimated_purge_relative' => 'In 6 days',
			'preview_url'              => 'https://iframe.mediadelivery.net/embed/734616/9846596e-5f9c-47cc-8f4a-acd37762e75e?autoplay=false&preload=false&token=signedtok456&expires=1800000000',
		),
		array(
			'guid'                     => '77777777-7777-4777-8777-777777777777',
			'title'                    => 'Encoding Clip',
			'status_key'               => 'processing',
			'status_label'             => 'Processing (62%)',
			'duration_formatted'       => '0:00',
			'storage_formatted'        => '48.0 MB',
			'resolution_label'         => '—',
			'format_label'             => 'Video Stream',
			'views'                    => 0,
			'thumbnail_url'            => '',
			'uploaded_uk'              => $up['uk'],
			'uploaded_hk'              => $up['hk'],
			'associated'               => true,
			'in_trash'                 => false,
			'protected'                => true,
			'course_id'                => 35,
			'course_title'             => 'Autumn Landscapes',
			'course_status'            => 'draft',
			'course_status_label'      => 'Draft',
			'course_status_short'      => 'Draft',
			'role_type'                => 'lesson',
			'role_label'               => 'Lesson',
			'lesson_id'                => 102,
			'lesson_title'             => 'Sky Washes',
			'lesson_status'            => 'draft',
			'lesson_status_short'      => 'Draft',
			'external_source_label'    => '',
			'has_external_refs'        => false,
			'tutor_slots'              => array(),
			'action_state'             => 'not_ready',
			'placement_label'          => 'Upload in progress: Sky Washes',
			'trash_note'               => '',
			'estimated_purge_at'       => null,
			'estimated_purge_uk'       => '',
			'estimated_purge_hk'       => '',
			'estimated_purge_relative' => '',
			'preview_url'              => '',
		),
		array(
			'guid'                     => '66666666-6666-4666-8666-666666666666',
			'title'                    => 'Brush Control Free Tip',
			'status_key'               => 'ready',
			'status_label'             => 'Ready',
			'duration_formatted'       => '3:12',
			'storage_formatted'        => '145.0 MB',
			'resolution_label'         => '1080p · 1920×1080 · x264',
			'format_label'             => 'HLS Stream',
			'views'                    => 200,
			'thumbnail_url'            => '',
			'uploaded_uk'              => $up['uk'],
			'uploaded_hk'              => $up['hk'],
			'associated'               => true,
			'in_trash'                 => false,
			'protected'                => true,
			'course_id'                => 0,
			'course_title'             => '',
			'course_status'            => 'publish',
			'course_status_label'      => 'Published',
			'course_status_short'      => '',
			'role_type'                => 'external',
			'role_label'               => 'Free Video',
			'lesson_id'                => 0,
			'lesson_title'             => '',
			'lesson_status'            => '',
			'lesson_status_short'      => '',
			'external_source_label'    => 'Brush Control Tip',
			'has_external_refs'        => true,
			'tutor_slots'              => array(),
			'action_state'             => 'managed_externally',
			'placement_label'          => 'Free Video: Brush Control Tip',
			'trash_note'               => '',
			'estimated_purge_at'       => null,
			'estimated_purge_uk'       => '',
			'estimated_purge_hk'       => '',
			'estimated_purge_relative' => '',
			'preview_url'              => 'https://iframe.mediadelivery.net/embed/734616/66666666-6666-4666-8666-666666666666?autoplay=false&preload=false&token=signedtok666&expires=1800000000',
		),
		array(
			'guid'                     => '88888888-8888-4888-8888-888888888888',
			'title'                    => 'Trashed Course Lesson',
			'status_key'               => 'ready',
			'status_label'             => 'Ready',
			'duration_formatted'       => '4:10',
			'storage_formatted'        => '112.0 MB',
			'resolution_label'         => '1080p · 1920×1080 · x264',
			'format_label'             => 'HLS Stream',
			'views'                    => 0,
			'thumbnail_url'            => '',
			'uploaded_uk'              => $up['uk'],
			'uploaded_hk'              => $up['hk'],
			'associated'               => false,
			'in_trash'                 => true,
			'protected'                => true,
			'course_id'                => 36,
			'course_title'             => 'Archived Demo Course',
			'course_status'            => 'trash',
			'course_status_label'      => 'In Trash (protected until emptied)',
			'course_status_short'      => 'In Trash',
			'role_type'                => 'lesson',
			'role_label'               => 'Lesson',
			'lesson_id'                => 103,
			'lesson_title'             => 'Old Demo',
			'lesson_status'            => 'trash',
			'lesson_status_short'      => 'Trash',
			'external_source_label'    => '',
			'has_external_refs'        => false,
			'tutor_slots'              => array(),
			'action_state'             => 'trashed',
			'placement_label'          => 'In Trash (protected until emptied) — Lesson: Old Demo',
			'trash_note'               => 'In Trash (protected until emptied) — Lesson: Old Demo',
			'estimated_purge_at'       => null,
			'estimated_purge_uk'       => '',
			'estimated_purge_hk'       => '',
			'estimated_purge_relative' => '',
			'preview_url'              => 'https://iframe.mediadelivery.net/embed/734616/88888888-8888-4888-8888-888888888888?autoplay=false&preload=false&token=signedtok789&expires=1800000000',
		),
	),
);

$html = CAS_Bunny_Dashboard::render_markup( $inventory, 'https://crystalau.com/wp-admin/admin.php?page=cas-content-hub', 'https://crystalau.com/wp-admin/admin.php?page=cas-bunny-dashboard&refresh=1&_wpnonce=abc', false );

// Asset version & Content Hub alignment assertions.
assert_true( '1.5.0' === CAS_Bunny_Dashboard::ASSET_VERSION, 'Dashboard asset version must be bumped to 1.5.0' );
assert_true( str_contains( $html, 'data-cas-bunny-dashboard="manage"' ), 'Dashboard root uses manage mode' );
assert_true( str_contains( $html, 'data-cas-rendered-at="' ), 'Dashboard root must include render timestamp attribute' );
assert_true( str_contains( $html, 'id="cas-bd-spotlight-expiry"' ) && str_contains( $html, 'Refresh List' ), 'Spotlight modal must include hidden 1-hour expiry notice prompting Refresh List' );
assert_true( str_contains( $html, 'wrap cas-content-ui cas-bd-wrap' ), 'Dashboard must use shared Content Hub .cas-content-ui wrapper' );
assert_true( str_contains( $html, 'cas-editor-header cas-bd-header' ), 'Dashboard header must align with Content Hub .cas-editor-header' );
assert_true( str_contains( $html, 'cas-bd-kpi cas-leather' ), 'KPI cards must use Content Hub .cas-leather stitched texture' );
assert_true( str_contains( $html, '<thead class="cas-leather">' ), 'Table header must use Content Hub .cas-leather texture' );
assert_true( ! str_contains( $html, 'Read-Only</span>' ), 'Header must drop legacy Read-Only pill now that safe association controls exist' );
assert_true( str_contains( $html, 'Upload new videos directly, preview Ready videos, or assign, move, and unlink them' ), 'Subtitle accurately describes direct upload, preview, assign/move/unlink, and 7-day purge' );

// Header button hierarchy: + Upload Video is primary; Refresh List is secondary.
assert_true( str_contains( $html, 'class="button button-primary cas-bd-upload-btn" id="cas-bd-upload-open">+ Upload Video</button>' ), '+ Upload Video must be the single primary header button' );
assert_true( str_contains( $html, 'class="button cas-bd-refresh-btn" id="cas-bd-refresh-btn"' ), 'Refresh List must be demoted to quiet secondary button (no button-primary)' );
assert_true( ! str_contains( $html, 'button-primary cas-bd-refresh-btn' ), 'Refresh List must NOT have button-primary class' );

// Item 387: All optional columns rendered BEFORE Action in BOTH <thead> and <tbody>!
$thead_html = '';
if ( preg_match( '#<thead[^>]*>(.*?)</thead>#s', $html, $tm ) ) {
	$thead_html = $tm[1];
}
assert_true( '' !== $thead_html, 'Table head must exist' );
$pos_action_th = strpos( $thead_html, 'class="cas-bd-col-action"' );
assert_true( false !== $pos_action_th, 'Action header column must exist' );
foreach ( array( 'status', 'duration', 'storage', 'resolution', 'format', 'guid', 'views' ) as $opt_col ) {
	$pos_col = strpos( $thead_html, 'data-cas-col="' . $opt_col . '"' );
	assert_true( false !== $pos_col && $pos_col < $pos_action_th, "Optional header column {$opt_col} must render BEFORE Action" );
}
if ( preg_match( '#<tr\s+class="cas-bd-row[^>]*>(.*?)</tr>#s', $html, $rm ) ) {
	$first_row     = $rm[1];
	$pos_action_td = strpos( $first_row, 'class="cas-bd-cell-action"' );
	assert_true( false !== $pos_action_td, 'Action body cell must exist' );
	foreach ( array( 'status', 'duration', 'storage', 'resolution', 'format', 'guid', 'views' ) as $opt_col ) {
		$pos_td = strpos( $first_row, 'data-cas-col="' . $opt_col . '"' );
		assert_true( false !== $pos_td && $pos_td < $pos_action_td, "Optional body cell {$opt_col} must render BEFORE Action" );
	}
} else {
	assert_true( false, 'At least one video row must exist' );
}

// Item 387: Upload Setup Modal & Bottom-Right Activity Drawer markup.
assert_true( str_contains( $html, 'id="cas-bd-upload-modal" role="dialog" aria-modal="true"' ), 'Accessible Upload Video setup modal must exist' );
assert_true( str_contains( $html, 'id="cas-bd-upload-dropzone"' ) && str_contains( $html, 'id="cas-bd-upload-title-input"' ), 'Upload modal includes dropzone and editable title input' );
assert_true( str_contains( $html, 'id="cas-bd-upload-dest-library"' ) && str_contains( $html, 'id="cas-bd-upload-dest-lesson"' ) && str_contains( $html, 'id="cas-bd-upload-dest-highlights"' ), 'Upload modal includes 3 destination radio cards' );
assert_true( str_contains( $html, 'id="cas-bd-upload-public-consent"' ) && str_contains( $html, 'id="cas-bd-upload-submit"' ), 'Upload modal includes public playback consent checkbox and submit button' );
assert_true( str_contains( $html, 'id="cas-bd-activity-drawer" role="region" aria-label="Activity and uploads" aria-live="polite"' ), 'Bottom-right Activity & Uploads drawer present with aria-live' );
assert_true( str_contains( $html, 'id="cas-bd-drawer-clear"' ) && str_contains( $html, 'Clear completed' ), 'Activity drawer includes Clear completed button' );
assert_true( str_contains( $html, 'id="cas-bd-drawer-toggle"' ) && str_contains( $html, 'id="cas-bd-drawer-close"' ), 'Activity drawer includes minimize/expand and close buttons' );
assert_true( ! str_contains( $html, 'id="cas-bd-notice"' ), 'Jumping top confirmation banner removed in favour of bottom-right Activity drawer' );

// Item 387: Fluid wide-screen CSS and full-width modal dropdown CSS checks.
$css_src = (string) file_get_contents( __DIR__ . '/../wp-content/plugins/cas-bunny-uploader/assets/dashboard.css' );
assert_true( str_contains( $css_src, 'max-width: 1920px' ) && str_contains( $css_src, 'margin: 0 auto' ), 'dashboard.css must enable fluid centered wide-screen container up to 1920px' );
assert_true( str_contains( $css_src, '96px' ), 'dashboard.css must reserve generous bottom padding (96px) for bottom-right drawer clearance' );
assert_true( str_contains( $css_src, '.cas-bd-modal select' ) && str_contains( $css_src, 'max-width: 100%' ), 'dashboard.css must force modal <select> dropdowns to full 100% width' );
assert_true( str_contains( $css_src, '#3d7489' ), 'dashboard.css must use Content Hub marine-teal #3d7489 for primary upload CTA' );

// Item 387: Local tus-js-client enqueued on dashboard screen (zero external CDN).
$GLOBALS['test_enqueued_scripts'] = array();
$GLOBALS['test_enqueued_styles']  = array();
function plugins_url( $path = '', $file = '' ) { return 'https://crystalau.com/wp-content/plugins/cas-bunny-uploader/' . ltrim( $path, '/' ); }
function wp_enqueue_style( $h, $src = '', $deps = array(), $ver = false ) { $GLOBALS['test_enqueued_styles'][ $h ] = array( 'src' => $src, 'deps' => $deps, 'ver' => $ver ); }
function wp_enqueue_script( $h, $src = '', $deps = array(), $ver = false, $in_footer = false ) { $GLOBALS['test_enqueued_scripts'][ $h ] = array( 'src' => $src, 'deps' => $deps, 'ver' => $ver ); }
function wp_localize_script( $h, $name, $data ) { $GLOBALS['test_localized'][ $h ] = array( 'name' => $name, 'data' => $data ); }
function wp_style_is( $h, $list = 'enqueued' ) { return 'cas-content-ui' === $h; }
function rest_url( $p = '' ) { return 'https://crystalau.com/wp-json/' . ltrim( $p, '/' ); }
function wp_create_nonce( $a = '' ) { return 'nonce-test'; }
$_GET['page']         = 'cas-bunny-dashboard';
$GLOBALS['test_caps'] = array( 'manage_cas_content' => true );
CAS_Bunny_Dashboard::enqueue_assets();
unset( $_GET['page'] );
assert_true( isset( $GLOBALS['test_enqueued_scripts']['cas-bunny-tus'] ), 'Local tus-js-client (cas-bunny-tus) must be enqueued on dashboard screen' );
assert_true( str_contains( $GLOBALS['test_enqueued_scripts']['cas-bunny-tus']['src'], 'vendor/tus.min.js' ), 'cas-bunny-tus must load locally bundled vendor/tus.min.js' );
assert_true( in_array( 'cas-bunny-tus', $GLOBALS['test_enqueued_scripts']['cas-bunny-dashboard']['deps'], true ), 'cas-bunny-dashboard script must depend on cas-bunny-tus' );
assert_true( '1.5.0' === $GLOBALS['test_enqueued_scripts']['cas-bunny-dashboard']['ver'], 'Enqueued dashboard.js version must be 1.5.0' );

// Part 1 decluttered table ("Zero Pill Soup") assertions.
assert_true( str_contains( $html, '<th scope="col" class="cas-bd-col-lesson">Associated Lesson</th>' ), 'Column renamed to Associated Lesson' );
assert_true( str_contains( $html, '<th scope="col" class="cas-bd-col-purge">Est. Purge (UK &amp; HK)</th>' ), 'Column header is Est. Purge (UK & HK)' );
assert_true( str_contains( $html, '<th scope="col" class="cas-bd-col-action">Action</th>' ), 'Action column present' );
assert_true( ! str_contains( $html, 'cas-bd-pill--course-publish' ) && ! str_contains( $html, '>Published<' ), 'Normal published rows must NOT render a Published pill' );
assert_true( ! str_contains( $html, 'cas-bd-pill--unassociated' ), 'Unassociated rows must NOT render an amber pill' );
assert_true( ! str_contains( $html, 'cas-bd-pill--purge' ), 'Est. Purge must NOT render a pill background/border' );
assert_true( ! str_contains( $html, 'cas-bd-pill--status-' ), 'Status must NOT render a pill background/border' );
assert_true( str_contains( $html, 'cas-bd-role-badge cas-bd-role-badge--highlights">Highlights</span>' ), 'Highlights role badge rendered in Associated Course' );
assert_true( str_contains( $html, 'cas-bd-role-badge cas-bd-role-badge--lesson">Lesson</span>' ), 'Lesson role badge rendered in Associated Course' );
assert_true( str_contains( $html, 'cas-bd-role-badge cas-bd-role-badge--external">Free Video</span>' ), 'External reference shows quiet role tag' );
assert_true( str_contains( $html, '<span class="cas-bd-status-note">&middot; Draft</span>' ), 'Draft course/lesson status rendered as plain muted text' );
assert_true( str_contains( $html, '<span class="cas-bd-not-linked">Not linked</span>' ), 'Unassociated row renders quiet muted italic Not linked' );
assert_true( str_contains( $html, '<span class="cas-bd-lesson-title">Introduction to Sketching Tools</span>' ), 'Associated Lesson shows exact lesson title without Lesson: prefix' );
assert_true( ! str_contains( $html, '>Lesson: Introduction to Sketching Tools<' ), 'Associated Lesson must drop Lesson: prefix' );
assert_true( str_contains( $html, '<div class="cas-bd-purge-rel">In 6 days</div>' ), 'Unassociated Est. Purge renders plain countdown text' );
assert_true( str_contains( $html, '<span class="cas-bd-trash-protected"' ) && str_contains( $html, '>In Trash (protected)</span>' ), 'Trashed row renders plain muted In Trash (protected)' );
assert_true( str_contains( $html, 'cas-bd-status cas-bd-status--ready' ) && str_contains( $html, 'cas-bd-status-dot' ), 'Status renders colored dot + plain text' );

// Action column states.
assert_true( str_contains( $html, 'data-cas-assoc-trigger data-guid="9846596e-5f9c-47cc-8f4a-acd37762e75e">Assign</button>' ), 'Unassociated Ready video renders Assign button' );
assert_true( str_contains( $html, 'data-cas-assoc-trigger data-guid="50a79b27-a32b-4a0f-9d53-81bbc065c7c3">Change</button>' ), 'Linked Ready lesson video renders Change button' );
assert_true( str_contains( $html, 'data-cas-assoc-trigger data-guid="11111111-1111-4111-8111-111111111111">Change</button>' ), 'Linked Ready highlights video renders Change button' );
assert_true( str_contains( $html, '<span class="cas-bd-action-muted">Managed on page</span>' ), 'External video renders Managed on page muted indicator' );
assert_true( str_contains( $html, '<span class="cas-bd-action-muted">Not ready</span>' ), 'Processing video renders Not ready muted indicator' );
assert_true( str_contains( $html, '<span class="cas-bd-action-muted">In Trash</span>' ), 'Trashed video renders In Trash muted indicator' );

// Accessible Change Association modal present.
assert_true( str_contains( $html, 'id="cas-bd-assoc-modal" role="dialog" aria-modal="true"' ), 'Accessible Change Association modal present' );
assert_true( str_contains( $html, 'id="cas-bd-public-consent"' ), 'Course Highlights public-playback consent checkbox present' );
assert_true( str_contains( $html, 'id="cas-bd-assoc-warning"' ), 'Live inline warning banner present in modal' );

// Security: zero delete/purge/rename controls, zero secrets, unsigned b-cdn thumbnails skipped.
assert_true( ! str_contains( $html, 'vz-test.b-cdn.net/50a79b27' ), 'Unsigned b-cdn.net thumbnail must not render a broken <img> tag' );
assert_true( ! str_contains( $html, CAS_BUNNY_TOKEN_KEY ), 'Signing key must NEVER appear in dashboard HTML' );
assert_true( ! preg_match( '/<button[^>]*>\s*(?:Delete|Purge|Rename)\b/i', $html ), 'Dashboard must expose zero delete/purge/rename buttons' );

// Bootstrap JSON must not leak signed preview tokens.
if ( preg_match( '#<script type="application/json" id="cas-bd-bootstrap">(.*?)</script>#s', $html, $bm ) ) {
	assert_true( ! str_contains( $bm[1], 'signedtok' ), 'Bootstrap JSON must not contain signed preview tokens' );
} else {
	assert_true( false, 'Bootstrap JSON element must be present' );
}

// Content Hub shared stylesheet screen hook includes cas-bunny-dashboard.
$_GET['page']         = 'cas-bunny-dashboard';
$GLOBALS['test_caps'] = array( 'manage_cas_content' => true );
assert_true( cas_content_ui_screen(), 'cas_content_ui_screen() must include cas-bunny-dashboard' );
assert_true( cas_content_ui_is_hub_styled(), 'cas_content_ui_is_hub_styled() must enable Hub theme on cas-bunny-dashboard' );
unset( $_GET['page'] );

// UK & HK timestamps and conditional Est. Purge assertions.
assert_true( str_contains( $html, '24 Dec 2026, 13:28 GMT' ), 'UK upload time rendered' );
assert_true( str_contains( $html, '24 Dec 2026, 21:28 HKT' ), 'HK upload time rendered' );
assert_true( str_contains( $html, $pg['uk'] ) && str_contains( $html, $pg['hk'] ), 'Unassociated row shows UK & HK purge timestamps' );
assert_true( str_contains( $html, 'data-purge-uk=""' ), 'Associated rows carry empty data-purge-uk' );
assert_true( str_contains( $html, 'token=signedtok123' ), 'Ready video includes server-signed preview URL' );
assert_true( str_contains( $html, 'Preview unavailable' ), 'Processing video omits preview trigger' );

// Optional columns exist in chooser & table.
foreach ( array( 'status', 'duration', 'storage', 'resolution', 'format', 'guid', 'views' ) as $col ) {
	assert_true( str_contains( $html, 'data-cas-col-toggle="' . $col . '"' ), "Column chooser missing {$col}" );
	assert_true( str_contains( $html, 'data-cas-col="' . $col . '"' ), "Table missing column {$col}" );
}

// Error state renders cleanly when inventory fails closed.
$err_html = CAS_Bunny_Dashboard::render_markup( new WP_Error( 'cas_bunny_api_error', 'Bunny Stream could not be reached.' ), '#', '#', false );
assert_true( str_contains( $err_html, 'Unable to load Bunny Stream inventory' ), 'Error state heading rendered' );
assert_true( str_contains( $err_html, 'no automatic deletions run' ), 'Fail-closed notice rendered' );

// 4. Content Hub Courses card includes View Bunny Video Dashboard link for manage_cas_content.
$GLOBALS['test_caps'] = array( 'manage_cas_content' => true, 'edit_posts' => true, 'customize' => true );
ob_start();
cas_content_hub_render();
$hub_html = (string) ob_get_clean();
assert_true( str_contains( $hub_html, 'View Bunny Video Dashboard' ), 'Courses Hub card must render View Bunny Video Dashboard link' );
assert_true( str_contains( $hub_html, 'admin.php?page=cas-bunny-dashboard' ), 'Courses Hub card must point to page=cas-bunny-dashboard' );

// 5. Item 379 regression: real Bunny Stream List Videos payload (outputCodecs: null, containerFormat omitted)
//    classifies as Ready and renders an active Spotlight Preview button (not "Preview unavailable"),
//    while genuine Processing / half-encoded / zero-length / Failed items render "Preview unavailable".
$list_ready_item = array(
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
$list_ready_status = CAS_Bunny_Inventory::classify_status( $list_ready_item );
assert_true( 'ready' === $list_ready_status['key'] && 'Ready' === $list_ready_status['label'], 'Item 379: real List Videos payload with outputCodecs=null must classify as Ready' );
$list_half_status = CAS_Bunny_Inventory::classify_status( array_merge( $list_ready_item, array( 'encodeProgress' => 75 ) ) );
assert_true( 'processing' === $list_half_status['key'] && 'Processing (75%)' === $list_half_status['label'], 'Item 379: encodeProgress < 100 must remain Processing (75%)' );
$list_zero_status = CAS_Bunny_Inventory::classify_status( array_merge( $list_ready_item, array( 'length' => 0 ) ) );
assert_true( 'processing' === $list_zero_status['key'], 'Item 379: zero-length video must remain Processing' );
$list_failed_status = CAS_Bunny_Inventory::classify_status( array_merge( $list_ready_item, array( 'status' => 5 ) ) );
assert_true( 'failed' === $list_failed_status['key'] && 'Failed' === $list_failed_status['label'], 'Item 379: status=5 must classify as Failed' );

$list_render_inv = array(
	'summary' => array(
		'total_count'             => 2,
		'in_use_count'            => 2,
		'unassociated_count'      => 0,
		'processing_failed_count' => 1,
		'total_storage_bytes'     => 305974599,
		'total_storage_formatted' => '291.8 MB',
		'grace_days'              => 7,
		'next_sweep_ts'           => $t0 + 12 * HOUR_IN_SECONDS,
		'next_sweep_uk'           => $sw['uk'],
		'next_sweep_hk'           => $sw['hk'],
		'generated_at'            => $t0,
		'generated_uk'            => $gn['uk'],
		'generated_hk'            => $gn['hk'],
	),
	'videos'  => array(
		array(
			'guid'                     => $list_ready_item['guid'],
			'title'                    => $list_ready_item['title'],
			'status_key'               => $list_ready_status['key'],
			'status_label'             => $list_ready_status['label'],
			'duration_formatted'       => CAS_Bunny_Inventory::format_duration( $list_ready_item['length'] ),
			'storage_formatted'        => CAS_Bunny_Inventory::format_bytes( $list_ready_item['storageSize'] ),
			'resolution_label'         => CAS_Bunny_Inventory::format_resolution_encoding( $list_ready_item ),
			'format_label'             => CAS_Bunny_Inventory::format_container_label( $list_ready_item ),
			'views'                    => $list_ready_item['views'],
			'thumbnail_url'            => '',
			'uploaded_uk'              => $up['uk'],
			'uploaded_hk'              => $up['hk'],
			'associated'               => true,
			'in_trash'                 => false,
			'protected'                => true,
			'course_title'             => 'Watercolour Trees',
			'course_status'            => 'publish',
			'course_status_label'      => 'Published',
			'placement_label'          => 'Lesson: Introduction to Sketching Tools',
			'trash_note'               => '',
			'estimated_purge_at'       => null,
			'estimated_purge_uk'       => '',
			'estimated_purge_hk'       => '',
			'estimated_purge_relative' => '',
			'preview_url'              => 'https://iframe.mediadelivery.net/embed/734616/50a79b27-a32b-4a0f-9d53-81bbc065c7c3?autoplay=false&preload=false&token=signedtok999&expires=1800000000',
		),
		array(
			'guid'                     => '99999999-9999-4999-8999-999999999999',
			'title'                    => 'Half Encoded Clip',
			'status_key'               => $list_half_status['key'],
			'status_label'             => $list_half_status['label'],
			'duration_formatted'       => '2:46',
			'storage_formatted'        => '120.0 MB',
			'resolution_label'         => '1080p · 1920×1080 · 25 fps',
			'format_label'             => 'HLS Stream',
			'views'                    => 0,
			'thumbnail_url'            => '',
			'uploaded_uk'              => $up['uk'],
			'uploaded_hk'              => $up['hk'],
			'associated'               => true,
			'in_trash'                 => false,
			'protected'                => true,
			'course_title'             => 'Watercolour Trees',
			'course_status'            => 'draft',
			'course_status_label'      => 'Draft',
			'placement_label'          => 'Lesson: Half Encoded Clip',
			'trash_note'               => '',
			'estimated_purge_at'       => null,
			'estimated_purge_uk'       => '',
			'estimated_purge_hk'       => '',
			'estimated_purge_relative' => '',
			'preview_url'              => '',
		),
	),
);
$list_render_html = CAS_Bunny_Dashboard::render_markup( $list_render_inv, '#', '#', false );
assert_true( str_contains( $list_render_html, 'data-cas-status="ready"' ), 'Item 379: Ready row renders data-cas-status="ready"' );
assert_true( str_contains( $list_render_html, 'aria-label="Preview Introduction to Sketching Tools"' ), 'Item 379: Ready row renders active Spotlight preview trigger' );
assert_true( str_contains( $list_render_html, 'cas-bd-status--ready' ) && str_contains( $list_render_html, 'Ready' ), 'Item 379: Ready row renders dot-text Ready status' );
assert_true( str_contains( $list_render_html, 'cas-bd-status--processing' ) && str_contains( $list_render_html, 'Processing (75%)' ), 'Item 379: Half-encoded row renders dot-text Processing (75%) status' );
assert_true( 1 === substr_count( $list_render_html, 'Preview unavailable' ), 'Item 379: Exactly one row (the half-encoded video) renders Preview unavailable' );

echo "PASS: Bunny Video Dashboard decluttered table, single role badge, Action states, modal markup, access control, and Courses Hub card link\n";
