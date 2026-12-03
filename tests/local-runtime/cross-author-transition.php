<?php
/** Each invocation boots a fresh WordPress request against the runner's isolated module copies. */
if ( PHP_SAPI !== 'cli' || '1' !== getenv( 'CAS_RUNTIME_TESTS' ) ) { exit( 2 ); }
$root = getenv( 'CAS_TRANSITION_ROOT' );
if ( ! preg_match( '#^/tmp/cas-transition\.[A-Za-z0-9]+$#D', $root ) ) { exit( 2 ); }
define( 'WP_CONTENT_DIR', $root );
$cached_hub = in_array( $argv[1], array( 'cached-forward', 'cached-rollback' ), true );
require '/var/www/html/wp-load.php';

function transition_check( $ok, $label ) {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
}
transition_check( in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ), 'Loopback fixture required' );
transition_check( '7.1.5' === get_bloginfo( 'version' ) && '4.1.3' === TUTOR_VERSION && '4.1.3' === TUTOR_PRO_VERSION
	&& '4.3.5' === ELEMENTOR_VERSION && '4.3.2' === ELEMENTOR_PRO_VERSION && '3.4.9' === wp_get_theme()->parent()->get( 'Version' )
	&& '1.0.0' === wp_get_theme()->get( 'Version' ), 'Fixture version mismatch' );
