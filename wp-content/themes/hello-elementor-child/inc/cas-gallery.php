<?php
defined( 'ABSPATH' ) || exit;

/**
 * Gallery — Crystal's own artwork, sold through Etsy.
 *
 * Artwork content and sale details are edited on the native Artwork screen.
 */

const CAS_ARTWORK_POST_TYPE    = 'cas_artwork';
const CAS_ARTWORK_META_PRICE   = '_cas_artwork_price';
const CAS_ARTWORK_META_SALE_PRICE = '_cas_artwork_sale_price';
const CAS_ARTWORK_META_ON_SALE    = '_cas_artwork_on_sale';
const CAS_ARTWORK_PRICE_ERROR     = 'Enter a regular price from £0 to £999,999.99, with at most two decimal places, or leave it blank when not on sale.';
const CAS_ARTWORK_SALE_ERROR      = 'Enter a sale price from £0.01 to £999,999.99, with at most two decimal places. When On sale is checked, it must be below the regular price.';
const CAS_ARTWORK_META_ETSY    = '_cas_artwork_etsy_url';
const CAS_ARTWORK_META_STOCK   = '_cas_artwork_stock';
const CAS_ARTWORK_META_MEDIUM  = '_cas_artwork_medium';
const CAS_ARTWORK_META_TYPE    = '_cas_artwork_type';
const CAS_ARTWORK_META_SIZE    = '_cas_artwork_size';


/* ------------------------------------------------------------------
   Post type and meta
   ------------------------------------------------------------------ */

/**
 * The type is public => false because an artwork has no page of its own: it is
 * read through [cas_gallery] and bought on Etsy. A single-artwork permalink would
 * be an empty room with a Buy button in it, and it would compete with the real
 * Etsy listing in search results.
 */
function cas_register_artwork_post_type() {
	register_post_type(
		CAS_ARTWORK_POST_TYPE,
		array(
			'labels'              => array(
				'name'               => 'Artwork',
				'singular_name'      => 'Artwork',
				'add_new'            => 'Add artwork',
				'add_new_item'       => 'Add artwork',
				'edit_item'          => 'Edit artwork',
				'new_item'           => 'New artwork',
				'view_item'          => 'View artwork',
				'search_items'       => 'Search artwork',
				'not_found'          => 'No artwork yet',
				'not_found_in_trash' => 'No artwork in the bin',
				'all_items'          => 'All artwork',
				'menu_name'          => 'Artwork',
			),
			'public'              => false,
			'publicly_queryable'  => false,
			'exclude_from_search' => true,
			'has_archive'         => false,
			'rewrite'             => false,
			'show_ui'             => true,
			'show_in_menu'        => true,
			'show_in_nav_menus'   => false,
			// The block editor is the agreed authoring surface for prose (2026-07-26
			// authoring decision), and it needs the REST route to exist.
			'show_in_rest'        => true,
			'menu_icon'           => 'dashicons-art',
			'menu_position'       => 21,
			// 'page-attributes' is what puts the Order box on the screen, which is
			// the "sort order" field the chapter opens.
			'supports'            => array( 'title', 'editor', 'thumbnail', 'page-attributes' ),
		)
	);
}
add_action( 'init', 'cas_register_artwork_post_type' );

/**
 * Registering the meta rather than trusting the save handler alone means the
 * sanitisers also run for anything that writes through update_post_meta later —
 * an importer, WP-CLI, or a bulk load of the real listings.
 */
function cas_register_artwork_meta() {
	$can_edit = function () {
		return current_user_can( 'edit_posts' );
	};

	register_post_meta(
		CAS_ARTWORK_POST_TYPE,
		CAS_ARTWORK_META_PRICE,
		array(
			'type'              => 'string',
			'single'            => true,
			'show_in_rest'      => false,
			'sanitize_callback' => 'cas_clean_artwork_price',
			'auth_callback'     => $can_edit,
		)
	);

	register_post_meta(
		CAS_ARTWORK_POST_TYPE,
		CAS_ARTWORK_META_ETSY,
		array(
			'type'              => 'string',
			'single'            => true,
			'show_in_rest'      => false,
			'sanitize_callback' => 'cas_sanitize_artwork_etsy_url',
			'auth_callback'     => $can_edit,
		)
	);

	register_post_meta(
		CAS_ARTWORK_POST_TYPE,
		CAS_ARTWORK_META_STOCK,
		array(
			'type'              => 'string',
			'single'            => true,
			'show_in_rest'      => false,
			'sanitize_callback' => 'cas_sanitize_artwork_stock',
			'auth_callback'     => $can_edit,
		)
	);

	register_post_meta(
		CAS_ARTWORK_POST_TYPE,
		CAS_ARTWORK_META_MEDIUM,
		array(
			'type'              => 'string',
			'single'            => true,
			'show_in_rest'      => false,
			'sanitize_callback' => 'cas_sanitize_artwork_medium',
			'auth_callback'     => $can_edit,
		)
	);
	foreach ( array( CAS_ARTWORK_META_SALE_PRICE => 'cas_clean_artwork_sale_price', CAS_ARTWORK_META_ON_SALE => 'cas_sanitize_artwork_on_sale' ) as $key => $callback ) {
		register_post_meta( CAS_ARTWORK_POST_TYPE, $key, array(
			'type'              => 'string',
			'single'            => true,
			'show_in_rest'      => false,
			'sanitize_callback' => $callback,
			'auth_callback'     => $can_edit,
		) );
	}
	foreach ( array( CAS_ARTWORK_META_TYPE, CAS_ARTWORK_META_SIZE ) as $key ) {
		register_post_meta(
			CAS_ARTWORK_POST_TYPE,
			$key,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => false,
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => $can_edit,
			)
		);
	}
}
add_action( 'init', 'cas_register_artwork_meta' );

