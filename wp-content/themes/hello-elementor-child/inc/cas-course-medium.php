<?php
/** One public course selection and Medium vocabulary for navigation and filters. */
defined( 'ABSPATH' ) || exit;

const CAS_MEDIUM_SHARED_COURSES = true;

function cas_public_course_ids() {
	static $ids;
	if ( null === $ids ) {
		$ids = get_posts( array( 'post_type' => 'courses', 'post_status' => 'publish', 'posts_per_page' => -1, 'fields' => 'ids', 'orderby' => 'menu_order date', 'order' => 'DESC', 'suppress_filters' => false ) );
	}
	return $ids;
}

function cas_course_medium_terms() {
	static $options;
	if ( null === $options ) {
		$options = array();
		$ids = cas_public_course_ids();
		$terms = $ids ? wp_get_object_terms( $ids, 'course-category', array( 'orderby' => 'name', 'order' => 'ASC' ) ) : array();
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) { $options[ $term->slug ] = $term->name; }
			natcasesort( $options );
		}
	}
	return $options;
}

/** Change labels only; native taxonomy IDs and saved tags remain intact. */
add_action( 'init', function () {
	$taxonomy = get_taxonomy( 'course-category' );
	if ( $taxonomy ) {
		foreach ( array( 'name' => 'Medium', 'singular_name' => 'Medium', 'menu_name' => 'Medium', 'add_new_item' => 'Add Medium', 'edit_item' => 'Edit Medium', 'search_items' => 'Search Medium', 'all_items' => 'All Media', 'parent_item' => 'Parent Medium', 'new_item_name' => 'New Medium' ) as $key => $label ) { $taxonomy->labels->$key = $label; }
	}
}, 100 );

add_filter( 'tutor_localize_data', function ( $data ) {
	if ( current_user_can( 'manage_cas_content' ) ) {
		if ( ! is_array( $data['visibility_control'] ?? null ) ) { $data['visibility_control'] = array(); }
		if ( ! is_array( $data['visibility_control']['course_builder'] ?? null ) ) { $data['visibility_control']['course_builder'] = array(); }
		$limited = function_exists( 'cas_content_is_user' ) && cas_content_is_user( get_current_user_id() );
		foreach ( array( 'admin', 'instructor' ) as $role ) {
			foreach ( array( 'basics_tags', 'basics_options_content_drip', 'basics_options_enrollment', 'additional_attachments' ) as $key ) {
				$data['visibility_control']['course_builder'][ $key . '_' . $role ] = 'off';
			}
			// Q&A is the only remaining General field once Difficulty is in the sidebar.
			if ( $limited || 'on' !== ( $data['settings']['enable_q_and_a_on_course'] ?? '' ) ) {
				$data['visibility_control']['course_builder'][ 'basics_options_general_' . $role ] = 'off';
			}
		}
	}
	return $data;
}, 1100 );

add_filter( 'tutor_admin_menu', function ( $menu ) {
	if ( current_user_can( 'manage_cas_content' ) ) {
		if ( isset( $menu['group_one']['categories'] ) ) { $menu['group_one']['categories']['page_title'] = 'Medium'; $menu['group_one']['categories']['menu_title'] = 'Medium'; }
		if ( function_exists( 'cas_content_is_user' ) && cas_content_is_user( get_current_user_id() ) ) { unset( $menu['group_one']['tags'] ); }
	}
	return $menu;
} );

