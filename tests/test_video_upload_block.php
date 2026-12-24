<?php
/** Offline unit tests for server-side video/* upload blocking in cas-content-media.php. */
define( 'ABSPATH', __DIR__ . '/' );

class WP_User {
	public $ID;
	public $is_admin;
	public function __construct( $id, $is_admin = false ) {
		$this->ID = $id;
		$this->is_admin = $is_admin;
	}
}

$GLOBALS['test_is_admin'] = false;
$GLOBALS['test_filters'] = array();
$GLOBALS['test_user_admins'] = array( 1 => false, 2 => true );

function add_action( ...$args ) {}
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['test_filters'][ $hook ][] = array( $callback, $priority, $accepted_args );
}
function current_user_can( $cap ) {
	return 'manage_options' === $cap ? (bool) $GLOBALS['test_is_admin'] : true;
}
function user_can( $user, $cap ) {
	if ( 'manage_options' !== $cap ) { return true; }
	if ( $user instanceof WP_User ) { return (bool) $user->is_admin; }
	return ! empty( $GLOBALS['test_user_admins'][ (int) $user ] );
}
function wp_get_mime_types() {
	return array(
		'jpg|jpeg|jpe' => 'image/jpeg',
		'png'          => 'image/png',
		'pdf'          => 'application/pdf',
		'docx'         => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'ogg'          => 'audio/ogg',
		'mp4|m4v'      => 'video/mp4',
		'mov|qt'       => 'video/quicktime',
		'webm'         => 'video/webm',
		'avi'          => 'video/avi',
		'ogv'          => 'video/ogg',
	);
}
function wp_check_filetype( $filename, $mimes = null ) {
	$mimes = is_array( $mimes ) ? $mimes : wp_get_mime_types();
	$ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
	foreach ( $mimes as $exts => $mime ) {
		if ( in_array( $ext, explode( '|', $exts ), true ) ) {
			return array( 'ext' => $ext, 'type' => $mime );
		}
	}
	return array( 'ext' => false, 'type' => false );
}

require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-content-media.php';

function assert_true( $cond, $msg ) {
	if ( ! $cond ) {
		throw new RuntimeException( 'FAIL: ' . $msg );
	}
}

// 1. Verify hooks are registered on both upload prefilter, sideload prefilter, and upload_mimes.
foreach ( array( 'wp_handle_upload_prefilter', 'wp_handle_sideload_prefilter' ) as $hook ) {
	assert_true(
		! empty( $GLOBALS['test_filters'][ $hook ] ) && 'cas_content_block_video_upload' === $GLOBALS['test_filters'][ $hook ][0][0],
		"Expected cas_content_block_video_upload on {$hook}"
	);
}
assert_true(
	! empty( $GLOBALS['test_filters']['upload_mimes'] ) && 'cas_content_filter_upload_mimes' === $GLOBALS['test_filters']['upload_mimes'][0][0],
	'Expected cas_content_filter_upload_mimes on upload_mimes'
);

// 2. Non-admin (cas_owner) video uploads are blocked with the clear Bunny Stream message.
$GLOBALS['test_is_admin'] = false;

$blocked_cases = array(
	array( 'name' => 'Tree221126-English_UK_with_captions.mp4', 'type' => 'video/mp4', 'tmp_name' => '', 'error' => 0 ),
	array( 'name' => 'StudioClip.MOV', 'type' => 'video/quicktime', 'tmp_name' => '', 'error' => 0 ),
	array( 'name' => 'spoofed.webm', 'type' => 'application/octet-stream', 'tmp_name' => '', 'error' => 0 ),
	array( 'name' => 'raw-capture.mkv', 'type' => '', 'tmp_name' => '', 'error' => 0 ),
	array( 'name' => 'unknown.bin', 'type' => 'video/mp4', 'tmp_name' => '', 'error' => 0 ),
);
foreach ( $blocked_cases as $case ) {
	$res = cas_content_block_video_upload( $case );
	assert_true(
		CAS_CONTENT_VIDEO_UPLOAD_ERROR === $res['error'],
		'Expected video block error for ' . $case['name'] . ' (got: ' . var_export( $res['error'], true ) . ')'
	);
}

// 3. Disguised MP4 file renamed to .jpg with image/jpeg MIME header is caught via magic bytes (finfo).
$tmp_mp4 = tempnam( sys_get_temp_dir(), 'cas_vid_' );
// Minimal ISO Base Media File (MP4 ftyp box) recognized as video/mp4 by libmagic.
file_put_contents( $tmp_mp4, "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" );
try {
	$disguised = cas_content_block_video_upload( array(
		'name'     => 'totally-a-photo.jpg',
		'type'     => 'image/jpeg',
		'tmp_name' => $tmp_mp4,
		'error'    => 0,
	) );
	assert_true(
		CAS_CONTENT_VIDEO_UPLOAD_ERROR === $disguised['error'],
		'Disguised MP4 magic bytes must be blocked even with .jpg name and image/jpeg header'
	);
} finally {
	@unlink( $tmp_mp4 );
}