/** GBP, up to six whole digits and two decimal places. Null is invalid, not blank. */
function cas_clean_artwork_price( $value ) {
	if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
		return null;
	}
	// Match cas-artwork-sale.js: ignore ASCII space and U+0009–U+000D only.
	$value = trim( (string) $value, " \x09\x0A\x0B\x0C\x0D" );
	if ( '' === $value ) {
		return '';
	}
	if ( ! preg_match( '/^[0-9]{1,6}(?:\.[0-9]{1,2})?$/D', $value ) ) {
		return null;
	}
	// Format the exact decimal string; there is no rounding or integer cast.
	list( $pounds, $pence ) = array_pad( explode( '.', $value, 2 ), 2, '' );
	$pounds = ltrim( $pounds, '0' ) ?: '0';
	$pence  = rtrim( $pence, '0' );
	return '' === $pence ? $pounds : $pounds . '.' . $pence;
}

/**
 * Only http(s) survives. A javascript: or data: URL in a field the client edits
 * would run in every visitor's browser from a button we tell them to trust.
 */
function cas_sanitize_artwork_etsy_url( $value ) {
	$value = trim( (string) $value );
	if ( '' === $value ) {
		return '';
	}
	return esc_url_raw( $value, array( 'http', 'https' ) );
}

/** A blank sale price can be cleared while off; a zero sale is never valid. */
function cas_clean_artwork_sale_price( $value ) {
	$price = cas_clean_artwork_price( $value );
	return '0' === $price ? null : $price;
}

function cas_sanitize_artwork_on_sale( $value ) {
	return '1' === $value ? '1' : '0';
}

function cas_artwork_is_discount( $sale, $regular ) {
	return null !== $sale && '' !== $sale
		&& is_numeric( $regular ) && is_finite( (float) $regular ) && (float) $sale < (float) $regular;
}

/** A sale is effective only while the saved amount is a valid discount. */
function cas_artwork_public_price( $post_id ) {
	$regular = get_post_meta( $post_id, CAS_ARTWORK_META_PRICE, true );
	$sale = '1' === get_post_meta( $post_id, CAS_ARTWORK_META_ON_SALE, true )
		? cas_clean_artwork_sale_price( get_post_meta( $post_id, CAS_ARTWORK_META_SALE_PRICE, true ) ) : '';
	$on_sale = cas_artwork_is_discount( $sale, $regular );
	return array( $on_sale ? $sale : $regular, $on_sale );
}

function cas_sanitize_artwork_stock( $value ) {
	return ( 'sold' === $value ) ? 'sold' : 'available';
}

/**
 * Medium is deliberately a free text field rather than a new taxonomy. The filter
 * chips are derived from the values Crystal actually enters, so the UI cannot invent
 * a list of media that the catalogue does not contain.
 */
function cas_sanitize_artwork_medium( $value ) {
	return trim( sanitize_text_field( (string) $value ) );
}


/* ------------------------------------------------------------------
   Meta box
   ------------------------------------------------------------------ */

function cas_add_artwork_meta_box() {
	add_meta_box(
		'cas-artwork-details',
		'Sale details',
		'cas_render_artwork_meta_box',
		CAS_ARTWORK_POST_TYPE,
		'side',
		'high'
	);
}
add_action( 'add_meta_boxes', 'cas_add_artwork_meta_box' );

add_action( 'enqueue_block_editor_assets', static function () {
	$screen = get_current_screen();
	if ( ! $screen || CAS_ARTWORK_POST_TYPE !== $screen->post_type ) {
		return;
	}
	$script = '/js/cas-artwork-sale.js';
	$path = get_stylesheet_directory() . $script;
	if ( is_readable( $path ) ) {
		wp_enqueue_script( 'cas-artwork-sale', get_stylesheet_directory_uri() . $script, array( 'wp-hooks', 'wp-data', 'wp-notices' ), filemtime( $path ), true );
	}
} );

/** Recognize literal positive decimals, without using a float to store or format them. */
function cas_artwork_size_is_decimal( $value ) {
	return 1 === preg_match( '/\A(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)\z/', $value )
		&& is_finite( (float) $value ) && (float) $value > 0;
}

/** Split only unambiguous cm pairs. All other stored strings stay as supplied. */
function cas_artwork_size_parts( $size ) {
	if ( preg_match( '/\A\s*([0-9.]+)\s*[xX×]\s*([0-9.]+)\s*cm\s*\z/ui', $size, $parts )
		&& cas_artwork_size_is_decimal( $parts[1] ) && cas_artwork_size_is_decimal( $parts[2] ) ) {
		return array( $parts[1], $parts[2] );
	}
	return null;
}

function cas_render_artwork_size_fields( $size ) {
	$parts = cas_artwork_size_parts( $size );
	$legacy = '' !== $size && null === $parts;
	?>
	<fieldset id="cas-artwork-size-fields">
		<legend><strong>Size</strong> (optional)</legend>
		<?php if ( $legacy ) : ?>
			<p class="cas-artwork-size-legacy">Saved size: <strong><?php echo esc_html( $size ); ?></strong></p>
		<?php endif; ?>
		<p class="description" id="cas-artwork-size-help"><?php echo $legacy
			? 'Leave both boxes empty to keep the saved size, or enter both measurements in cm to replace it.'
			: 'Enter both measurements in cm, using a decimal point if needed, or leave both empty.'; ?></p>
		<div class="cas-artwork-size-row">
			<div class="cas-artwork-size-width">
				<label for="cas-artwork-width">Width</label>
				<input type="number" id="cas-artwork-width" name="cas_artwork_width" step="any" min="0" inputmode="decimal"
					aria-describedby="cas-artwork-size-help" value="<?php echo esc_attr( $parts[0] ?? '' ); ?>">
			</div>
			<span class="cas-artwork-size-times" aria-hidden="true">&times;</span>
			<div class="cas-artwork-size-height">
				<label for="cas-artwork-height">Height</label>
				<input type="number" id="cas-artwork-height" name="cas_artwork_height" step="any" min="0" inputmode="decimal"
					aria-describedby="cas-artwork-size-help" value="<?php echo esc_attr( $parts[1] ?? '' ); ?>">
			</div>
			<span class="cas-artwork-size-unit" aria-hidden="true">cm</span>
		</div>
		<input type="hidden" name="cas_artwork_size_clear" value="">
		<p id="cas-artwork-size-error" role="status"></p>
	</fieldset>
	<?php
}

