<?php
/**
 * Offline unit tests for the Read-Only Bunny Video Dashboard & Courses Hub entry point:
 * - Access control: cas_owner (manage_cas_content) & admin allowed; subscriber/logged-out denied (403)
 * - cas_content_allowed_pages includes 'cas-bunny-dashboard'
 * - Zero delete/purge/edit/upload controls or secrets in HTML output
 * - UK & HK timestamps rendered; Estimated Purge rendered ONLY on unassociated rows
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
	public function __construct( $c = '', $m = '' ) { $this->code = $c; $this->message = $m; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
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
assert_true( CAS_Bunny_Dashboard::can_view(), 'cas_owner (manage_cas_content) must have read-only access' );

$GLOBALS['test_caps'] = array( 'manage_options' => true ); // admin
assert_true( CAS_Bunny_Dashboard::can_view(), 'Administrator (manage_options) must have access' );

// 2. Allowed admin pages filter includes cas-bunny-dashboard.
$allowed = apply_filters( 'cas_content_allowed_pages', array( 'cas-content-hub' ) );
assert_true( in_array( 'cas-bunny-dashboard', $allowed, true ), 'cas_content_allowed_pages must include cas-bunny-dashboard' );

// 3. Render dashboard markup with associated Ready, unassociated Ready, and Processing videos.
$t0 = strtotime( '2026-12-25 10:00:00 UTC' );
$up = CAS_Bunny_Inventory::format_uk_hk( strtotime( '2026-12-24 13:28:00 UTC' ) );
$pg = CAS_Bunny_Inventory::format_uk_hk( $t0 + 6 * DAY_IN_SECONDS );
$sw = CAS_Bunny_Inventory::format_uk_hk( $t0 + 12 * HOUR_IN_SECONDS );
$gn = CAS_Bunny_Inventory::format_uk_hk( $t0 );

$inventory = array(
	'summary' => array(
		'total_count'             => 4,
		'in_use_count'            => 3,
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
			'course_title'             => 'Watercolour Trees',
			'course_status'            => 'publish',
			'course_status_label'      => 'Published',
			'placement_label'          => 'Lesson: Introduction to Sketching Tools',
			'trash_note'               => '',
			'estimated_purge_at'       => null,
			'estimated_purge_uk'       => '',
			'estimated_purge_hk'       => '',
			'estimated_purge_relative' => '',
			'preview_url'              => 'https://iframe.mediadelivery.net/embed/734616/50a79b27-a32b-4a0f-9d53-81bbc065c7c3?autoplay=false&preload=false&token=signedtok123&expires=1800000000',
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
			'course_title'             => '',
			'course_status'            => '',
			'course_status_label'      => '',
			'placement_label'          => 'Not linked on site',
			'trash_note'               => '',
			'estimated_purge_at'       => $t0 + 6 * DAY_IN_SECONDS,
			'estimated_purge_uk'       => $pg['uk'],
			'estimated_purge_hk'       => $pg['hk'],
			'estimated_purge_relative' => 'in 6 days',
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
			'course_title'             => 'Watercolour Trees',
			'course_status'            => 'draft',
			'course_status_label'      => 'Draft',
			'placement_label'          => 'Upload in progress: Lesson 2',
			'trash_note'               => '',
			'estimated_purge_at'       => null,
			'estimated_purge_uk'       => '',
			'estimated_purge_hk'       => '',
			'estimated_purge_relative' => '',
			'preview_url'              => '',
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
			'course_title'             => 'Archived Demo Course',
			'course_status'            => 'trash',
			'course_status_label'      => 'In Trash (protected until emptied)',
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

// Read-only security & Content Hub theme alignment assertions.
assert_true( '1.3.2' === CAS_Bunny_Dashboard::ASSET_VERSION, 'Dashboard asset version must be bumped to 1.3.2' );
assert_true( str_contains( $html, 'data-cas-rendered-at="' ), 'Dashboard root must include render timestamp attribute' );
assert_true( str_contains( $html, 'id="cas-bd-spotlight-expiry"' ) && str_contains( $html, 'Refresh List' ), 'Spotlight modal must include hidden 1-hour expiry notice prompting Refresh List' );
assert_true( str_contains( $html, 'In Trash (protected until emptied)' ), 'Trashed video row must clearly render In Trash (protected until emptied)' );
assert_true( str_contains( $html, 'Protected while in WordPress Trash until emptied' ), 'Trashed video purge cell must explain Trash protection' );
assert_true( str_contains( $html, 'wrap cas-content-ui cas-bd-wrap' ), 'Dashboard must use shared Content Hub .cas-content-ui wrapper' );
assert_true( str_contains( $html, 'cas-editor-header cas-bd-header' ), 'Dashboard header must align with Content Hub .cas-editor-header' );
assert_true( str_contains( $html, 'cas-bd-kpi cas-leather' ), 'KPI cards must use Content Hub .cas-leather stitched texture' );
assert_true( str_contains( $html, '<thead class="cas-leather">' ), 'Table header must use Content Hub .cas-leather texture' );
assert_true( ! str_contains( $html, 'vz-test.b-cdn.net/50a79b27' ), 'Unsigned b-cdn.net thumbnail must not render a broken <img> tag' );
assert_true( ! str_contains( $html, CAS_BUNNY_TOKEN_KEY ), 'Signing key must NEVER appear in dashboard HTML' );
assert_true( ! str_contains( $html, '<form' ), 'Read-only dashboard must contain zero mutation forms' );
assert_true( ! preg_match( '/<button[^>]*>\s*(?:Delete|Purge|Rename|Remove|Upload|Edit)\b/i', $html ), 'Read-only dashboard must expose zero delete/purge/rename/upload/edit buttons' );
assert_true( str_contains( $html, 'data-cas-bunny-dashboard="readonly"' ), 'Readonly dashboard root present' );

// Content Hub shared stylesheet screen hook includes cas-bunny-dashboard.
$_GET['page']         = 'cas-bunny-dashboard';
$GLOBALS['test_caps'] = array( 'manage_cas_content' => true );
assert_true( cas_content_ui_screen(), 'cas_content_ui_screen() must include cas-bunny-dashboard' );
assert_true( cas_content_ui_is_hub_styled(), 'cas_content_ui_is_hub_styled() must enable Hub theme on cas-bunny-dashboard' );
unset( $_GET['page'] );

// UK & HK timestamps and conditional Estimated Purge assertions.
assert_true( str_contains( $html, '24 Dec 2026, 13:28 GMT' ), 'UK upload time rendered' );
assert_true( str_contains( $html, '24 Dec 2026, 21:28 HKT' ), 'HK upload time rendered' );
assert_true( str_contains( $html, 'in 6 days' ), 'Unassociated row shows relative purge countdown' );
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
assert_true( str_contains( $list_render_html, 'cas-bd-pill--status-ready">Ready</span>' ), 'Item 379: Ready row renders Ready pill' );
assert_true( str_contains( $list_render_html, 'cas-bd-pill--status-processing">Processing (75%)</span>' ), 'Item 379: Half-encoded row renders Processing (75%) pill' );
assert_true( 1 === substr_count( $list_render_html, 'Preview unavailable' ), 'Item 379: Exactly one row (the half-encoded video) renders Preview unavailable' );

echo "PASS: read-only Bunny Video Dashboard access control, secret-free markup, UK/HK purge display, and Courses Hub card link\n";
