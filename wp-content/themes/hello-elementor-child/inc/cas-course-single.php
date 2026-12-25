<?php
/**
 * Single course page.
 *
 * Mirrors the prototype's course.dc.html structure so the existing CSS applies, but
 * every value comes from Tutor rather than a generated data file. Tutor renders its own
 * single-course template by default; this replaces it the same way the archive is
 * replaced, and for the same reason — its layout is not the agreed design.
 *
 * Deliberately not reproduced yet: the "test your own photo" block (.own-test). It is
 * developer scaffolding for a purchased/not-purchased switch the CTA does not have.
 */

defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/cas-course-frames.php';

/** True when a course embeds a Bunny Stream highlights video whose signed URL has a finite TTL. */
function cas_course_has_signed_highlight( $course_id ) {
	$video = get_post_meta( (int) $course_id, '_video', true );
	return is_array( $video )
		&& 'embedded' === ( $video['source'] ?? '' )
		&& ! empty( $video['source_embedded'] )
		&& false !== stripos( (string) $video['source_embedded'], 'mediadelivery.net' );
}

/** Bound caching on single course pages that embed signed Course Highlights Bunny URLs. */
function cas_course_single_cache_headers() {
	if ( ! is_singular( 'courses' ) ) {
		return;
	}
	$course_id = get_queried_object_id();
	if ( ! $course_id || ! cas_course_has_signed_highlight( $course_id ) ) {
		return;
	}
	if ( is_user_logged_in() ) {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'Logged-in course page with signed highlights' );
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0', true );
			header( 'Vary: Cookie', false );
		}
		return;
	}
	do_action( 'litespeed_control_set_ttl', 300, 'Course signed highlight video URL' );
	if ( ! headers_sent() ) {
		header( 'Cache-Control: public, max-age=300', true );
	}
}
add_action( 'template_redirect', 'cas_course_single_cache_headers', -10 );

/** Public and intact, including inherited attachment status and paid-file protection. */
function cas_course_highlights_public_image( $id ) {
	if ( $id <= 0 || 'attachment' !== get_post_type( $id ) || ! wp_attachment_is_image( $id )
		|| ! function_exists( 'cas_private_is' ) || cas_private_is( $id ) ) { return false; }
	$status = get_post_status_object( get_post_status( $id ) );
	if ( ! $status || ! $status->public ) { return false; }
	$parent = wp_get_post_parent_id( $id );
	if ( ! $parent ) { return true; }
	$parent_status = get_post_status_object( get_post_status( $parent ) );
	return $parent_status && $parent_status->public && '' === get_post_field( 'post_password', $parent );
}

/** Render only the Highlights player, keeping its first-party cover above the player. */
function cas_render_course_highlights( $id ) {
	$film = cas_lesson_film( $id );
	$video = get_post_meta( $id, '_video', true );
	$video = is_array( $video ) ? $video : array();
	$runtime = (array) ( $video['runtime'] ?? array() );
	$duration = (int) ( $runtime['hours'] ?? 0 ) * 3600 + (int) ( $runtime['minutes'] ?? 0 ) * 60 + (int) ( $runtime['seconds'] ?? 0 );
	$poster_id = (int) ( $video['poster'] ?? 0 );
	$poster = cas_course_highlights_public_image( $poster_id ) ? wp_get_attachment_image( $poster_id, 'large', false, array( 'class' => 'co-hl-poster', 'alt' => '', 'loading' => 'lazy', 'sizes' => '(max-width: 900px) 92vw, 914px' ) ) : '';
	$has_video = $film['src'] || $film['native'];
	?>
	<div id="co-highlight" class="co-highlight<?php echo $has_video ? ' has-video' : ''; ?>">
		<?php echo $poster; // phpcs:ignore WordPress.Security.EscapeOutput -- WordPress attachment markup. ?>
		<?php if ( $poster && $has_video ) : ?>
			<button class="btn primary co-hl-reveal" type="button" hidden>Show video player</button>
			<div class="co-hl-player">
		<?php endif; ?>
		<?php if ( $film['src'] ) : ?>
			<iframe class="gdrive-frame" data-cas-media-src="<?php echo esc_url( $film['src'] ); ?>" title="Course preview" allow="autoplay; fullscreen" allowfullscreen loading="lazy"></iframe>
		<?php elseif ( $film['native'] ) : ?>
			<?php
			$native = $film['native'];
			if ( $poster_id && ! $poster ) {
				$tags = new WP_HTML_Tag_Processor( $native );
				while ( $tags->next_tag( 'VIDEO' ) ) { $tags->remove_attribute( 'poster' ); }
				$native = $tags->get_updated_html();
			}
			echo cas_privacy_video_html( $native ); // phpcs:ignore WordPress.Security.EscapeOutput -- Tutor's native video renderer.
			?>
		<?php elseif ( ! $poster ) : ?>
			<div class="co-highlight-empty">Course highlights video &mdash; to be supplied</div>
		<?php endif; ?>
		<?php if ( $poster && $has_video ) : ?></div><?php endif; ?>
		<?php if ( $duration && $has_video ) : ?><span class="co-hl-dur">Preview &middot; <?php echo esc_html( $duration >= 60 ? intdiv( $duration, 60 ) . 'm ' . ( $duration % 60 ) . 's' : $duration . 's' ); ?></span><?php endif; ?>
	</div>
	<?php
}

/**
 * Tutor stores benefits, audience and materials as newline-separated text.
 */
function cas_course_lines( $course_id, $key ) {
	$raw = (string) get_post_meta( $course_id, $key, true );

	return array_values( array_filter( array_map( 'trim', explode( "\n", $raw ) ) ) );
}

function cas_course_chips( $course_id ) {
	$level   = get_post_meta( $course_id, '_tutor_course_level', true );
	$lessons = cas_course_lesson_count( $course_id );
	$runtime = cas_course_runtime( $course_id );
	$media   = wp_get_post_terms( $course_id, 'course-category', array( 'fields' => 'names' ) );
	if ( is_wp_error( $media ) ) { $media = array(); }

	return array_values(
		array_filter(
			[
				$media[0] ?? '',
				$runtime,
				$lessons ? $lessons . ( 1 === $lessons ? ' lesson' : ' lessons' ) : '',
				$level ? ucfirst( str_replace( '-', ' ', $level ) ) : '',
			]
		)
	);
}

function cas_course_media_label( $course_id ) {
	$terms = wp_get_post_terms( $course_id, 'course-category', array( 'fields' => 'names' ) );
	return ! is_wp_error( $terms ) ? implode( ' & ', $terms ) : '';
}

function cas_course_lesson_span( $lesson_id ) {
	return max( 1, min( 100, (int) get_post_meta( $lesson_id, '_cas_lesson_span', true ) ) );
}

/** A film can cover two numbered lessons; progress still counts native lesson records. */
function cas_course_lesson_count( $course_id ) {
	$ids = tutor_utils()->get_course_content_ids_by( 'lesson', 'courses', $course_id );
	return array_sum( array_map( 'cas_course_lesson_span', $ids ) );
}