/** Run only behind the Sale details save's existing nonce and capability checks. */
function cas_save_artwork_size( $post_id ) {
	if ( ! isset( $_POST['cas_artwork_width'], $_POST['cas_artwork_height'] )
		|| ! is_string( $_POST['cas_artwork_width'] ) || ! is_string( $_POST['cas_artwork_height'] ) ) {
		return;
	}

	$width = wp_unslash( $_POST['cas_artwork_width'] );
	$height = wp_unslash( $_POST['cas_artwork_height'] );
	$parts = cas_artwork_size_parts( get_post_meta( $post_id, CAS_ARTWORK_META_SIZE, true ) );

	if ( '' === $width && '' === $height ) {
		// Blank numeric boxes cannot erase a saved size that they did not represent.
		if ( null !== $parts && '1' === ( $_POST['cas_artwork_size_clear'] ?? '' ) ) {
			update_post_meta( $post_id, CAS_ARTWORK_META_SIZE, '' );
		}
		return;
	}

	if ( ! cas_artwork_size_is_decimal( $width ) || ! cas_artwork_size_is_decimal( $height )
		|| array( $width, $height ) === $parts ) {
		return;
	}
	update_post_meta( $post_id, CAS_ARTWORK_META_SIZE, $width . ' × ' . $height . ' cm' );
}

function cas_enqueue_artwork_details_assets() {
	$screen = get_current_screen();
	if ( ! $screen || 'post' !== $screen->base || CAS_ARTWORK_POST_TYPE !== $screen->post_type ) {
		return;
	}

	$dir = get_stylesheet_directory();
	$uri = get_stylesheet_directory_uri();
	wp_enqueue_style( 'cas-artwork-details', $uri . '/css/cas-artwork-details.css', array(), filemtime( $dir . '/css/cas-artwork-details.css' ) );
	wp_enqueue_script( 'cas-artwork-size', $uri . '/js/cas-artwork-size.js', array( 'wp-dom-ready' ), filemtime( $dir . '/js/cas-artwork-size.js' ), true );
}
add_action( 'admin_enqueue_scripts', 'cas_enqueue_artwork_details_assets' );

