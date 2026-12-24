<?php
/** Exercise selection validation and the real native-save callback without WordPress writes. */
define( 'ABSPATH', __DIR__ );
$hooks = array();
function add_action( $name, $callback, ...$args ) { global $hooks; $hooks[ $name ][] = $callback; }
function add_filter( $name, $callback, ...$args ) { add_action( $name, $callback ); }
function add_shortcode( ...$args ) {}
class WP_Error { public function __construct( ...$args ) {} }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_unslash( $value ) { return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return esc_html( $value ); }
function esc_url( $value ) { return esc_attr( $value ); }
function wp_strip_all_tags( $value ) { return trim( strip_tags( $value ) ); }
function strip_shortcodes( $content ) {
	return (string) preg_replace( '#\[(video|audio|playlist|embed|gallery|caption|wp_caption)\b[^\]]*\](?:.*?\[/\1\])?#is', '', (string) $content );
}
$fixture_meta = array();
$fixture_content = array();
function get_post_meta( $id, $key, $single = true ) { global $fixture_meta; return $fixture_meta[ $id ][ $key ] ?? ''; }
function get_post_field( $key, $id ) { global $fixture_content; return 'post_content' === $key && array_key_exists( $id, $fixture_content ) ? $fixture_content[ $id ] : 'Lesson description'; }
$allowed = true;
$nonce = true;
$writes = array();
function current_user_can( $cap, $id = null ) { global $allowed; return $allowed && 117 !== $id; }
function wp_attachment_is_image( $id ) { return in_array( $id, array( 115, 116, 117, 118, 119 ), true ); }
function get_post_status( $id ) { return 118 === $id ? 'trash' : 'inherit'; }
function cas_private_is( $id ) { return 119 === $id; }
function get_post_type( $id ) { return 34 === $id ? 'courses' : 'post'; }
function cas_builder_nonce_valid() { global $nonce; return $nonce; }
function update_post_meta( $id, $key, $value ) { global $writes; $writes[ $key ] = $value; }
function delete_post_meta( $id, $key ) { global $writes; $writes[ $key ] = null; }
function cas_raw_content_without_image_captions( $html ) { return $html; } // Covered separately with the native parser.
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-course-single.php';
function check( $passed, $message ) { if ( ! $passed ) { throw new RuntimeException( $message ); } }
$key = '_cas_course_photo_large';
check( array() === cas_course_builder_photo_ids( array() ), 'Missing fields must not clear photographs.' );
foreach ( array( 115, '115', array( 'id' => '115', 'url' => 'https://untrusted.invalid/ignored.jpg' ), '{"id":115,"url":"https://untrusted.invalid/ignored.jpg"}', addslashes( '{"id":115,"url":"https://untrusted.invalid/ignored.jpg"}' ) ) as $value ) {
    check( array( $key => 115 ) === cas_course_builder_photo_ids( array( $key => $value ) ), 'Native image ID must be accepted; client URLs are ignored.' );
}
foreach ( array( null, 'null', '', 0, '0', array( 'id' => 0 ), '{"id":0}' ) as $value ) {
    check( array( $key => 0 ) === cas_course_builder_photo_ids( array( $key => $value ) ), 'Explicit remove must clear its slot.' );
}
foreach ( array( -115, '115junk', true, 115.0, array(), array( 'url' => 'https://example.com/a.jpg' ), array( 'id' => array( 115 ) ), '999999999999999999999999', 999, 117, 118, 119 ) as $value ) {
    check( is_wp_error( cas_course_builder_photo_ids( array( $key => $value ) ) ), 'Malformed, missing, unreadable, trashed and private images must be rejected.' );
}
$save = $hooks['tutor_after_prepare_update_post_meta'][0];
$params = array( $key => array( 'id' => 115 ), '_cas_course_photo_1' => array( 'id' => 116 ) );
$save( 34, $params );
check( array( $key => 115, '_cas_course_photo_1' => 116 ) === $writes, 'Native save must persist the supplied slot IDs.' );
$writes = array();
$save( 34, $params + array( '_cas_course_photo_2' => array( 'id' => 119 ) ) );
check( array() === $writes, 'One invalid slot must prevent every photograph write.' );
$save( 34, array( '_cas_course_photo_1' => null ) );
check( array( '_cas_course_photo_1' => null ) === $writes, 'Remove must touch only its supplied slot.' );
foreach ( array( 'permission', 'nonce', 'post_type' ) as $case ) {
    $writes = array(); $allowed = 'permission' !== $case; $nonce = 'nonce' !== $case;
    $save( 'post_type' === $case ? 10 : 34, $params );
    check( array() === $writes, 'Native save must check ' . $case );
}
echo "PASS: native course-photo validation, partial saves, removals and authorization\n";

