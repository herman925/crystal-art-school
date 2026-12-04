<?php
/**
 * Free video editor: the portrait cover preview and its upload advice.
 *
 * Loads the real inc/cas-free-videos.php with a minimal WordPress stand-in and
 * checks the parts this change added:
 *  - the editor stylesheet is enqueued for the Free videos post type only;
 *  - the Video details box still renders the Section select the stylesheet keys
 *    off, with its id and the three section values intact;
 *  - the cover advice states the 9:16 Shorts size and keeps the landscape one;
 *  - the recommendation is advice, not a restriction: no accept/min/max, no
 *    required attribute, and the save path is untouched.
 *
 * No WordPress, no database, no writes.
 *
 * Run: php tests/test_free_video_editor_scoped.php
 */
define( 'ABSPATH', __DIR__ );

$GLOBALS['hooks']      = array();
$GLOBALS['screen']     = null;
$GLOBALS['styles']     = array();
$GLOBALS['theme_uri']  = 'https://example.test/theme';
$GLOBALS['theme_dir']  = dirname( __DIR__ ) . '/wp-content/themes/hello-elementor-child';

function add_action( $name, $fn, $priority = 10, $args = 1 ) { $GLOBALS['hooks'][ $name ][] = $fn; }
function add_filter( $name, $fn, $priority = 10, $args = 1 ) { add_action( $name, $fn ); }
function add_shortcode( ...$args ) {}
function register_post_type( ...$args ) {}
function register_post_meta( ...$args ) {}
function add_meta_box( ...$args ) {}
function get_stylesheet_directory() { return $GLOBALS['theme_dir']; }
function get_stylesheet_directory_uri() { return $GLOBALS['theme_uri']; }
function get_current_screen() { return $GLOBALS['screen']; }
function wp_enqueue_style( $handle, $src, $deps = array(), $ver = false ) {
	$GLOBALS['styles'][ $handle ] = $src;
}
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function wp_nonce_field( ...$args ) {}
/* Mirrors __checked_selected_helper(): WordPress emits selected='selected'. */
function selected( $a, $b, $echo = true ) {
	$out = (string) $a === (string) $b ? " selected='selected'" : '';
	if ( $echo ) { echo $out; }
	return $out;
}
function get_post_meta( $id, $key, $single = true ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
function wp_kses_post( $s ) { return $s; }
function get_theme_mod( $k, $d = '' ) { return $d; }
function home_url( $p = '' ) { return 'https://example.test' . $p; }
function get_post_type_archive_link( $t ) { return false; }
function wp_verify_nonce( ...$args ) { return true; }
function update_post_meta( ...$args ) {}
function cas_video_sign_url( $u ) { return $u; }
function has_post_thumbnail( $id ) { return false; }

require $GLOBALS['theme_dir'] . '/inc/cas-free-videos.php';

$fail = 0;
function check( $ok, $label ) {
	global $fail;
	if ( ! $ok ) { $fail++; echo "FAIL: $label\n"; } else { echo "ok: $label\n"; }
}

/* --- 1. The stylesheet loads on the Free videos editor and nowhere else --- */

function run_editor_assets( $post_type ) {
	$GLOBALS['styles'] = array();
	$GLOBALS['screen'] = (object) array( 'post_type' => $post_type );
	foreach ( $GLOBALS['hooks']['enqueue_block_editor_assets'] ?? array() as $fn ) { $fn(); }
	return $GLOBALS['styles'];
}

$styles = run_editor_assets( CAS_FV_POST_TYPE );
check( isset( $styles['cas-free-video-editor'] ), 'stylesheet enqueued for cas_free_video' );
check( false !== strpos( $styles['cas-free-video-editor'] ?? '', '/css/cas-free-video-editor.css' ), 'stylesheet points at the scoped file' );

check( array() === run_editor_assets( 'post' ), 'no stylesheet on posts' );
check( array() === run_editor_assets( 'cas_artwork' ), 'no stylesheet on artwork' );
check( array() === run_editor_assets( 'page' ), 'no stylesheet on pages' );

$GLOBALS['screen'] = null;
$GLOBALS['styles'] = array();
foreach ( $GLOBALS['hooks']['enqueue_block_editor_assets'] ?? array() as $fn ) { $fn(); }
check( array() === $GLOBALS['styles'], 'no stylesheet when there is no screen' );

/* --- 2. The stylesheet keys off the Section control, and only there ------ */

$css = file_get_contents( $GLOBALS['theme_dir'] . '/css/cas-free-video-editor.css' );
check( false !== strpos( $css, '#cas-fv-section option[value="shorts"]:checked' ), 'CSS keys off the Shorts option being checked' );
check( false !== strpos( $css, 'body.post-type-cas_free_video' ), 'every rule is scoped to the Free videos editor' );
check( false !== strpos( $css, 'aspect-ratio: 9 / 16' ), 'Shorts box is 9:16' );
check( false !== strpos( $css, 'object-fit: cover' ), 'picture is cropped, not stretched' );
/* No rule may target a non-free-video editor or a public page. Parse each
   declaration block and require EVERY selector in it to be scoped. */
$stripped = preg_replace( '~/\*.*?\*/~s', '', $css );
foreach ( explode( '}', $stripped ) as $block ) {
	if ( false === strpos( $block, '{' ) ) { continue; }
	list( $selectors ) = explode( '{', $block, 2 );
	foreach ( explode( ',', $selectors ) as $selector ) {
		$selector = trim( preg_replace( '/\s+/', ' ', $selector ) );
		if ( '' === $selector ) { continue; }
		check( 0 === strpos( $selector, 'body.post-type-cas_free_video' ), 'selector scoped to the Free videos editor: ' . $selector );
	}
}

/* --- 3. The box still renders the Section select the CSS depends on ----- */

$GLOBALS['meta'] = array( 7 => array( '_cas_free_video_section' => 'shorts' ) );
ob_start();
cas_render_free_video_meta_box( (object) array( 'ID' => 7 ) );
$box = ob_get_clean();

check( false !== strpos( $box, 'id="cas-fv-section"' ), 'Section select keeps its id' );
foreach ( array( 'demos', 'quick', 'shorts' ) as $value ) {
	check( false !== strpos( $box, 'value="' . $value . '"' ), "section value $value still offered" );
}
check( 1 === preg_match( '~value="shorts"\s+selected=.(selected).~', $box ), 'a saved Shorts section renders selected' );

/* --- 4. The advice names 9:16 with example pixels and keeps landscape ---- */

check( false !== strpos( $box, '9:16' ), 'advice states 9:16 for Shorts' );
check( false !== strpos( $box, '1080' ) && false !== strpos( $box, '1920' ), 'advice gives 1080 x 1920 for Shorts' );
check( false !== strpos( $box, '1280' ) && false !== strpos( $box, '720' ), 'advice keeps 1280 x 720 for landscape' );
check( false !== strpos( $box, 'cropped to fill' ), 'advice says the image is cropped to fit' );

/* --- 5. Guidance only: nothing restricts the upload --------------------- */

foreach ( array( 'required', 'accept=', 'min-width', 'min-height', 'max-width' ) as $forbidden ) {
	check( false === stripos( $box, $forbidden ), "no upload restriction marker: $forbidden" );
}

/* --- 6. The save path is unchanged -------------------------------------- */

check( isset( $GLOBALS['hooks']['save_post_' . CAS_FV_POST_TYPE] ), 'native save hook still registered' );
check( function_exists( 'cas_fv_sanitize_section' ) && 'shorts' === cas_fv_sanitize_section( 'shorts' ), 'section sanitiser still accepts shorts' );
check( 'demos' === cas_fv_sanitize_section( 'nonsense' ), 'section sanitiser still falls back to demos' );

echo $fail ? "\n$fail check(s) failed\n" : "\nPASS free-video editor: scoped stylesheet, intact Section control, 9:16 advice, no restrictions, unchanged save\n";
exit( $fail ? 1 : 0 );
