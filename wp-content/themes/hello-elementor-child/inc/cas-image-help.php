<?php
/** Editorial guidance only. Neither the picker nor image validation reads these values. */
defined( 'ABSPATH' ) || exit;

function cas_image_help_fixed( $ratio, $size, $note, $approximate = false ) {
	return 'Recommended ' . ( $approximate ? 'about ' : '' ) . $ratio . ' (width:height), e.g. ' . $size . ' px (width × height). ' . $note . ' This is a recommendation, not an upload requirement.';
}

function cas_image_help_text( $slot ) {
	static $text;
	$text ??= array(
		'large' => cas_image_help_fixed( '5:4', '974 × 774', 'The large slide image is cropped; keep the subject near the centre.', true ),
		'small' => cas_image_help_fixed( '8:7', '560 × 490', 'The small slide image sits in front of the large image and is cropped to fit.' ),
		'cas_home_about_image' => cas_image_help_fixed( '1:1', '840 × 840', 'The arched slot crops to a square; keep the subject near the centre.' ),
		'cas_home_free_videos_photo' => cas_image_help_fixed( '1:1', '750 × 750', 'The photo crops to fill the card. A darker or quieter image keeps the title readable.' ),
		'cas_home_tools_photo' => cas_image_help_fixed( '1:1', '400 × 400', 'Optional. Choose a quiet or dark image behind the wrench and title. With no photo the card stays a dark square.' ),
		'cas_about_portrait' => cas_image_help_fixed( '5:6', '1168 × 1400', 'The portrait crops to fill the arch; keep yourself near the centre.', true ),
		'cas_trial_photo' => cas_image_help_fixed( '1:1', '600 × 600', 'This photo is cropped to a square beside the free trial text.' ),
		'cas_logo' => cas_image_help_fixed( '2:1', '720 × 340', 'Use a wide, transparent mark. The header recolours it; its original colour does not matter.', true ),
		'cas_logo2' => cas_image_help_fixed( '2:1', '1000 × 523', 'Use a wide, transparent signature mark.', true ),
		'cas_signature' => cas_image_help_fixed( '3:2', '900 × 600', 'Use a transparent background so the signature works on the dark footer.', true ),
		'course-card' => cas_image_help_fixed( '4:3', '1200 × 900', 'The catalogue card crops to 4:3; the homepage and the course-gallery fallback crop differently. Keep the subject central with space around it.' ),
		'course-gallery' => cas_image_help_fixed( '3:2', '1500 × 1000', 'The large view crops to about 3:2; the desktop thumbnails crop to 4:3. Keep the subject away from the edges.' ),
		'course-home' => cas_image_help_fixed( '16:9', '1280 × 720', 'The lower homepage course card crops to a wide frame.' ),
		'lesson' => cas_image_help_fixed( '1:1', '800 × 800', 'Keep the subject central for the square (1:1) public syllabus thumbnail and wider 13:8 student lesson-list crop. The larger description image keeps its original shape.' ),
		'coming-soon' => 'This is a separate Tutor Coming Soon image, not the Course Card Cover on this site. Choose for the native placement you use, e.g. 1200 × 900 px (width × height) for a 4:3 (width:height) landscape image. This is guidance only.',
		'video-poster' => cas_image_help_fixed( '16:9', '1280 × 720', 'For a landscape native video player, use a separate poster; this does not change the lesson image or the Highlights cover.' ),
		'quiz-answer' => cas_image_help_fixed( '70:43', '700 × 430', 'Keep answer images consistently framed so the choices are easy to compare.' ),
		'quiz-puzzle' => 'Keep the full image and its original width:height ratio: Tutor splits the whole image into pieces. A clear 1200 × 900 px (width × height) landscape image at 4:3 is one example, not an upload requirement.',
		'quiz-base' => 'Keep the original width:height ratio and show the full reference so students can draw or pin accurately. For example, a 4:3 landscape image could use 1200 × 900 px (width × height). This is guidance only.',
		'assignment-files' => 'For assignment reference images, keep the original width:height ratio so students can see the whole image. For example, use 1600 × 1200 px (width × height) for a 4:3 landscape photo. This is guidance only.',
		'assignment-submit' => 'If you submit a photo of your work, show the whole piece and keep its original width:height ratio. For example, a 4:5 portrait could use 1200 × 1500 px (width × height). Follow the assignment instructions and file limit; these dimensions are only a suggestion.',
		'playlist-thumb' => cas_image_help_fixed( '16:9', '640 × 360', 'The small playlist thumbnail displays at roughly 16:9. Keep the subject central.' ),
		'playlist-overlay' => cas_image_help_fixed( '16:9', '1280 × 720', 'For a landscape player, use a separate cover and allow room for the player to crop it.' ),
		'elementor-gallery' => 'Use consistent framing for equal tiles, e.g. 1200 × 900 px (width × height) for a 4:3 (width:height) layout. For masonry or variable artwork, keep the original proportions. This is guidance only.',
		'elementor-background' => 'Match the section or slide rather than a fixed crop. For a wide section, 1600 × 900 px (width × height; 16:9 width:height) is one example. Leave space around the subject and preview desktop and phone. Use similar framing across slideshow images. This is guidance only.',
		'course-files' => 'If a download is a reference photo, keep its original width:height ratio so students can see the whole picture. For example, use 1600 × 1200 px (width × height) for a 4:3 photo. This is guidance only, not an upload requirement.',
		'lesson-files' => 'For reference photos, keep the original width:height ratio; the student reference panel does not force a crop. For example, use 1600 × 1200 px (width × height) for a 4:3 landscape photo. This is guidance only, not a requirement.',
		'post' => 'The same photo is cropped into several shapes. For the article banner, compose for 48:9 (width:height), e.g. 1600 × 300 px (width × height); the Keep reading cards use 4:3, e.g. 904 × 678 px, and list cards use 3:2. Keep the important part in the middle band. These are recommendations, not upload requirements.',
		'cas_artwork' => 'Keep the width:height ratio of the artwork itself and photograph it edge to edge. For example, a 4:5 painting could use 1200 × 1500 px (width × height), but other shapes are welcome. The gallery frame follows the artwork, while the homepage may crop it differently.',
		'cas_showcase' => cas_image_help_fixed( '1:1', '1000 × 1000', 'The Showcase card crops to a square; keep the artwork central. The full photo can retain its original proportions.' ),
		'cas_certificate' => 'Keep the original width:height ratio so the whole public scan stays legible. For example, use 1200 × 1600 px (width × height) for a 3:4 portrait scan; landscape and other shapes also work. Upload only the version visitors may see.',
		'live-drawing' => 'A near-square or slightly wide image works well, e.g. 1200 × 1000 px (width × height; 6:5 width:height). The crop is wider on a phone, so leave room around the subject and check both Reposition previews. This is a recommendation, not an upload requirement.',
		'cas_about_photo' => 'For Exhibitions, try a wide photo such as 1200 × 900 px (width × height; 4:3 width:height). For Artful Living, try an upright photo such as 900 × 1200 px (3:4). The strips crop differently by screen size. For Live Drawing, a slightly wide 1200 × 1000 px (6:5) image works well. These are recommendations, not requirements.',
		'cas_free_video' => 'For landscape sections, use 16:9 (width:height), e.g. 1280 × 720 px (width × height). For Shorts, use upright 9:16 (width:height), e.g. 1080 × 1920 px (width × height). Both are recommendations; the cover is cropped to the selected section.',
		'profile-cover' => cas_image_help_fixed( '4:1', '1600 × 400', 'The native profile banner is wide and crops from the centre on different screens.', true ),
		'profile' => cas_image_help_fixed( '1:1', '400 × 400', 'Use a centred face or subject so it fits the small round avatar.' ),
		'media' => 'There is no single size or width:height ratio for Media or inline images. Follow the help at the destination for a cropped slot. For an ordinary landscape image in an article, 1200 × 800 px (width × height; 3:2 width:height) is one example. Keep the original proportions for artwork and reference photos. This is guidance only.',
		'site_icon' => 'Use a square 1:1 image (width:height). WordPress recommends at least 512 × 512 px (width × height) for the browser tab and site icon.',
	);
	return $text[ $slot ] ?? '';
}