$allowed = true; $nonce = true;
foreach ( array( 0, -1, 101, '1.5', true, array( 2 ) ) as $value ) {
    check( is_wp_error( cas_course_lesson_values( array( '_cas_lesson_span' => $value ) ) ), 'Invalid combined-lesson counts must be rejected.' );
}
check( array( '_cas_lesson_span' => 2 ) === cas_course_lesson_values( array( '_cas_lesson_span' => '2' ) ), 'Native numeric strings must preserve combined lessons.' );
check( array() === cas_course_lesson_values( array() ), 'Missing lesson details must remain untouched.' );
check( array( '_cas_lesson_focus' => '' ) === cas_course_lesson_values( array( '_cas_lesson_focus' => '' ) ), 'A detail field can be cleared.' );
$save_lesson = $hooks['save_post_lesson'][0];
$_POST = array( 'action' => 'tutor_save_lesson', 'topic_id' => '200', '_cas_lesson_span' => '2', '_cas_lesson_focus' => 'A new focus.' );
$writes = array(); $save_lesson( 201, (object) array( 'post_parent' => 200 ) );
check( array( '_cas_lesson_span' => 2, '_cas_lesson_focus' => 'A new focus.' ) === $writes, 'Native lesson save must store just the supplied supplemental fields.' );
foreach ( array( 'permission', 'nonce', 'parent' ) as $case ) {
    $writes = array(); $allowed = 'permission' !== $case; $nonce = 'nonce' !== $case;
    $save_lesson( 201, (object) array( 'post_parent' => 'parent' === $case ? 999 : 200 ) );
    check( array() === $writes, 'Lesson supplemental save must check ' . $case );
}
$allowed = true; $nonce = true; $_POST = array();
$items = array();
for ( $i = 0; $i < 13; ++$i ) {
    $id = 201 + $i;
    $items[] = array( 'id' => $id, 'topic' => $i < 5 ? 0 : 1, 'topic_t' => $i < 5 ? 'Perspective' : 'Watercolour', 'open' => false, 'done' => false, 'title' => 'Lesson ' . $id, 'seconds' => 60, 'thumb' => 0, 'url' => 'https://example.com/lesson/' . $id );
}
$fixture_meta[202]['_cas_lesson_span'] = 2;
$fixture_meta[202]['_cas_lesson_focus'] = '<img src=x onerror=alert(1)>';
function cas_lesson_clock( $seconds ) { return '1:00'; }
$html = cas_render_course_syllabus( array( 'items' => $items ) );
check( 2 === substr_count( $html, 'class="syl-phase-btn"' ), 'Both real phases must render.' );
check( str_contains( $html, '6 lessons' ) && str_contains( $html, '8 lessons' ) && str_contains( $html, '>2 &amp; 3<' ), 'Numbered lessons must count 14 across 13 films, including 2 & 3.' );
check( 1 === substr_count( $html, 'class="syl-more"' ) && str_contains( $html, 'class="syl-detail"' ), 'Only lessons with supplied details get a disclosure control.' );
check( ! str_contains( $html, '<img src=x' ) && str_contains( $html, '&lt;img src=x' ), 'Public detail text must be escaped.' );
check( ! str_contains( $html, '<a class="syl-row"' ), 'Paid lesson rows must not link for a locked visitor.' );
$flat = cas_render_course_syllabus( array( 'items' => array( $items[0] ) ) );
check( ! str_contains( $flat, 'syl-phase-btn' ) && ! str_contains( $flat, ' hidden' ), 'A single unmodularised course must have the prototype flat syllabus.' );
$fixture_meta[201]['_is_preview'] = '1';
check( str_contains( cas_render_course_syllabus( array( 'items' => array( $items[0] ) ) ), 'free preview' ), 'An unpaid visitor must see the preview label.' );
check( ! str_contains( cas_render_course_syllabus( array( 'items' => array( $items[0] ) ), true ), 'free preview' ), 'An enrolled visitor must see the normal unlocked syllabus.' );
$fixture_content[201] = '<p>[video width="1920" height="1080" mp4="https://crystalau.com/wp-content/uploads/2026/12/Tree221126-English_UK_with_captions.mp4"][/video]</p>';
$video_only_syllabus = cas_render_course_syllabus( array( 'items' => array( $items[0] ) ) );
check( ! str_contains( $video_only_syllabus, 'syl-sub' ) && ! str_contains( $video_only_syllabus, '[video' ) && ! str_contains( $video_only_syllabus, '.mp4' ), 'Stray video shortcodes must not appear in syllabus summaries.' );
$fixture_content[201] = '<p>[video width="1920" height="1080" mp4="https://example.test/lesson.mp4"][/video]</p><p>Tree structure [optional] and sketching.</p>';
$mixed_syllabus = cas_render_course_syllabus( array( 'items' => array( $items[0] ) ) );
check( str_contains( $mixed_syllabus, '<div class="syl-sub">Tree structure [optional] and sketching.</div>' ) && ! str_contains( $mixed_syllabus, '[video' ), 'Syllabus strips shortcodes while preserving normal lesson prose.' );
unset( $fixture_content[201] );
echo "PASS: lesson authoring guards, combined numbering, phase totals, detail disclosures, escaping and flat syllabuses\n";

