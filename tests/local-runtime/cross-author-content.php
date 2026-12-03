<?php
/** Run only in a disposable loopback installation with an existing synthetic cas_owner.
 * Leaves uniquely labelled synthetic records so the checks never require permanent deletion.
 */
if ( PHP_SAPI !== 'cli' || '1' !== getenv( 'CAS_RUNTIME_TESTS' ) ) { exit( 2 ); }
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/post.php';

function editorial_check( $ok, $message ) {
	if ( ! $ok ) { throw new RuntimeException( $message ); }
}
editorial_check( in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ), 'Loopback fixture required' );
// Pinned to the December 3 read-only Hostinger inventory. Stop before creating fixtures.
$theme = wp_get_theme();
editorial_check( '7.1.5' === get_bloginfo( 'version' ) && '4.1.3' === TUTOR_VERSION && '4.1.3' === TUTOR_PRO_VERSION
	&& '4.3.5' === ELEMENTOR_VERSION && '4.3.2' === ELEMENTOR_PRO_VERSION
	&& 'hello-elementor-child' === $theme->get_stylesheet() && '1.0.0' === $theme->get( 'Version' )
	&& 'hello-elementor' === $theme->get_template() && '3.4.9' === $theme->parent()->get( 'Version' ), 'Editorial acceptance requires the production-matched runtime' );
$owner = username_exists( 'cas_owner' );
editorial_check( $owner && cas_content_is_owner( $owner ), 'Expected the real restricted owner entitlement' );
$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID;
wp_set_current_user( $admin );
$run = 'editorial-' . wp_generate_uuid4();
function editorial_user( $role ) {
	global $run;
	$id = wp_insert_user( array( 'user_login' => $role . '-' . $run, 'user_pass' => wp_generate_password(), 'role' => $role ) );
	editorial_check( ! is_wp_error( $id ), 'Fixture actor creation failed' );
	return $id;
}
function editorial_record( $type, $author, $status = 'draft', $parent = 0, $body = '' ) {
	global $run, $admin;
	wp_set_current_user( $admin );
	$id = wp_insert_post( array(
		'post_type' => $type, 'post_author' => $author, 'post_title' => $run . ' ' . $type,
		'post_status' => $status, 'post_parent' => $parent, 'post_content' => $body,
	), true );
	editorial_check( ! is_wp_error( $id ) && $id, "Fixture creation failed for $type" );
	return $id;
}

$student = editorial_user( 'subscriber' );
$staff   = editorial_user( CAS_CONTENT_ROLE );
$roles_before = get_option( $wpdb->prefix . 'user_roles' );
$sticky_before = get_option( 'sticky_posts' );
foreach ( array_merge( CAS_CONTENT_POST_TYPES, array( 'page' ) ) as $type ) {
	if ( in_array( $type, array( 'attachment', 'lesson', 'courses' ), true ) ) { continue; }
	foreach ( array( 'draft' => $student, 'publish' => $admin ) as $status => $author ) {
		$id = editorial_record( $type, $author, $status );
		if ( 'post' === $type ) { update_post_meta( $id, '_wp_page_template', 'elementor_canvas' ); }
		foreach ( array( 0, $staff, $student ) as $actor ) {
			wp_set_current_user( $actor );
			editorial_check( ! current_user_can( 'edit_post', $id ) && ! current_user_can( 'delete_post', $id ), "$type foreign row available to account $actor" );
		}
		wp_set_current_user( $owner );
		editorial_check( false === apply_filters( 'pre_delete_post', null, get_post( $id ), true ), 'Foreign records must be Trash-only' );
		editorial_check( current_user_can( 'edit_post', $id ) && current_user_can( 'publish_post', $id ), "$type edit/publish denied" );
		$_POST = array();
		if ( 'cas_free_video' === $type ) {
			$_POST = array(
				'cas_free_video_nonce' => wp_create_nonce( 'cas_save_free_video_details' ),
				'cas_free_video_url' => 'https://www.youtube.com/shorts/fixturevideo',
				'cas_free_video_section' => 'shorts',
			);
		}
		$result = edit_post( array( 'post_ID' => $id, 'post_type' => $type, 'post_status' => 'publish', 'post_title' => 'Saved ' . $run, 'post_author' => $author ) );
		clean_post_cache( $id );
		$post = get_post( $id );
		editorial_check( $id === $result && 'publish' === $post->post_status && 'Saved ' . $run === $post->post_title && (int) $post->post_author === (int) $author, "$type native save/reopen" );
		if ( 'post' === $type ) { editorial_check( 'elementor_canvas' === get_post_meta( $id, '_wp_page_template', true ), 'Post template changed' ); }
		if ( 'cas_free_video' === $type ) {
			editorial_check( 'shorts' === get_post_meta( $id, CAS_FV_META_SECTION, true ) && $_POST['cas_free_video_url'] === get_post_meta( $id, CAS_FV_META_URL, true ), 'Film fields did not persist' );
		}
		$_POST = array();
		editorial_check( current_user_can( 'delete_post', $id ) && wp_trash_post( $id ) && 'trash' === get_post_status( $id ), "$type trash" );
		editorial_check( current_user_can( 'delete_post', $id ) && wp_untrash_post( $id ) && 'draft' === get_post_status( $id ), "$type restore" );
	}
	echo "PASS $type draft/published, two authors, native save/publish/trash/restore and three negative actors\n";
}