// 4. Non-admin allowed files (images, PDFs, Office docs, audio) pass through untouched.
$tmp_png = tempnam( sys_get_temp_dir(), 'cas_img_' );
file_put_contents( $tmp_png, "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x02\x00\x00\x00\x90wS\xde" );
try {
	$allowed_cases = array(
		array( 'name' => 'reference.jpg', 'type' => 'image/jpeg', 'tmp_name' => '', 'error' => 0 ),
		array( 'name' => 'swatch.png', 'type' => 'image/png', 'tmp_name' => $tmp_png, 'error' => 0 ),
		array( 'name' => 'worksheet.pdf', 'type' => 'application/pdf', 'tmp_name' => '', 'error' => 0 ),
		array( 'name' => 'notes.docx', 'type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'tmp_name' => '', 'error' => 0 ),
		array( 'name' => 'voice-note.ogg', 'type' => 'audio/ogg', 'tmp_name' => '', 'error' => 0 ),
	);
	foreach ( $allowed_cases as $case ) {
		$res = cas_content_block_video_upload( $case );
		assert_true( 0 === $res['error'], 'Allowed file must not be blocked: ' . $case['name'] );
	}
} finally {
	@unlink( $tmp_png );
}

// 5. Existing upload errors are preserved without overwriting.
$pre_errored = cas_content_block_video_upload( array(
	'name'  => 'clip.mp4',
	'type'  => 'video/mp4',
	'error' => 'The uploaded file exceeds upload_max_filesize.',
) );
assert_true( 'The uploaded file exceeds upload_max_filesize.' === $pre_errored['error'], 'Existing upload error must be preserved' );

// 6. upload_mimes strips video/* for non-admins and preserves images/PDFs/docs/audio.
$filtered_mimes = cas_content_filter_upload_mimes( wp_get_mime_types() );
assert_true( ! isset( $filtered_mimes['mp4|m4v'] ), 'mp4 must be stripped from upload_mimes for non-admins' );
assert_true( ! isset( $filtered_mimes['mov|qt'] ), 'mov must be stripped from upload_mimes for non-admins' );
assert_true( ! isset( $filtered_mimes['webm'] ), 'webm must be stripped from upload_mimes for non-admins' );
assert_true( ! isset( $filtered_mimes['ogv'] ), 'ogv must be stripped from upload_mimes for non-admins' );
assert_true( isset( $filtered_mimes['jpg|jpeg|jpe'] ) && isset( $filtered_mimes['png'] ) && isset( $filtered_mimes['pdf'] ) && isset( $filtered_mimes['ogg'] ), 'Non-video mimes must remain allowed' );

// 7. Administrator (manage_options) is unaffected for both upload prefilter and upload_mimes.
$GLOBALS['test_is_admin'] = true;
$admin_res = cas_content_block_video_upload( array(
	'name'     => 'admin-demo.mp4',
	'type'     => 'video/mp4',
	'tmp_name' => '',
	'error'    => 0,
) );
assert_true( 0 === $admin_res['error'], 'manage_options administrator must not be blocked from video uploads' );

$admin_mimes = cas_content_filter_upload_mimes( wp_get_mime_types() );
assert_true( isset( $admin_mimes['mp4|m4v'] ) && isset( $admin_mimes['webm'] ), 'manage_options administrator keeps video mimes' );

// Also check explicit user parameter on upload_mimes (both WP_User and numeric user ID).
$GLOBALS['test_is_admin'] = false;
$explicit_admin_mimes = cas_content_filter_upload_mimes( wp_get_mime_types(), new WP_User( 2, true ) );
assert_true( isset( $explicit_admin_mimes['mp4|m4v'] ), 'Explicit admin WP_User keeps video mimes' );
$explicit_owner_mimes = cas_content_filter_upload_mimes( wp_get_mime_types(), new WP_User( 1, false ) );
assert_true( ! isset( $explicit_owner_mimes['mp4|m4v'] ), 'Explicit cas_owner WP_User has video mimes stripped' );
$explicit_id_admin = cas_content_filter_upload_mimes( wp_get_mime_types(), 2 );
assert_true( isset( $explicit_id_admin['mp4|m4v'] ), 'Explicit admin user ID keeps video mimes' );

echo "PASS: server-side video/* upload block (non-admin blocked, admin unaffected, images/PDFs/docs allowed, magic bytes checked)\n";
