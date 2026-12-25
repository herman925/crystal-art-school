<?php
/**
 * The cas_content role: Crystal's limited editor (issue #150, Route A, piece W1-1).
 *
 * manage_options is never granted to this role, and nothing here adds it to any role.
 * Theme CPTs and the Elementor library use the core 'post' capability type, so the role's
 * primitive caps (edit_posts and friends) cover every post type. The object gate refuses post types outside the allowlist, with a separate owner entitlement for cross-author editorial workflows.
 */

const CAS_CONTENT_ROLE         = 'cas_content';
const CAS_CONTENT_CAP          = 'manage_cas_content';
const CAS_CONTENT_HUB_SLUG     = 'cas-content-hub';
const CAS_CONTENT_ROLE_VERSION = 3; // 3: native own-course publication, gated by confirmed initial price. Bump on every change to the caps.

/** Editorial post types for the restricted role. Course prices are gated in cas-price-gate.php. */
const CAS_CONTENT_POST_TYPES = array(
	'post',
	'attachment',
	'cas_artwork',
	'cas_showcase',
	'cas_free_video',
	'cas_about_photo',
	'cas_certificate',
	'cas_faq',
	'cas_testimonial',
	'cas_overview_qa',
	'courses',
	'lesson',
);

/** Admin screens the role may open. Everything else is sent to the hub. */
const CAS_CONTENT_SCREENS = array(
	'index.php',
	'admin.php',
	'upload.php',
	'media.php',
	'media-new.php',
	'profile.php',
	'edit.php',
	'post.php',
	'post-new.php',
	'async-upload.php',
	'customize.php', // Settings are gated one by one in cas-customizer-allowlist.php.
	'admin-ajax.php',
	'admin-post.php',
);

/** Capabilities the role is granted. Nothing here is an admin power; see the contract test. */
function cas_content_role_caps() {
	return array(
		'read'                   => true,
		'upload_files'           => true,
		CAS_CONTENT_CAP          => true,
		'edit_posts'             => true,
		'edit_published_posts'   => true,
		'publish_posts'          => true,
		'delete_posts'           => true,
		'delete_published_posts' => true,
		'edit_tutor_courses'     => true,
		'publish_tutor_courses'  => true,
		'edit_tutor_lessons'     => true,
		'publish_tutor_lessons'  => true,
	);
}

/** True when the user's only role is cas_content (never an administrator). */
function cas_content_is_user( $user_id ) {
	$user = get_userdata( (int) $user_id );
	return $user && in_array( CAS_CONTENT_ROLE, (array) $user->roles, true ) && ! in_array( 'administrator', (array) $user->roles, true );
}

/** True when this user is the exact owner account on the restricted role. */
function cas_content_is_owner( $user_id ) {
	$user = get_userdata( (int) $user_id );
	return $user
		&& 'cas_owner' === $user->user_login
		&& array( CAS_CONTENT_ROLE ) === array_values( $user->roles )
		&& user_can( $user_id, CAS_CONTENT_CAP );
}

/** Inspect the code loaded in this PHP request, including the early plugin and
 * private-response hooks. A cached old module keeps this request on own-author access.
 * The uploader is optional; if active, its library and course checks must agree.
 */
function cas_content_shared_editor( $user_id ) {
	if ( ! cas_content_is_owner( $user_id ) ) { return false; }
	$loaded = defined( 'CAS_HUB_STANDALONE_PAGES' ) && defined( 'CAS_MEDIUM_SHARED_COURSES' )
		&& defined( 'CAS_DURATION_SHARED_COURSES' ) && defined( 'CAS_PRICE_GATE_SHARED_COURSES' )
		&& function_exists( 'cas_builder_can_edit_course' ) && function_exists( 'cas_builder_sale_nonce_action' )
		&& defined( 'CAS_ELEMENTOR_BLOG_EVALUATED_USER' )
		&& false !== has_filter( 'tutor_course_details_response', 'cas_private_editor_attachments' )
		&& false !== has_filter( 'tutor_lesson_details_response', 'cas_private_editor_attachments' )
		&& ( ! class_exists( 'CAS_Bunny_Uploader', false ) || method_exists( 'CAS_Bunny_Uploader', 'cross_author_courses' ) );
	if ( ! $loaded ) { return false; }

	// The Hub goes in last and rolls back first. Read its WordPress header from
	// disk once per eligible request, independently of cached PHP bytecode.
	static $installed;
	if ( null === $installed ) {
		$header = get_file_data( __DIR__ . '/cas-content-hub.php', array( 'workflow' => 'CAS Editorial Workflow' ) );
		$installed = 'shared-v1' === $header['workflow'];
	}
	return $installed;
}

/** Core's list, classic and bulk editors ask the *type*, separately from edit_post(ID).
 * Give just the editorial types a distinct primitive and resolve it for the checked user.
 * The shared core primitive also covers attachments, templates and plugin records.
 */
function cas_content_cross_author_type( $type ) {
	return in_array( $type, CAS_CONTENT_POST_TYPES, true ) && 'attachment' !== $type;
}

/** These core primitives are shared with other plugins. Alias only the capabilities
 * used by an editorial post type. Every other account retains its native mapping.
 */
const CAS_EDITORIAL_CAPABILITIES = array(
	'edit_others_posts'         => 'edit_posts',
	'edit_others_tutor_courses' => 'edit_tutor_courses',
	'edit_others_tutor_lessons' => 'edit_tutor_lessons',
	'delete_tutor_courses'      => 'delete_posts',
	'delete_tutor_lessons'      => 'delete_posts',
	'edit_pages'                => 'edit_posts',
	'edit_others_pages'         => 'edit_posts',
	'edit_published_pages'      => 'edit_published_posts',
	'publish_pages'             => 'publish_posts',
	'delete_pages'              => 'delete_posts',
	'delete_others_pages'       => 'delete_posts',
	'delete_published_pages'    => 'delete_published_posts',
);