function cas_render_artwork_meta_box( $post ) {
	wp_nonce_field( 'cas_save_artwork_details', 'cas_artwork_nonce' );

	$price   = get_post_meta( $post->ID, CAS_ARTWORK_META_PRICE, true );
	$sale    = get_post_meta( $post->ID, CAS_ARTWORK_META_SALE_PRICE, true );
	$on_sale = get_post_meta( $post->ID, CAS_ARTWORK_META_ON_SALE, true );
	$etsy   = get_post_meta( $post->ID, CAS_ARTWORK_META_ETSY, true );
	$stock  = get_post_meta( $post->ID, CAS_ARTWORK_META_STOCK, true );
	$size   = get_post_meta( $post->ID, CAS_ARTWORK_META_SIZE, true );
	$stock  = ( 'sold' === $stock ) ? 'sold' : 'available';
	$price_error = $_GET['cas_artwork_sale_error'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only feedback.
	?>
	<?php cas_render_artwork_size_fields( $size ); ?>
	<p>
		<label for="cas-artwork-price"><strong>Regular price (&pound;)</strong></label><br>
		<input type="number" id="cas-artwork-price" name="cas_artwork_price" class="widefat"
			step="0.01" min="0" max="999999.99" inputmode="decimal" aria-describedby="cas-artwork-regular-help<?php if ( 'regular' === $price_error ) { echo ' cas-artwork-sale-error'; } ?>"
			<?php if ( 'regular' === $price_error ) { echo 'aria-invalid="true"'; } ?>
			value="<?php echo esc_attr( $price ); ?>">
		<span class="description" id="cas-artwork-regular-help">Use up to six whole digits and two decimal places. Leave empty to show no price when not on sale.</span>
	</p>
	<p>
		<label for="cas-artwork-sale-price"><strong>Sale price (&pound;)</strong></label><br>
		<input type="text" id="cas-artwork-sale-price" name="cas_artwork_sale_price" class="widefat"
			inputmode="decimal" aria-describedby="cas-artwork-sale-help<?php if ( 'sale' === $price_error ) { echo ' cas-artwork-sale-error'; } ?>"
			<?php if ( 'sale' === $price_error ) { echo 'aria-invalid="true"'; } ?> value="<?php echo esc_attr( $sale ); ?>">
		<span class="description" id="cas-artwork-sale-help">Use a positive amount with up to six whole digits and two decimal places. While On sale is checked, it must be below the regular price. This does not change the price on Etsy.</span>
		<span class="description" id="cas-artwork-sale-error" data-regular-error="<?php echo esc_attr( CAS_ARTWORK_PRICE_ERROR ); ?>" data-error="<?php echo esc_attr( CAS_ARTWORK_SALE_ERROR ); ?>"><?php if ( in_array( $price_error, array( 'regular', 'sale' ), true ) ) { echo esc_html( 'Prices and On sale were not changed. ' . ( 'regular' === $price_error ? CAS_ARTWORK_PRICE_ERROR : CAS_ARTWORK_SALE_ERROR ) ); } ?></span>
	</p>
	<p>
		<label for="cas-artwork-on-sale" style="display:inline-flex;align-items:center;gap:.5em;min-block-size:44px;padding-inline-end:.5em;">
			<input type="checkbox" id="cas-artwork-on-sale" name="cas_artwork_on_sale" value="1"
				style="margin:0;" aria-describedby="cas-artwork-on-sale-help" <?php checked( $on_sale, '1' ); ?>>
			<strong>On sale</strong>
		</label><br>
		<span class="description" id="cas-artwork-on-sale-help">Off shows the regular price and keeps the sale price for later.</span>
	</p>
	<p>
		<label for="cas-artwork-etsy"><strong>Etsy listing link</strong></label><br>
		<input type="url" id="cas-artwork-etsy" name="cas_artwork_etsy_url" class="widefat"
			placeholder="https://www.etsy.com/listing/&hellip;"
			value="<?php echo esc_attr( $etsy ); ?>">
		<span class="description">
			The link to <em>this</em> piece on Etsy. Without it the gallery shows the
			artwork with no Buy button, so a buyer is never sent to a different listing.
		</span>
	</p>
	<p>
		<label for="cas-artwork-stock"><strong>Availability</strong></label><br>
		<select id="cas-artwork-stock" name="cas_artwork_stock" class="widefat">
			<option value="available" <?php selected( $stock, 'available' ); ?>>Available</option>
			<option value="sold" <?php selected( $stock, 'sold' ); ?>>Sold</option>
		</select>
	</p>
	<?php
}

function cas_save_artwork_details( $post_id ) {
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}
	if ( ! isset( $_POST['cas_artwork_nonce'] ) || ! is_string( $_POST['cas_artwork_nonce'] ) ) {
		return;
	}
	if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['cas_artwork_nonce'] ) ), 'cas_save_artwork_details' ) ) {
		return;
	}
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	$saved_price = get_post_meta( $post_id, CAS_ARTWORK_META_PRICE, true );
	$raw_price   = wp_unslash( $_POST['cas_artwork_price'] ?? $saved_price );
	$price       = cas_clean_artwork_price( $raw_price );

	// Keep the stored representation of an unchanged price (e.g. "120.00").
	$price_changed = $raw_price !== $saved_price;
	$has_sale_box  = array_key_exists( 'cas_artwork_sale_price', $_POST );
	$saved_toggle  = get_post_meta( $post_id, CAS_ARTWORK_META_ON_SALE, true );
	$saved_sale    = get_post_meta( $post_id, CAS_ARTWORK_META_SALE_PRICE, true );
	$on_sale       = $has_sale_box ? ( $_POST['cas_artwork_on_sale'] ?? '0' ) : $saved_toggle;
	$raw_sale      = $has_sale_box ? wp_unslash( $_POST['cas_artwork_sale_price'] ) : $saved_sale;
	$sale          = cas_clean_artwork_sale_price( $raw_sale );
	$error         = '';
	if ( null === $price && ( $price_changed || '1' === $on_sale ) ) {
		$error = 'regular';
	} elseif ( ( $has_sale_box && ( null === $sale || ! in_array( $on_sale, array( '0', '1' ), true ) ) )
		|| ( ( $has_sale_box || $price_changed ) && '1' === $on_sale && ! cas_artwork_is_discount( $sale, $price_changed ? $price : $saved_price ) ) ) {
		$error = 'sale';
	}

	if ( '' === $error ) {
		if ( $price_changed ) {
			update_post_meta( $post_id, CAS_ARTWORK_META_PRICE, $price );
		}
		// Keep untouched sale values exact when only Size or another field changed.
		if ( $has_sale_box && $raw_sale !== $saved_sale ) {
			update_post_meta( $post_id, CAS_ARTWORK_META_SALE_PRICE, $sale );
		}
		if ( $has_sale_box && $on_sale !== cas_sanitize_artwork_on_sale( $saved_toggle ) ) {
			update_post_meta( $post_id, CAS_ARTWORK_META_ON_SALE, $on_sale );
		}
	} else {
		add_filter( 'redirect_post_location', static function ( $location ) use ( $error ) {
			return add_query_arg( 'cas_artwork_sale_error', $error, $location );
		} );
	}
	// A partial Size save must not reset fields that were not submitted.
	if ( isset( $_POST['cas_artwork_etsy_url'] ) ) {
		update_post_meta( $post_id, CAS_ARTWORK_META_ETSY, wp_unslash( $_POST['cas_artwork_etsy_url'] ) );
	}
	if ( isset( $_POST['cas_artwork_stock'] ) ) {
		update_post_meta( $post_id, CAS_ARTWORK_META_STOCK, wp_unslash( $_POST['cas_artwork_stock'] ) );
	}
	cas_save_artwork_size( $post_id );
}
add_action( 'save_post_' . CAS_ARTWORK_POST_TYPE, 'cas_save_artwork_details' );

/**
 * A missing Etsy link is invisible from the artwork list, and it is the one
 * omission that silently costs a sale. The column makes it countable at a glance.
 */
function cas_artwork_admin_columns( $columns ) {
	$date = isset( $columns['date'] ) ? array( 'date' => $columns['date'] ) : array();
	unset( $columns['date'] );

	$columns['cas_price']  = 'Price';
	$columns['cas_etsy']   = 'Etsy link';
	$columns['cas_stock']  = 'Availability';
	$columns['cas_medium'] = 'Medium';

	return array_merge( $columns, $date );
}
add_filter( 'manage_' . CAS_ARTWORK_POST_TYPE . '_posts_columns', 'cas_artwork_admin_columns' );