/** Tutor serializes hidden fields too. Only the server knows their current saved values. */
function cas_course_preserve_hidden_builder_fields() {
	if ( ! current_user_can( 'manage_cas_content' ) || ! function_exists( 'cas_builder_nonce_valid' ) || ! cas_builder_nonce_valid() ) { return; }
	$raw = $_POST['course_id'] ?? '';
	$id = is_scalar( $raw ) && ctype_digit( (string) $raw ) ? (int) $raw : 0;
	$post = $id ? get_post( $id ) : null;
	if ( ! $post || 'courses' !== $post->post_type || ! current_user_can( 'edit_post', $id ) ) { return; }
	// Pro deletes attachments when the edit marker is set and the list is empty.
	unset( $_POST['_tutor_attachments_main_edit'], $_POST['tutor_attachments'], $_REQUEST['_tutor_attachments_main_edit'], $_REQUEST['tutor_attachments'] );

	// Both native save handlers write this flag. Let Tutor initialize an unset course to "no".
	unset( $_POST['is_public_course'], $_POST['_tutor_is_public_course'] );
	add_filter( 'update_post_metadata', static function ( $check, $post_id, $key ) use ( $id ) {
		if ( $id === (int) $post_id && '_tutor_is_public_course' === $key && metadata_exists( 'post', $id, $key ) ) {
			return true;
		}
		return $check;
	}, 10, 3 );

	// Tutor merges missing settings but coerces submitted numeric strings to integers.
	$hidden = array_flip( array( 'enable_content_drip', 'content_drip_type', 'maximum_students', 'enrollment_expiry', 'course_enrollment_period', 'enrollment_starts_at', 'enrollment_ends_at', 'pause_enrollment' ) );
	$_POST['course_settings'] = array_diff_key( (array) ( $_POST['course_settings'] ?? array() ), $hidden );
	if ( 'future' === ( $_POST['post_status'] ?? '' ) ) {
		// Native schedule validation needs the actual enrollment window before save_post.
		$saved = (array) get_post_meta( $id, '_tutor_course_settings', true );
		$_POST['course_settings']['course_enrollment_period'] = $saved['course_enrollment_period'] ?? 'no';
		$_POST['course_settings']['enrollment_starts_at'] = $saved['enrollment_starts_at'] ?? '';
		add_action( 'tutor_save_course', static function ( $course_id ) use ( $id ) {
			if ( $id === (int) $course_id ) {
				unset( $_POST['_tutor_course_settings']['course_enrollment_period'], $_POST['_tutor_course_settings']['enrollment_starts_at'] );
			}
		}, 1 );
	}

	$tags = wp_get_post_terms( $id, 'course-tag', array( 'fields' => 'ids' ) );
	if ( is_wp_error( $tags ) ) { wp_send_json( array( 'status_code' => 503, 'message' => 'Course labels could not be checked. Please try again.' ), 503 ); }
	if ( $tags ) {
		$_POST['course_tags'] = $tags;
		$_REQUEST['course_tags'] = $tags;
	} else {
		// Tutor rejects an explicitly empty array; omission preserves the empty selection.
		unset( $_POST['course_tags'], $_REQUEST['course_tags'] );
	}
}
add_action( 'wp_ajax_tutor_update_course', 'cas_course_preserve_hidden_builder_fields', 3 );

/**
 * Project-owned "Add Medium" action for the restricted role (item 41, e1445).
 *
 * Core's /wp/v2/course-category endpoint is deliberately NOT opened and NOT used. course-category
 * is hierarchical, so core's create check requires `manage_categories` (WP_Taxonomy defaults,
 * class-wp-taxonomy.php:430-437) — the general taxonomy-administration power this work must not
 * grant — and that route carries no course context at all, so it cannot enforce the approved
 * boundary either. This action verifies the specific editable course instead, then creates the
 * term through core's own wp_insert_term(), so sanitising and duplicate behaviour are unchanged.
 *
 * A course that cannot be determined is refused with a clear message; nothing is guessed.
 */
const CAS_MEDIUM_TAXONOMY = 'course-category';
const CAS_MEDIUM_ADD_NONCE = 'cas_medium_add';

/** Digit-string to ID, the same strict shape the builder's own IDs use. */
function cas_medium_add_course_id( $raw ) {
	if ( ! is_scalar( $raw ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) $raw ) ) {
		return 0;
	}
	return (int) $raw;
}