add_action( 'registered_post_type', static function ( $type, $object ) {
	if ( 'page' !== $type && ! cas_content_cross_author_type( $type ) ) { return; }
	foreach ( $object->cap as $key => $original ) {
		if ( isset( CAS_EDITORIAL_CAPABILITIES[ $original ] ) ) {
			$object->cap->$key = 'cas_editorial_' . $original;
		}
	}
}, 10, 2 );

add_filter( 'map_meta_cap', static function ( $caps, $cap, $user_id ) {
	foreach ( $caps as $key => $required ) {
		if ( ! str_starts_with( $required, 'cas_editorial_' ) ) { continue; }
		$original = substr( $required, strlen( 'cas_editorial_' ) );
		if ( isset( CAS_EDITORIAL_CAPABILITIES[ $original ] ) ) {
			$caps[ $key ] = cas_content_shared_editor( $user_id ) ? CAS_EDITORIAL_CAPABILITIES[ $original ] : $original;
		}
	}
	return $caps;
}, 9, 3 );

/** Page wrappers are application routes. Their editable fields live in the Hub.
 * Ordinary WordPress pages can use the native editor regardless of author.
 */
function cas_content_plain_page( $post ) {
	$routes = array( 'home', 'about', 'blog', 'courses', 'gallery', 'showcase', 'free-videos', 'faq', 'login', 'signup', 'dashboard', 'basket', 'cart', 'checkout', 'student-registration', 'instructor-registration' );
	$ids = array_merge( cas_account_page_ids(), array( get_option( 'page_on_front' ), get_option( 'page_for_posts' ), get_option( 'wp_page_for_privacy_policy' ) ) );
	if ( function_exists( 'tutor_utils' ) ) {
		foreach ( array( 'course_archive_page', 'instructor_register_page', 'tutor_toc_page_id', 'ecommerce_privacy_policy' ) as $key ) {
			$ids[] = tutor_utils()->get_option( $key );
		}
	}
	return ! in_array( $post->ID, array_map( 'intval', $ids ), true )
		&& ! in_array( preg_replace( '/__trashed(?:-[0-9]+)?$/', '', $post->post_name ), $routes, true )
		&& ! get_page_template_slug( $post )
		&& ! get_post_meta( $post->ID, '_elementor_edit_mode', true )
		&& ! preg_match( '/\[(?:cas_|tutor_|woocommerce_)/i', $post->post_content );
}

function cas_content_type_available( $type, $user_id ) {
	return in_array( $type, CAS_CONTENT_POST_TYPES, true ) || ( 'page' === $type && cas_content_shared_editor( $user_id ) );
}

const CAS_PAGE_FIXED_CLASS = '(?:^|[\s_-])(?:eyebrow|kicker|overline|section-head|section-heading|section-title|btn|button)(?:$|[\s_-])';

/** Mask only the fields a Media Library replacement changes. Bind the block ID,
 * URL and wp-image class to the same public attachment and requested image size.
 */
function cas_content_mask_page_image( $html, $id, $size ) {
	if ( ! is_int( $id ) || ! cas_about_photos_attachment_ok( $id ) || ! is_string( $size ) || ! $size
		|| null !== $html->get_attribute( 'srcset' ) || null !== $html->get_attribute( 'sizes' )
		|| strpbrk( (string) $html->get_attribute( 'alt' ), '[]' ) !== false ) { return false; }
	$status = get_post_status_object( get_post_status( $id ) );
	if ( ! $status || ! $status->public ) { return false; }
	$parent = wp_get_post_parent_id( $id );
	if ( $parent && '' !== get_post_field( 'post_password', $parent ) ) { return false; }
	$url = wp_get_attachment_image_url( $id, $size );
	if ( ! $url || $html->get_attribute( 'src' ) !== $url ) { return false; }
	preg_match_all( '/(?:^|\s)wp-image-(\d+)(?=\s|$)/', (string) $html->get_attribute( 'class' ), $classes );
	if ( $classes[1] && array( (string) $id ) !== $classes[1] ) { return false; }
	$html->set_attribute( 'src', '' );
	$html->remove_attribute( 'alt' );
	$html->remove_class( 'wp-image-' . $id );
	return true;
}