foreach ( array( 'cas_content_is_user', 'cas_builder_is_editor', 'cas_private_can_download', 'cas_can_view_builder_duration',
	'cas_medium_add_can_edit_course', 'cas_content_hub_cards', 'cas_price_current', 'cas_builder_sale_value', 'cas_elementor_blog_allows_request' ) as $fn ) {
	transition_check( str_starts_with( ( new ReflectionFunction( $fn ) )->getFileName(), $root . '/' ), 'Module escaped fixture overlay: ' . $fn );
}
transition_check( str_starts_with( ( new ReflectionClass( 'CAS_Bunny_Uploader' ) )->getFileName(), $root . '/' ), 'Uploader escaped overlay' );
if ( $cached_hub ) {
	transition_check( ( 'cached-rollback' === $argv[1] ) === defined( 'CAS_HUB_STANDALONE_PAGES' ), 'Expected cached Hub generation' );
	$disk = get_file_data( $root . '/themes/hello-elementor-child/inc/cas-content-hub.php', array( 'workflow' => 'CAS Editorial Workflow' ) );
	transition_check( ( 'cached-forward' === $argv[1] ) === ( 'shared-v1' === $disk['workflow'] ), 'Expected opposite on-disk generation' );
}
$owner = (int) username_exists( 'cas_owner' );
$student = (int) username_exists( 'demo_student' );
$staff = (int) username_exists( 'other_staff' );
$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
transition_check( $owner && $student && $staff && $admin, 'Expected synthetic fixture actors' );
if ( 'first-price' === $argv[1] ) {
	// Insert as the other restricted creator so WordPress records freshness in this request.
	wp_set_current_user( $staff );
	$foreign = wp_insert_post( array( 'post_type' => 'courses', 'post_status' => 'draft', 'post_title' => 'First price ' . wp_generate_uuid4() ), true );
	transition_check( ! is_wp_error( $foreign ) && cas_builder_fresh_course( $foreign ), 'Foreign creator draft must be fresh' );
	wp_set_current_user( $admin );
	update_post_meta( $foreign, '_tutor_course_price_type', 'free' );
	wp_set_current_user( $owner );
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST = array( 'action' => 'tutor_create_new_draft_course', tutor()->nonce => wp_create_nonce( tutor()->nonce_action ) );
	$_REQUEST = $_POST;
	transition_check( 'free' === get_post_meta( $foreign, '_tutor_course_price_type', true )
		&& cas_builder_nonce_valid() && ! cas_builder_owns_course( $foreign )
		&& ( 'shared' === $argv[2] ) === current_user_can( 'edit_post', $foreign ), 'Foreign draft edit scope' );
	foreach ( array( CAS_PRICE_PENDING_META, 'tutor_course_price', 'tutor_course_sale_price' ) as $key ) {
		transition_check( ! metadata_exists( 'post', $foreign, $key ), 'Foreign draft must begin without a marker or amounts' );
	}
	do_action( 'tutor_draft_course_created', $foreign );
	transition_check( 'free' === get_post_meta( $foreign, '_tutor_course_price_type', true )
		&& ! metadata_exists( 'post', $foreign, CAS_PRICE_PENDING_META )
		&& $staff === (int) get_post_field( 'post_author', $foreign ), 'Foreign draft initialization changed its type, marker or author' );
	// An already pending draft keeps the creator's exact marker as well.
	wp_set_current_user( $admin );
	$pending = wp_generate_uuid4();
	update_post_meta( $foreign, '_tutor_course_price_type', 'paid' );
	add_post_meta( $foreign, CAS_PRICE_PENDING_META, $pending, true );
	wp_set_current_user( $owner );
	do_action( 'tutor_draft_course_created', $foreign );
	transition_check( 'paid' === get_post_meta( $foreign, '_tutor_course_price_type', true )
		&& array( $pending ) === get_post_meta( $foreign, CAS_PRICE_PENDING_META ), 'Foreign pending draft changed' );

	// Tutor inserts the owner's draft and emits the creation hook before its 201 response.
	add_action( 'tutor_draft_course_created', static function ( $id ) use ( $owner ) {
		transition_check( $owner === (int) get_post_field( 'post_author', $id ) && 'draft' === get_post_status( $id )
			&& cas_builder_fresh_course( $id ) && 'paid' === get_post_meta( $id, '_tutor_course_price_type', true )
			&& wp_is_uuid( get_post_meta( $id, CAS_PRICE_PENDING_META, true ), 4 ), 'Native own draft did not initialize first pricing' );
	}, 20 );
	do_action( 'wp_ajax_tutor_create_new_draft_course' );
	throw new RuntimeException( 'Missing native Tutor creation response' );
}
if ( 'seed' === $argv[1] ) {
	wp_set_current_user( $admin );
	$add = static function ( $type, $author, $parent = 0, $status = 'publish' ) {
		$id = wp_insert_post( array( 'post_type' => $type, 'post_title' => 'Transition ' . wp_generate_uuid4(), 'post_content' => 'Synthetic copy',
			'post_author' => $author, 'post_parent' => $parent, 'post_status' => $status ), true );
		transition_check( $id && ! is_wp_error( $id ), 'Failed to seed ' . $type );
		return $id;
	};
	$blog = $add( 'post', $admin );
	$own_blog = $add( 'post', $owner );
	$page = $add( 'page', $admin );
	$private = $add( 'post', $admin, 0, 'private' );
	$art = $add( 'cas_artwork', $admin );
	$short = $add( 'cas_free_video', $admin );
	$own = $add( 'courses', $owner, 0, 'draft' );
	$own_topic = $add( 'topics', $owner, $own );
	$own_lesson = $add( 'lesson', $owner, $own_topic );
	$course = $add( 'courses', $admin, 0, 'draft' );
	$topic = $add( 'topics', $admin, $course );
	$lesson = $add( 'lesson', $student, $topic );
	$enrollment = $add( 'tutor_enrolled', $student, $course, 'completed' );
	$sheet = static function ( $author ) {
		$upload = wp_upload_bits( wp_generate_uuid4() . '.pdf', null, '%PDF synthetic transition sheet' );
		transition_check( ! $upload['error'], 'Fixture upload unavailable' );
		return wp_insert_attachment( array( 'post_title' => 'Synthetic sheet', 'post_author' => $author, 'post_mime_type' => 'application/pdf' ), $upload['file'] );
	};
	$file = $sheet( $admin );
	$own_file = $sheet( $owner );
	$cover = wp_insert_attachment( array( 'post_title' => 'Synthetic cover', 'post_author' => $admin, 'post_mime_type' => 'image/png' ) );
	update_post_meta( $lesson, '_thumbnail_id', $cover );
	update_post_meta( $own_lesson, '_thumbnail_id', $cover );
	update_post_meta( $own_lesson, '_tutor_attachments', array( $own_file ) );
	update_post_meta( $lesson, '_tutor_attachments', array( $file ) );
	update_post_meta( $course, '_tutor_attachments', array( $file ) );
	update_post_meta( $own, '_tutor_course_price_type', 'paid' );
	update_post_meta( $own, 'tutor_course_price', '35' );
	update_post_meta( $course, '_tutor_course_price_type', 'paid' );
	update_post_meta( $course, 'tutor_course_price', '35' );
	transition_check( cas_private_is( $file ), 'Fixture exercise sheet was not secured' );
	$ids = compact( 'blog', 'own_blog', 'page', 'private', 'art', 'short', 'own', 'own_lesson', 'own_file', 'course', 'lesson', 'file', 'cover' );
	file_put_contents( $root . '/ids.json', wp_json_encode( $ids ), LOCK_EX );
	exit;
}
$ids = json_decode( file_get_contents( $root . '/ids.json' ), true );
if ( 'render-sale' === $argv[1] || 'check-sale' === $argv[1] ) {
	wp_set_current_user( $owner );
	$id = $ids['own'];
	transition_check( '35.00' === cas_price_current( $id )['regular'] && '' === cas_price_sale_amount( cas_price_current( $id ) ), 'Initial price changed' );
	if ( 'render-sale' === $argv[1] ) { echo cas_builder_sale_value( $id ); exit; }
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST = array( tutor()->nonce => wp_create_nonce( tutor()->nonce_action ), 'course_id' => $id, 'pricing' => array( 'type' => 'paid' ),
		'course_price' => '35', 'course_sale_price' => $argv[2], '_cas_builder_sale' => file_get_contents( 'php://stdin' ) );
	CAS_Builder_Sale::start();
	echo wp_json_encode( array( 'proposed' => CAS_Builder_Sale::proposed( $id )['sale'], 'remembered' => CAS_Builder_Sale::proposed( $id )['saved_sale'] ) );
	exit; // Preflight only. Leave the synthetic course price untouched in every case.
}
$shared = 'shared' === $argv[1];
wp_set_current_user( 0 );
$request = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $ids['blog'] );
transition_check( 200 === rest_do_request( $request )->get_status() && get_permalink( $ids['blog'] ), 'Public Blog read' );
transition_check( is_array( cas_public_course_ids() ) && is_int( cas_course_total_seconds( $ids['course'] ) ), 'Public course helpers' );
foreach ( array( $owner, $admin ) as $session ) {
	wp_set_current_user( $session );
	foreach ( array( 'blog', 'page', 'art', 'short', 'course', 'lesson' ) as $key ) {
		transition_check( $shared === user_can( $owner, 'edit_post', $ids[$key] ), 'Owner edit decision: ' . $key );
		foreach ( array( 0, $student, $staff ) as $actor ) {
			transition_check( ! user_can( $actor, 'edit_post', $ids[$key] ), 'Outsider edit decision: ' . $key );
		}
	}
	transition_check( ! user_can( $owner, 'edit_post', $ids['private'] ) && user_can( $admin, 'edit_post', $ids['private'] ), 'Private post decision' );
}
wp_set_current_user( $owner );
transition_check( ! current_user_can( 'manage_options' ) && ! current_user_can( 'list_users' )
	&& ! current_user_can( 'delete_post', $ids['course'] ) && ! current_user_can( 'edit_post', $ids['file'] ), 'Commerce, files or administration boundary' );