function cas_artwork_admin_column( $column, $post_id ) {
	if ( 'cas_price' === $column ) {
		$price = get_post_meta( $post_id, CAS_ARTWORK_META_PRICE, true );
		echo ( '' === $price ) ? '&mdash;' : '&pound;' . esc_html( $price );
	} elseif ( 'cas_etsy' === $column ) {
		$etsy = get_post_meta( $post_id, CAS_ARTWORK_META_ETSY, true );
		echo ( '' === $etsy ) ? 'Missing &mdash; no Buy button' : 'Linked';
	} elseif ( 'cas_stock' === $column ) {
		echo ( 'sold' === get_post_meta( $post_id, CAS_ARTWORK_META_STOCK, true ) ) ? 'Sold' : 'Available';
	} elseif ( 'cas_medium' === $column ) {
		$medium = cas_content_term_text( $post_id, 'cas_artwork_medium', CAS_ARTWORK_META_MEDIUM );
		echo ( '' === $medium ) ? '&mdash;' : esc_html( $medium );
	}
}
add_action( 'manage_' . CAS_ARTWORK_POST_TYPE . '_posts_custom_column', 'cas_artwork_admin_column', 10, 2 );


/* ------------------------------------------------------------------
   Front end
   ------------------------------------------------------------------ */

add_shortcode( 'cas_gallery', 'cas_render_gallery' );