/** Preserve markup, block settings and protected copy when comparing two Page bodies. */
function cas_content_page_structure( $content ) {
	$image_slots = array();
	$classic = ! has_blocks( $content );
	if ( $classic ) {
		$content = '' === trim( $content ) ? '<p></p>' : wpautop( $content );
	} else {
		$blocks = parse_blocks( trim( $content ) );
		if ( 1 === count( $blocks ) && 'core/paragraph' === $blocks[0]['blockName'] && ! $blocks[0]['attrs'] && ! $blocks[0]['innerBlocks'] ) {
			$content = $blocks[0]['innerHTML'];
		} elseif ( has_block( 'core/image', $content ) ) {
			$content = traverse_and_serialize_blocks( $blocks, static function ( &$block ) use ( &$image_slots ) {
				if ( 'core/image' !== $block['blockName'] ) { return ''; }
				$img = new WP_HTML_Tag_Processor( $block['innerHTML'] );
				$valid = ! $block['innerBlocks'] && $img->next_tag( 'IMG' )
					&& cas_content_mask_page_image( $img, $block['attrs']['id'] ?? 0, $block['attrs']['sizeSlug'] ?? 'full' )
					&& ! $img->next_tag( 'IMG' );
				$image_slots[] = $valid;
				if ( $valid ) {
					$block['attrs']['id'] = 0;
					$block['innerContent'] = array( $img->get_updated_html() );
				}
				return '';
			} );
		}
	}
	$html = WP_HTML_Processor::create_fragment( $content );
	$locked_depth = 0;
	$structure = '';
	while ( $html->next_token() ) {
		$depth = $html->get_current_depth();
		if ( $locked_depth && ( $depth < $locked_depth || ( $depth === $locked_depth && ! $html->is_tag_closer() ) ) ) { $locked_depth = 0; }
		if ( ! $locked_depth && ! $html->is_tag_closer() && '#tag' === $html->get_token_type() ) {
			$class = (string) $html->get_attribute( 'class' );
			if ( in_array( $html->get_tag(), array( 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'BUTTON', 'NAV' ), true ) || 'heading' === $html->get_attribute( 'role' )
				|| preg_match( '/' . CAS_PAGE_FIXED_CLASS . '/i', $class ) ) {
				$locked_depth = $depth;
			} elseif ( $classic && 'IMG' === $html->get_tag() ) {
				preg_match( '/(?:^|\s)wp-image-(\d+)(?:$|\s)/', $class, $id );
				preg_match( '/(?:^|\s)size-([\w-]+)(?:$|\s)/', $class, $size );
				$attachment = isset( $id[1] ) ? (int) $id[1] : attachment_url_to_postid( (string) $html->get_attribute( 'src' ) );
				$image_slots[] = cas_content_mask_page_image( $html, $attachment, $size[1] ?? 'full' );
			}
		}
		if ( ! $locked_depth && '#text' === $html->get_token_type() ) {
			preg_match_all( '/\[[^\]]*\]/', $html->get_modifiable_text(), $tokens );
			$structure .= esc_html( implode( '', $tokens[0] ) );
		} else {
			$structure .= $html->serialize_token();
		}
	}
	return $html->get_last_error() || $html->paused_at_incomplete_token() ? null : array( $structure, $image_slots );
}

function cas_content_page_layout_error( $previous, $content, $parent, $order ) {
	$old = $previous ? $previous->post_content : '';
	if ( (int) $parent === (int) ( $previous->post_parent ?? 0 ) && (int) $order === (int) ( $previous->menu_order ?? 0 ) ) {
		if ( $content === $old ) { return null; }
		$structure = cas_content_page_structure( $old );
		if ( null !== $structure && $structure === cas_content_page_structure( $content ) ) { return null; }
	}
	return new WP_Error( 'cas_page_layout', 'Edit the body copy or replace a content image from the Media Library. Section headings, layout and page hierarchy are managed by the webmaster.', array( 'status' => 403 ) );
}

add_filter( 'rest_pre_insert_page', static function ( $prepared, $request ) {
	if ( is_wp_error( $prepared ) || ! cas_content_is_owner( get_current_user_id() ) ) { return $prepared; }
	$old = empty( $prepared->ID ) ? null : get_post( $prepared->ID );
	if ( ! empty( $request['template'] ) && 'default' !== $request['template'] ) {
		return new WP_Error( 'cas_page_template', 'Page templates are managed by the webmaster.', array( 'status' => 403 ) );
	}
	return cas_content_page_layout_error( $old, $prepared->post_content ?? $old->post_content ?? '', $prepared->post_parent ?? $old->post_parent ?? 0, $prepared->menu_order ?? $old->menu_order ?? 0 ) ?: $prepared;
}, 10, 2 );

add_filter( 'block_editor_settings_all', static function ( $settings, $context ) {
	if ( 'page' === ( $context->post->post_type ?? '' ) && cas_content_is_owner( get_current_user_id() ) ) {
		// The legacy Classic block has no content-role attribute. Lock its
		// position but leave the existing text editor available.
		$classic = '' !== trim( $context->post->post_content ) && ! has_blocks( $context->post->post_content );
		$settings['templateLock'] = $classic ? 'all' : 'contentOnly';
		$settings['canLockBlocks'] = false;
		$settings['codeEditingEnabled'] = false;
		if ( '' === trim( $context->post->post_content ) ) { $settings['template'] = array( array( 'core/paragraph' ) ); }
	}
	return $settings;
}, 10, 2 );

