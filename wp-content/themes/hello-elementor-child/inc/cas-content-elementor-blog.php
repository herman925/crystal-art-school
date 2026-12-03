<?php
/**
 * Owner-only Elementor entry for standard blog posts (candidate, isolated, not deployed).
 *
 * A request is let through only when ALL of these hold (checked by cas_elementor_blog_allows_request):
 *  1. The user is the exact configured owner account on the
 *     cas_content role only. Administrators are never matched by this exception.
 *  2. The request is non-REST, targets one standard 'post' that the user can already edit natively
 *     (edit_post on that ID; this module grants no capability).
 *  3. Entry (admin.php/post.php action=elementor) uses the request's `post` parameter. The editor's
 *     AJAX calls (admin-ajax.php action=elementor_ajax) use the editor's `editor_post_id`, and every
 *     batched sub-action must be on the allowlist below and name the same post, or name none where
 *     it acts on the current user only.
 *
 * Anything else falls through to the cas_content guard, which stays deny-by-default. Nonces and
 * the native object checks in Elementor are not touched.
 */
defined( 'ABSPATH' ) || exit;

/**
 * Batch sub-actions that the editor needs to load and save a blog document, each verified against
 * the installed Elementor 4.3.5 source for its target key.
 *
 * - get_document_config   data.id = the document (documents-manager.php:619-620)
 * - save_builder          target = top-level editor_post_id, filled by the dispatcher (documents-manager.php:511-512)
 * - discard_changes       target = top-level editor_post_id (documents-manager.php:605-606)
 * - render_widget         target = top-level editor_post_id via get_with_permissions (widgets.php:485)
 * - get_revisions         target = top-level editor_post_id (revisions-manager.php:362-363)
 * - get_widgets_config    target = top-level editor_post_id via check_permissions (widgets.php:391)
 * - dismissed_editor_notices, introduction_viewed
 *                         act on the current user's own meta only (includes/user.php); no post target.
 *                         notice_bar_dismiss is NOT allowed: it requires manage_options (notice-bar.php:133-135).
 *
 * Deliberately NOT allowed: get_revision_data (takes a revision id, not verifiably this post),
 * render_tags (takes data.post_id, unverified against this post), enqueue_google_fonts (no object
 * check at all). Each denial is a fail-closed decision, not an oversight.
 */
const CAS_ELEMENTOR_BLOG_ALLOWED_ACTIONS = array(
	'get_document_config'      => 'data.id',
	'save_builder'             => 'editor_post_id',
	'discard_changes'          => 'editor_post_id',
	'render_widget'            => 'editor_post_id',
	'get_revisions'            => 'editor_post_id',
	'get_widgets_config'       => 'editor_post_id',
	'dismissed_editor_notices' => null,
	'introduction_viewed'      => null,
);

const CAS_ELEMENTOR_BLOG_EVALUATED_USER = true;
const CAS_ELEMENTOR_BLOG_OWNER_LOGIN = 'cas_owner';

/** Keep the existing owner-only editor guard active with either role implementation.
 * Foreign document access still requires the evaluated user's native object permission.
 */
function cas_elementor_blog_is_owner( $user_id ) {
	if ( function_exists( 'cas_content_is_owner' ) ) { return cas_content_is_owner( $user_id ); }
	if ( ! defined( 'CAS_CONTENT_ROLE' ) || ! defined( 'CAS_CONTENT_CAP' ) ) { return false; }
	$user = get_userdata( (int) $user_id );
	return $user && CAS_ELEMENTOR_BLOG_OWNER_LOGIN === $user->user_login && array( CAS_CONTENT_ROLE ) === array_values( $user->roles )
		&& user_can( $user_id, CAS_CONTENT_CAP );
}

/** Shared by the request boundary and editor UI; never resolve a missing ID to the global post. */
function cas_elementor_blog_can_edit( $user_id, $post_id ) {
	$post = $post_id > 0 ? get_post( $post_id ) : null;
	return $post && 'post' === $post->post_type
		&& in_array( $post->post_status, array( 'draft', 'publish' ), true )
		&& user_can( $user_id, 'edit_post', $post->ID );
}

