<?php
/** Configuration regression only: no WordPress server, browser, or data writes. */
define( 'ABSPATH', __DIR__ . '/' );
define( 'CAS_CONTENT_CAP', 'manage_cas_content' );
define( 'CAS_CONTENT_HUB_SLUG', 'cas-content-hub' );

function add_action( ...$args ) {}
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	if ( 'tutor_course_builder_localized_data' === $hook ) {
		$GLOBALS['builder_localize'] = array( $callback, $args );
	}
}
function get_current_user_id() { return 7; }
function cas_content_is_user( $id ) { return 7 === $id && $GLOBALS['restricted']; }
function current_user_can( $cap ) { return CAS_CONTENT_CAP !== $cap || $GLOBALS['hub_cap']; }
function cas_price_assert_publishable() {}
function get_post( $id ) {
	return 42 === $id ? (object) array( 'ID' => $id, 'post_author' => 7, 'post_type' => 'courses', 'post_status' => 'draft' ) : null;
}
function is_admin() { return $GLOBALS['admin']; }
function admin_url( $path ) { return 'https://example.test/subsite/wp-admin/' . $path; }

require $argv[1] ?? __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-content-builder.php';
$native = array( 'backend_course_list_url' => admin_url( 'admin.php?page=tutor' ), 'frontend_course_list_url' => '/dashboard/my-courses/', 'settings' => array() );
$cases  = array(
	'restricted builder' => array( true, 'admin.php', 'create-course', true, true, 42, true ),
	'normal admin builder' => array( true, 'admin.php', 'create-course', false, true, 42, false ),
	'frontend builder' => array( false, 'index.php', 'create-course', true, true, 42, false ),
	'other admin page' => array( true, 'admin.php', 'tutor', true, true, 42, false ),
	'other admin script' => array( true, 'edit.php', 'create-course', true, true, 42, false ),
	'no Hub capability' => array( true, 'admin.php', 'create-course', true, false, 42, false ),
	'unavailable course' => array( true, 'admin.php', 'create-course', true, true, 43, false ),
);
foreach ( $cases as $case => list( $admin, $pagenow, $page, $restricted, $hub_cap, $id, $returns_to_hub ) ) {
	$_GET = array( 'page' => $page, 'redirect_to' => 'https://example.invalid/' );
	$expected = $native;
	if ( $returns_to_hub ) {
		$expected['backend_course_list_url'] = admin_url( 'admin.php?page=cas-content-hub' );
	}
	$actual = isset( $builder_localize ) ? call_user_func_array( $builder_localize[0], array_slice( array( $native, $id ), 0, $builder_localize[1] ) ) : $native;
	if ( $expected !== $actual ) {
		throw new RuntimeException( 'Incorrect builder navigation configuration: ' . $case );
	}
}
echo "Builder Hub return: seven configuration cases passed.\n";