add_action( 'enqueue_block_editor_assets', static function () {
	if ( 'page' !== get_current_screen()->post_type || ! cas_content_is_owner( get_current_user_id() ) ) { return; }
	$pattern = wp_json_encode( CAS_PAGE_FIXED_CLASS );
	wp_add_inline_script( 'wp-block-editor', "
		wp.hooks.addFilter('editor.BlockEdit', 'cas/fixed-page-labels', BlockEdit => props => {
			const fixed = ['core/heading', 'core/button', 'core/navigation'].includes(props.name)
				|| new RegExp($pattern, 'i').test(props.attributes.className || '');
			wp.blockEditor.useBlockEditingMode(fixed ? 'disabled' : undefined);
			return wp.element.createElement(BlockEdit, props);
		});
	" );
} );

/** Core Quick Edit and some native savers supply the acting user as author. */
add_filter( 'wp_insert_post_data', static function ( $data, $input, $raw, $update ) {
	if ( ! cas_content_is_owner( get_current_user_id() ) ) { return $data; }
	$previous = $update ? get_post( $input['ID'] ) : null;
	if ( $previous && $previous->post_type !== $data['post_type'] ) {
		wp_die( 'Changing the type of a content record requires an administrator.', '', array( 'response' => 403 ) );
	}
	if ( 'page' === $data['post_type'] ) {
		$error = cas_content_page_layout_error( $previous, wp_unslash( $data['post_content'] ), $data['post_parent'], $data['menu_order'] );
		if ( $error ) { wp_die( esc_html( $error->get_error_message() ), '', array( 'response' => 403 ) ); }
	}
	if ( cas_content_cross_author_type( $data['post_type'] ) || in_array( $data['post_type'], array( 'page', 'topics' ), true ) ) {
		$data['post_author'] = $previous ? $previous->post_author : get_current_user_id();
	}
	return $data;
}, -1, 4 );

// Featured articles use their own picker. A classic or bulk save may otherwise
// clear a native sticky flag merely because the corresponding checkbox was absent.
add_filter( 'pre_update_option_sticky_posts', static function ( $value, $old ) {
	return cas_content_is_owner( get_current_user_id() ) ? $old : $value;
}, 10, 2 );

function cas_content_preserve_template( $check, $id, $key ) {
	if ( '_wp_page_template' === $key && cas_content_is_owner( get_current_user_id() ) ) {
		return false;
	}
	return $check;
}
foreach ( array( 'add_post_metadata', 'update_post_metadata', 'delete_post_metadata' ) as $hook ) {
	add_filter( $hook, 'cas_content_preserve_template', 10, 3 );
}

// The native editor advertises these controls from the type's edit-others
// capability. The owner can change content, but authorship and core sticky flags
// remain fixed; use the project's Featured control on the Posts list.
foreach ( array_merge( CAS_CONTENT_POST_TYPES, array( 'page' ) ) as $type ) {
	if ( 'attachment' === $type ) { continue; }
	add_filter( "rest_prepare_{$type}", static function ( $response ) {
		if ( cas_content_is_owner( get_current_user_id() ) ) {
			$response->remove_link( 'https://api.w.org/action-assign-author' );
			$response->remove_link( 'https://api.w.org/action-sticky' );
		}
		return $response;
	} );
}
add_action( 'add_meta_boxes', static function ( $type ) {
	if ( cas_content_is_owner( get_current_user_id() ) ) {
		remove_meta_box( 'authordiv', $type, 'normal' );
	}
} );
// Core's quick/bulk and classic author lists query stored role capabilities.
add_filter( 'wp_dropdown_users_args', static function ( $query, $args ) {
	if ( ! in_array( $args['name'], array( 'post_author', 'post_author_override' ), true ) ) { return $query; }
	if ( cas_content_is_owner( get_current_user_id() ) ) {
		$query['include'] = array( 0 );
	} elseif ( array( 'cas_editorial_edit_pages' ) === ( $query['capability'] ?? null ) ) {
		$query['capability'] = array( 'edit_pages' );
	}
	return $query;
}, 10, 2 );
add_filter( 'rest_user_query', static function ( $query ) {
	if ( 'authors' === ( $query['who'] ?? '' ) && cas_content_is_owner( get_current_user_id() ) ) {
		$query['include'] = array( get_current_user_id() );
	}
	return $query;
} );
add_action( 'admin_head-edit.php', static function () {
	if ( cas_content_is_owner( get_current_user_id() ) ) {
		echo '<style>.inline-edit-row .inline-edit-author,.inline-edit-row label:has([name="sticky"]){display:none}</style>';
	}
} );

/** Create or refresh the role. Runs on init; the version option makes it a one-time write per change. */
function cas_content_role_install() {
	if ( (int) get_option( 'cas_content_role_version' ) === CAS_CONTENT_ROLE_VERSION && get_role( CAS_CONTENT_ROLE ) ) {
		return;
	}
	remove_role( CAS_CONTENT_ROLE );
	add_role( CAS_CONTENT_ROLE, __( 'Content editor', 'hello-elementor-child' ), cas_content_role_caps() );
	update_option( 'cas_content_role_version', CAS_CONTENT_ROLE_VERSION, false );
}
add_action( 'init', 'cas_content_role_install', 1 );

/** Own-course lesson authority for the CHECKED user, never the ambient current user or instructor links. */
function cas_content_author_lesson_course( $lesson_id, $user_id, $editor = false, $restore = false ) {
	if ( ( ! is_int( $lesson_id ) && ( ! is_string( $lesson_id ) || ! ctype_digit( $lesson_id ) ) )
		|| ! ( $lesson_id = filter_var( $lesson_id, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) )
		|| ! cas_content_is_user( $user_id ) || ! user_can( $user_id, CAS_CONTENT_CAP ) ) {
		return 0;
	}
	global $wpdb;
	$course = $wpdb->get_row( $wpdb->prepare(
		"SELECT c.ID,c.post_author FROM {$wpdb->posts} l INNER JOIN {$wpdb->posts} t ON t.ID=l.post_parent AND t.post_type='topics' AND t.post_status<>'trash' INNER JOIN {$wpdb->posts} c ON c.ID=t.post_parent AND c.post_type='courses' AND c.post_status<>'trash' WHERE l.ID=%d AND l.post_type='lesson' AND (l.post_status<>'trash' OR %d=1)",
		$lesson_id, (int) $restore
	) );
	// The nested object-cap check targets a REAL course, so it cannot recurse into this lesson branch.
	return $course && ( (int) $course->post_author === (int) $user_id || ( $editor && cas_content_shared_editor( $user_id ) ) ) && user_can( $user_id, 'edit_post', (int) $course->ID ) ? (int) $course->ID : 0;
}

/** Trash is an internal status. Keep the visibility of the stored pre-Trash status. */
function cas_content_private_record( $post ) {
	$statuses = 'trash' === $post->post_status ? get_post_meta( $post->ID, '_wp_trash_meta_status', false ) : array( $post->post_status );
	return (bool) array_intersect( get_post_stati( array( 'private' => true ) ), $statuses );
}

/** Native lists and REST collections select rows before they ask about individual actions. */
function cas_content_visibility_sql( $types ) {
	global $wpdb;
	$user_id = get_current_user_id();
	if ( ! $types || ! cas_content_is_owner( $user_id ) ) { return ''; }
	$restricted = array();
	foreach ( $types as $type ) {
		if ( ! user_can( $user_id, get_post_type_object( $type )->cap->read_private_posts ) ) { $restricted[] = $type; }
	}
	if ( ! $restricted ) { return ''; }
	$private = array_values( get_post_stati( array( 'private' => true ) ) );
	$types_sql = implode( ',', array_fill( 0, count( $restricted ), '%s' ) );
	$status_sql = implode( ',', array_fill( 0, count( $private ), '%s' ) );
	return $wpdb->prepare(
		" AND NOT ({$wpdb->posts}.post_type IN ($types_sql) AND {$wpdb->posts}.post_author <> %d
		AND ({$wpdb->posts}.post_status IN ($status_sql) OR ({$wpdb->posts}.post_status = 'trash' AND EXISTS (
			SELECT 1 FROM {$wpdb->postmeta} cas_trash WHERE cas_trash.post_id = {$wpdb->posts}.ID
			AND cas_trash.meta_key = '_wp_trash_meta_status' AND cas_trash.meta_value IN ($status_sql)))))",
		array_merge( $restricted, array( $user_id ), $private, $private )
	);
}
add_filter( 'posts_where', static function ( $where, $query ) {
	$types = array( 'post', 'page' );
	$requested = $query->get( 'post_type' );
	if ( $requested && 'any' !== $requested ) { $types = array_intersect( $types, (array) $requested ); }
	return $where . cas_content_visibility_sql( $types );
}, 10, 2 );
add_filter( 'wp_count_posts', static function ( $counts, $type, $perm ) {
	if ( 'readable' !== $perm || ! in_array( $type, array( 'post', 'page' ), true ) ) { return $counts; }
	$where = cas_content_visibility_sql( array( $type ) );
	if ( '' === $where ) { return $counts; }
	global $wpdb;
	$counts = clone $counts;
	$statuses = array_merge( array( 'trash' ), array_values( get_post_stati( array( 'private' => true ) ) ) );
	$slots = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
	$sql = $wpdb->prepare( "SELECT post_status, COUNT(*) AS total FROM {$wpdb->posts} WHERE post_type=%s AND post_status IN ($slots)", array_merge( array( $type ), $statuses ) );
	$rows = $wpdb->get_results( $sql . $where . ' GROUP BY post_status', OBJECT_K );
	foreach ( $statuses as $status ) { $counts->$status = (int) ( $rows[ $status ]->total ?? 0 ); }
	return $counts;
}, 10, 3 );