function cas_render_gallery() {
	$query = new WP_Query(
		array(
			'post_type'      => CAS_ARTWORK_POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			// Publication date drives Newest; the client's order breaks date ties.
			'orderby'        => array(
				'date'       => 'DESC',
				'menu_order' => 'ASC',
			),
			'no_found_rows'  => true,
		)
	);

	$items = array();
	$index = 0;

	foreach ( $query->posts as $post ) {
		$card = cas_artwork_card( $post, $index );
		if ( '' === $card ) {
			continue;
		}

		list( $price ) = cas_artwork_public_price( $post->ID );
		$items[] = array(
			'html'   => $card,
			'medium' => trim( (string) cas_content_term_text( $post->ID, 'cas_artwork_medium', CAS_ARTWORK_META_MEDIUM ) ),
			'type'   => trim( (string) cas_content_term_text( $post->ID, 'cas_artwork_type', CAS_ARTWORK_META_TYPE ) ),
			'price'  => is_numeric( $price ) ? (float) $price : null,
			'date'   => (int) get_post_time( 'U', true, $post ),
		);
		++$index;
	}

	wp_reset_postdata();
	$rail = cas_gallery_filter_rail( $items );

	ob_start();

	// The helper's contract is not visible from this file, so a banner that is
	// printed and a banner that is returned are both handled. Guarded because a
	// helper that failed to load should cost the banner, not the whole page.
	if ( function_exists( 'cas_page_hero' ) ) {
		$hero = cas_page_hero( 'The gallery shop', 'Take a Piece Home' );
		if ( is_string( $hero ) ) {
			echo $hero; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup from the theme's own helper.
		}
	}
	?>

	<!-- Crystal's own introduction, quoted in full in the design direction (9.1)
	     with the instruction 不改寫 — do not rewrite. It was once replaced by a
	     paraphrase during an anti-fabrication sweep, which misread her copy as an
	     invented claim. The fulfilment promises in it are hers to make. -->
	<div class="container page-lead-wrap"><p class="page-lead">Original artworks and limited-edition prints directly from the studio — each piece is signed by the artist and comes with a certificate of authenticity and elegant packaging. You can filter by medium, price, or date added, then head over to Etsy to make your purchase.</p></div>

	<main class="container store-head" id="content" tabindex="-1">
		<?php if ( $rail ) : ?>
			<div class="store-layout">
				<div class="filter-col">
					<?php echo $rail; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- filter values are escaped in cas_gallery_filter_rail(). ?>
				</div>
		<?php endif; ?>
			<section class="store-main">
				<div class="store-bar">
					<span class="store-count" id="store-count" role="status" aria-live="polite"><?php echo esc_html( $index . ( 1 === $index ? ' piece' : ' pieces' ) ); ?></span>
					<div class="active-tags" id="active-tags"></div>
				</div>
				<div class="store-grid" id="store-grid">
					<?php foreach ( $items as $item ) : ?>
						<?php echo $item['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped field by field in cas_artwork_card(). ?>
					<?php endforeach; ?>
				</div>
				<?php if ( 0 === $index ) : ?>
					<div class="store-empty" id="store-empty" role="status">No artwork is published yet.</div>
				<?php else : ?>
					<div class="store-empty" id="store-empty" role="status" style="display:none;">No pieces match those filters &mdash; try widening your search.</div>
				<?php endif; ?>
			</section>
		<?php if ( $rail ) : ?>
			</div>
		<?php endif; ?>
	</main>

	<?php
	// The dialog is one element for the whole page, so a second [cas_gallery]
	// reuses it instead of duplicating its ids.
	cas_artwork_modal();

	return ob_get_clean();
}

/**
 * Build the left rail from the visible cards rather than from every published post.
 * An artwork without a featured image is intentionally not a card, so it must not
 * create a medium chip or a price range that can never return a visible result.
 */
function cas_gallery_filter_rail( array $items ) {
	$media  = array();
	$types  = array();
	$prices = array();

	foreach ( $items as $item ) {
		$media = array_unique( array_merge( $media, cas_content_term_parts( $item['medium'] ) ) );
		$types = array_unique( array_merge( $types, cas_content_term_parts( $item['type'] ) ) );
		if ( null !== $item['price'] ) {
			$prices[] = $item['price'];
		}
	}

	natcasesort( $media );
	$media = array_values( $media );
	natcasesort( $types );
	$types = array_values( $types );
	$groups = '';

	if ( count( $media ) > 0 ) {
		$groups .= '<div class="fgroup" data-group="medium">'
			. '<div class="fg-title">Medium</div>'
			. '<div class="fg-opts">';

		foreach ( $media as $medium ) {
			$groups .= cas_gallery_filter_chip( $medium, $medium );
		}

		$groups .= '</div></div>';
	}

	if ( count( $types ) > 1 ) {
		$groups .= '<div class="fgroup" data-group="type"><div class="fg-title">Type</div><div class="fg-opts">';
		foreach ( $types as $type ) {
			$groups .= cas_gallery_filter_chip( $type, $type );
		}
		$groups .= '</div></div>';
	}

	if ( $prices && min( $prices ) < max( $prices ) ) {
		$range = cas_gallery_price_range( $prices );
		$groups .= '<div class="fgroup" data-group="price">'
			. '<div class="fg-title">Max price</div>'
			. '<div class="price-val" id="artwork-price-val" data-symbol="£">' . esc_html( 'Up to £' . $range['max'] . '+' ) . '</div>'
			. '<div class="slider-wrap">'
			. '<div class="slider-ui" id="artwork-price-ui" style="--pct:100%;">'
			. '<div class="slider-track"></div><div class="slider-fill"></div>'
			. '<input class="price-slider" id="artwork-price-slider" type="range"'
			. ' min="' . esc_attr( $range['min'] ) . '" max="' . esc_attr( $range['max'] ) . '"'
			. ' step="' . esc_attr( $range['step'] ) . '" value="' . esc_attr( $range['max'] ) . '"'
			. ' aria-label="Maximum price" aria-valuetext="' . esc_attr( 'Up to £' . $range['max'] . '+' ) . '">'
			. '<div class="slider-knob"></div>'
			. '</div>'
			. '<div class="price-scale">'
			. '<span>' . esc_html( '£' . $range['min'] ) . '</span>'
			. '<span>' . esc_html( '£' . $range['max'] . '+' ) . '</span>'
			. '</div>'
			. '</div></div>';
	}

	if ( $groups ) {
		$filters = '<aside class="filter-panel" aria-label="Filter artwork">'
			. '<div class="fp-head"><span class="fp-title">Filter</span><button class="fp-clear" id="artwork-filter-clear" type="button">Clear all</button></div>'
			. $groups
			. '</aside>';
	} else {
		$filters = '';
	}

	if ( count( $items ) > 1 ) {
		$sort = '<aside class="filter-panel sort-panel" aria-label="Sort artwork">'
			. '<div class="fp-head"><span class="fp-title">Sort by</span></div>'
			. '<div class="fg-opts" id="artwork-sort">'
			. cas_gallery_filter_chip( 'newest', 'Newest', true )
			. cas_gallery_filter_chip( 'oldest', 'Oldest' )
			. cas_gallery_filter_chip( 'price-asc', 'Price ↑' )
			. cas_gallery_filter_chip( 'price-desc', 'Price ↓' )
			. '</div></aside>';
	} else {
		$sort = '';
	}

	return $sort . $filters;
}

function cas_gallery_filter_chip( $value, $label, $active = false ) {
	return sprintf(
		'<button class="fopt%1$s" type="button" data-val="%2$s" aria-pressed="%3$s">%4$s</button>',
		$active ? ' active' : '',
		esc_attr( $value ),
		$active ? 'true' : 'false',
		esc_html( $label )
	);
}

/**
 * Same rounded slider range as the Courses rail, kept local so Gallery does not
 * depend on another page module's helper existing first.
 */
function cas_gallery_price_range( array $prices ) {
	$lo    = min( $prices );
	$hi    = max( $prices );
	$span  = max( $hi - $lo, 1 );
	$steps = array( 1, 2, 5, 10, 20, 25, 50, 100, 200 );
	$step  = 200;

	foreach ( $steps as $candidate ) {
		if ( $span / $candidate <= 20 ) {
			$step = $candidate;
			break;
		}
	}

	while ( $step > 1 && $span / $step < 5 ) {
		$step = $steps[ array_search( $step, $steps, true ) - 1 ];
	}

	return array(
		'min'  => (int) ( floor( $lo / $step ) * $step ),
		'max'  => (int) ( ceil( $hi / $step ) * $step ),
		'step' => $step,
	);
}

/**
 * One card. Returns an empty string for an artwork with no featured image: the
 * card IS the framed photograph, and an empty frame reads as a broken page rather
 * than as a missing upload.
 */
function cas_artwork_card( $post, $index ) {
	$thumb_id = get_post_thumbnail_id( $post );
	if ( ! $thumb_id ) {
		return '';
	}

	$title  = get_the_title( $post );
	list( $price, $on_sale ) = cas_artwork_public_price( $post->ID );
	$etsy   = get_post_meta( $post->ID, CAS_ARTWORK_META_ETSY, true );
	$sold   = ( 'sold' === get_post_meta( $post->ID, CAS_ARTWORK_META_STOCK, true ) );
	$medium = trim( (string) cas_content_term_text( $post->ID, 'cas_artwork_medium', CAS_ARTWORK_META_MEDIUM ) );
	$type   = trim( (string) cas_content_term_text( $post->ID, 'cas_artwork_type', CAS_ARTWORK_META_TYPE ) );
	$size   = trim( (string) get_post_meta( $post->ID, CAS_ARTWORK_META_SIZE, true ) );
	$date   = (int) get_post_time( 'U', true, $post );

	// The ratio comes from the file the client actually uploaded. The prototype
	// learned this the hard way: a filename-keyed lookup table fell back to 0.8
	// and squashed every piece it did not recognise.
	$ratio = cas_artwork_ratio( $thumb_id );

	// The first row is above the fold at every width — three cards at 1692, one at
	// 390 — so those three load eagerly and the first carries the priority.
	$img_attr = array(
		// A fixed 306px is correct at every width this grid has, so no per-viewport
		// override is needed.
		'sizes' => '306px',
		'alt'   => $title,
	);
	if ( 0 === $index ) {
		$img_attr['loading']       = 'eager';
		$img_attr['fetchpriority'] = 'high';
	} elseif ( $index < 3 ) {
		$img_attr['loading'] = 'eager';
	}
	$img = wp_get_attachment_image( $thumb_id, 'large', false, $img_attr );

	// The Buy button exists only when this piece has its own listing to open. A
	// shop-front or search URL here would look like a working link and land the
	// buyer on the wrong page, which is worse than no button at all.
	$can_buy = ( ! $sold && '' !== $etsy );

	// Only ever read in the quick view, so the description rides along hidden
	// rather than in a data- attribute, which would flatten the client's
	// paragraphs into one attribute value.
	//
	// Blocks and paragraphs are rendered directly instead of through
	// apply_filters( 'the_content' ). That filter is already running one level up
	// for the page this shortcode sits in, and anything hooked to it — sharing
	// buttons, related posts, a subscribe box — would be injected into every
	// artwork's two-line description.
	$description = wp_kses_post( wpautop( wptexturize( cas_raw_content_without_image_captions( do_blocks( $post->post_content ) ) ) ) );
	$has_desc    = '' !== trim( wp_strip_all_tags( $description ) ) || false !== stripos( $description, '<img' );

	ob_start();
	?>
	<article class="art-card" data-medium="<?php echo esc_attr( $medium ); ?>" data-type="<?php echo esc_attr( $type ); ?>" data-price="<?php echo esc_attr( is_numeric( $price ) ? $price : '' ); ?>" data-date="<?php echo esc_attr( $date ); ?>">
		<div class="art-frame-wrap">
			<?php if ( $on_sale ) : ?>
				<div class="sale-ribbon"><span>SALE</span></div>
			<?php endif; ?>
			<figure class="art-frame<?php echo ( $ratio > 1.15 ) ? ' land' : ''; ?>">
				<div class="art-img" style="--r:<?php echo esc_attr( $ratio ); ?>"><?php
					echo $img; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_get_attachment_image() escapes its own attributes.
				?></div>
				<?php echo cas_artwork_ornate(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_url() inside the helper. ?>
			</figure>
		</div>
		<div class="art-meta">
			<h3 class="art-title"><?php echo esc_html( $title ); ?></h3>
			<?php if ( '' !== $type ) : ?>
				<div class="art-sub"><?php echo esc_html( $type ); ?></div>
			<?php endif; ?>
			<?php if ( '' !== $size ) : ?>
				<div class="art-size"><?php echo esc_html( $size ); ?></div>
			<?php endif; ?>
			<?php if ( '' !== $medium || $sold ) : ?>
				<div class="art-tagrow">
					<?php if ( '' !== $medium ) : ?>
						<span class="art-tagchip"><?php echo esc_html( $medium ); ?></span>
					<?php endif; ?>
					<?php if ( $sold ) : ?>
						<span class="art-tagchip">Sold</span>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<?php if ( $has_desc ) : ?>
				<div class="cas-art-desc" hidden><?php echo $description; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- sanitized above.
				?></div>
			<?php endif; ?>
			<div class="art-row">
				<?php if ( '' !== $price ) : ?>
					<span class="art-price">&pound;<?php echo esc_html( $price ); ?></span>
				<?php endif; ?>
				<div class="art-actions">
					<?php if ( $can_buy ) : ?>
						<a class="art-btn etsy" href="<?php echo esc_url( $etsy ); ?>" target="_blank" rel="noopener" aria-label="Buy <?php echo esc_attr( $title ); ?> on Etsy (opens in a new tab)">Buy on Etsy</a>
					<?php endif; ?>
					<button class="art-btn detail" type="button" data-cas-detail aria-label="View details of <?php echo esc_attr( $title ); ?>">View details</button>
				</div>
			</div>
		</div>
	</article>
	<?php
	return ob_get_clean();
}

/**
 * width / height of the uploaded file, which is what both the --r custom property
 * and the rotated .land frame are keyed on. 0.8 is the same fallback the
 * stylesheet already carries, so an attachment with no stored dimensions lands
 * where the CSS would have put it anyway.
 */
function cas_artwork_ratio( $thumb_id ) {
	$meta = wp_get_attachment_metadata( $thumb_id );
	if ( empty( $meta['width'] ) || empty( $meta['height'] ) ) {
		return 0.8;
	}
	return round( $meta['width'] / $meta['height'], 3 );
}

/**
 * The carved frame overlay. The Gallery module owns both the SVG and the page-scoped
 * CSS that positions it around portrait and landscape uploads. The file check still
 * keeps a broken image out of every card if the asset is ever removed accidentally.
 */
function cas_artwork_ornate() {
	static $markup = null;
	if ( null !== $markup ) {
		return $markup;
	}

	$markup = '';
	if ( file_exists( get_stylesheet_directory() . '/img/deer-black.svg' ) ) {
		$markup = '<img class="art-ornate" src="' . esc_url( get_stylesheet_directory_uri() . '/img/deer-black.svg' ) . '" alt="" aria-hidden="true" loading="lazy" decoding="async">';
	}
	return $markup;
}

/**
 * The quick-view dialog, printed once per page. It carries no artwork of its own;
 * the script fills it from the card that opened it, so there is a single source
 * for every value and no chance of the card and the dialog disagreeing.
 */
function cas_artwork_modal() {
	static $printed = false;
	if ( $printed ) {
		return;
	}
	$printed = true;

	$ornate = str_replace( 'class="art-ornate"', 'class="am-ornate"', cas_artwork_ornate() );
	?>
	<div class="art-modal" id="art-modal" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="am-title">
		<div class="am-backdrop" data-close></div>
		<div class="am-panel">
			<button class="am-close" type="button" aria-label="Close" data-close>&#10005;</button>
			<div class="am-frame-wrap">
				<figure class="am-frame">
					<div class="sale-ribbon" id="am-sale" hidden><span>SALE</span></div>
					<div class="am-img"><img id="am-img" alt="" style="display:none;"></div>
					<?php echo $ornate; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_url() in cas_artwork_ornate(). ?>
				</figure>
			</div>
			<div class="am-body">
				<span class="am-sub" id="am-sub" hidden></span>
				<h2 class="am-title" id="am-title">&mdash;</h2>
				<div class="am-tags" id="am-tags"></div>
				<div class="am-desc" id="am-desc"></div>
				<dl class="am-spec" id="am-spec" hidden><dt>Size</dt><dd></dd></dl>
				<div class="am-price" id="am-price" style="display:none;"></div>
				<div class="am-actions">
					<!-- Hidden by inline style, not by the `hidden` attribute: the UA rule
					     for [hidden] loses to `.art-btn { display: inline-flex }`, so the
					     attribute alone would leave the button on screen. -->
					<a class="art-btn etsy" id="am-buy" target="_blank" rel="noopener" style="padding:12px 18px;display:none;">Buy on Etsy</a>
				</div>
			</div>
		</div>
	</div>
	<?php
}

/* ------------------------------------------------------------------
   Assets
   ------------------------------------------------------------------ */

function cas_gallery_is_here() {
	if ( ! is_singular() ) {
		return false;
	}

	$post = get_post();

	return is_page( 'gallery' )
		|| ( $post instanceof WP_Post && has_shortcode( (string) $post->post_content, 'cas_gallery' ) );
}

/**
 * The rail and carved-frame layout lived in Gallery.dc.html's page-scoped style
 * block. Keep that CSS owned by the Gallery module instead of changing the shared
 * industrial bundle or the shared enqueue file.
 */
add_action(
	'wp_enqueue_scripts',
	function () {
		if ( ! cas_gallery_is_here() ) {
			return;
		}

		$dir = get_stylesheet_directory();
		$uri = get_stylesheet_directory_uri();

		wp_register_style( 'cas-gallery', false, array( 'cas-industrial-3' ), null );
		wp_enqueue_style( 'cas-gallery' );
		wp_add_inline_style( 'cas-gallery', cas_gallery_css() );
		wp_enqueue_script( 'cas-gallery', $uri . '/js/cas-gallery.js', array(), filemtime( $dir . '/js/cas-gallery.js' ), true );
	},
	27
);

function cas_gallery_css() {
	return <<<'CSS'
/* The carved deer frame is the Gallery's page-scoped frame in every theme. */
.art-frame, .art-modal .am-frame { margin: 0; }
.art-frame { background: transparent; border: 0; box-shadow: none; position: relative; aspect-ratio: 18426 / 21301; height: 92cqh; width: auto; max-width: 92cqw; max-height: 92cqh; }
.art-frame .art-img { position: absolute; top: 7.4%; bottom: 7.4%; left: 9.1%; right: 9.1%; height: auto; aspect-ratio: auto; box-shadow: inset 0 0 0 1px rgba(0,0,0,.35); }
.art-ornate { display: block; position: absolute; inset: 0; width: 100%; height: 100%; pointer-events: none; filter: drop-shadow(0 16px 26px rgba(0,0,0,.55)); }
.art-frame.land { container-type: size; aspect-ratio: 21301 / 18426; width: 92cqw; height: auto; max-width: 92cqw; max-height: 92cqh; }
.art-frame.land .art-ornate { inset: auto; left: 50%; top: 50%; width: 100cqh; height: 100cqw; transform: translate(-50%, -50%) rotate(90deg); }
.art-frame.land .art-img { top: 9.1%; bottom: 9.1%; left: 7.4%; right: 7.4%; }

/* Quick view uses the same carved frame, with a landscape rotation when needed. */
.art-modal .am-frame { background: transparent; border: 0; box-shadow: none; position: relative; aspect-ratio: 18426 / 21301; width: 78%; }
.art-modal .am-frame .am-img { position: absolute; top: 7.4%; bottom: 7.4%; left: 9.1%; right: 9.1%; aspect-ratio: auto !important; box-shadow: inset 0 0 0 1px rgba(0,0,0,.35); }
.am-ornate { display: block; position: absolute; inset: 0; width: 100%; height: 100%; pointer-events: none; filter: drop-shadow(0 16px 26px rgba(0,0,0,.55)); }
.art-modal .am-frame.land { container-type: size; aspect-ratio: 21301 / 18426; width: 88%; }
.art-modal .am-frame.land .am-ornate { inset: auto; left: 50%; top: 50%; width: 100cqh; height: 100cqw; transform: translate(-50%, -50%) rotate(90deg); }
.art-modal .am-frame.land .am-img { top: 9.1%; bottom: 9.1%; left: 7.4%; right: 7.4%; }

/* Theme A uses the same asset with a lighter treatment. */
.cas-root:not([data-theme="D"]) .art-ornate,
.cas-root:not([data-theme="D"]) .am-ornate {
	filter: brightness(2.15) sepia(.5) saturate(1.1) drop-shadow(0 12px 20px rgba(96,66,34,.38));
}

/* Active-filter chips are real buttons, so neutralise browser button chrome. */
button.active-tag { margin: 0; border: 0; line-height: 1.25; font-weight: 500; -webkit-appearance: none; appearance: none; }
.filter-panel .fp-clear { padding: 1px 6px; border-radius: 0; }
.store-grid > .art-card, .art-modal .am-body { min-width: 0; }
.art-title, .art-sub, .art-size, .art-modal .am-title, .art-modal .am-sub, .art-modal .am-desc, .art-modal .am-spec dd { overflow-wrap: anywhere; }
.art-modal .am-sub[hidden], .art-modal .am-spec[hidden] { display: none; }
/* Keep dismissal available while the phone detail panel scrolls. */
@media (max-width: 1024px) {
  .art-modal .am-close { position: fixed; top: max(12px, env(safe-area-inset-top)); right: max(12px, env(safe-area-inset-right)); }
  body.admin-bar .art-modal .am-close { top: calc(var(--wp-admin--admin-bar--height, 32px) + 12px); }
}

CSS;
}