function cas_course_lesson_fields() {
	return array(
		'_cas_lesson_span' => array( 'type' => 'number', 'label' => 'Number of Lessons in This Film', 'defaultValue' => 1, 'helpText' => 'Usually 1. Use 2 for one film covering two numbered lessons; completion still tracks the one film.' ),
		'_cas_lesson_focus' => array( 'type' => 'textarea', 'label' => 'Focus' ),
		'_cas_lesson_tools' => array( 'type' => 'textarea', 'label' => 'Tools & Techniques' ),
		'_cas_lesson_outcome' => array( 'type' => 'textarea', 'label' => 'Learning Outcome' ),
	);
}

function cas_course_lesson_values( $params ) {
	$values = array();
	foreach ( cas_course_lesson_fields() as $key => $field ) {
		if ( ! array_key_exists( $key, $params ) ) { continue; }
		$value = $params[ $key ];
		if ( '_cas_lesson_span' === $key ) {
			if ( ( ! is_int( $value ) && ! is_string( $value ) ) || ! preg_match( '/^[1-9][0-9]{0,2}$/', (string) $value ) || (int) $value > 100 ) {
				return new WP_Error( 'cas_lesson_span', 'Number of lessons in this film must be a whole number from 1 to 100.' );
			}
			$values[ $key ] = (int) $value;
		} else {
			if ( ! is_string( $value ) ) { return new WP_Error( 'cas_lesson_detail', 'Lesson details must be plain text.' ); }
			$values[ $key ] = sanitize_textarea_field( $value );
		}
	}
	return $values;
}

add_filter( 'tutor_lesson_details_response', function ( $data, $id ) {
	foreach ( cas_course_lesson_fields() as $key => $field ) { $data[ $key ] = '_cas_lesson_span' === $key ? cas_course_lesson_span( $id ) : (string) get_post_meta( $id, $key, true ); }
	return $data;
}, 10, 2 );

add_action( 'wp_ajax_tutor_save_lesson', function () {
	if ( ! function_exists( 'cas_builder_nonce_valid' ) || ! cas_builder_nonce_valid() ) { return; }
	$values = cas_course_lesson_values( wp_unslash( $_POST ) );
	if ( is_wp_error( $values ) ) { wp_send_json( array( 'status_code' => 400, 'message' => $values->get_error_message() ), 400 ); }
}, 1 );

add_action( 'save_post_lesson', function ( $id, $post ) {
	if ( 'tutor_save_lesson' !== ( $_POST['action'] ?? '' ) || ! function_exists( 'cas_builder_nonce_valid' ) || ! cas_builder_nonce_valid()
		|| ! current_user_can( 'edit_post', $id ) || ! isset( $_POST['topic_id'] ) || ! is_scalar( $_POST['topic_id'] ) || (int) $_POST['topic_id'] !== (int) $post->post_parent ) { return; }
	$values = cas_course_lesson_values( wp_unslash( $_POST ) );
	if ( is_wp_error( $values ) ) { return; }
	foreach ( $values as $key => $value ) { update_post_meta( $id, $key, $value ); }
}, 20, 2 );

/** Explain Tutor's shared cover separately from the five course-page photographs. */
add_filter( 'tutor_course_builder_localized_data', function ( $data ) {
	$data['course_builder_basic_locales']['Featured Image'] = array( 'Course Card Cover' );
	$data['course_builder_basic_locales']['Intro Video'] = array( 'Course Highlights Video' );
	return $data;
} );

/* ------------------------------------------------------------------
   The course photograph set — direction document section 7.1
   ------------------------------------------------------------------ */

/**
 * 7.1 fixes the set at five pictures per course: one large and four small,
 * named `cloudslesson12.jpg` and `cloudslesson12A`..`D` in her own convention.
 *
 * The featured image is deliberately not one of the five. It is the catalogue
 * card cover, and both courses that have a set ship a different picture for
 * each role — the beginner card carries `Beginner HighlightCover.JPG` while its
 * large detail image is `CloudsLesson12.jpg`. Folding the two together would
 * mean she cannot change one without changing the other.
 */
function cas_course_photo_fields() {
	return [
		'_cas_course_photo_large' => 'Gallery Photo 1 (Initially Shown)',
		'_cas_course_photo_1'     => 'Gallery Photo 2',
		'_cas_course_photo_2'     => 'Gallery Photo 3',
		'_cas_course_photo_3'     => 'Gallery Photo 4',
		'_cas_course_photo_4'     => 'Gallery Photo 5',
	];
}

/** Editor-only override; it is not a sixth photograph in the course-page gallery. */
function cas_course_image_fields() {
	return array( '_cas_home_course_image' => 'Homepage — Custom Image' ) + cas_course_photo_fields();
}

function cas_home_course_image_sources() {
	return array( 'gallery_1' => 'Gallery Photo 1 (default)', 'gallery_2' => 'Gallery Photo 2', 'gallery_3' => 'Gallery Photo 3', 'gallery_4' => 'Gallery Photo 4', 'gallery_5' => 'Gallery Photo 5', 'custom' => 'Custom upload / Media Library image' );
}

function cas_home_course_image_source( $id ) {
	$source = get_post_meta( $id, '_cas_home_course_source', true );
	if ( is_string( $source ) && isset( cas_home_course_image_sources()[ $source ] ) ) { return $source; }
	return '' === $source && (int) get_post_meta( $id, '_cas_home_course_image', true ) ? 'custom' : 'gallery_1';
}

function cas_home_course_source_param( $params ) {
	if ( ! array_key_exists( '_cas_home_course_source', $params ) ) { return null; }
	$source = $params['_cas_home_course_source'];
	return is_string( $source ) && isset( cas_home_course_image_sources()[ $source ] ) ? $source : new WP_Error( 'cas_home_source', 'Please choose a homepage image source from Gallery Photos 1–5 or Custom image.' );
}

function cas_save_home_course_source( $id, $params, $ids ) {
	$source = cas_home_course_source_param( $params );
	if ( is_wp_error( $source ) ) { return; }
	if ( null === $source && array_key_exists( '_cas_home_course_image', $ids ) ) {
		$source = $ids['_cas_home_course_image'] ? 'custom' : ( 'custom' === cas_home_course_image_source( $id ) ? 'gallery_1' : null );
	}
	if ( 'custom' === $source && ! (int) get_post_meta( $id, '_cas_home_course_image', true ) ) { $source = 'gallery_1'; }
	if ( null !== $source ) { update_post_meta( $id, '_cas_home_course_source', $source ); }
}

/** True only when an attachment ID points to an existing, non-trashed public image. */
function cas_course_photo_valid_id( $id ) {
	$id = (int) $id;
	return $id > 0
		&& wp_attachment_is_image( $id )
		&& 'trash' !== get_post_status( $id )
		&& ! ( function_exists( 'cas_private_is' ) && cas_private_is( $id ) );
}

/** Help text for each course photograph slot, including the aspect-ratio tip for Homepage — Custom Image. */
function cas_course_image_field_help_text( $key ) {
	$base = '_cas_home_course_image' === $key
		? 'Used only when Lower Image Source is Custom. Upload your own public image or choose from the Media Library. Removing the custom image and saving returns to Gallery Photo 1. Gallery choices do not use this image.'
		: ( '_cas_course_photo_large' === $key
		? 'The first photograph shown in the gallery. All five thumbnails can be clicked to change the large image; they do not rotate automatically. Upload original photographs; thumbnails are generated for you. The Course Card Cover is separate. Save with Update.'
		: 'Clicking this photograph\'s thumbnail displays it as the large gallery image. Upload an original photograph, not a small thumbnail. Save with Update.' );
	return $base . ( function_exists( 'cas_image_help_text' ) ? ' ' . cas_image_help_text( '_cas_home_course_image' === $key ? 'course-home' : 'course-gallery' ) : '' );
}