/**
 * Object-level gate for the role. Other users are not affected.
 * A post type outside the allowlist is denied for every object cap, which covers the
 * Elementor library and system pages. Lesson edits require a valid course graph.
 */
function cas_content_map_meta_cap( $caps, $cap, $user_id, $args ) {
	if ( ! cas_content_is_user( $user_id ) || in_array( 'do_not_allow', $caps, true ) ) {
		return $caps;
	}
	$object_caps = array( 'edit_post', 'edit_page', 'edit_tutor_lesson', 'delete_tutor_lesson', 'delete_post', 'delete_page', 'read_post', 'read_page', 'publish_post' );
	if ( ! in_array( $cap, $object_caps, true ) ) {
		return $caps;
	}
	$object = $args[0] ?? null;
	$id = $object instanceof WP_Post ? $object->ID : $object;
	$id = ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) ? (int) $id : 0;
	$post = $id > 0 ? get_post( $id ) : null;
	if ( ! $post || ! cas_content_type_available( $post->post_type, $user_id ) || ( 'page' === $post->post_type && ! cas_content_plain_page( $post ) ) || ( 'edit_tutor_lesson' === $cap && 'lesson' !== $post->post_type ) ) {
		return array( 'do_not_allow' );
	}
	if ( in_array( $post->post_type, array( 'post', 'page' ), true ) && (int) $post->post_author !== (int) $user_id
		&& cas_content_is_owner( $user_id ) && cas_content_private_record( $post ) ) {
		$type_caps = get_post_type_object( $post->post_type )->cap;
		$caps[] = $type_caps->read_private_posts;
		if ( in_array( $cap, array( 'delete_post', 'delete_page' ), true ) ) {
			$caps[] = $type_caps->delete_private_posts;
		} elseif ( ! in_array( $cap, array( 'read_post', 'read_page' ), true ) ) {
			$caps[] = $type_caps->edit_private_posts;
		}
	}
	if ( 'courses' === $post->post_type && 'read_post' !== $cap && (int) $post->post_author !== (int) $user_id && cas_content_shared_editor( $user_id )
		&& ! cas_content_primary_instructor_linked( $post ) ) {
		return array( 'do_not_allow' );
	}
	if ( in_array( $cap, array( 'delete_post', 'delete_tutor_lesson' ), true ) && cas_content_shared_editor( $user_id ) ) {
		$trash_caps = array_merge( array( 'delete_posts' ), array_diff( $caps, array( 'delete_others_posts', 'delete_tutor_lesson' ) ) );
		if ( 'lesson' === $post->post_type ) {
			return cas_content_author_lesson_course( $id, $user_id, true, true ) && EMPTY_TRASH_DAYS ? $trash_caps : array( 'do_not_allow' );
		}
		if ( 'courses' === $post->post_type ) {
			return user_can( $user_id, 'edit_post', $id ) && cas_content_course_can_trash( $id ) ? $trash_caps : array( 'do_not_allow' );
		}
		if ( 'delete_tutor_lesson' === $cap ) {
			return array( 'do_not_allow' );
		}
	}
	if ( 'delete_post' === $cap && ! in_array( $post->post_type, array( 'attachment', 'courses', 'lesson' ), true ) && cas_content_shared_editor( $user_id ) ) {
		foreach ( array_keys( $caps, 'delete_others_posts', true ) as $key ) {
			$caps[ $key ] = 'delete_posts';
		}
	}
	if ( 'lesson' === $post->post_type && in_array( $cap, array( 'edit_post', 'edit_tutor_lesson' ), true ) ) {
		$course = cas_content_author_lesson_course( (int) $post->ID, $user_id, true );
		return $course ? array_merge( array( CAS_CONTENT_CAP ), map_meta_cap( 'edit_post', $user_id, $course ) ) : array( 'do_not_allow' );
	}
	return $caps;
}
add_filter( 'map_meta_cap', 'cas_content_map_meta_cap', 10, 4 );

