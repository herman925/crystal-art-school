<?php
/**
 * Unit/contract regression test for Tutor cart/checkout canonical page URLs.
 *
 * Verifies that `inc/cas-checkout.php` filters `post_type_link` so Tutor's
 * `CartController::get_page_url()` and `CheckoutController::get_page_url()`
 * (which call `get_post_permalink()` on built-in `page` posts) resolve to
 * `/cart/` and `/checkout/` instead of `/?post_type=page&p=9`.
 */

namespace Tutor\Ecommerce {
	class CartController {
		public static $page_id = 9;
		public static function get_page_id() {
			return self::$page_id;
		}
		public static function get_page_url() {
			return \get_post_permalink( self::get_page_id() );
		}
	}

	class CheckoutController {
		public static $page_id = 10;
		public static function get_page_id() {
			return self::$page_id;
		}
		public static function get_page_url() {
			return \get_post_permalink( self::get_page_id() );
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['cas_filters'] = array();
	$GLOBALS['cas_posts']   = array(
		9  => (object) array( 'ID' => 9,  'post_type' => 'page',    'post_status' => 'publish', 'post_name' => 'cart' ),
		10 => (object) array( 'ID' => 10, 'post_type' => 'page',    'post_status' => 'publish', 'post_name' => 'checkout' ),
		12 => (object) array( 'ID' => 12, 'post_type' => 'page',    'post_status' => 'publish', 'post_name' => 'home' ),
		42 => (object) array( 'ID' => 42, 'post_type' => 'courses', 'post_status' => 'publish', 'post_name' => 'watercolour-basics' ),
		99 => (object) array( 'ID' => 99, 'post_type' => 'page',    'post_status' => 'draft',   'post_name' => 'draft-cart' ),
	);

	function add_action( ...$args ) {}
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['cas_filters'][ $hook ][] = array( $callback, (int) $priority, (int) $accepted_args );
	}
	function apply_filters( $hook, $value, ...$args ) {
		foreach ( $GLOBALS['cas_filters'][ $hook ] ?? array() as $entry ) {
			list( $callback, , $accepted_args ) = $entry;
			$call_args = array_slice( array_merge( array( $value ), $args ), 0, $accepted_args );
			$value     = call_user_func_array( $callback, $call_args );
		}
		return $value;
	}
	function get_page_link( $post, $leavename = false, $sample = false ) {
		if ( ! is_object( $post ) ) {
			$post = $GLOBALS['cas_posts'][ (int) $post ] ?? null;
		}
		if ( ! $post ) {
			return '';
		}
		if ( ! empty( $GLOBALS['cas_empty_page_link'] ) ) {
			return '';
		}
		$slug = $leavename ? '%pagename%' : $post->post_name;
		return 'https://example.test/' . $slug . '/';
	}
	function get_post_permalink( $post = 0, $leavename = false, $sample = false ) {
		$post = is_object( $post ) ? $post : ( $GLOBALS['cas_posts'][ (int) $post ] ?? null );
		if ( ! $post ) {
			return false;
		}
		$post_link = 'page' === $post->post_type
			? 'https://example.test/?post_type=page&p=' . $post->ID
			: 'https://example.test/' . $post->post_type . '/' . $post->post_name . '/';
		return apply_filters( 'post_type_link', $post_link, $post, $leavename, $sample );
	}

	require $argv[1] ?? __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-checkout.php';

	$assert_same = static function ( $expected, $actual, $label ) {
		if ( $expected !== $actual ) {
			throw new RuntimeException(
				sprintf( '%s: expected %s, got %s', $label, var_export( $expected, true ), var_export( $actual, true ) )
			);
		}
	};

	// 1. Filter is registered on post_type_link with 4 args.
	$assert_same( false, empty( $GLOBALS['cas_filters']['post_type_link'] ), 'post_type_link filter registered' );

	// 2. CartController::get_page_url() resolves to /cart/ (fixes /checkout/ redirect & casCartDrawer.cartUrl).
	$assert_same(
		'https://example.test/cart/',
		\Tutor\Ecommerce\CartController::get_page_url(),
		'CartController::get_page_url() canonical /cart/'
	);

	// 3. CheckoutController::get_page_url() resolves to /checkout/.
	$assert_same(
		'https://example.test/checkout/',
		\Tutor\Ecommerce\CheckoutController::get_page_url(),
		'CheckoutController::get_page_url() canonical /checkout/'
	);

	// 4. Unrelated published pages and CPTs remain untouched.
	$assert_same(
		'https://example.test/?post_type=page&p=12',
		get_post_permalink( 12 ),
		'non-Tutor page untouched'
	);
	$assert_same(
		'https://example.test/courses/watercolour-basics/',
		get_post_permalink( 42 ),
		'custom post type untouched'
	);

	// 5. Draft Tutor page keeps plain link unless $sample is true.
	\Tutor\Ecommerce\CartController::$page_id = 99;
	$assert_same(
		'https://example.test/?post_type=page&p=99',
		\Tutor\Ecommerce\CartController::get_page_url(),
		'draft cart page keeps plain link'
	);
	$assert_same(
		'https://example.test/%pagename%/',
		get_post_permalink( 99, true, true ),
		'sample permalink honors leavename and sample'
	);
	\Tutor\Ecommerce\CartController::$page_id = 9;

	// 6. Empty get_page_link() falls back safely to original $post_link.
	$GLOBALS['cas_empty_page_link'] = true;
	$assert_same(
		'https://example.test/?post_type=page&p=9',
		\Tutor\Ecommerce\CartController::get_page_url(),
		'empty canonical link falls back to original link'
	);
	$GLOBALS['cas_empty_page_link'] = false;

	// 7. Also verify cas_account_page_ids() branch when loaded alongside inc/cas-account.php.
	if ( ! function_exists( 'cas_account_page_ids' ) ) {
		function cas_account_page_ids() {
			return array( 'dashboard' => 7, 'register' => 8, 'cart' => 9, 'checkout' => 10 );
		}
	}
	$assert_same(
		array( 9, 10 ),
		cas_checkout_tutor_page_ids(),
		'cas_checkout_tutor_page_ids() reads cas_account_page_ids()'
	);
	$assert_same(
		'https://example.test/cart/',
		\Tutor\Ecommerce\CartController::get_page_url(),
		'CartController::get_page_url() canonical /cart/ with cas_account_page_ids()'
	);

	// 8. Contract check: cas_account_cart_url() delegates to CartController::get_page_url() and feeds casCartDrawer.cartUrl.
	$account_src   = file_get_contents( __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-account.php' );
	$functions_src = file_get_contents( __DIR__ . '/../wp-content/themes/hello-elementor-child/functions.php' );
	$assert_same( true, false !== strpos( $account_src, '\Tutor\Ecommerce\CartController::get_page_url()' ), 'cas_account_cart_url uses CartController::get_page_url()' );
	$assert_same( true, false !== strpos( $functions_src, "'cartUrl'       => cas_account_cart_url()" ), 'casCartDrawer.cartUrl uses cas_account_cart_url()' );

	echo "Cart/checkout canonical page URL: all 8 checks passed.\n";
}