/** The one authorization decision: this exact course, editable by this exact restricted user. */
function cas_medium_add_can_edit_course( $course_id, $user_id ) {
	if ( ! $course_id || ! $user_id || ! function_exists( 'cas_content_is_user' ) || ! cas_content_is_user( $user_id ) ) {
		return false;
	}
	$post = get_post( $course_id );
	return $post && 'courses' === $post->post_type && 'trash' !== $post->post_status
		&& ( (int) $post->post_author === (int) $user_id || ( function_exists( 'cas_content_shared_editor' ) && cas_content_shared_editor( $user_id ) ) )
		&& user_can( $user_id, 'edit_post', $post->ID );
}

add_action( 'wp_ajax_cas_medium_add', function () {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		wp_send_json_error( array( 'message' => 'Adding a Medium needs a save action.' ), 405 );
	}
	$user_id = get_current_user_id();
	if ( ! function_exists( 'cas_content_is_user' ) || ! cas_content_is_user( $user_id ) || ! current_user_can( 'manage_cas_content' ) ) {
		wp_send_json_error( array( 'message' => 'You cannot add a Medium.' ), 403 );
	}
	$nonce = $_POST['_wpnonce'] ?? null;
	if ( ! is_string( $nonce ) || ! wp_verify_nonce( wp_unslash( $nonce ), CAS_MEDIUM_ADD_NONCE ) ) {
		wp_send_json_error( array( 'message' => 'The security check expired. Reload the course and try again.' ), 403 );
	}
	$course_id = cas_medium_add_course_id( $_POST['course_id'] ?? null );
	if ( ! $course_id ) {
		wp_send_json_error( array( 'message' => 'This page could not tell which course you are editing, so no Medium was added. Reload the course and try again.' ), 422 );
	}
	if ( ! cas_medium_add_can_edit_course( $course_id, $user_id ) ) {
		wp_send_json_error( array( 'message' => 'You can only add a Medium from a course you are allowed to edit.' ), 403 );
	}
	$name = is_string( $_POST['name'] ?? null ) ? trim( sanitize_text_field( wp_unslash( $_POST['name'] ) ) ) : '';
	if ( '' === $name ) {
		wp_send_json_error( array( 'message' => 'Type a Medium name first.' ), 422 );
	}
	// Refuse an over-long name rather than let core silently cut it short. strlen() matches
	// how wp_insert_term() measures the 200-character limit.
	if ( strlen( $name ) > 200 ) {
		wp_send_json_error( array( 'message' => 'That Medium name is too long. Use 200 characters or fewer.' ), 422 );
	}
	// Core's own path: it sanitises, applies parent/duplicate rules and returns term_exists.
	$created = wp_insert_term( $name, CAS_MEDIUM_TAXONOMY );
	if ( is_wp_error( $created ) ) {
		$existing = $created->get_error_data( 'term_exists' );
		if ( $existing ) {
			$term = get_term( (int) $existing, CAS_MEDIUM_TAXONOMY );
			wp_send_json_error( array( 'message' => 'That Medium already exists. Choose it in the list instead.', 'existing' => $term && ! is_wp_error( $term ) ? $term->name : '' ), 409 );
		}
		wp_send_json_error( array( 'message' => 'The Medium could not be added. Nothing has been saved.' ), 422 );
	}
	$term = get_term( (int) $created['term_id'], CAS_MEDIUM_TAXONOMY );
	$label = $term && ! is_wp_error( $term ) ? $term->name : $name;
	if ( function_exists( 'cas_audit_log' ) ) {
		cas_audit_log( 'medium-created', 'term=' . (int) $created['term_id'] . ' course=' . $course_id );
	}
	wp_send_json_success( array( 'id' => (int) $created['term_id'], 'name' => $label, 'slug' => $term && ! is_wp_error( $term ) ? $term->slug : '' ) );
} );

/**
 * The control itself, rendered by the project beside the builder — not by intercepting Tutor's
 * request. Shown only to the restricted role, and only for a course they can edit.
 */