// Verify the native status decisions independently of the user driving the session.
foreach ( array( 'post', 'page' ) as $type ) {
	$hidden = editorial_record( $type, $admin, 'private' );
	$removed = editorial_record( $type, $admin, 'private' );
	wp_trash_post( $removed );
	$visible = editorial_record( $type, $admin );
	wp_trash_post( $visible );
	foreach ( array( $admin, $owner ) as $session ) {
		wp_set_current_user( $session );
		foreach ( array( $hidden, $removed ) as $record ) {
			foreach ( array( 'read_post', 'edit_post', 'delete_post', 'publish_post' ) as $cap ) {
				editorial_check( ! user_can( $owner, $cap, $record ) && user_can( $admin, $cap, $record ), "$type private capability decision" );
			}
		}
		$list = new WP_Query( array( 'post_type' => $type, 'post_status' => array( 'private', 'trash' ),
			'post__in' => array( $hidden, $removed, $visible ), 'fields' => 'ids', 'posts_per_page' => -1 ) );
		$expected = $session === $admin ? array( $hidden, $removed, $visible ) : array( $visible );
		$listed = array_map( 'intval', $list->posts );
		sort( $listed );
		editorial_check( $expected === $listed, "$type listing privacy" );
		$object = get_post_type_object( $type );
		$controller = $object->get_rest_controller();
		$can_manage = $session === $admin;
		editorial_check( $can_manage === $controller->check_read_permission( get_post( $removed ) ), "$type REST visibility" );
		$item = new WP_REST_Request();
		$item->set_param( 'id', $removed );
		editorial_check( $can_manage === ( true === $controller->update_item_permissions_check( $item ) )
			&& $can_manage === ( true === $controller->delete_item_permissions_check( $item ) ), "$type REST management permissions" );
		$collection = new WP_REST_Request( 'GET', '/wp/v2/' . $object->rest_base );
		$collection->set_param( 'status', 'trash' );
		$collection->set_param( 'include', array( $visible, $removed ) );
		$result = rest_do_request( $collection );
		$ids = array_column( $result->get_data(), 'id' );
		editorial_check( $result->get_status() === 200 && in_array( $visible, $ids, true ) && $can_manage === in_array( $removed, $ids, true ), "$type REST list" );
	}
	editorial_check( false === apply_filters( 'pre_untrash_post', null, get_post( $removed ), 'private' ), "$type restricted restore decision" );
	$own_private = editorial_record( $type, $owner, 'private' );
	wp_set_current_user( $owner );
	editorial_check( wp_trash_post( $own_private ) && wp_untrash_post( $own_private ) && 'private' === get_post_status( $own_private ), "$type author private round trip" );
}
echo "PASS Blog and Page private visibility, evaluated capabilities and Trash lifecycle\n";