/** Tutor treats a missing primary instructor link as a transfer on the next save. */
function cas_content_primary_instructor_linked( $course ) {
	return in_array( (string) $course->ID, get_user_meta( (int) $course->post_author, '_tutor_instructor_course_id', false ), true );
}

/** The native order tables and enrollment posts are authoritative on this site.
 * Fail closed on missing tables. Restoring a course cannot interrupt paid access.
 */
function cas_content_course_can_trash( $id ) {
	if ( ! EMPTY_TRASH_DAYS ) { return false; }
	if ( 'trash' === get_post_status( $id ) ) { return true; }
	global $wpdb;
	$clear = $wpdb->get_var( $wpdb->prepare(
		"SELECT NOT EXISTS (SELECT 1 FROM {$wpdb->posts} WHERE post_type='tutor_enrolled' AND post_parent=%d)
		 AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}tutor_order_items WHERE item_id=%d)",
		$id, $id
	) );
	return '1' === (string) $clear;
}

// Core uses the same delete_post check for Trash, Restore and permanent deletion.
// The newly shared records may only take the reversible path.
function cas_content_trash_only( $post ) {
	return cas_content_is_owner( get_current_user_id() )
		&& ( in_array( $post->post_type, array( 'page', 'courses', 'lesson' ), true )
			|| ( (int) $post->post_author !== get_current_user_id() && cas_content_cross_author_type( $post->post_type ) ) );
}
// In the Trash list core tests the direct type capability to render Empty Trash.
add_filter( 'map_meta_cap', static function ( $caps, $cap, $user_id ) {
	if ( in_array( $cap, array( 'cas_editorial_edit_others_pages', 'cas_editorial_edit_others_posts', 'cas_editorial_edit_others_tutor_lessons', 'cas_editorial_edit_others_tutor_courses' ), true )
		&& 'edit.php' === ( $GLOBALS['pagenow'] ?? '' ) && 'trash' === ( $_GET['post_status'] ?? '' )
		&& cas_content_is_owner( $user_id ) ) {
		return array( 'do_not_allow' );
	}
	return $caps;
}, 11, 3 );
foreach ( array_merge( CAS_CONTENT_POST_TYPES, array( 'page' ) ) as $type ) {
	if ( 'attachment' === $type ) { continue; }
	add_filter( "bulk_actions-edit-{$type}", static function ( $actions ) {
		if ( cas_content_is_owner( get_current_user_id() ) ) { unset( $actions['delete'] ); }
		return $actions;
	} );
}
foreach ( array( 'pre_trash_post', 'pre_untrash_post' ) as $hook ) {
	add_filter( $hook, static function ( $result, $post ) {
		if ( in_array( $post->post_type, array( 'post', 'page' ), true ) && cas_content_is_owner( get_current_user_id() )
			&& cas_content_private_record( $post ) && ! current_user_can( 'delete_post', $post->ID ) ) {
			return false;
		}
		return $result;
	}, 10, 2 );
}
add_filter( 'wp_untrash_post_status', static function ( $status, $id, $previous ) {
	if ( in_array( get_post_type( $id ), array( 'post', 'page' ), true ) && cas_content_is_owner( get_current_user_id() )
		&& in_array( $previous, get_post_stati( array( 'private' => true ) ), true ) ) {
		return $previous;
	}
	return $status;
}, 10, 3 );
add_filter( 'pre_delete_post', static function ( $result, $post ) {
	return cas_content_trash_only( $post ) ? false : $result;
}, 10, 2 );
add_filter( 'wp_list_table_show_post_checkbox', static function ( $show, $post ) {
	if ( 'trash' === $post->post_status && 'lesson' === $post->post_type && cas_content_is_owner( get_current_user_id() ) ) {
		return current_user_can( 'delete_post', $post->ID );
	}
	return $show;
}, 10, 2 );
function cas_content_trash_row_actions( $actions, $post ) {
	if ( cas_content_trash_only( $post ) ) { unset( $actions['delete'] ); }
	return $actions;
}
add_filter( 'post_row_actions', 'cas_content_trash_row_actions', 30, 2 );
add_filter( 'page_row_actions', 'cas_content_trash_row_actions', 30, 2 );

/**
 * Create is not an object cap, so map_meta_cap cannot stop it. This closes the create, edit and
 * publish primitives for one request when that request targets a closed post type: a wp-admin
 * screen with a post_type off the allowlist, a REST route for such a type, or any Elementor AJAX
 * or admin-post action. Requests for allowed types are untouched.
 */
function cas_content_user_has_cap( $allcaps, $caps, $args, $user ) {
	$cap = isset( $args[0] ) ? $args[0] : '';
	if ( ! in_array( $cap, array( 'create_posts', 'edit_posts', 'publish_posts' ), true ) || ! cas_content_is_user( $user->ID ) ) {
		return $allcaps;
	}
	if ( cas_content_request_targets_closed_type( $user->ID ) ) {
		$allcaps[ $cap ] = false;
	}
	return $allcaps;
}
add_filter( 'user_has_cap', 'cas_content_user_has_cap', 10, 4 );

/** Resolve a /wp/v2/<segment> REST route segment to any registered post types that use it. */
function cas_content_rest_segment_post_types( $segment ) {
	$segment = strtolower( (string) $segment );
	if ( '' === $segment ) {
		return array();
	}
	$matched = array();
	foreach ( get_post_types( array(), 'objects' ) as $obj ) {
		$base = $obj->rest_base ? $obj->rest_base : $obj->name;
		if ( strtolower( (string) $base ) === $segment ) {
			$matched[] = $obj->name;
		}
	}
	return $matched;
}