function cas_image_help_markup( $label, $text ) {
	return '<span class="cas-image-help"><button type="button" class="cas-image-help-trigger" aria-label="' . esc_attr( $label . ' image guidance' ) . '">!</button><span class="cas-image-help-note">' . esc_html( $text ) . '</span></span>';
}

function cas_image_help_assets( $deps = array() ) {
	$dir = get_stylesheet_directory();
	$uri = get_stylesheet_directory_uri();
	wp_enqueue_style( 'cas-image-help', $uri . '/css/cas-image-help.css', array(), filemtime( $dir . '/css/cas-image-help.css' ) );
	wp_enqueue_script( 'cas-image-help', $uri . '/js/cas-image-help.js', $deps, filemtime( $dir . '/js/cas-image-help.js' ), true );
}

function cas_image_help_featured_slot( $type ) {
	$slots = array( 'post' => 'post', 'courses' => 'course-card', 'lesson' => 'lesson', 'page' => 'media', 'cas_artwork' => 'cas_artwork', 'cas_showcase' => 'cas_showcase', 'cas_certificate' => 'cas_certificate', 'cas_about_photo' => 'cas_about_photo', 'cas_free_video' => 'cas_free_video' );
	return $slots[ $type ] ?? '';
}

add_filter( 'admin_post_thumbnail_html', static function ( $html, $post_id ) {
	$slot = cas_image_help_featured_slot( get_post_type( $post_id ) );
	return $slot ? $html . cas_image_help_markup( 'Featured image', cas_image_help_text( $slot ) ) : $html;
}, 10, 2 );