function editorial_image( $author, $status = 'inherit' ) {
	global $run;
	$upload = wp_upload_bits( $run . '.png', null, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jZQAAAABJRU5ErkJggg==' ) );
	editorial_check( ! $upload['error'], 'Fixture image upload failed' );
	return wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_author' => $author, 'post_status' => $status ), $upload['file'] );
}
function editorial_image_block( $id ) {
	return get_comment_delimited_block_content( 'core/image', array( 'id' => $id, 'sizeSlug' => 'full' ), '<figure class="wp-block-image size-full"><img src="' . esc_url( wp_get_attachment_url( $id ) ) . '" alt="" class="wp-image-' . $id . '" /></figure>' );
}
wp_set_current_user( $admin );
$image_one = editorial_image( $admin );
$image_two = editorial_image( $student );
$private_image = editorial_image( $admin, 'private' );
$layout = '<!-- wp:heading --><h2 class="wp-block-heading">Paper</h2><!-- /wp:heading -->'
	. '<!-- wp:paragraph {"className":"eyebrow"} --><p class="eyebrow">Studio</p><!-- /wp:paragraph -->'
	. '<!-- wp:paragraph --><p>First paragraph.</p><!-- /wp:paragraph -->' . editorial_image_block( $image_one );
$layout_page_id = editorial_record( 'page', $admin, 'draft', 0, $layout );
$own_page = editorial_record( 'page', $owner );
$article = editorial_record( 'post', $admin );
$editor = editorial_user( 'editor' );
$user_list = array( 'name' => 'post_author', 'echo' => false, 'capability' => array( get_post_type_object( 'page' )->cap->edit_posts ) );
wp_set_current_user( $editor );
$html = wp_dropdown_users( $user_list );
editorial_check( str_contains( $html, "value='$editor'" ) && $html === wp_dropdown_users( array_merge( $user_list, array( 'capability' => array( 'edit_pages' ) ) ) ), 'Native Page author choices lost' );
$request_before = $_REQUEST;
$_REQUEST = array( 'action' => 'elementor', 'post' => $article );
foreach ( array( $owner, $staff ) as $session ) {
	wp_set_current_user( $session );
	editorial_check( user_can( $owner, 'edit_post', $layout_page_id ) && ! user_can( $staff, 'edit_post', $layout_page_id ), 'Actor leaked into Page object capability' );
	editorial_check( user_can( $owner, 'edit_posts' ) && ! user_can( $staff, 'edit_posts' ), 'Actor leaked into the Elementor request capability' );
	editorial_check( user_can( $owner, $user_list['capability'][0] ) && ! user_can( $staff, $user_list['capability'][0] ), 'Actor leaked into Page list capability' );
}
$_REQUEST = $request_before;
wp_set_current_user( $owner );
editorial_check( '' === wp_dropdown_users( $user_list ), 'Owner received Page author picker' );
editorial_check( false === apply_filters( 'pre_delete_post', null, get_post( $own_page ), true ), 'Owner-authored Page must also be Trash-only' );
editorial_check( ! isset( apply_filters( 'bulk_actions-edit-page', array( 'delete' => 'Delete' ) )['delete'] ), 'Page bulk permanent deletion is shown' );
$old_page = get_post( $layout_page_id );
editorial_check( ! cas_content_page_layout_error( $old_page, str_replace( 'First paragraph.', 'Updated copy.', $layout ), 0, 0 ), 'Paragraph edit denied' );
foreach ( array( 'Paper', 'Studio' ) as $fixed_text ) {
	editorial_check( is_wp_error( cas_content_page_layout_error( $old_page, str_replace( $fixed_text, 'New label', $layout ), 0, 0 ) ), 'Protected label changed' );
}
editorial_check( is_wp_error( cas_content_page_layout_error( $old_page, $layout . $layout, 0, 0 ) ), 'Added section accepted' );
editorial_check( is_wp_error( cas_content_page_layout_error( $old_page, $layout, $own_page, 0 ) ), 'Hierarchy change accepted' );
editorial_check( is_wp_error( cas_content_page_layout_error( $old_page, str_replace( 'wp-block-heading', 'other-layout', $layout ), 0, 0 ) ), 'Layout attribute change accepted' );
$request = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $layout_page_id );
$request->set_param( 'content', $layout . $layout );
$response = rest_do_request( $request );
editorial_check( 403 === $response->get_status() && $layout === get_post( $layout_page_id )->post_content, 'Native Page update failed to protect section order' );
$changed = str_replace( editorial_image_block( $image_one ), editorial_image_block( $image_two ), $layout );
editorial_check( is_wp_error( cas_content_page_layout_error( $old_page, str_replace( editorial_image_block( $image_one ), editorial_image_block( $private_image ), $layout ), 0, 0 ) ), 'A private image was eligible' );
editorial_check( is_wp_error( cas_content_page_layout_error( $old_page, str_replace( 'size-full', 'new-layout', $changed ), 0, 0 ) ), 'The image swap changed the layout class' );
$request->set_param( 'content', $changed );
$response = rest_do_request( $request );
editorial_check( 200 === $response->get_status(), 'Native Page image save returned ' . $response->get_status() );
$stored = parse_blocks( get_post( $layout_page_id )->post_content );
$stored_image = end( $stored );
editorial_check( $stored_image['attrs']['id'] === $image_two && str_contains( $stored_image['innerHTML'], esc_url( wp_get_attachment_url( $image_two ) ) ), 'Native Page did not save both image references' );
echo "PASS mixed-session Page permissions, editor author picker, owner Trash controls and structure checks\n";

