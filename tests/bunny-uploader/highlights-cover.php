<?php
/** Offline check of the cover payload parser and actual public Highlights markup. */
define( 'ABSPATH', __DIR__ );
define( 'DB_NAME', 'offline_test' );
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function add_shortcode( ...$args ) {}
function wp_unslash( $value ) { return stripslashes( $value ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function esc_html( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }
function esc_url( $value ) { return esc_html( $value ); }
function get_post_meta( $id, $key, $single ) {
	if ( '_video' === $key ) { return $GLOBALS['video']; }
	return '_cas_private' === $key && 11 === $id;
}
function get_post_type( $id ) { return $id >= 10 && $id <= 22 && 16 !== $id ? 'attachment' : 'post'; }
function get_post_status( $id ) {
	return array( 13 => 'private', 14 => 'trash', 101 => 'draft', 102 => 'pending', 103 => 'future', 104 => 'trash' )[ $id ] ?? 'publish';
}
function get_post_status_object( $status ) { return (object) array( 'public' => 'publish' === $status ); }
function wp_get_post_parent_id( $id ) { return array( 17 => 100, 18 => 101, 19 => 102, 20 => 103, 21 => 104, 22 => 105 )[ $id ] ?? 0; }
function get_post_field( $field, $id ) { return 'post_password' === $field && 105 === $id ? 'protected' : ''; }
function wp_attachment_is_image( $id ) { return 12 !== $id; }
function current_user_can( $cap, $id ) { return 'read_post' === $cap && 15 !== $id; }
function wp_get_attachment_image_url( $id, $size ) { return '/uploads/cover-' . $id . '.jpg'; }
function wp_get_attachment_image( $id, $size, $icon, $attrs ) {
	return '<img class="' . esc_html( $attrs['class'] ) . '" src="' . wp_get_attachment_image_url( $id, $size ) . '" alt="">';
}
function cas_lesson_film( $id ) { return array( 'src' => $GLOBALS['video']['source_embedded'] ?? '', 'native' => '' ); }
require __DIR__ . '/../../wp-content/themes/hello-elementor-child/inc/cas-course-single.php';
require __DIR__ . '/../../wp-content/themes/hello-elementor-child/inc/cas-private-files.php';
require __DIR__ . '/../../wp-content/plugins/cas-bunny-uploader/includes.php';
function check( $passed, $message ) { if ( ! $passed ) { throw new RuntimeException( $message ); } }
function render_highlights( $value ) {
	$GLOBALS['video'] = $value;
	ob_start();
	cas_render_course_highlights( 30 );
	return ob_get_clean();
}
check( 10 === CAS_Bunny_Uploader::cover_choice( addslashes( '{"id":10,"url":"https://ignored.invalid/"}' ) ), 'Use the attachment ID, not the submitted URL.' );
check( 0 === CAS_Bunny_Uploader::cover_choice( 'null' ), 'Native image removal must clear.' );
foreach ( array( 'false', '{"id":-1}', '{"id":true}', '{"id":[]}', '{"id":"99999999999999999999999999"}', array( 'id' => 10 ) ) as $value ) {
	try { CAS_Bunny_Uploader::cover_choice( $value ); throw new LogicException( 'Invalid pick accepted.' ); }
	catch ( RuntimeException $e ) { check( 400 === json_decode( $e->getMessage(), true )[2], 'Malformed selection must be rejected.' ); }
}
check( '/uploads/cover-10.jpg' === CAS_Bunny_Uploader::cover_url( 10 ), 'Accessible public image has a server preview URL.' );
check( CAS_Bunny_Uploader::cover_url( 17 ), 'A public parent without a password remains eligible.' );
foreach ( array( 11, 12, 13, 14, 15, 16, 18, 19, 20, 21, 22 ) as $unavailable ) { check( ! CAS_Bunny_Uploader::cover_url( $unavailable ), 'Unavailable images cannot be assigned.' ); }
$embed = array( 'source_embedded' => 'https://video.invalid/film', 'runtime' => array( 'seconds' => 9 ) );
$html = render_highlights( array( 'poster' => 10 ) + $embed );
check( str_contains( $html, 'src="/uploads/cover-10.jpg"' ) && str_contains( $html, 'Show video player' ), 'Public Highlights uses the saved cover before the player.' );
check( str_contains( $html, 'data-cas-media-src="https://video.invalid/film"' ) && ! preg_match( '/<iframe[^>]*\s+src=/', $html ), 'The existing privacy gate still controls the external player.' );
check( str_contains( $html, '9s' ), 'Preview duration is unchanged.' );
foreach ( array( 11, 12, 13, 14, 16, 18, 19, 20, 21, 22 ) as $unavailable ) { check( ! str_contains( render_highlights( array( 'poster' => $unavailable ) + $embed ), 'co-hl-poster' ), 'Invalid or private covers are never rendered.' ); }
check( ! str_contains( render_highlights( $embed ), 'Show video player' ), 'Uncovered videos retain the prior presentation.' );
check( str_contains( render_highlights( array( 'poster' => 10 ) ), 'cover-10.jpg' ), 'The image is independent of a selected video.' );
check( str_contains( render_highlights( array() ), 'co-highlight-empty' ), 'No video and no cover retain the empty fallback.' );
echo "PASS: Highlights cover payload, media permission, public markup and video privacy\n";

// Exercise the advisory-lock protocol with a DB stand-in, not simulated requests.
$wpdb = new class {
	public $posts = 'wp_posts';
	public $answers = array( 0, 1, 1, 0, 1 );
	public $statements = array();
	function prepare( $sql, $name ) { return array( $sql, $name ); }
	function get_var( $statement ) {
		$this->statements[] = $statement;
		return array_shift( $this->answers );
	}
};
check( ! cas_private_image_write_lock( 10 ), 'Busy image is not writable.' );
check( cas_private_image_write_lock( 10 ), 'An available image can be reserved.' );
check( cas_private_image_write_lock( 10 ), 'Nested use checks the current connection without acquiring twice.' );
check( ! cas_private_image_write_lock( 10 ), 'A lost connection is not treated as still holding the lock.' );
check( cas_private_image_write_lock( 17 ), 'Different images use independent locks.' );
check( $wpdb->statements[0][1] === $wpdb->statements[2][1] && $wpdb->statements[0][1] !== $wpdb->statements[4][1], 'Lock keys are scoped by image.' );
register_shutdown_function( static function () use ( $wpdb ) {
	check( 'SELECT RELEASE_LOCK(%s)' === $wpdb->statements[5][0] && 'SELECT RELEASE_LOCK(%s)' === $wpdb->statements[6][0], 'Both acquired locks release at request end.' );
	echo "PASS: scoped image lock contention, ownership and release
";
} );