/**
 * Canonical REST boundary for cas_content users.
 *
 * Runs on every REST request and every /batch/v1 sub-request with the decoded canonical route,
 * preventing percent-encoding, publish_posts mapping (wp_block) and Elementor REST bypasses.
 */
function cas_content_rest_pre_dispatch( $result, $server, $request ) {
	if ( null !== $result || ! cas_content_is_user( get_current_user_id() ) ) {
		return $result;
	}
	$user_id = get_current_user_id();
	$route   = is_object( $request ) && method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';
	if ( preg_match( '#^/elementor(?:-pro)?(?:/|$)#i', $route ) ) {
		return new WP_Error( 'cas_content_rest_forbidden', 'This REST route requires an administrator.', array( 'status' => 403 ) );
	}
	if ( preg_match( '#^/wp/v2/([a-z0-9_-]+)(?:/|$)#i', $route, $m ) ) {
		foreach ( cas_content_rest_segment_post_types( $m[1] ) as $type ) {
			if ( ! cas_content_type_available( $type, $user_id ) ) {
				return new WP_Error( 'cas_content_rest_forbidden', 'This content type requires an administrator.', array( 'status' => 403 ) );
			}
		}
	}
	return $result;
}
add_filter( 'rest_pre_dispatch', 'cas_content_rest_pre_dispatch', 0, 3 );