transition_check( ! cas_private_can_download( $ids['file'] ) && ! cas_builder_owns_course( $ids['course'] ), 'Protected file or legacy ownership predicate' );
transition_check( $shared === current_user_can( 'delete_post', $ids['blog'] ) && current_user_can( 'edit_post', $ids['own_blog'] ), 'Blog trash or own edit' );
$request->set_param( 'context', 'edit' );
transition_check( ( $shared ? 200 : 403 ) === rest_do_request( $request )->get_status(), 'Blog REST editor' );
foreach ( array( 'own' => true, 'course' => $shared ) as $key => $allowed ) {
	$id = $ids[$key];
	transition_check( $allowed === cas_can_view_builder_duration( $id ) && $allowed === cas_medium_add_can_edit_course( $id, $owner )
		&& $allowed === CAS_Bunny_Uploader::course( $id ) && $allowed === cas_builder_sale_may_edit( $id ), 'Tutor duration, Medium, uploader or sale authority: ' . $key );
	$_GET['course_id'] = $id;
	$data = apply_filters( 'tutor_localize_data', array( 'local' => get_locale() ) );
	if ( $allowed ) { transition_check( 'on' === $data['visibility_control']['course_builder']['basics_pricing_options_instructor'], 'Builder pricing controls' ); }
}
unset( $_GET['course_id'] );
transition_check( $shared === str_contains( wp_json_encode( cas_content_hub_cards() ), 'Standalone WordPress pages' ), 'Content Hub Page link' );
foreach ( array( 'own_blog' => true, 'blog' => $shared, 'page' => false ) as $key => $allowed ) {
	$_REQUEST = array( 'action' => 'elementor', 'post' => $ids[$key] );
	transition_check( $allowed === cas_elementor_blog_allows_request(), 'Elementor entry: ' . $key );
}
$_REQUEST = array();
$edit = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $ids[$shared ? 'blog' : 'own_blog'] );
$edit->set_param( 'content', 'Synthetic copy saved through REST' );
transition_check( 200 === rest_do_request( $edit )->get_status(), 'Permitted Blog edit' );
// The baseline Tutor saver expects a full lesson form. Its existing author can
// safely save through either generation with an explicit current cover.
$_POST = array( 'action' => 'tutor_save_lesson', 'thumbnail_id' => $ids['cover'], 'tutor_attachments' => array( $ids['own_file'] ) );
wp_update_post( array( 'ID' => $ids['own_lesson'], 'post_content' => 'Full synthetic lesson form' ) );
if ( function_exists( 'cas_private_editor_attachments' ) ) {
	unset( $_POST['thumbnail_id'] );
	wp_update_post( array( 'ID' => $ids['own_lesson'], 'post_content' => 'Copy update retaining the selected exercise sheet' ) );
}
$_POST = array();
transition_check( (int) get_post_thumbnail_id( $ids['own_lesson'] ) === $ids['cover']
	&& array_map( 'intval', get_post_meta( $ids['own_lesson'], '_tutor_attachments', true ) ) === array( $ids['own_file'] )
	&& cas_private_author_can_download( $ids['own_file'] ), 'Own lesson cover or exercise sheet round trip' );
