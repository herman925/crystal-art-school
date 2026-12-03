<?php
/** Exercise the native artwork save and actual card markup without WordPress writes. */
define( 'ABSPATH', __DIR__ );
function add_action( ...$args ) {}
function add_shortcode( ...$args ) {}
function add_filter( $hook, $callback ) { $GLOBALS['filters'][ $hook ] = $callback; }
function add_query_arg( $key, $value, $url ) { return $url . '?' . $key . '=' . $value; }
function register_post_meta( $type, $key, $args ) { $GLOBALS['registered'][ $key ] = $args; }
function current_user_can( $cap, $id = 0 ) { return $GLOBALS['allowed'] && 'edit_post' === $cap && 42 === $id; }
function wp_verify_nonce( $nonce, $action ) { return 'saved-box' === $nonce && 'cas_save_artwork_details' === $action; }
function sanitize_key( $value ) { return $value; }
function wp_unslash( $value ) { return $value; }
function sanitize_text_field( $value ) { return $value; }
function get_post_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $key ] ?? ''; }
function update_post_meta( $id, $key, $value ) {
	$GLOBALS['meta'][ $key ] = ( $GLOBALS['registered'][ $key ]['sanitize_callback'] )( $value );
	$GLOBALS['writes'][] = $key;
}
function wp_nonce_field( ...$args ) {}
function checked( $value, $expected ) { if ( $value === $expected ) { echo 'checked'; } }
function selected( ...$args ) {}
function get_post_thumbnail_id( $post ) { return 13; }
function get_the_title( $post ) { return 'Painting'; }
function cas_content_term_text( ...$args ) { return ''; }
function get_post_time( ...$args ) { return 1; }
function wp_get_attachment_metadata( $id ) { return array(); }
function wp_get_attachment_image( ...$args ) { return '<img src="painting.jpg" alt="Painting">'; }
function wpautop( $text ) { return $text; }
function wptexturize( $text ) { return $text; }
function do_blocks( $text ) { return $text; }
function wp_strip_all_tags( $text ) { return strip_tags( $text ); }
function get_stylesheet_directory() { return __DIR__; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return esc_html( $value ); }
function esc_url( $value ) { return esc_attr( $value ); }
function esc_url_raw( $value, $protocols ) { return $value; }
function check( $passed, $message ) { if ( ! $passed ) { throw new RuntimeException( $message ); } }

require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-gallery.php';
cas_register_artwork_meta();
$allowed = true;
$etsy = 'https://www.etsy.com/listing/42/painting';
$post = (object) array( 'ID' => 42, 'post_content' => '' );
$meta = array( CAS_ARTWORK_META_PRICE => '120.00', CAS_ARTWORK_META_ETSY => $etsy );
$base = array( 'cas_artwork_nonce' => 'saved-box', 'cas_artwork_price' => '120.00', 'cas_artwork_etsy_url' => $etsy );

// The Node test pipes the exact same field values into the real PHP save callback.
if ( '--price-whitespace' === ( $argv[1] ?? '' ) ) {
	$input = json_decode( stream_get_contents( STDIN ), true, 512, JSON_THROW_ON_ERROR );
	$_POST = array_replace( $base, $input );
	cas_save_artwork_details( 42 );
	echo json_encode( array( 'accepted' => ! isset( $filters['redirect_post_location'] ), 'regular' => $meta[ CAS_ARTWORK_META_PRICE ], 'effective' => cas_artwork_public_price( 42 ) ), JSON_THROW_ON_ERROR );
	exit;
}

check( array( '120.00', false ) === cas_artwork_public_price( 42 ), 'Legacy prices are exact and off by default.' );
check( ! $registered[ CAS_ARTWORK_META_SALE_PRICE ]['show_in_rest'] && ! $registered[ CAS_ARTWORK_META_ON_SALE ]['show_in_rest'], 'New meta must not widen the REST surface.' );
ob_start(); cas_render_artwork_meta_box( $post ); $form = ob_get_clean();
check( str_contains( $form, '<label for="cas-artwork-on-sale"' ) && str_contains( $form, 'type="checkbox" id="cas-artwork-on-sale"' ) && ! preg_match( '/<input type="checkbox"[^>]*\bchecked\b/', $form ), 'Legacy editor must render a labelled native checkbox, unchecked.' );

$_POST = $base + array( 'cas_artwork_sale_price' => '85.50', 'cas_artwork_on_sale' => '1' );
cas_save_artwork_details( 42 );
check( ! in_array( CAS_ARTWORK_META_PRICE, $writes, true ), 'Toggling on must not rewrite the regular price.' );
check( array( '85.5', true ) === cas_artwork_public_price( 42 ), 'On uses the independently stored sale price.' );
$card = cas_artwork_card( $post, 0 );
check( 1 === substr_count( $card, '>SALE<' ) && preg_match( '/<div class="art-frame-wrap">\s*<div class="sale-ribbon"><span>SALE<\/span><\/div>/', $card ), 'On-sale artwork must show exactly one corner ribbon, not a generic medium chip.' );
check( str_contains( $card, 'data-price="85.5"' ) && str_contains( $card, 'class="art-price">&pound;85.5' ) && str_contains( $card, '>SALE<' ) && str_contains( $card, $etsy ), 'Valid sale updates display/sort price and badge, not Etsy.' );
$meta[ CAS_ARTWORK_META_STOCK ] = 'sold';
$card = cas_artwork_card( $post, 0 );
check( str_contains( $card, '>Sold<' ) && ! str_contains( $card, $etsy ), 'Sold still removes the Etsy CTA.' );