$course = editorial_record( 'courses', $admin );
$topic  = editorial_record( 'topics', $admin, 'publish', $course );
$lesson = editorial_record( 'lesson', $student, 'publish', $topic );
$upload = wp_upload_bits( $run . '.pdf', null, '%PDF synthetic exercise sheet' );
editorial_check( ! $upload['error'], 'Fixture upload directory must be writable' );
$file = wp_insert_attachment( array( 'post_title' => $run, 'post_author' => $admin, 'post_mime_type' => 'application/pdf', 'post_status' => 'inherit' ), $upload['file'] );
$cover = $image_one;
update_post_meta( $lesson, '_thumbnail_id', $cover );
update_post_meta( $lesson, '_tutor_attachments', array( $file ) );
update_post_meta( $course, '_tutor_attachments', array( $file ) );
editorial_check( cas_private_is( $file ), 'Fixture PDF was not moved into private storage' );
$lesson_details = \Tutor\Models\LessonModel::get_lesson_details( $lesson );
editorial_check( (int) $lesson_details['attachments'][0]->id === $file, 'Eligible lesson file missing' );
$film = CAS_Bunny_Uploader::insert( 'catalog', $course, $lesson, array( 'target' => 'lesson', 'state' => 'ready', 'video_id' => wp_generate_uuid4() ) );
wp_set_current_user( $owner );
$lesson_details = \Tutor\Models\LessonModel::get_lesson_details( $lesson );
editorial_check( array() === $lesson_details['attachments'], 'Foreign lesson details disclose private material' );
if ( tutor_utils()->is_addon_enabled( 'tutor-course-attachments' ) ) {
	$course_details = apply_filters( 'tutor_course_details_response', array( 'ID' => $course ) );
	editorial_check( array() === $course_details['course_attachments'], 'Foreign course details disclose private material' );
}
$library = CAS_Bunny_Uploader::api( 'library', array( 'course' => $course, 'id' => '', 'target' => 'lesson' ) );
editorial_check( in_array( $film['id'], array_column( $library, 'id' ), true ), 'Approved film absent from foreign course picker' );
$highlights = CAS_Bunny_Uploader::api( 'library', array( 'course' => $course, 'id' => '', 'target' => 'course' ) );
editorial_check( ! in_array( $film['id'], array_column( $highlights, 'id' ), true ), 'Lesson film exposed as a public highlight' );
editorial_check( CAS_Bunny_Uploader::course( $course ) && current_user_can( 'edit_post', $lesson ), 'Builder/media denied' );
editorial_check( ! cas_private_author_can_download( $file ) && ! cas_private_can_download( $file ), 'Private file access changed' );
editorial_check( ! current_user_can( 'edit_post', $file ), 'Foreign attachment authority changed' );
$copy_only = array( 'action' => 'tutor_save_lesson' );
foreach ( array( array( $copy_only, $cover ), array( $copy_only + array( 'thumbnail_id' => $image_two ), $image_two ),
	array( $copy_only + array( 'thumbnail_id' => 0 ), 0 ), array( $copy_only + array( 'thumbnail_id' => $cover ), $cover ) ) as list( $form, $expected_cover ) ) {
	$_POST = $form;
	wp_update_post( array( 'ID' => $lesson, 'post_content' => 'Lesson copy ' . $run ) );
	editorial_check( $expected_cover === (int) get_post_thumbnail_id( $lesson ) && array( $file ) === get_post_meta( $lesson, '_tutor_attachments', true )
		&& (int) $student === (int) get_post_field( 'post_author', $lesson ), 'Lesson save changed the cover, exercise file or byline unexpectedly' );
}
$_POST = array();
foreach ( array( $lesson, $course ) as $id ) {
	editorial_check( current_user_can( 'delete_post', $id ) && wp_trash_post( $id ) && 'trash' === get_post_status( $id ), 'Curriculum trash' );
	editorial_check( current_user_can( 'delete_post', $id ) && wp_untrash_post( $id ) && 'draft' === get_post_status( $id ), 'Curriculum restore' );
}
editorial_check( (int) get_post_meta( $lesson, '_thumbnail_id', true ) === $cover && array( $file ) === get_post_meta( $lesson, '_tutor_attachments', true ) && array( $file ) === get_post_meta( $course, '_tutor_attachments', true ), 'Restore lost media' );
// Exercise the historical order-item guard without creating a payable order.
$wpdb->query( 'START TRANSACTION' );
try {
	editorial_check( 1 === $wpdb->insert( $wpdb->prefix . 'tutor_orders', array(
		'user_id' => $student, 'order_type' => 'single', 'order_status' => 'completed', 'payment_status' => 'paid',
		'subtotal_price' => 10, 'pre_tax_price' => 10, 'total_price' => 10, 'net_payment' => 10,
		'created_at_gmt' => current_time( 'mysql', true ), 'created_by' => $admin, 'updated_by' => $admin,
	) ), 'Synthetic order unavailable' );
	editorial_check( 1 === $wpdb->insert( $wpdb->prefix . 'tutor_order_items', array( 'order_id' => $wpdb->insert_id, 'item_id' => $course, 'regular_price' => '10.00' ) ), 'Order fixture unavailable' );
	editorial_check( ! current_user_can( 'delete_post', $course ), 'Course with order history may be trashed' );
} finally {
	$wpdb->query( 'ROLLBACK' );
}
$enrollment = editorial_record( 'tutor_enrolled', $student, 'completed', $course );
$wrapper    = editorial_record( 'page', $admin, 'publish', 0, '[cas_about]' );
$template   = editorial_record( 'elementor_library', $admin );
wp_set_current_user( $owner );
editorial_check( ! current_user_can( 'delete_post', $course ), 'Enrollment-bearing course may be trashed' );
wp_set_current_user( $student );
editorial_check( cas_private_can_download( $file ) && ! current_user_can( 'upload_files' ), 'Enrolled student file boundary' );
wp_set_current_user( $owner );
foreach ( array( $wrapper, $template, $enrollment ) as $id ) {
	editorial_check( ! current_user_can( 'edit_post', $id ) && ! current_user_can( 'delete_post', $id ), 'Protected record available' );
}
foreach ( array( 'manage_options', 'edit_users', 'list_users', 'activate_plugins', 'edit_theme_options', 'edit_others_posts', 'manage_tutor', 'edit_pages' ) as $cap ) {
	editorial_check( ! current_user_can( $cap ), "Unexpected global capability $cap" );
}
foreach ( array( 0, $student, $staff ) as $actor ) {
	wp_set_current_user( $actor );
	editorial_check( ! CAS_Bunny_Uploader::course( $course ) && ! current_user_can( 'edit_post', $lesson ) && ! current_user_can( 'edit_post', $course ), 'Unexpected course/media authority' );
}
wp_set_current_user( $admin );
editorial_check( current_user_can( 'edit_post', $wrapper ) && current_user_can( 'edit_post', $template ), 'Admin lost native access' );
editorial_check( $roles_before === get_option( $wpdb->prefix . 'user_roles' ), 'Stored roles changed' );
editorial_check( $sticky_before === get_option( 'sticky_posts' ), 'Sticky selection changed' );
echo "PASS Tutor course/lesson Trash and Restore, media retention, enrollment, protected records, administrator and stored roles\n";