add_action( 'admin_enqueue_scripts', static function ( $hook ) {
	if ( in_array( $hook, array( 'upload.php', 'media-new.php', 'options-general.php', 'profile.php', 'user-edit.php' ), true ) || ( in_array( $hook, array( 'post.php', 'post-new.php' ), true ) && ! get_current_screen()->is_block_editor() && cas_image_help_featured_slot( get_current_screen()->post_type ?? '' ) ) ) {
		cas_image_help_assets();
		if ( 'options-general.php' === $hook ) { wp_localize_script( 'cas-image-help', 'casSiteIconHelp', array( 'text' => cas_image_help_text( 'site_icon' ) ) ); }
	}
} );

add_action( 'enqueue_block_editor_assets', static function () {
	$slot = cas_image_help_featured_slot( get_current_screen()->post_type ?? '' );
	if ( $slot ) {
		cas_image_help_assets( array( 'wp-hooks', 'wp-element', 'wp-editor' ) );
		wp_localize_script( 'cas-image-help', 'casEditorImageHelp', array( 'featured' => cas_image_help_text( $slot ), 'media' => cas_image_help_text( 'media' ) ) );
	}
} );

// Include the same CSS in the block editor canvas when WordPress uses an iframe.
add_filter( 'block_editor_settings_all', static function ( $settings, $context ) {
	if ( cas_image_help_featured_slot( $context->post->post_type ?? '' ) ) {
		$path = get_stylesheet_directory() . '/css/cas-image-help.css';
		if ( is_readable( $path ) ) { $settings['styles'][] = array( 'css' => file_get_contents( $path ) ); }
	}
	return $settings;
}, 10, 2 );

add_action( 'post-upload-ui', static function () {
	if ( current_user_can( 'upload_files' ) && in_array( $GLOBALS['pagenow'] ?? '', array( 'upload.php', 'media-new.php' ), true ) ) {
		echo cas_image_help_markup( 'Media Library', cas_image_help_text( 'media' ) );
	}
} );

add_action( 'media_buttons', static function ( $editor ) {
	if ( 'content' === $editor && current_user_can( 'upload_files' ) && function_exists( 'get_current_screen' ) && cas_image_help_featured_slot( get_current_screen()->post_type ?? '' ) ) {
		echo cas_image_help_markup( 'Insert media', cas_image_help_text( 'media' ) );
	}
} );