function get_posts( $args ) {
	$topic = (object) array( 'ID' => 20, 'post_title' => 'Techniques', 'post_status' => 'publish' );
	if ( 'topics' === $args['post_type'] ) { return array( $topic ); }
	check( 'lesson' === $args['post_type'] && array( 20 ) === $args['post_parent__in'], 'Query lessons under this course topic.' );
	$lessons = array();
	foreach ( array( 201 => 'publish', 202 => 'publish', 203 => 'draft' ) as $id => $status ) {
		if ( in_array( $status, (array) $args['post_status'], true ) ) {
			$lessons[] = (object) array( 'ID' => $id, 'post_title' => 'Film ' . $id, 'post_status' => $status, 'post_parent' => 20 );
		}
	}
	return $lessons;
}
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-courses.php';
$film = array( 'source' => 'embedded', 'source_embedded' => '<iframe src="https://example.test/film"></iframe>' );
$fixture_meta[201]['_video'] = $film + array( 'runtime' => array( 'hours' => 2, 'minutes' => 35 ) );
$fixture_meta[202]['_video'] = $film + array( 'runtime' => array( 'seconds' => 35 ) );
check( 9335 === cas_course_total_seconds( 34 ) && '2h 35m' === cas_course_runtime( 34 ), 'Each saved lesson record contributes its runtime, even with a shared film.' );
$fixture_meta[201]['_video']['runtime'] = array( 'minutes' => 59, 'seconds' => 55 );
unset( $fixture_meta[202]['_video'] );
check( '59m' === cas_course_runtime( 34 ), 'Public labels must use the same whole minutes as the populated Tutor basket.' );
$fixture_meta[201]['_video']['runtime'] = array( 'seconds' => 25 );
check( '25s' === cas_course_runtime( 34 ), 'A known sub-minute duration must remain visible.' );
$fixture_meta[34]['_course_duration'] = array( 'hours' => 9 );
$fixture_meta[201]['_video'] = array( 'runtime' => array( 'hours' => 9 ) );
check( 0 === cas_course_total_seconds( 34 ) && '' === cas_course_runtime( 34 ), 'Legacy course duration and orphaned runtime cannot supply missing films.' );
function maybe_serialize( $data ) { return is_array( $data ) ? serialize( $data ) : $data; }
$zero = array( 'hours' => 0, 'minutes' => 0, 'seconds' => 0 );
$archived = array( '_course_duration' => array( serialize( array( 'hours' => 9 ) ) ), 'other_key' => array( 'preserved' ) );
check( array( $zero ) === cas_course_duration_meta( null, 34, '_course_duration', false ), 'Tutor REST keeps its list of duration arrays, including a computed zero.' );
$bulk = cas_course_duration_meta( $archived, 34, '', false );
check( $zero === unserialize( $bulk['_course_duration'][0] ) && $bulk['other_key'] === $archived['other_key'], 'A bulk export can only see the computed value and keeps other metadata.' );
check( true === cas_ignore_course_duration_write( null, 34, '_course_duration' ) && null === cas_ignore_course_duration_write( null, 34, '_video' ), 'Native writes ignore manual course duration and preserve independent video handling.' );
echo "PASS: saved lesson runtimes alone determine duration, including empty courses\n";