if ( $shared ) {
	$details = \Tutor\Models\LessonModel::get_lesson_details( $ids['lesson'] );
	transition_check( array() === $details['attachments'], 'Foreign lesson response' );
	$_POST = array( 'action' => 'tutor_save_lesson' );
	wp_update_post( array( 'ID' => $ids['lesson'], 'post_content' => 'Synthetic lesson copy' ) );
	$_POST = array();
}
transition_check( (int) get_post_field( 'post_author', $ids['blog'] ) === $admin
	&& (int) get_post_field( 'post_author', $ids['lesson'] ) === $student && (int) get_post_thumbnail_id( $ids['lesson'] ) === $ids['cover']
	&& get_post_meta( $ids['lesson'], '_tutor_attachments', true ) === array( $ids['file'] )
	&& get_post_meta( $ids['course'], '_tutor_attachments', true ) === array( $ids['file'] ), 'Stored byline, cover or attachments' );
$price = cas_price_current( $ids['course'] );
transition_check( '35.00' === $price['regular'] && '' === cas_price_sale_amount( $price ), 'Stored pricing' );
wp_set_current_user( $student );
transition_check( cas_private_can_download( $ids['file'] ) && ! current_user_can( 'upload_files' ), 'Student enrollment or upload boundary' );
echo "PASS\n";
