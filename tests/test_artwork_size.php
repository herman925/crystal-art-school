<?php
/** Offline contract: exercise the actual meta-box renderer and nonce-protected save callback. */
define( 'ABSPATH', __DIR__ );
function add_action( ...$args ) {}
function add_filter( $hook, $callback ) { $GLOBALS['filters'][$hook] = $callback; }
function add_query_arg( $key, $value, $url ) { return $url . '?' . $key . '=' . $value; }
function add_shortcode( ...$args ) {}
function wp_nonce_field( $action, $name ) { echo '<input type="hidden" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '">'; }
function checked( $value, $expected ) { if ( $value === $expected ) { echo 'checked'; } }
function sanitize_key( $value ) { return $value; }
function wp_unslash( $value ) { return stripslashes( $value ); }
function wp_verify_nonce( $value, $action ) { return 'valid' === $value && 'cas_save_artwork_details' === $action; }
function current_user_can( $cap, $id ) { return 'edit_post' === $cap && 42 === $id && $GLOBALS['allowed']; }
function get_post_meta( $id, $key, $single ) { return $GLOBALS['meta'][$key] ?? ''; }
function update_post_meta( $id, $key, $value ) { $GLOBALS['writes'][] = $key; $GLOBALS['meta'][$key] = $value; }
function esc_html( $value ) { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return esc_html( $value ); }
function selected( $value, $option ) { if ( $value === $option ) { echo 'selected'; } }

$allowed = true;
$meta = $writes = array();
$theme = __DIR__ . '/../wp-content/themes/hello-elementor-child';
require $theme . '/inc/cas-gallery.php';

function need( $condition, $message ) { if ( ! $condition ) { throw new RuntimeException( $message ); } }
function save_fields( $fields = array(), $nonce = 'valid' ) {
	$GLOBALS['writes'] = array();
	$_POST = $fields + array( 'cas_artwork_nonce' => $nonce, 'cas_artwork_price' => '60', 'cas_artwork_stock' => 'sold' );
	cas_save_artwork_details( 42 );
}
function size_fields( $width, $height ) { return array( 'cas_artwork_width' => $width, 'cas_artwork_height' => $height ); }
function render_details() {
	ob_start();
	cas_render_artwork_meta_box( (object) array( 'ID' => 42 ) );
	return ob_get_clean();
}
function unchanged_size( $value ) {
	need( $value === get_post_meta( 42, CAS_ARTWORK_META_SIZE, true ), 'Stored size must stay byte-identical.' );
	need( ! in_array( CAS_ARTWORK_META_SIZE, $GLOBALS['writes'], true ), 'Unchanged or invalid dimensions must not write size.' );
}

save_fields( size_fields( '', '' ) );
unchanged_size( '' );
save_fields( size_fields( '60.5000', '.123456789012345678901' ) );
$saved = '60.5000 × .123456789012345678901 cm';
need( $saved === $meta[CAS_ARTWORK_META_SIZE], 'Store width first, with no decimal rounding.' );
$html = render_details();
need( preg_match( '/<legend><strong>Size<\/strong> \(optional\)<\/legend>/', $html ), 'Group the optional dimensions.' );
foreach ( array( 'width' => '60.5000', 'height' => '.123456789012345678901' ) as $axis => $value ) {
	need( str_contains( $html, '<label for="cas-artwork-' . $axis . '">' . ucfirst( $axis ) . '</label>' ), 'Each dimension has a visible label.' );
	need( preg_match( '/type="number" id="cas-artwork-' . $axis . '"[^>]+step="any"[^>]+value="' . preg_quote( $value, '/' ) . '"/', $html ), 'Reopen exact decimal in the labelled numeric input.' );
}
need( str_contains( $html, 'id="cas-artwork-stock"' ) && str_contains( $html, 'value="sold" selected' ), 'Availability remains a native select and reopens saved.' );
need( str_contains( $html, '>&times;</span>' ) && str_contains( $html, '>cm</span>' ), 'The dimension row has a multiplication sign and cm suffix.' );

foreach ( array( '60 x 30 cm', ' 060.00 X .25 CM ', '60×30cm' ) as $value ) {
	$meta[CAS_ARTWORK_META_SIZE] = $value;
	list( $w, $h ) = cas_artwork_size_parts( $value );
	save_fields( size_fields( $w, $h ) );
	unchanged_size( $value );
	save_fields( size_fields( '', '' ) );
	unchanged_size( $value );
}
foreach ( array( '24 × 12 in', 'A4', '60 x 30', '60,5 x 30 cm', '0 x 30 cm', 'Framed <size> & notes', '  ' ) as $value ) {
	$meta[CAS_ARTWORK_META_SIZE] = $value;
	need( str_contains( render_details(), 'Saved size: <strong>' . esc_html( $value ) . '</strong>' ), 'Show legacy size safely.' );
	save_fields( size_fields( '', '' ) + array( 'cas_artwork_size_clear' => '1' ) );
	unchanged_size( $value );
}
save_fields( size_fields( '12.50', '7.25' ) );
need( '12.50 × 7.25 cm' === $meta[CAS_ARTWORK_META_SIZE], 'Two valid measurements explicitly replace legacy text.' );
foreach ( array( array(), size_fields( '12', '' ), size_fields( '0', '12' ), size_fields( '-1', '10' ), size_fields( '1e2', '2' ), size_fields( array( '8' ), '9' ), array( 'cas_artwork_height' => '9' ) ) as $fields ) {
	save_fields( $fields );
	unchanged_size( '12.50 × 7.25 cm' );
	need( in_array( CAS_ARTWORK_META_STOCK, $writes, true ), 'Other sale fields still save.' );
}
save_fields( size_fields( '4', '5' ), 'invalid' );
need( array() === $writes, 'Wrong nonce prevents all writes.' );
$allowed = false;
save_fields( size_fields( '4', '5' ) );
need( array() === $writes, 'Missing edit permission prevents all writes.' );
$allowed = true;
save_fields( size_fields( '', '' ) + array( 'cas_artwork_size_clear' => '1' ) );
need( '' === $meta[CAS_ARTWORK_META_SIZE], 'Deliberate clear removes recognized dimensions.' );

// Integration cases against the deployed sale/ribbon baseline plus the Size delta.
$legacy = '  24  ×  12 in (framed)  ';
$etsy_url = 'https://www.etsy.com/listing/42/painting';
$meta = array(
	CAS_ARTWORK_META_SIZE => $legacy, CAS_ARTWORK_META_PRICE => '120.00',
	CAS_ARTWORK_META_SALE_PRICE => '80', CAS_ARTWORK_META_ON_SALE => '1',
	CAS_ARTWORK_META_STOCK => 'sold', CAS_ARTWORK_META_ETSY => $etsy_url,
);
$nonce = array( 'cas_artwork_nonce' => 'valid' );
$_POST = $nonce + array( 'cas_artwork_sale_price' => '75', 'cas_artwork_on_sale' => '1' ) + size_fields( '', '' );
$writes = array();
cas_save_artwork_details( 42 );
unchanged_size( $legacy );
need( array( '75', true ) === cas_artwork_public_price( 42 ), 'Sale-only edit still updates the public price.' );
$before = $meta;
$_POST = $nonce + size_fields( '60', '30' );
$writes = array();
cas_save_artwork_details( 42 );
need( array( CAS_ARTWORK_META_SIZE ) === $writes, 'A partial Size-only save writes nothing else.' );
need( array_replace( $before, array( CAS_ARTWORK_META_SIZE => '60 × 30 cm' ) ) === $meta, 'A partial Size save preserves the sale, stock and Etsy link.' );
$all = $nonce + array( 'cas_artwork_price' => '120.00', 'cas_artwork_sale_price' => '75',
	'cas_artwork_on_sale' => '1', 'cas_artwork_stock' => 'sold', 'cas_artwork_etsy_url' => $etsy_url );
$meta[CAS_ARTWORK_META_SALE_PRICE] = '75.00';
$before[CAS_ARTWORK_META_SALE_PRICE] = '75.00';
$all['cas_artwork_sale_price'] = '75.00';
$_POST = $all + size_fields( '60.25', '30' );
cas_save_artwork_details( 42 );
need( array_replace( $before, array( CAS_ARTWORK_META_SIZE => '60.25 × 30 cm' ) ) === $meta, 'A full-form Size-only edit preserves all other values.' );
$_POST = array_replace( $all, array( 'cas_artwork_sale_price' => '65' ) ) + size_fields( '62', '30.50' );
cas_save_artwork_details( 42 );
need( '62 × 30.50 cm' === $meta[CAS_ARTWORK_META_SIZE] && array( '65', true ) === cas_artwork_public_price( 42 ), 'Both valid edits save from the same panel.' );
$before = $meta;
$all['cas_artwork_sale_price'] = '65';
foreach ( array( '', '120', '1e2' ) as $invalid_sale ) {
	$_POST = array_replace( $all, array( 'cas_artwork_sale_price' => $invalid_sale ) ) + size_fields( '62', '' );
	$filters = array();
	cas_save_artwork_details( 42 );
	need( $before === $meta, 'Invalid and incomplete edits preserve existing values.' );
	need( '/edit?cas_artwork_sale_error=sale' === $filters['redirect_post_location']( '/edit' ), 'Preserve the sale correction path.' );
}
$_POST = $all + size_fields( '63', '31' );
cas_save_artwork_details( 42 );
need( '63 × 31 cm' === $meta[CAS_ARTWORK_META_SIZE] && array( '65', true ) === cas_artwork_public_price( 42 ), 'A corrected edit can be saved without changing the existing sale.' );
$html = render_details();
preg_match_all( '/\sid="([^"]+)"/', $html, $ids );
need( count( $ids[1] ) === count( array_unique( $ids[1] ) ), 'All control and help IDs are distinct in the integrated panel.' );
need( 1 === substr_count( $html, 'name="cas_artwork_nonce"' ), 'The two features share one nonce.' );
foreach ( array( 'price', 'sale-price', 'on-sale', 'etsy', 'stock', 'width', 'height' ) as $id ) {
	need( str_contains( $html, '<label for="cas-artwork-' . $id . '"' ), 'Native visible label remains associated: ' . $id );
}

$css = file_get_contents( $theme . '/css/cas-artwork-details.css' );
need( preg_match( '/#cas-artwork-details :is\(input\[type="number"\], input\[type="url"\], input\[type="text"\], select\)\s*\{([^}]+)\}/', $css, $styles ), 'Size, price, link and select share the same box-scoped width rule; checkboxes do not.' );
foreach ( array( 'inline-size: 100%', 'max-inline-size: none', 'box-sizing: border-box', 'margin: 0' ) as $rule ) {
	need( str_contains( $styles[1], $rule ), 'Missing common alignment rule: ' . $rule );
}
need( str_contains( $css, 'grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr) auto' ), 'The paired numeric tracks shrink with the panel, not a viewport breakpoint.' );
echo "PASS: artwork Size save/reopen, precision, legacy preservation, permissions and layout contract\n";