/** True when this request aims at a post type that is not on the allowlist, or at Elementor. */
function cas_content_request_targets_closed_type( $user_id = null ) {
	$user_id = $user_id ?? get_current_user_id();
	$types = array();
	if ( isset( $_REQUEST['post_type'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$types[] = sanitize_key( wp_unslash( $_REQUEST['post_type'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}
	$raw_uri     = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	$decoded_uri = rawurldecode( $raw_uri );
	$rest_route  = isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ? rawurldecode( wp_unslash( $_GET['rest_route'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput
	// REST requests are never eligible for the owner blog exception.
	$is_rest = ( defined( 'REST_REQUEST' ) && REST_REQUEST )
		|| '' !== $rest_route
		|| (bool) preg_match( '#/wp-json/|[?&]rest_route=#i', $decoded_uri );
	if ( isset( $_REQUEST['action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = sanitize_key( wp_unslash( $_REQUEST['action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( false !== strpos( $action, 'elementor' ) ) {
			// Owner-only blog exception (cas-content-elementor-blog.php). Any other Elementor request stays closed.
			return $is_rest || ( $user_id !== get_current_user_id() && ! defined( 'CAS_ELEMENTOR_BLOG_EVALUATED_USER' ) )
				|| ! ( function_exists( 'cas_elementor_blog_allows_request' ) && cas_elementor_blog_allows_request( $user_id ) );
		}
	}
	if ( preg_match( '#/wp-json/elementor(?:-pro)?(?:/|$)|[?&]rest_route=/elementor(?:-pro)?(?:/|$)#i', $decoded_uri )
		|| preg_match( '#^/elementor(?:-pro)?(?:/|$)#i', $rest_route ) ) {
		return true;
	}
	if ( preg_match( '#/wp-json/wp/v2/([a-z0-9_-]+)|[?&]rest_route=/wp/v2/([a-z0-9_-]+)#i', $decoded_uri, $m ) ) {
		$segment = ! empty( $m[1] ) ? $m[1] : $m[2];
		$types   = array_merge( $types, cas_content_rest_segment_post_types( $segment ) );
	}
	if ( '' !== $rest_route && preg_match( '#^/wp/v2/([a-z0-9_-]+)(?:/|$)#i', $rest_route, $m ) ) {
		$types = array_merge( $types, cas_content_rest_segment_post_types( $m[1] ) );
	}
	foreach ( $types as $type ) {
		if ( ! cas_content_type_available( $type, $user_id ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Post-insert boundary for cas_content users.
 *
 * Allows editorial types on cas_content_type_available(), plus narrow system records needed by
 * allowed workflows: own customize_changeset drafts, topics inside an editable course, revisions
 * of allowed types, oembed_cache, and tutor_enrolled records created by manual enrolment/sales.
 */
function cas_content_insert_type_allowed( $type, $data, $postarr, $user_id ) {
	$type = (string) $type;
	if ( '' === $type ) {
		$type = 'post';
	}
	if ( cas_content_type_available( $type, $user_id ) ) {
		return true;
	}
	$id     = (int) ( $postarr['ID'] ?? 0 );
	$parent = (int) ( $data['post_parent'] ?? $postarr['post_parent'] ?? 0 );
	if ( 'customize_changeset' === $type ) {
		if ( $id > 0 ) {
			$prev = get_post( $id );
			return $prev && 'customize_changeset' === $prev->post_type && (int) $prev->post_author === (int) $user_id;
		}
		return user_can( $user_id, CAS_CONTENT_CAP );
	}
	if ( 'topics' === $type ) {
		return $parent > 0 && 'courses' === get_post_type( $parent ) && user_can( $user_id, 'edit_post', $parent );
	}
	if ( 'revision' === $type ) {
		$parent_type = $parent > 0 ? get_post_type( $parent ) : false;
		return is_string( $parent_type ) && cas_content_type_available( $parent_type, $user_id );
	}
	if ( 'oembed_cache' === $type ) {
		return true;
	}
	if ( 'tutor_enrolled' === $type ) {
		return $parent > 0 && 'courses' === get_post_type( $parent ) && user_can( $user_id, CAS_CONTENT_CAP );
	}
	return false;
}

function cas_content_guard_empty_insert( $maybe_empty, $postarr ) {
	$user_id = get_current_user_id();
	if ( $maybe_empty || ! cas_content_is_user( $user_id ) ) {
		return $maybe_empty;
	}
	$type = is_array( $postarr ) ? ( $postarr['post_type'] ?? 'post' ) : 'post';
	if ( ! cas_content_insert_type_allowed( $type, is_array( $postarr ) ? $postarr : array(), is_array( $postarr ) ? $postarr : array(), $user_id ) ) {
		return true;
	}
	return $maybe_empty;
}
add_filter( 'wp_insert_post_empty_content', 'cas_content_guard_empty_insert', 0, 2 );

function cas_content_guard_insert_post_data( $data, $postarr ) {
	$user_id = get_current_user_id();
	if ( ! cas_content_is_user( $user_id ) ) {
		return $data;
	}
	$type = is_array( $data ) ? ( $data['post_type'] ?? '' ) : '';
	if ( ! cas_content_insert_type_allowed( $type, is_array( $data ) ? $data : array(), is_array( $postarr ) ? $postarr : array(), $user_id ) ) {
		wp_die( 'This content type requires an administrator.', '', array( 'response' => 403 ) );
	}
	return $data;
}
add_filter( 'wp_insert_post_data', 'cas_content_guard_insert_post_data', -2, 2 );

/** Block Tutor 4.2.4 unguarded debug AJAX handler for non-administrators (keeps protected mu-plugin untouched). */
function cas_content_block_tutor_debug_ajax() {
	if ( ! wp_doing_ajax() || empty( $_REQUEST['action'] ) || ! is_string( $_REQUEST['action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return;
	}
	$action = wp_unslash( $_REQUEST['action'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput
	if ( 'tutor_send_mail_test' !== $action || current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( function_exists( 'cas_audit_log' ) ) {
		cas_audit_log( 'ajax_denied', 'tutor_send_mail_test' );
	}
	wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
}
add_action( 'admin_init', 'cas_content_block_tutor_debug_ajax', 0 );
add_action( 'wp_ajax_tutor_send_mail_test', 'cas_content_block_tutor_debug_ajax', 0 );

/** Extend cas-hero-lock.php's edit_post protection to delete_post without modifying the protected mu-plugin. */
function cas_content_hero_lock_delete_guard( $caps, $cap, $user_id, $args ) {
	if ( 'delete_post' !== $cap || empty( $args[0] ) ) {
		return $caps;
	}
	if ( function_exists( 'cas_hero_lock_locked_ids' ) ) {
		$ids = cas_hero_lock_locked_ids();
	} else {
		$raw = get_option( 'cas_locked_template_ids', array() );
		$ids = is_array( $raw ) ? array_map( 'intval', $raw ) : array();
	}
	if ( ! in_array( (int) $args[0], $ids, true ) ) {
		return $caps;
	}
	$allowed = defined( 'CAS_HERO_LOCK_ALLOWED_LOGINS' ) ? (array) CAS_HERO_LOCK_ALLOWED_LOGINS : array( 'cas_dev' );
	$user    = get_userdata( $user_id );
	if ( $user && in_array( $user->user_login, $allowed, true ) ) {
		return $caps;
	}
	return array( 'do_not_allow' );
}
add_filter( 'map_meta_cap', 'cas_content_hero_lock_delete_guard', 10, 4 );

/** The hub is where the role lands after login. */
function cas_content_login_redirect( $redirect_to, $requested, $user ) {
	if ( $user instanceof WP_User && cas_content_is_user( $user->ID ) ) {
		return admin_url( 'admin.php?page=' . CAS_CONTENT_HUB_SLUG );
	}
	return $redirect_to;
}
add_filter( 'login_redirect', 'cas_content_login_redirect', 10, 3 );

/** Hide every admin menu the role does not use. Hiding is cosmetic; the screen guard below is the control. */
function cas_content_admin_menu() {
	if ( ! cas_content_is_user( get_current_user_id() ) ) {
		return;
	}
	global $menu;
	$keep = array( CAS_CONTENT_HUB_SLUG, 'upload.php', 'edit.php', 'profile.php' );
	if ( cas_content_shared_editor( get_current_user_id() ) ) {
		$keep[] = 'edit.php?post_type=page';
	}
	foreach ( CAS_CONTENT_POST_TYPES as $type ) {
		if ( 'post' !== $type && 'attachment' !== $type ) {
			$keep[] = 'edit.php?post_type=' . $type;
		}
	}
	foreach ( (array) $menu as $item ) {
		if ( ! empty( $item[2] ) && ! in_array( $item[2], $keep, true ) ) {
			remove_menu_page( $item[2] );
		}
	}
}
add_action( 'admin_menu', 'cas_content_admin_menu', 999 );

/** Exact, closed set of content subpages the role may open. Modules still enforce their own cap and nonce. */
function cas_content_allowed_admin_page( $page ) {
	$pages = apply_filters(
		'cas_content_allowed_pages',
		array( CAS_CONTENT_HUB_SLUG, 'cas-sales', 'cas-coupons', 'cas-enrol', 'cas-course-prices' )
	);
	return in_array( sanitize_key( $page ), $pages, true );
}

/** Direct request to a closed admin screen returns to the hub. */
function cas_content_screen_guard() {
	if ( ! cas_content_is_user( get_current_user_id() ) ) {
		return;
	}
	global $pagenow;
	$post_type = isset( $_REQUEST['post_type'] ) ? sanitize_key( wp_unslash( $_REQUEST['post_type'] ) ) : '';  // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( ! $post_type && isset( $_GET['post'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$found = get_post( absint( $_GET['post'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$post_type = $found ? $found->post_type : '';
	}
	$screen_ok  = in_array( $pagenow, CAS_CONTENT_SCREENS, true );
	$type_ok    = ! $post_type || cas_content_type_available( $post_type, get_current_user_id() );
	$admin_page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$page_ok    = ! $admin_page || cas_content_allowed_admin_page( $admin_page );
	if ( ! $screen_ok || ! $type_ok || ! $page_ok ) {
		wp_safe_redirect( admin_url( 'admin.php?page=' . CAS_CONTENT_HUB_SLUG ) );
		exit;
	}
}
add_action( 'admin_init', 'cas_content_screen_guard', 1 );