/** Remove deleted attachment IDs from all six course photo and homepage override slots. */
function cas_course_cleanup_deleted_photo( $attachment_id ) {
	$id = (int) $attachment_id;
	if ( $id <= 0 || ! function_exists( 'delete_metadata' ) ) {
		return;
	}
	foreach ( array_keys( cas_course_image_fields() ) as $key ) {
		delete_metadata( 'post', 0, $key, $id, true );
	}
}
add_action( 'delete_attachment', 'cas_course_cleanup_deleted_photo', 10, 1 );

/** Native Tutor fields share the gallery slots and optional homepage override with the classic editor. */
add_action( 'tutor_course_builder_footer', function () {
	$id = isset( $_GET['course_id'] ) && is_scalar( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : 0;
	if ( ! $id || 'courses' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) { return; }
	$fields = array();
	$fields[] = array( 'name' => 'post_excerpt', 'type' => 'text', 'label' => 'Course Subtitle', 'defaultValue' => (string) get_post_field( 'post_excerpt', $id ), 'helpText' => 'Optional line below the highlights video, above the description.' );
	$options = array();
	foreach ( cas_home_course_image_sources() as $value => $label ) { $options[] = array( 'value' => $value, 'label' => $label ); }
	$fields[] = array( 'name' => '_cas_home_course_source', 'type' => 'select', 'label' => 'Homepage — Lower Image Source', 'options' => $options, 'defaultValue' => cas_home_course_image_source( $id ), 'helpText' => 'Choose one of this course’s five gallery slots, or Custom to upload/select a separate image below. A gallery choice follows later replacements of that slot. The top homepage image always uses Course Card Cover. Save with Update.' );
	foreach ( cas_course_image_fields() as $key => $label ) {
		$raw_attachment = (int) get_post_meta( $id, $key, true );
		$attachment = cas_course_photo_valid_id( $raw_attachment ) ? $raw_attachment : 0;
		$fields[] = array(
			'name' => $key, 'type' => 'image', 'label' => '_cas_home_course_image' === $key ? $label : 'Course Page — ' . $label,
			'defaultValue' => array( 'id' => $attachment, 'url' => $attachment ? (string) wp_get_attachment_image_url( $attachment, 'large' ) : '' ),
			'buttonText' => 'Choose or Upload Picture',
			'helpText' => cas_course_image_field_help_text( $key ),
		);
	}
	$fields[] = array( 'name' => CAS_COURSE_FRAMES_FORM, 'type' => 'text', 'defaultValue' => cas_course_frames_form_value( $id ) );
	$dir = get_stylesheet_directory();
	$uri = get_stylesheet_directory_uri();
	wp_enqueue_style( 'cas-content-images', $uri . '/css/cas-content-images.css', array(), filemtime( $dir . '/css/cas-content-images.css' ) );
	wp_enqueue_script( 'cas-image-frame-editor', $uri . '/js/cas-image-frame-editor.js', array(), filemtime( $dir . '/js/cas-image-frame-editor.js' ), true );
	wp_enqueue_script( 'cas-course-builder-photos', get_stylesheet_directory_uri() . '/js/cas-course-builder-photos.js', array( 'tutor-course-builder' ), filemtime( $dir . '/js/cas-course-builder-photos.js' ), true );
	wp_localize_script( 'cas-course-builder-photos', 'casCoursePhotoFields', $fields );
	if ( function_exists( 'cas_image_help_assets' ) ) {
		cas_image_help_assets( array( 'tutor-course-builder' ) );
		wp_localize_script( 'cas-image-help', 'casTutorImageHelp', array(
			'attachmentButton' => __( 'Upload Attachment', 'tutor' ),
			'attachmentsLabel' => __( 'Attachments', 'tutor' ),
			'exerciseFilesLabel' => __( 'Exercise Files', 'tutor' ),
			'course-card' => cas_image_help_text( 'course-card' ),
			'lesson' => cas_image_help_text( 'lesson' ),
			'lesson-files' => cas_image_help_text( 'lesson-files' ),
			'coming-soon' => cas_image_help_text( 'coming-soon' ),
			'course-files' => cas_image_help_text( 'course-files' ),
			'inline' => cas_image_help_text( 'media' ),
			'video-poster' => cas_image_help_text( 'video-poster' ),
			'quiz-answer' => cas_image_help_text( 'quiz-answer' ),
			'quiz-puzzle' => cas_image_help_text( 'quiz-puzzle' ),
			'quiz-base' => cas_image_help_text( 'quiz-base' ),
			'assignment-files' => cas_image_help_text( 'assignment-files' ),
		) );
	}
	wp_enqueue_script( 'cas-course-frame-controls', $uri . '/js/cas-course-frame-controls.js', array( 'cas-course-builder-photos', 'cas-image-frame-editor' ), filemtime( $dir . '/js/cas-course-frame-controls.js' ), true );
	$lesson_fields = array();
	foreach ( cas_course_lesson_fields() as $key => $field ) { $lesson_fields[] = array_merge( array( 'name' => $key ), $field ); }
	wp_localize_script( 'cas-course-builder-photos', 'casCourseLessonFields', $lesson_fields );
	wp_enqueue_script( 'cas-builder-layout', get_stylesheet_directory_uri() . '/js/cas-builder-layout.js', array( 'cas-course-builder-photos' ), filemtime( $dir . '/js/cas-builder-layout.js' ), true );
	wp_enqueue_style( 'cas-builder-layout', get_stylesheet_directory_uri() . '/css/cas-builder-layout.css', array(), filemtime( $dir . '/css/cas-builder-layout.css' ) );
	if ( current_user_can( 'manage_cas_content' ) ) {
		wp_localize_script( 'cas-builder-layout', 'casBuilderDifficulty', array( 'options' => tutor_utils()->course_levels(), 'value' => (string) get_post_meta( $id, '_tutor_course_level', true ) ?: 'all_levels' ) );
	}
} );

add_filter( 'tutor_course_details_response', function ( $data ) {
	// The builder converter sends an attachment-edit marker even for an empty list.
	if ( current_user_can( 'manage_cas_content' ) ) { $data['_tutor_attachments_main_edit'] = '0'; }
	// Tutor's native General control hydrates an unset admin course as Intermediate.
	if ( '' === ( $data['course_level'] ?? null ) && current_user_can( 'manage_options' ) ) {
		$data['course_level'] = 'intermediate';
	}
	$data['_cas_course_tag'] = cas_course_media_label( (int) $data['ID'] );
	$data['_cas_home_course_source'] = cas_home_course_image_source( (int) $data['ID'] );
	foreach ( cas_course_image_fields() as $key => $label ) {
		$raw_id = (int) get_post_meta( (int) $data['ID'], $key, true );
		$id = cas_course_photo_valid_id( $raw_id ) ? $raw_id : 0;
		$data[ $key ] = array( 'id' => $id, 'url' => $id ? (string) wp_get_attachment_image_url( $id, 'large' ) : '' );
	}
	$data[ CAS_COURSE_FRAMES_FORM ] = cas_course_frames_form_value( (int) $data['ID'] );
	return $data;
} );

/** Validate the whole selection before changing any of the stored photographs. */
function cas_course_builder_photo_ids( $params ) {
	$ids = array();
	foreach ( cas_course_image_fields() as $key => $label ) {
		if ( ! array_key_exists( $key, $params ) ) { continue; }
		$value = $params[ $key ];
		if ( is_string( $value ) && '' !== $value && ! ctype_digit( $value ) ) {
			$decoded = json_decode( $value, true );
			if ( JSON_ERROR_NONE !== json_last_error() ) { $decoded = json_decode( wp_unslash( $value ), true ); }
			if ( JSON_ERROR_NONE !== json_last_error() ) { return new WP_Error( 'cas_course_photo', 'Invalid course photograph selection. Please choose it again.' ); }
			$value = $decoded;
		}
		$raw = is_array( $value ) ? ( $value['id'] ?? null ) : $value;
		if ( null === $value || '' === $value ) { $raw = 0; }
		if ( ( ! is_int( $raw ) && ! is_string( $raw ) ) || ! preg_match( '/^(0|[1-9][0-9]*)$/', (string) $raw ) ) {
			return new WP_Error( 'cas_course_photo', 'Please choose a valid course photograph from the Media Library.' );
		}
		$id = filter_var( $raw, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
		if ( false === $id || ( $id && ( ! wp_attachment_is_image( $id ) || 'trash' === get_post_status( $id )
			|| ! current_user_can( 'read_post', $id ) || ( function_exists( 'cas_private_is' ) && cas_private_is( $id ) ) ) ) ) {
			return new WP_Error( 'cas_course_photo', 'Course photographs must be available public images, not private course materials.' );
		}
		$ids[ $key ] = $id;
	}
	return $ids;
}

add_filter( 'tutor_is_error_before_course_update', function ( $error, $params ) {
	if ( is_wp_error( $error ) ) { return $error; }
	foreach ( array( 'post_excerpt', '_cas_course_tag' ) as $key ) {
		if ( isset( $params[ $key ] ) && ! is_string( $params[ $key ] ) ) { return new WP_Error( 'cas_course_text', 'Course subtitle and media label must be plain text.' ); }
	}
	$ids = cas_course_builder_photo_ids( $params );
	if ( is_wp_error( $ids ) ) { return $ids; }
	$source = cas_home_course_source_param( $params );
	if ( is_wp_error( $source ) ) { return $source; }
	$frames = cas_course_frames_param( $params );
	return is_wp_error( $frames ) ? $frames : $error;
}, 10, 2 );

add_action( 'tutor_after_prepare_update_post_meta', function ( $id, $params ) {
	if ( 'courses' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id )
		|| ! function_exists( 'cas_builder_nonce_valid' ) || ! cas_builder_nonce_valid() ) { return; }
	$ids = cas_course_builder_photo_ids( $params );
	$frames = cas_course_frames_param( $params );
	if ( is_wp_error( $ids ) || is_wp_error( $frames ) || is_wp_error( cas_home_course_source_param( $params ) ) ) { return; }
	foreach ( $ids as $key => $attachment ) {
		if ( $attachment ) { update_post_meta( $id, $key, $attachment ); }
		else { delete_post_meta( $id, $key ); }
	}
	cas_save_home_course_source( $id, $params, $ids );
	cas_save_course_frames( $id, $frames );
	if ( isset( $params['_cas_course_tag'] ) ) { update_post_meta( $id, '_cas_course_tag', sanitize_text_field( wp_unslash( $params['_cas_course_tag'] ) ) ); }
}, 10, 2 );

/**
 * Registering the meta rather than trusting the save handler alone means absint
 * also runs for anything that writes later — WP-CLI, or the import script that
 * seeded the beginner set.
 */
add_action(
	'init',
	function () {
		$auth = static function ( $allowed, $key, $id ) { return current_user_can( 'edit_post', $id ); };
		register_post_meta( 'courses', '_cas_course_tag', array( 'type' => 'string', 'single' => true, 'show_in_rest' => false, 'sanitize_callback' => 'sanitize_text_field', 'auth_callback' => $auth ) );
		register_post_meta( 'courses', '_cas_home_course_source', array( 'type' => 'string', 'single' => true, 'show_in_rest' => false, 'auth_callback' => $auth ) );
		foreach ( cas_course_lesson_fields() as $key => $field ) {
			register_post_meta( 'lesson', $key, array( 'type' => '_cas_lesson_span' === $key ? 'integer' : 'string', 'single' => true, 'show_in_rest' => false, 'auth_callback' => $auth ) );
		}
		foreach ( array_keys( cas_course_image_fields() ) as $key ) {
			register_post_meta(
				'courses',
				$key,
				[
					'type'              => 'integer',
					'single'            => true,
					'show_in_rest'      => false,
					'sanitize_callback' => 'absint',
					'auth_callback'     => $auth,
				]
			);
		}
	}
);

/**
 * The set as the page should draw it: the large picture first, then whichever of
 * the four small slots are filled.
 *
 * An attachment that has been deleted from the library leaves its ID behind in
 * the meta, so each one is checked before it is trusted — otherwise a removed
 * picture becomes a thumbnail-shaped hole that clicks to nothing.
 *
 * The large slot falls back to the featured image so a course with no set at all
 * still shows a picture, which is what little-house and urban-sketch do today.
 */
function cas_course_photo_set( $course_id ) {
	$ids    = [];

	foreach ( array_keys( cas_course_photo_fields() ) as $key ) {
		$att = (int) get_post_meta( $course_id, $key, true );

		if ( $att && wp_attachment_is_image( $att ) ) {
			$ids[ $key ] = $att;
		}
	}
	return $ids;
}

function cas_course_photos( $course_id ) {
	$ids = cas_course_photo_set( $course_id );
	$has_set = (bool) $ids;

	if ( empty( $ids['_cas_course_photo_large'] ) ) {
		$thumb = (int) get_post_thumbnail_id( $course_id );

		if ( $thumb && wp_attachment_is_image( $thumb ) ) {
			$ids = [ 'featured' => $thumb ] + $ids;
		}
	}
	if ( ! $has_set ) {
		foreach ( cas_lesson_outline( $course_id )['items'] as $item ) {
			if ( count( $ids ) >= 5 ) { break; }
			if ( $item['thumb'] && wp_attachment_is_image( $item['thumb'] ) ) { $ids[] = $item['thumb']; }
		}
	}

	return $ids;
}

/** True when the current visitor may see and download a course attachment on the single-course page. */
function cas_course_attachment_visible( $attachment ) {
	$id = is_object( $attachment ) ? (int) ( $attachment->id ?? 0 ) : ( is_array( $attachment ) ? (int) ( $attachment['id'] ?? 0 ) : (int) $attachment );
	if ( $id <= 0 ) {
		return false;
	}
	if ( function_exists( 'cas_private_is' ) && cas_private_is( $id ) ) {
		return function_exists( 'cas_private_can_download' ) && cas_private_can_download( $id );
	}
	return true;
}

/** Scope Tutor's template-side _tutor_attachments read to the already-authorized attachment IDs. */
function cas_course_attachments_scope( $course_id = null, $attachments = null ) {
	static $scope  = array( 'course_id' => 0, 'ids' => array() );
	static $hooked = false;
	if ( null === $course_id ) {
		return $scope;
	}
	$ids = array();
	foreach ( (array) $attachments as $att ) {
		$id = is_object( $att ) ? (int) ( $att->id ?? 0 ) : ( is_array( $att ) ? (int) ( $att['id'] ?? 0 ) : (int) $att );
		if ( $id > 0 ) {
			$ids[] = $id;
		}
	}
	$scope = array( 'course_id' => (int) $course_id, 'ids' => $ids );
	if ( $scope['course_id'] > 0 && ! $hooked ) {
		$hooked = true;
		add_filter( 'get_post_metadata', 'cas_course_filter_scoped_attachments_meta', 99, 3 );
	}
	return $scope;
}

function cas_course_filter_scoped_attachments_meta( $value, $object_id, $meta_key ) {
	if ( '_tutor_attachments' !== $meta_key || null !== $value ) {
		return $value;
	}
	$scope = cas_course_attachments_scope();
	if ( $scope['course_id'] > 0 && (int) $object_id === $scope['course_id'] ) {
		return array( $scope['ids'] );
	}
	return $value;
}

/**
 * Render Tutor's course attachment shelf without creating course content.
 *
 * The official template resolves attachments from the current course post. This helper
 * is called while that post is current, after the course ID has been validated above.
 * Tutor owns the attachment markup, escaping and open-mode behavior. A course with no
 * attachments returns an empty string: Tutor's empty state is never printed on a public page.
 */
function cas_render_course_attachments( $course_id ) {
	if ( ! $course_id || ! function_exists( 'tutor_utils' ) || ! function_exists( 'tutor_load_template' ) ) {
		return '';
	}

	$utils = tutor_utils();

	if ( ! is_object( $utils ) || ! method_exists( $utils, 'get_attachments' ) ) {
		return '';
	}

	$attachments = $utils->get_attachments( $course_id );
	if ( is_array( $attachments ) ) {
		$attachments = array_values( array_filter( $attachments, 'cas_course_attachment_visible' ) );
	}
	cas_course_attachments_scope( ( is_array( $attachments ) && $attachments ) ? (int) $course_id : 0, is_array( $attachments ) ? $attachments : array() );

	// get_attachments() returns an empty array for a course with none, and Tutor's template then
	// prints its own empty state ("No Attachment Found" and a stock picture). Nothing to show means
	// no markup at all, so the caller can leave the whole shelf out.
	if ( ! is_array( $attachments ) || ! $attachments ) {
		return '';
	}

	ob_start();
	tutor_load_template( 'global.attachments' );
	cas_course_attachments_scope( 0, array() );

	return (string) ob_get_clean();
}

/** The real Tutor curriculum, with the prototype's collapsed phases and lesson covers. */
function cas_render_course_syllabus( $outline, $enrolled = false ) {
	$phases = array();
	foreach ( $outline['items'] as $index => $item ) { $phases[ $item['topic'] ][ $index ] = $item; }
	$phased = count( $phases ) > 1;
	$number = 1;
	ob_start();
	?>
	<div id="co-syllabus" class="syllabus">
		<?php foreach ( $phases as $topic => $items ) :
			$first = reset( $items );
			$count = array_sum( array_map( static function ( $item ) { return cas_course_lesson_span( $item['id'] ); }, $items ) );
			?>
			<?php if ( $phased ) : ?>
			<section class="syl-phase">
				<button type="button" class="syl-phase-btn" aria-expanded="false" aria-controls="cas-phase-<?php echo esc_attr( $topic ); ?>">
					<span class="sp-n">Phase <?php echo esc_html( $topic + 1 ); ?></span>
					<span class="sp-name"><?php echo esc_html( $first['topic_t'] ); ?></span>
					<span class="sp-count"><?php echo esc_html( $count . ( 1 === $count ? ' lesson' : ' lessons' ) ); ?></span>
					<svg width="12" height="12" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8h16L12 18z"/></svg>
				</button>
				<div id="cas-phase-<?php echo esc_attr( $topic ); ?>" class="syl-phase-body" hidden>
			<?php endif; ?>
					<?php foreach ( $items as $index => $item ) :
						$span = cas_course_lesson_span( $item['id'] );
						$details = array();
						foreach ( array( 'focus' => 'Focus', 'tools' => 'Tools & techniques', 'outcome' => 'Learning outcome' ) as $key => $label ) {
							$value = (string) get_post_meta( $item['id'], '_cas_lesson_' . $key, true );
							if ( '' !== trim( $value ) ) { $details[ $label ] = $value; }
						}
						$panel = 'cas-lesson-detail-' . $item['id'];
						?>
						<div class="syl-item<?php echo $details ? ' has-detail' : ''; ?>" data-odd="<?php echo esc_attr( $index % 2 ); ?>">
							<?php if ( $item['open'] ) : ?><a class="syl-row" href="<?php echo esc_url( $item['url'] ); ?>"><?php else : ?><div class="syl-row is-locked"><?php endif; ?>
								<div class="syl-num"><?php echo $item['done'] ? '&#10003;' : esc_html( $span > 1 ? $number . ' & ' . ( $number + $span - 1 ) : $number ); ?></div>
								<div>
									<div class="syl-title"><?php echo esc_html( $item['title'] ); ?><?php if ( ! $enrolled && get_post_meta( $item['id'], '_is_preview', true ) ) : ?> <span class="syl-preview">free preview</span><?php endif; ?><?php if ( $span > 1 ) : ?> <span class="syl-spans"><?php echo 2 === $span ? 'one film, two lessons' : esc_html( 'one film, ' . $span . ' lessons' ); ?></span><?php endif; ?></div>
									<?php $subtitle = trim( wp_strip_all_tags( strip_shortcodes( cas_raw_content_without_image_captions( (string) get_post_field( 'post_content', $item['id'] ) ) ) ) ); ?>
									<?php if ( $subtitle ) : ?><div class="syl-sub"><?php echo esc_html( $subtitle ); ?></div><?php endif; ?>
								</div>
								<div class="syl-len">
									<?php if ( $item['open'] ) : ?><svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M7 4.5v15l13-7.5z"/></svg><?php else : ?><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" role="img" aria-label="Locked"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg><?php endif; ?>
									<?php echo esc_html( $item['seconds'] ? cas_lesson_clock( $item['seconds'] ) : '—' ); ?>
								</div>
								<?php if ( $item['thumb'] ) { echo wp_get_attachment_image( $item['thumb'], 'thumbnail', false, array( 'class' => 'syl-thumb', 'alt' => '', 'loading' => 'lazy', 'decoding' => 'async' ) ); } ?>
							<?php if ( $item['open'] ) : ?></a><?php else : ?></div><?php endif; ?>
							<?php if ( $details ) : ?>
								<button class="syl-more" type="button" aria-expanded="false" aria-controls="<?php echo esc_attr( $panel ); ?>"><span>What you will cover</span><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg></button>
								<dl class="syl-detail" id="<?php echo esc_attr( $panel ); ?>" hidden><?php foreach ( $details as $label => $value ) : ?><dt><?php echo esc_html( $label ); ?></dt><dd><?php echo esc_html( $value ); ?></dd><?php endforeach; ?></dl>
							<?php endif; ?>
						</div>
						<?php $number += $span; ?>
					<?php endforeach; ?>
			<?php if ( $phased ) : ?></div></section><?php endif; ?>
		<?php endforeach; ?>
	</div>
	<?php
	return ob_get_clean();
}

function cas_render_course_single() {
	$id = get_the_ID();

	if ( ! $id || 'courses' !== get_post_type( $id ) ) {
		return '';
	}

	$price   = tutor_utils()->get_raw_course_price( $id );
	$reg     = (float) ( $price->regular_price ?? 0 );
	$sale    = (float) ( $price->sale_price ?? 0 );
	$is_sale = $sale > 0 && $sale < $reg;
	if ( function_exists( 'cas_price_current' ) && '' !== get_post_meta( $id, '_cas_zero_sale_regular', true ) ) {
		$configured = cas_price_current( $id );
		if ( '' !== $configured['zero_sale_regular'] && '0.00' === $configured['sale'] ) {
			$reg = (float) $configured['regular']; $sale = 0.0; $is_sale = true;
		}
	}

	$tag = cas_course_media_label( $id );

	$benefits  = cas_course_lines( $id, '_tutor_course_benefits' );
	$audience  = cas_course_lines( $id, '_tutor_course_target_audience' );
	$materials = cas_course_lines( $id, '_tutor_course_material_includes' );
	$attachments_markup = cas_render_course_attachments( $id );

	$outline = cas_lesson_outline( $id );
	$enrolled = (bool) \Tutor\Models\EnrollmentModel::is_enrolled( $id );
	$resume = null;
	foreach ( $outline['items'] as $item ) { $resume = $item; if ( ! $item['done'] ) { break; } }
	$completed = count( array_filter( $outline['items'], static function ( $item ) { return $item['done']; } ) );

	ob_start();
	?>
	<div class="container cas-course-page">
		<div class="logo2 is-center"><img src="<?php echo esc_url( cas_brand_image( 'cas_logo2' ) ); ?>" alt="Crystal Lau Art" decoding="async"></div>
		<div class="crumbs">
			<a href="<?php echo esc_url( get_post_type_archive_link( 'courses' ) ); ?>">Courses</a>
			<span aria-hidden="true">&rarr;</span>
			<span id="crumb-title"><?php echo esc_html( get_the_title( $id ) ); ?></span>
		</div>

		<header class="course-hero">
			<div class="course-left reveal-one">
				<?php
				/* 7.1: one large picture, then the strip beneath it. Both slots crop
				   what they are given — .course-cover is 3/2 and .co-thumb is 4/3, both
				   with object-fit: cover — so a picture of any shape lands in its slot
				   rather than moving what is under it. */
				$shots = cas_course_photos( $id );
				$first_slot = array_key_first( $shots );
				$first = $shots ? reset( $shots ) : 0;
				$frame_style = static function ( $slot, $att ) use ( $id ) {
					return isset( cas_course_photo_fields()[ $slot ] ) ? cas_image_frame_values_style( cas_image_frame_values( cas_course_frame_read( $id, $slot, $att ) ) ) : '';
				};
				$sizes = [
					'hero'  => '(max-width: 900px) 100vw, 446px',
					'thumb' => '(max-width: 900px) 18vw, 80px',
				];
				?>
				<div class="course-cover">
					<?php
					if ( $shots ) {
						echo wp_get_attachment_image( // phpcs:ignore WordPress.Security.EscapeOutput -- escapes its own attributes.
							$first,
							'large',
							false,
							[
								'id'            => 'co-cover',
								'style'         => $frame_style( $first_slot, $first ),
								'sizes'         => $sizes['hero'],
								'alt'           => get_the_title( $id ),
								'fetchpriority' => 'high',
								'decoding'      => 'async',
							]
						);
					}
					?>
					<?php if ( $is_sale ) : ?><span class="sale-flag">Sale</span><?php endif; ?>
				</div>
				<?php
				/* The strip lists every picture in the set, the large one included, so
				   that nothing becomes unreachable once a small one has been clicked.
				   The column count is fixed at five rather than following the set size:
				   with three pictures, three columns of 1fr each make every thumbnail
				   half again as tall and push the CTA below the fold, which is the one
				   thing 7.1 asks this block to avoid. A short set leaves the trailing
				   columns empty. Not a carousel and no timer — 7.1 struck auto-rotation
				   out, and a purchase decision must not be made against moving content. */
				if ( count( $shots ) > 1 ) :
					?>
					<div class="co-thumbs" id="co-thumbs" style="grid-template-columns:repeat(5,1fr)">
						<?php $i = 0; foreach ( $shots as $slot => $att ) : ?>
							<button class="co-thumb<?php echo 0 === $i ? ' is-active' : ''; ?>" type="button"
								aria-pressed="<?php echo 0 === $i ? 'true' : 'false'; ?>"
								aria-controls="co-cover"
								aria-label="<?php echo esc_attr( sprintf( 'Show photograph %d of %d', $i + 1, count( $shots ) ) ); ?>"
								data-full="<?php echo esc_url( (string) wp_get_attachment_image_url( $att, 'large' ) ); ?>"
								data-frame="<?php echo esc_attr( $frame_style( $slot, $att ) ); ?>"
								data-srcset="<?php echo esc_attr( (string) wp_get_attachment_image_srcset( $att, 'large' ) ); ?>"
								data-alt="<?php echo esc_attr( 0 === $i ? get_the_title( $id ) : sprintf( '%s — photograph %d', get_the_title( $id ), $i + 1 ) ); ?>">
								<?php
								echo wp_get_attachment_image( // phpcs:ignore WordPress.Security.EscapeOutput -- escapes its own attributes.
									$att,
									'medium',
									false,
									[
										'sizes'    => $sizes['thumb'],
										'alt'      => '',
										'loading'  => 'lazy',
										'decoding' => 'async',
									]
								);
								?>
							</button>
						<?php ++$i; endforeach; ?>
					</div>
				<?php endif; ?>
				<?php if ( ! cas_course_photo_set( $id ) && $shots ) : ?><p class="co-thumbs-note course-terms-note">These are the lesson cover photographs, standing in until the course photographs are supplied.</p><?php endif; ?>
				<div class="course-buy">
					<div id="co-price" class="course-price">
						<?php if ( $enrolled ) : ?>
							<span class="course-purchased">Purchased &#10003;</span>
						<?php elseif ( $is_sale ) : ?>
							<s class="was"><?php echo esc_html( cas_course_price( $reg ) ); ?></s><span class="now"><?php echo esc_html( 0.0 === $sale ? 'Free' : cas_course_price( $sale ) ); ?></span>
						<?php else : ?>
							<?php echo esc_html( cas_course_price( $reg ) ); ?>
						<?php endif; ?>
					</div>
					<?php if ( $enrolled && $resume ) : ?>
						<a class="btn primary" href="<?php echo esc_url( $resume['url'] ); ?>">View course <span class="arr" aria-hidden="true">&rarr;</span></a>
					<?php elseif ( ! $enrolled ) : ?>
					<button class="btn primary" type="button" data-cas-add-to-cart data-course-id="<?php echo esc_attr( $id ); ?>">Add to cart</button>
					<?php endif; ?>
				</div>
				<?php if ( $enrolled ) : ?><p class="course-tier-note"><strong><?php echo esc_html( $completed . ' of ' . count( $outline['items'] ) ); ?></strong> <?php echo 1 === count( $outline['items'] ) ? 'film' : 'films'; ?> complete — your progress is saved automatically.</p><?php endif; ?>
			</div>

			<div class="course-right reveal-one">
				<?php if ( $tag ) : ?>
					<div class="eyebrow"><span class="star" aria-hidden="true">&#10038;</span> <?php echo esc_html( $tag ); ?> course</div>
				<?php endif; ?>
				<h1 id="co-title" class="marker-title font-a"><?php echo esc_html( get_the_title( $id ) ); ?></h1>
				<?php cas_render_course_highlights( $id ); ?>
				<?php $subline = (string) get_post_field( 'post_excerpt', $id ); ?>
				<?php if ( $subline ) : ?><p class="co-subline" id="co-subline"><?php echo esc_html( $subline ); ?></p><?php endif; ?>
				<div id="co-blurb" class="lead"><?php echo wpautop( wp_kses_post( cas_raw_content_without_image_captions( get_post_field( 'post_content', $id ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
				<div id="co-chips" class="course-meta-chips">
					<?php foreach ( cas_course_chips( $id ) as $chip ) : ?>
						<span class="cmc <?php echo preg_match( '/^[0-9]+ lessons?$/', $chip ) ? 'is-fact' : 'is-filter'; ?>"><?php echo esc_html( $chip ); ?></span>
					<?php endforeach; ?>
				</div>
				<p class="course-terms-note">Access period and refund terms to be confirmed &mdash; both will be published here before launch.</p>
			</div>
		</header>

		<?php if ( $benefits ) : ?>
			<section id="learn" class="section">
				<div class="section-head reveal-one">
					<div class="eyebrow"><span class="star" aria-hidden="true">&#10038;</span> By the end</div>
					<h2 class="section-title">What you'll learn</h2>
				</div>
				<ul id="co-learn" class="learn-list">
					<?php foreach ( $benefits as $b ) : ?>
						<li><?php echo esc_html( $b ); ?></li>
					<?php endforeach; ?>
				</ul>
			</section>
		<?php endif; ?>

		<?php if ( $outline['items'] ) : ?>
			<section id="syllabus" class="section">
				<div class="section-head reveal-one">
					<div class="eyebrow"><span class="star" aria-hidden="true">&#10038;</span> Phase by phase, lesson by lesson</div>
					<h2 class="section-title">Syllabus</h2>
				</div>
				<?php echo cas_render_course_syllabus( $outline, $enrolled ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped by the renderer. ?>
				<div class="course-teacher reveal-one">
					<img src="<?php echo esc_url( cas_about_value( 'cas_about_portrait' ) ); ?>" alt="Crystal Lau" width="74" height="74" loading="lazy" decoding="async">
					<div>
						<h3 class="marker-title">Taught by Crystal Lau</h3>
						<p>Hong Kong–based painter and teacher — eight years of small-group classes, now teaching the same slow, value-first way online. <a class="link-squiggle" href="<?php echo esc_url( cas_page_url( 'about' ) ); ?>">More about Crystal &rarr;</a></p>
					</div>
				</div>
			</section>
		<?php endif; ?>

		<?php if ( $audience ) : ?>
			<section id="who" class="section">
				<div class="section-head reveal-one">
					<div class="eyebrow"><span class="star" aria-hidden="true">&#10038;</span> Is this you?</div>
					<h2 class="section-title">Who this course is for</h2>
				</div>
				<div id="co-who">
					<?php
					foreach ( $audience as $line ) :
						/* Stored as "Audience — explanation"; split so the two halves can be
						   styled differently, and fall back gracefully if the dash is absent. */
						$parts = array_map( 'trim', explode( '—', $line, 2 ) );
						?>
						<div class="card">
							<h3 class="marker-title"><?php echo esc_html( $parts[0] ); ?></h3>
							<?php if ( ! empty( $parts[1] ) ) : ?>
								<p><?php echo esc_html( $parts[1] ); ?></p>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
				</div>
			</section>
		<?php endif; ?>

		<?php if ( $materials || $attachments_markup ) : ?>
			<section id="materials" class="section">
				<div class="section-head reveal-one">
					<div class="eyebrow">Included</div>
					<h2 class="section-title">What comes with it</h2>
				</div>
				<?php if ( $materials ) : ?>
					<ul class="learn-list">
						<?php foreach ( $materials as $m ) : ?>
							<li><?php echo esc_html( $m ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( $attachments_markup ) : ?>
					<div class="cas-course-attachments">
						<?php echo $attachments_markup; // phpcs:ignore WordPress.Security.EscapeOutput -- Tutor's official template escapes attachment values. ?>
					</div>
				<?php endif; ?>
			</section>
		<?php endif; ?>

		<?php
		$fv_page = cas_page_url( 'free-videos' );
		$fv_cover = cas_course_free_video_cover();
		?>
		<?php if ( $fv_page && $fv_cover ) : ?>
			<section class="section">
				<div class="band-forest reveal-one">
					<div style="flex:0 0 180px;border-radius:var(--radius-card);overflow:hidden;aspect-ratio:1/1;position:relative;z-index:1;">
						<img src="<?php echo esc_url( $fv_cover ); ?>" alt="Free videos preview" style="width:100%;height:100%;object-fit:cover;" loading="lazy" decoding="async">
					</div>
					<div style="flex:1;">
						<div class="eyebrow"><span class="star">&#10038;</span> Not ready to buy?</div>
						<h2 class="marker-title" style="font-size:clamp(31px,3.1vw,44px);">Try the free videos first.</h2>
						<p style="margin:0;max-width:54ch;">Full tutorials on skies, colour mixing and materials &mdash; see exactly how Crystal teaches before you commit.</p>
					</div>
					<a class="btn-big" href="<?php echo esc_url( $fv_page ); ?>" style="flex:none;">Watch free videos &rarr;</a>
				</div>
			</section>
		<?php endif; ?>
	</div>
	<?php

	return ob_get_clean();
}

/**
 * The cover picture for the Free videos band.
 *
 * The newest published free film that carries a Featured image. Returns an empty
 * string when there is none, which is what keeps the band off the page.
 *
 * @return string
 */
function cas_course_free_video_cover() {
	if ( ! defined( 'CAS_FV_POST_TYPE' ) ) {
		return '';
	}

	$films = get_posts(
		array(
			'post_type'   => CAS_FV_POST_TYPE,
			'post_status' => 'publish',
			'numberposts' => 10,
			'orderby'     => 'date',
			'order'       => 'DESC',
		)
	);

	foreach ( $films as $film ) {
		$url = get_the_post_thumbnail_url( $film, 'large' );

		if ( $url ) {
			return (string) $url;
		}
	}

	return '';
}

add_shortcode( 'cas_course', 'cas_render_course_single' );

/**
 * Tutor swaps the single-course template through `template_include` just as it does the
 * archive, so the theme file has to be claimed back at a later priority.
 */
add_filter(
	'template_include',
	function ( $template ) {
		if ( ! is_singular( 'courses' ) ) {
			return $template;
		}

		$own = get_stylesheet_directory() . '/single-courses.php';

		return file_exists( $own ) ? $own : $template;
	},
	999
);

/**
 * The add-to-cart button exists here too, so its script and config must load.
 */
add_action(
	'wp_enqueue_scripts',
	function () {
		if ( ! is_singular( 'courses' ) ) {
			return;
		}

		$dir = get_stylesheet_directory();
		$uri = get_stylesheet_directory_uri();
		wp_enqueue_style( 'cas-course-single', $uri . '/css/cas-course-single.css', array( 'cas-industrial-3' ), filemtime( $dir . '/css/cas-course-single.css' ) );

		wp_enqueue_script( 'cas-courses', $uri . '/js/cas-courses.js', [], filemtime( $dir . '/js/cas-courses.js' ), true );

		wp_enqueue_script( 'cas-course-photos', $uri . '/js/cas-course-photos.js', [], filemtime( $dir . '/js/cas-course-photos.js' ), true );

		wp_localize_script(
			'cas-courses',
			'casCourses',
			[
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => is_user_logged_in() ? 'tutor_add_course_to_cart' : 'tutor_guest_add_course_to_cart',
				'nonce'   => wp_create_nonce( tutor()->nonce_action ),
				'cartUrl' => get_permalink( get_tutor_option( 'tutor_cart_page_id' ) ),
			]
		);
	},
	25
);

/* ------------------------------------------------------------------
   Editing the photograph set
   ------------------------------------------------------------------ */

/**
 * Five media-library pickers on the course screen. 7.1 opens the pictures for
 * editing and names recommended proportions rather than pixel sizes, so the
 * slots crop what they are given and the box says what each one is shaped like.
 *
 * Tutor puts its own panels below the editor; this sits in the sidebar with the
 * featured image, because that is where the person adding a course is already
 * looking for pictures.
 */
add_action(
	'add_meta_boxes',
	function () {
		add_meta_box(
			'cas-course-photos',
			'Course photographs',
			'cas_render_course_photos_meta_box',
			'courses',
			'side',
			'default'
		);
	}
);

function cas_render_course_photos_meta_box( $post ) {
	wp_nonce_field( 'cas_save_course_photos', 'cas_course_photos_nonce' );
	?>
	<p><label for="cas-home-course-source"><strong>Homepage — Lower Image Source</strong></label><br><select id="cas-home-course-source" name="_cas_home_course_source">
	<?php foreach ( cas_home_course_image_sources() as $value => $label ) : ?><option value="<?php echo esc_attr( $value ); ?>" <?php selected( cas_home_course_image_source( $post->ID ), $value ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
	</select></p>
	<p class="description" style="margin-top:0">
		Five gallery photographs, with Photo 1 shown initially. Clicking any thumbnail
		changes the large image; the gallery does not rotate automatically. Upload
		original photographs — thumbnails are generated for you. The large display
		crops to 3:2 and the thumbnail strip crops to 4:3. With no gallery photographs,
		the course card cover and lesson covers provide the fallback set.
	</p>
	<?php
	foreach ( cas_course_image_fields() as $key => $label ) :
		$raw_att = (int) get_post_meta( $post->ID, $key, true );
		$att = cas_course_photo_valid_id( $raw_att ) ? $raw_att : 0;
		$src = $att ? wp_get_attachment_image_url( $att, 'medium' ) : '';
		?>
		<div class="cas-photo-slot" data-field="<?php echo esc_attr( $key ); ?>" style="margin:0 0 14px">
			<strong><?php echo esc_html( $label ); ?></strong>
			<?php if ( function_exists( 'cas_image_help_markup' ) ) { echo cas_image_help_markup( $label, cas_image_help_text( '_cas_home_course_image' === $key ? 'course-home' : 'course-gallery' ) ); } ?>
			<?php if ( '_cas_home_course_image' === $key ) : ?><p class="description">Used only with Custom source. Choose or upload an image; gallery sources use the five slots below.</p><?php endif; ?>
			<div class="cas-photo-preview" style="margin:6px 0">
				<?php if ( $src ) : ?>
					<img src="<?php echo esc_url( $src ); ?>" alt="" style="max-width:100%;height:auto;display:block;border-radius:4px">
				<?php endif; ?>
			</div>
			<input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $att ?: '' ); ?>">
			<button type="button" class="button cas-photo-choose"><?php echo $att ? 'Replace' : 'Choose picture'; ?></button>
			<button type="button" class="button-link cas-photo-clear" style="margin-left:8px<?php echo $att ? '' : ';display:none'; ?>">Remove</button>
		</div>
		<?php
	endforeach;
}

function cas_save_course_photos( $post_id ) {
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}
	if ( ! isset( $_POST['cas_course_photos_nonce'] ) ) {
		return;
	}
	if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['cas_course_photos_nonce'] ) ), 'cas_save_course_photos' ) ) {
		return;
	}
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}
	$override = cas_course_builder_photo_ids( array_intersect_key( $_POST, array( '_cas_home_course_image' => true ) ) );
	if ( is_wp_error( $override ) || is_wp_error( cas_home_course_source_param( $_POST ) ) ) { return; }

	foreach ( array_keys( cas_course_photo_fields() ) as $key ) {
		$att = isset( $_POST[ $key ] ) ? absint( wp_unslash( $_POST[ $key ] ) ) : 0;

		if ( $att ) {
			update_post_meta( $post_id, $key, $att );
		} else {
			delete_post_meta( $post_id, $key );
		}
	}
	foreach ( $override as $key => $att ) {
		if ( $att ) { update_post_meta( $post_id, $key, $att ); }
		else { delete_post_meta( $post_id, $key ); }
	}
	cas_save_home_course_source( $post_id, $_POST, $override );
	cas_save_course_frames( $post_id, null );
}
add_action( 'save_post_courses', 'cas_save_course_photos' );

add_action(
	'admin_enqueue_scripts',
	function ( $hook ) {
		if ( ! in_array( $hook, [ 'post.php', 'post-new.php' ], true ) ) {
			return;
		}

		$screen = get_current_screen();

		if ( ! $screen || 'courses' !== $screen->post_type ) {
			return;
		}

		$dir = get_stylesheet_directory();

		wp_enqueue_media();
		wp_enqueue_script(
			'cas-course-photos-admin',
			get_stylesheet_directory_uri() . '/js/cas-course-photos-admin.js',
			[ 'jquery' ],
			filemtime( $dir . '/js/cas-course-photos-admin.js' ),
			true
		);
		wp_localize_script(
			'cas-course-photos-admin',
			'casCoursePhotosAdmin',
			[
				'mediaNonce'   => ( current_user_can( 'manage_cas_content' ) && current_user_can( 'upload_files' ) ) ? wp_create_nonce( 'cas_hero_media' ) : '',
				'privateQuery' => defined( 'CAS_PRIVATE_QUERY_VAR' ) ? CAS_PRIVATE_QUERY_VAR : 'cas_private_file',
			]
		);
	}
);