add_action( 'tutor_course_builder_footer', function () {
	if ( ! function_exists( 'cas_content_is_user' ) || ! cas_content_is_user( get_current_user_id() ) ) {
		return;
	}
	$id = isset( $_GET['course_id'] ) && is_scalar( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : 0;
	if ( ! $id || ! cas_medium_add_can_edit_course( $id, get_current_user_id() ) ) {
		return;
	}
	$dir = get_stylesheet_directory();
	wp_enqueue_script( 'cas-medium-add', get_stylesheet_directory_uri() . '/js/cas-medium-add.js', array(), filemtime( $dir . '/js/cas-medium-add.js' ), true );
	wp_enqueue_style( 'cas-medium-add', get_stylesheet_directory_uri() . '/css/cas-medium-add.css', array(), filemtime( $dir . '/css/cas-medium-add.css' ) );
	?>
	<section class="cas-medium-add" id="cas-medium-add" aria-labelledby="cas-medium-add-title"
		data-endpoint="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
		data-nonce="<?php echo esc_attr( wp_create_nonce( CAS_MEDIUM_ADD_NONCE ) ); ?>"
		data-course="<?php echo esc_attr( (string) $id ); ?>">
		<h2 id="cas-medium-add-title">Add a Medium</h2>
		<p>Adds a new value to the Medium list for every course. Choose it above afterwards, then save the course.</p>
		<form class="cas-medium-add-form">
			<label for="cas-medium-add-name">New Medium name</label>
			<input type="text" id="cas-medium-add-name" name="name" required maxlength="200" autocomplete="off" autocapitalize="sentences" spellcheck="false">
			<button type="submit">Add Medium</button>
		</form>
		<p class="cas-medium-add-status" role="status"></p>
	</section>
	<?php
}, 5 );
add_action( 'tutor_after_course_builder_load', function () {
	if ( ! current_user_can( 'manage_cas_content' ) ) { return; }
	$labels = array( 'Basics' => 'Course', 'Curriculum' => 'Lessons', 'Additional' => 'Outcomes/Materials', 'Categories' => 'Medium', 'Category' => 'Medium', 'Category name' => 'Medium name', 'Category name is required' => 'Medium name is required', 'No categories found.' => 'No media found.' );
	wp_add_inline_script( 'tutor-course-builder', 'wp.hooks.addFilter("i18n.gettext","cas/course-labels",function(value,text,domain){var labels=' . wp_json_encode( $labels ) . ';return domain==="tutor"&&Object.prototype.hasOwnProperty.call(labels,text)?labels[text]:value;});', 'before' );
} );

/** Both catalogues use the same progressive, searchable Medium picker. */
add_action( 'wp_enqueue_scripts', function () {
	$post = get_post();
	$custom = $post && ( has_shortcode( (string) $post->post_content, 'cas_courses' ) || has_shortcode( (string) $post->post_content, 'cas_gallery' ) );
	if ( ! $custom && ! is_page( array( 'courses', 'gallery' ) ) && ! is_post_type_archive( 'courses' ) && ! is_tax( 'course-category' ) && count( cas_course_medium_terms() ) <= 6 ) { return; }
	$dir = get_stylesheet_directory();
	$deps = array( 'cas-site-extras' );
	if ( wp_script_is( 'cas-mobile-filters', 'enqueued' ) ) { $deps[] = 'cas-mobile-filters'; }
	wp_enqueue_script( 'cas-medium-picker', get_stylesheet_directory_uri() . '/js/cas-medium-picker.js', $deps, filemtime( $dir . '/js/cas-medium-picker.js' ), true );
	wp_enqueue_style( 'cas-medium-picker', get_stylesheet_directory_uri() . '/css/cas-medium-picker.css', array( 'cas-industrial-3' ), filemtime( $dir . '/css/cas-medium-picker.css' ) );
}, 35 );

require_once __DIR__ . '/cas-course-popularity.php';