add_action( 'customize_register', static function ( $customizer ) {
	foreach ( $customizer->controls() as $id => $control ) {
		if ( preg_match( '/^cas_hero_[1-3]_(large|small)$/', $id, $match ) ) {
			$id = $match[1];
		}
		$text = cas_image_help_text( $id );
		if ( $text && $control instanceof WP_Customize_Media_Control ) {
			$control->description .= ' ' . cas_image_help_markup( wp_strip_all_tags( $control->label ), $text );
		}
	}
}, 1100 );
add_action( 'customize_controls_enqueue_scripts', 'cas_image_help_assets' );

add_action( 'wp_enqueue_scripts', static function () {
	if ( is_user_logged_in() && ( 'dashboard' === cas_account_current_key() || cas_account_has_shortcode() ) ) {
		cas_image_help_assets();
	}
} );

add_action( 'tutor_profile_edit_input_before', static function () {
	echo cas_image_help_markup( 'Profile photo', cas_image_help_text( 'profile' ) );
	if ( ! cas_account_dashboard_should_render_studio() ) {
		echo ' ' . cas_image_help_markup( 'Profile banner', cas_image_help_text( 'profile-cover' ) );
	}
} );

add_action( 'tutor_backend_profile_fields_after', static function () {
	echo '<tr><th scope="row">Profile photo help</th><td>' . cas_image_help_markup( 'Profile photo', cas_image_help_text( 'profile' ) ) . '</td></tr>';
} );

// Authorize only the initial editor script; it attaches to controls that Elementor already rendered.
// No widget AJAX action or authorization allowlist is added or changed.
add_action( 'elementor/editor/after_enqueue_scripts', static function () {
	$post_id = \Elementor\Plugin::$instance->editor->get_post_id();
	if ( ! $post_id || ( ! cas_elementor_blog_editor_ui_allowed( $post_id ) && ! ( current_user_can( 'manage_options' ) && current_user_can( 'edit_post', $post_id ) ) ) ) { return; }
	cas_image_help_assets();
	$inline = cas_image_help_text( 'media' );
	$gallery = cas_image_help_text( 'elementor-gallery' );
	$background = cas_image_help_text( 'elementor-background' );
	wp_localize_script( 'cas-image-help', 'casElementorImageHelp', array(
		'fields' => array(
			'image' => $inline, 'wp_gallery' => $gallery, 'gallery' => $gallery, 'multiple_gallery' => $gallery, 'carousel' => $gallery,
			'background_image' => $background, 'background_hover_image' => $background,
			'background_slideshow_gallery' => $background, 'background_hover_slideshow_gallery' => $background,
			'background_overlay_image' => $background, 'background_overlay_hover_image' => $background,
		),
		'videoPlaylist' => array( 'thumbnail' => cas_image_help_text( 'playlist-thumb' ), 'image_overlay' => cas_image_help_text( 'playlist-overlay' ) ),
		'atomic' => $inline,
		'background' => $background,
		'backgroundOverlayLabel' => __( 'Background Overlay', 'elementor' ),
		'selectImage' => __( 'Select image', 'elementor' ),
		'upload' => __( 'Upload', 'elementor' ),
		'insertUrl' => __( 'Insert from URL', 'elementor' ),
	) );
} );

// Both Pro assignment templates use their native render hooks; the adapter adds nothing unless a chooser exists.
function cas_image_help_student_assignment_assets() {
	if ( ! is_user_logged_in() ) { return; }
	cas_image_help_assets();
	wp_localize_script( 'cas-image-help', 'casStudentAssignmentImageHelp', array( 'text' => cas_image_help_text( 'assignment-submit' ) ) );
}
add_action( 'tutor_assignment/single/before/content', 'cas_image_help_student_assignment_assets' );
add_action( 'tutor_single_content_tutor_assignments', 'cas_image_help_student_assignment_assets', 9 );