function absint( $value ) { return abs( (int) $value ); }
function get_current_user_id() { return 2; }
function cas_content_is_user( $id ) { return 2 === $id; }
function cas_builder_owns_course( $id, $allow_shared = false ) { return 34 === $id; }
function get_post_status_object( $status ) { return (object) array( 'label' => ucfirst( $status ) ); }
function check_ajax_referer( $action, $key ) { check( 'cas_course_video_times_34' === $action && 'nonce' === $key, 'Course-bound nonce.' ); }
function wp_send_json_success( $html ) { $GLOBALS['step_two'] = $html; }

$visibility = array();
foreach ( $hooks['tutor_localize_data'] as $filter ) {
	$visibility = $filter( $visibility );
}
foreach ( array( 'admin', 'instructor' ) as $role ) {
	check( 'off' === $visibility['visibility_control']['course_builder'][ 'additional_total_course_duration_' . $role ], "Manual $role duration inputs must be hidden." );
}

$_POST = array( 'course_id' => 34 );
$legacy = array( 'hours' => '9', 'minutes' => '13', 'seconds' => '19' );
$archived['_course_duration'] = array( serialize( $legacy ) );
$fixture_meta[34]['_course_duration'] = $legacy;
$meta_read = $hooks['get_post_metadata'][0];
foreach ( array( 1863, 0 ) as $seconds ) {
	$fixture_meta[201]['_video'] = $film + array( 'runtime' => array( 'minutes' => 31, 'seconds' => 3 ) );
	$fixture_meta[203]['_video'] = $film + array( 'runtime' => array( 'seconds' => 58 ) );
	if ( 0 === $seconds ) { unset( $fixture_meta[201]['_video'], $fixture_meta[203]['_video'] ); }
	$tuple = $seconds ? array( 'hours' => 0, 'minutes' => 31, 'seconds' => 3 ) : $zero;
	// WP metadata filters see the incoming value only through the write API's fourth argument.
	foreach ( array( 'add_post_metadata', 'update_post_metadata' ) as $name ) {
		$check = null;
		foreach ( $hooks[ $name ] ?? array() as $filter ) {
			$check = $filter( $check, 34, '_course_duration', array( 'hours' => '888', 'minutes' => '0' ) );
		}
		check( true === $check, "$name must short-circuit the stale submission with success." );
	}
	check( array( $tuple ) === $meta_read( null, 34, '_course_duration', true ), 'WP unwraps the first element for the native basket/model single read.' );
	check( array( $tuple ) === $meta_read( null, 34, '_course_duration', false ), 'REST receives a list of integer tuples.' );
	check( array( '_course_duration' => array( serialize( $tuple ) ), 'other_key' => array( 'preserved' ) ) === $meta_read( $archived, 34, '', false ), 'Bulk export preserves serialized rows.' );
	check( ( $seconds ? 'short' : '' ) === cas_course_duration_bucket( 34 ), 'Published Length must use only published lesson runtime.' );
	check( ( $seconds ? '31m' : '' ) === cas_course_runtime( 34 ), 'Published compact label.' );
	$hooks['wp_ajax_cas_course_video_times'][0]();
	$builder_total = $seconds ? '0:32:01' : '0:00:00';
	foreach ( array( 'Topic subtotal', 'Grand total' ) as $label ) {
		check( str_contains( $step_two, "$label</th><td>$builder_total</td>" ), "Step 2 $label must include saved drafts." );
	}
	check( str_contains( $step_two, 'Film 203 (Draft)' ) && str_contains( $step_two, 'Unavailable' ) && ! str_contains( $step_two, '<input' ), 'Step 2 is a read-only report of saved lessons.' );
}
echo "PASS: Step 2, stale submission, legacy mismatch, published Length and native metadata shapes\n";