unset( $_POST['cas_artwork_on_sale'] );
cas_save_artwork_details( 42 );
check( '85.5' === $meta[ CAS_ARTWORK_META_SALE_PRICE ] && array( '120.00', false ) === cas_artwork_public_price( 42 ), 'Off retains the sale amount and restores the exact regular price.' );
check( ! str_contains( cas_artwork_card( $post, 0 ), '>SALE<' ), 'Off hides the badge.' );
ob_start(); cas_artwork_modal(); $details = ob_get_clean();
check( preg_match( '/<figure class="am-frame">\s*<div class="sale-ribbon" id="am-sale" hidden><span>SALE<\/span>/', $details ), 'Details starts with a hidden image ribbon, not a tag.' );

foreach ( array( '', '0', '-5', '1e2', '10.005', '120', '139', '£85', array( '85' ) ) as $invalid ) {
	$writes = $filters = array();
	$_POST = array_replace( $base, array( 'cas_artwork_price' => '119', 'cas_artwork_sale_price' => $invalid, 'cas_artwork_on_sale' => '1' ) );
	cas_save_artwork_details( 42 );
	check( ! array_intersect( $writes, array( CAS_ARTWORK_META_PRICE, CAS_ARTWORK_META_SALE_PRICE, CAS_ARTWORK_META_ON_SALE ) ), 'Reject the entire price change on invalid sale input.' );
	check( isset( $filters['redirect_post_location'] ), 'Invalid sale input must surface a classic-editor notice.' );
	check( array( '120.00', false ) === cas_artwork_public_price( 42 ), 'Invalid input cannot alter the effective price.' );
}
$_POST = $base + array( 'cas_artwork_sale_price' => '85.5', 'cas_artwork_on_sale' => '1' );
cas_save_artwork_details( 42 );
$writes = array();
$_POST = $base;
cas_save_artwork_details( 42 );
check( array( '85.5', true ) === cas_artwork_public_price( 42 ), 'Legacy editor submits must not deactivate sales.' );
foreach ( array( '', '0', 'bad', '120.0' ) as $broken ) {
	$meta[ CAS_ARTWORK_META_SALE_PRICE ] = $broken;
	check( array( '120.00', false ) === cas_artwork_public_price( 42 ), 'Corrupt or stale saved sale must fall back to the regular price and no badge.' );
}
$meta[ CAS_ARTWORK_META_ON_SALE ] = '1';
$meta[ CAS_ARTWORK_META_SALE_PRICE ] = '85.5';
foreach ( array( '1000000', '18446744073709551616', '120.004', '-120', '1e4' ) as $regular_input ) {
	foreach ( array( '0', '1' ) as $toggle_input ) {
		$writes = $filters = array();
		$_POST = array_replace( $base, array( 'cas_artwork_price' => $regular_input, 'cas_artwork_sale_price' => '76', 'cas_artwork_on_sale' => $toggle_input ) );
		cas_save_artwork_details( 42 );
		check( ! array_intersect( $writes, array( CAS_ARTWORK_META_PRICE, CAS_ARTWORK_META_SALE_PRICE, CAS_ARTWORK_META_ON_SALE ) ), 'Invalid regular price must preserve both old amounts and toggle, even when off.' );
		check( array( '85.5', true ) === cas_artwork_public_price( 42 ) && '120.00' === $meta[ CAS_ARTWORK_META_PRICE ], 'Rejecting the edit must not overflow to zero or normalize previous values.' );
		check( '/edit?cas_artwork_sale_error=regular' === $filters['redirect_post_location']( '/edit' ), 'Regular price errors must identify the correct field.' );
	}
}
$_POST = array_replace( $base, array( 'cas_artwork_price' => '999999.99', 'cas_artwork_sale_price' => '999999.98', 'cas_artwork_on_sale' => '1' ) );
cas_save_artwork_details( 42 );
check( '999999.99' === $meta[ CAS_ARTWORK_META_PRICE ] && array( '999999.98', true ) === cas_artwork_public_price( 42 ), 'Discount comparison must use the persisted decimal representation at the upper bound.' );
$_POST = array_replace( $_POST, array( 'cas_artwork_price' => '00100.00', 'cas_artwork_sale_price' => '00099.99' ) );
cas_save_artwork_details( 42 );
check( '100' === $meta[ CAS_ARTWORK_META_PRICE ] && '99.99' === $meta[ CAS_ARTWORK_META_SALE_PRICE ], 'Both saved amounts use the same decimal normalizer.' );
$_POST['cas_artwork_sale_price'] = '1000000';
cas_save_artwork_details( 42 );
check( array( '99.99', true ) === cas_artwork_public_price( 42 ), 'An oversized sale must keep the prior valid sale.' );
foreach ( array( 'bad nonce', 'no permission', 'autosave' ) as $case ) {
	$writes = array();
	$_POST = $base + array( 'cas_artwork_sale_price' => '85', 'cas_artwork_on_sale' => '1' );
	if ( 'bad nonce' === $case ) { $_POST['cas_artwork_nonce'] = 'bad'; }
	$allowed = 'no permission' !== $case;
	if ( 'autosave' === $case ) { define( 'DOING_AUTOSAVE', true ); }
	cas_save_artwork_details( 42 );
	check( array() === $writes, 'Do not save: ' . $case );
}
echo "PASS: artwork sale storage, validation, authorization and card rendering\n";