/** The single standard post ID named by the request, or 0. The target key depends on the request kind. */
function cas_elementor_blog_request_post_id( $user_id, $is_ajax ) {
	$key = $is_ajax ? 'editor_post_id' : 'post';
	$raw = $_REQUEST[ $key ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$post_id = ( is_int( $raw ) || is_string( $raw ) ) && ctype_digit( (string) $raw ) ? absint( $raw ) : 0;
	return cas_elementor_blog_can_edit( $user_id, $post_id ) ? $post_id : 0;
}

/**
 * Core 4.3.5 sends the same status in both fields (editor.js, document/save/commands/internal/save).
 * The outer field selects the autosave document; Page Manager uses settings.post_status for the
 * actual transition. Save Draft on a published post uses native revision autosave, not unpublish.
 */
function cas_elementor_blog_save_status_allowed( $post_id, $data, $user_id = null ) {
	$user_id = $user_id ?? get_current_user_id();
	$status = $data['status'] ?? null;
	if ( ! isset( $data['settings'] ) || ! is_array( $data['settings'] ) || $status !== ( $data['settings']['post_status'] ?? null ) ) {
		return false;
	}

	$current = get_post_status( $post_id );
	if ( 'draft' !== $current && 'publish' !== $current ) {
		return false;
	}
	return 'autosave' === $status || $current === $status
		|| ( 'draft' === $current && 'publish' === $status && user_can( $user_id, 'publish_post', $post_id ) );
}


/**
 * Batch check. Every sub-action must be on the allowlist and its target must be exactly the
 * authorised post (or absent, for user-scoped actions). Any unknown, malformed or mismatched entry
 * denies the whole batch.
 */
function cas_elementor_blog_batch_allowed( $post_id, $user_id = null ) {
	$user_id = $user_id ?? get_current_user_id();
	$raw = $_REQUEST['actions'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$requests = is_string( $raw ) ? json_decode( wp_unslash( $raw ), true ) : null;
	if ( ! is_array( $requests ) || empty( $requests ) ) {
		return false;
	}
	$saw_save = false;
	foreach ( $requests as $req ) {
		if ( ! is_array( $req ) || empty( $req['action'] ) || ! is_string( $req['action'] ) || ! array_key_exists( $req['action'], CAS_ELEMENTOR_BLOG_ALLOWED_ACTIONS ) ) {
			return false;
		}
		$data = $req['data'] ?? array();
		if ( ! is_array( $data ) ) {
			return false;
		}
		if ( 'save_builder' === $req['action'] ) {
			// Validate against one starting status, not a state another save in the batch could change.
			if ( $saw_save || ! cas_elementor_blog_save_status_allowed( $post_id, $data, $user_id ) ) {
				return false;
			}
			$saw_save = true;
		}
		$key  = CAS_ELEMENTOR_BLOG_ALLOWED_ACTIONS[ $req['action'] ];
		if ( null === $key ) {
			continue; // Acts on the current user's own meta only.
		}
		if ( 'data.id' === $key ) {
			if ( ! isset( $data['id'] ) || absint( $data['id'] ) !== (int) $post_id ) {
				return false;
			}
			continue;
		}
		// Top-level target: the dispatcher fills data.editor_post_id from the request, so a sub-action
		// may carry it or leave it to the dispatcher. If it names a post it must be this one.
		if ( isset( $data[ $key ] ) && absint( $data[ $key ] ) !== (int) $post_id ) {
			return false;
		}
	}
	// The top-level editor_post_id is the target the dispatcher copies into sub-actions. It must be this post.
	if ( ! isset( $_REQUEST['editor_post_id'] ) || absint( wp_unslash( $_REQUEST['editor_post_id'] ) ) !== (int) $post_id ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return false;
	}
	return true;
}

/**
 * Decides whether the cas_content Elementor closure should be lifted for this request.
 * Only ever called for non-REST requests (the guard rejects REST before calling this).
 */
function cas_elementor_blog_allows_request( $user_id = null ) {
	$user_id = $user_id ?? get_current_user_id();
	if ( ! $user_id || ! cas_elementor_blog_is_owner( $user_id ) ) {
		return false;
	}
	$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( 'elementor' === $action ) {
		return cas_elementor_blog_request_post_id( $user_id, false ) > 0;
	}
	if ( 'elementor_ajax' === $action ) {
		$post_id = cas_elementor_blog_request_post_id( $user_id, true );
		return $post_id > 0 && cas_elementor_blog_batch_allowed( $post_id, $user_id );
	}
	return false;
}

// Core's post-meta filter covers both first-time and existing usage rows written by Pro's after-save callback.
function cas_elementor_blog_guard_widget_usage( $check, $object_id, $meta_key ) {
	if ( '_elementor_global_widget_included_posts' === $meta_key && doing_action( 'elementor/editor/after_save' ) && ! current_user_can( 'edit_post', $object_id ) ) {
		return false;
	}
	return $check;
}

// Some batched callbacks don't check edit_posts, so enforce the owner boundary before dispatch as well.
add_action( 'wp_ajax_elementor_ajax', function () {
	if ( ! cas_elementor_blog_is_owner( get_current_user_id() ) ) {
		return;
	}
	if ( cas_content_request_targets_closed_type() ) {
		wp_send_json_error( null, 403 );
	}
	add_filter( 'update_post_metadata', 'cas_elementor_blog_guard_widget_usage', 10, 3 );
}, 1 );

// UI only. None of these hooks grants or denies access to the builder.
function cas_elementor_blog_row_actions( $actions, $post ) {
	$user_id = get_current_user_id();
	if ( cas_elementor_blog_is_owner( $user_id ) && ! cas_elementor_blog_can_edit( $user_id, $post->ID ) ) {
		unset( $actions['edit_with_elementor'] );
	}
	return $actions;
}
add_filter( 'post_row_actions', 'cas_elementor_blog_row_actions', 20, 2 );
add_filter( 'page_row_actions', 'cas_elementor_blog_row_actions', 20, 2 );

function cas_elementor_blog_editor_ui_allowed( $post_id ) {
	$user_id = get_current_user_id();
	return cas_elementor_blog_is_owner( $user_id ) && cas_elementor_blog_can_edit( $user_id, (int) $post_id );
}

add_filter( 'elementor/document/config', function ( $config, $post_id ) {
	if ( cas_elementor_blog_editor_ui_allowed( $post_id ) ) {
		$config['panel']['show_copy_and_share'] = false;
	}
	return $config;
}, 20, 2 );

function cas_elementor_blog_enqueue_editor_style( $post_id ) {
	$asset = '/css/cas-content-elementor-blog.css';
	$path  = get_stylesheet_directory() . $asset;
	if ( cas_elementor_blog_editor_ui_allowed( $post_id ) && is_readable( $path ) ) {
		wp_enqueue_style( 'cas-content-elementor-blog', get_stylesheet_directory_uri() . $asset, array(), filemtime( $path ) );
	}
}

add_action( 'elementor/editor/after_enqueue_styles', function () {
	cas_elementor_blog_enqueue_editor_style( \Elementor\Plugin::$instance->editor->get_post_id() );
} );
// The Add Template button is also rendered inside Elementor's canvas iframe.
add_action( 'elementor/preview/enqueue_styles', function () {
	cas_elementor_blog_enqueue_editor_style( \Elementor\Plugin::$instance->preview->get_post_id() );
} );

add_action( 'elementor/editor/after_enqueue_scripts', function () {
	$handle = 'elementor-v2-editor-design-system';
	if ( ! cas_elementor_blog_editor_ui_allowed( \Elementor\Plugin::$instance->editor->get_post_id() ) || ! wp_script_is( $handle, 'enqueued' ) ) {
		return;
	}
	// Core 4.3.5 registers this tools-menu action during package init. Replace just that entry, including in overflow.
	wp_add_inline_script( $handle, 'window.elementorV2?.editorAppBar?.toolsMenu?.registerToggleAction?.({id:"open-design-system-toolbar",priority:4,overwrite:true,props:{visible:false}});' );
} );

add_action( 'current_screen', function ( $screen ) {
	if ( ! $screen || 'post' !== $screen->base || 'post' === $screen->post_type || ! cas_elementor_blog_is_owner( get_current_user_id() ) || ! class_exists( '\Elementor\Plugin' ) ) {
		return;
	}
	$plugin = \Elementor\Plugin::$instance;
	remove_action( 'edit_form_after_title', array( $plugin->admin, 'print_switch_mode_button' ) );
	$gutenberg = $plugin->modules_manager->get_modules( 'gutenberg' );
	if ( $gutenberg ) {
		remove_action( 'enqueue_block_editor_assets', array( $gutenberg, 'enqueue_assets' ) );
	}
}, 20 );

add_filter( 'elementor/frontend/admin_bar/settings', function ( $settings ) {
	if ( ! cas_elementor_blog_is_owner( get_current_user_id() ) || ! isset( $settings['elementor_edit_page'] ) ) {
		return $settings;
	}
	if ( ! is_singular() || ! cas_elementor_blog_editor_ui_allowed( get_queried_object_id() ) || empty( $settings['elementor_edit_page']['href'] ) ) {
		unset( $settings['elementor_edit_page'] );
	} else {
		$settings['elementor_edit_page']['children'] = array(); // Keep the blog's link, not embedded template links.
	}
	return $settings;
}, 600 );
