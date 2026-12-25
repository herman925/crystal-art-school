<?php

defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/cas-image-frame.php';

function cas_content_hero_local_upload( $url ) {
	$parts = wp_parse_url( $url );
	$uploads = wp_get_upload_dir();
	$base = wp_parse_url( $uploads['baseurl'] );
	$home = wp_parse_url( home_url( '/' ) );
	if ( ! is_array( $parts ) || ! is_array( $base ) ) {
		return true;
	}
	$host = rtrim( strtolower( rawurldecode( $parts['host'] ?? '' ) ), '.' );
	$hosts = array( rtrim( strtolower( $base['host'] ?? '' ), '.' ), rtrim( strtolower( $home['host'] ?? '' ), '.' ) );
	if ( $host && ! in_array( $host, $hosts, true ) ) {
		return false;
	}
	$paths = array();
	foreach ( array( $parts['path'] ?? '', $base['path'] ?? '' ) as $path ) {
		$segments = array();
		foreach ( explode( '/', str_replace( '\\', '/', rawurldecode( $path ) ) ) as $part ) {
			if ( '..' === $part ) {
				array_pop( $segments );
			} elseif ( '' !== $part && '.' !== $part ) {
				$segments[] = $part;
			}
		}
		$paths[] = '/' . implode( '/', $segments );
	}
	return false !== strpos( $paths[0], '%' ) || $paths[0] === $paths[1] || 0 === strpos( $paths[0], rtrim( $paths[1], '/' ) . '/' );
}

function cas_content_hero_image_allowed( $url ) {
	if ( false === cas_image_frame( $url ) ) { return false; }
	if ( '' === $url ) {
		return true;
	}
	$query = wp_parse_url( $url, PHP_URL_QUERY );
	if ( is_string( $query ) ) {
		wp_parse_str( $query, $args );
		if ( array_key_exists( CAS_PRIVATE_QUERY_VAR, $args ) ) {
			return false;
		}
	}
	$lookup = preg_replace( '/[?#].*$/', '', $url );
	$attachment = attachment_url_to_postid( $lookup );
	if ( $attachment ) {
		return wp_attachment_is_image( $attachment ) && ! in_array( get_post_status( $attachment ), array( 'private', 'trash' ), true ) && ! cas_private_is( $attachment );
	}
	foreach ( array( 1, 2, 3 ) as $slide ) {
		foreach ( array( 'large', 'small' ) as $part ) {
			if ( $lookup === cas_hero_default( $slide, $part ) ) {
				return true;
			}
		}
	}
	// Unknown managed-upload URLs are not evidence of a public image or derivative ownership.
	return ! cas_content_hero_local_upload( $lookup );
}

function cas_content_image_slot( $key, $name, $value, $field, $can_media ) {
	$missing_local = '' !== $value && cas_content_is_missing_local_upload( $value );
	if ( $missing_local ) {
		$value = '';
	}
	$fallback = ! empty( $field['restore'] ) && cas_content_hero_image_allowed( $field['default'] ) ? $field['default'] : '';
	$preview = '' === $value ? $fallback : $value;
	$allowed = cas_content_hero_image_allowed( $preview );
	$choose_text = $value ? 'Replace Image' : 'Choose Image';
	$clear_text = ! empty( $field['restore'] ) ? 'Use Shipped Default' : 'Clear Slot';
	$shape = $field['frame'] ?? '';
	$position = $key === 'cas_home_about_image' && cas_image_frame_url( $preview ) === cas_home_about_default_image() ? '100' : '50';
	echo '<div class="cas-hero-image-slot" data-cas-label="' . esc_attr( $field['label'] ) . '" data-cas-fallback="' . esc_attr( $fallback ) . '" data-frame-shape="' . esc_attr( $shape ) . '" data-frame-y="' . esc_attr( $position ) . '"><input type="hidden" id="' . esc_attr( $key ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"><div class="cas-image-edit-row"><div class="cas-hero-image-preview">';
	if ( $preview && $allowed ) {
		echo '<img src="' . esc_url( cas_image_frame_url( $preview ) ) . '" alt="" style="' . esc_attr( 'object-position:50% ' . $position . '%;' . cas_image_frame_style( $preview ) ) . '">';
	}
	echo '</div><div class="cas-image-actions"><button type="button" class="button cas-hero-image-choose" aria-label="' . esc_attr( $choose_text . ' for ' . $field['label'] ) . '"' . ( $can_media ? '' : ' disabled' ) . '>' . esc_html( $choose_text ) . '</button>';
	if ( $shape ) { echo '<button type="button" class="button cas-image-reposition" aria-label="' . esc_attr( 'Reposition for ' . $field['label'] ) . '"' . ( $preview && $allowed ? '' : ' disabled' ) . '>Reposition</button>'; }
	echo '<button type="button" class="button cas-hero-image-clear" aria-label="' . esc_attr( $clear_text . ' for ' . $field['label'] ) . '">' . esc_html( $clear_text ) . '</button></div></div>';
	if ( $can_media && function_exists( 'cas_image_help_text' ) ) {
		$help = cas_image_help_text( $key );
		if ( ! $help && preg_match( '/^cas_hero_[1-3]_(large|small)$/', $key, $match ) ) { $help = cas_image_help_text( $match[1] ); }
		if ( $help ) { echo cas_image_help_markup( $field['label'], $help ); }
	} elseif ( ! empty( $field['description'] ) ) {
		echo '<p class="description cas-image-recommendation">' . esc_html( $field['description'] ) . '</p>';
	}
	echo '<p class="description cas-hero-media-error" role="alert"' . ( $allowed ? ' hidden' : '' ) . '>Choose a known public original image from Media; private files and unresolved local uploads are not allowed.</p>';
	if ( $missing_local ) {
		echo '<p class="description cas-hero-media-missing">The previously selected Media Library image was deleted. Saving will clear this slot back to the default or empty state unless you choose a new image.</p>';
	}
	echo '</div>';
}

function cas_content_hero_enqueue() {
	$page = $_GET['page'] ?? null;
	if ( ! is_string( $page ) || ! in_array( $page, array( 'cas-content-hero', 'cas-content-home-images', 'cas-content-about-image', 'cas-content-brand-images', 'cas-content-home-page', 'cas-content-about-page', 'cas-content-site-details' ), true ) || ! current_user_can( CAS_CONTENT_CAP ) ) {
		return;
	}
	$can_media = current_user_can( 'upload_files' );
	if ( $can_media ) {
		if ( function_exists( 'cas_image_help_assets' ) ) { cas_image_help_assets(); }
		wp_enqueue_media();
	}
	wp_enqueue_style( 'cas-content-images', get_stylesheet_directory_uri() . '/css/cas-content-images.css', array(), filemtime( get_stylesheet_directory() . '/css/cas-content-images.css' ) );
	wp_enqueue_script( 'cas-image-frame-editor', get_stylesheet_directory_uri() . '/js/cas-image-frame-editor.js', array(), filemtime( get_stylesheet_directory() . '/js/cas-image-frame-editor.js' ), true );
	wp_enqueue_script( 'cas-content-hero', get_stylesheet_directory_uri() . '/js/cas-content-hero.js', array( 'jquery' ), filemtime( get_stylesheet_directory() . '/js/cas-content-hero.js' ), true );
	wp_localize_script( 'cas-content-hero', 'casHeroMedia', array( 'allowed' => $can_media, 'nonce' => wp_create_nonce( 'cas_hero_media' ), 'privateQuery' => CAS_PRIVATE_QUERY_VAR ) );
}
add_action( 'admin_enqueue_scripts', 'cas_content_hero_enqueue' );

function cas_content_hero_media_query( $query ) {
	$raw = $_REQUEST['query'] ?? null;
	if ( ! is_array( $raw ) || ! array_key_exists( 'cas_hero_media', $raw ) ) {
		return $query;
	}
	$nonce = $raw['cas_hero_media'];
	if ( ! current_user_can( CAS_CONTENT_CAP ) || ! current_user_can( 'upload_files' ) || ! is_string( $nonce ) || ! wp_verify_nonce( wp_unslash( $nonce ), 'cas_hero_media' ) || ( isset( $query['meta_query'] ) && ! is_array( $query['meta_query'] ) ) ) {
		$query['post__in'] = array( 0 );
		return $query;
	}
	$query['post_mime_type'] = 'image';
	$query['post_status'] = 'inherit';
	$public = array( 'key' => CAS_PRIVATE_META_FLAG, 'compare' => 'NOT EXISTS' );
	$query['meta_query'] = isset( $query['meta_query'] ) ? array( 'relation' => 'AND', $query['meta_query'], $public ) : array( $public );
	return $query;
}
add_filter( 'ajax_query_attachments_args', 'cas_content_hero_media_query', 20 );

/** True when a stored URL points inside the local uploads folder whose attachment no longer exists. */
function cas_content_is_missing_local_upload( $url ) {
	if ( ! is_string( $url ) || '' === trim( $url ) ) {
		return false;
	}
	$query = wp_parse_url( $url, PHP_URL_QUERY );
	if ( is_string( $query ) ) {
		wp_parse_str( $query, $args );
		if ( defined( 'CAS_PRIVATE_QUERY_VAR' ) && array_key_exists( CAS_PRIVATE_QUERY_VAR, $args ) ) {
			return false;
		}
	}
	$lookup = preg_replace( '/[?#].*$/', '', $url );
	if ( ! cas_content_hero_local_upload( $lookup ) ) {
		return false;
	}
	return 0 === (int) attachment_url_to_postid( $lookup );
}

/** Refresh the public media-picker nonce on WordPress Heartbeat ticks so long-open Hub pages stay usable. */
function cas_content_hero_heartbeat_refresh( $response, $data ) {
	if ( ! is_array( $response ) || ! is_array( $data ) || empty( $data['cas_hero_media_refresh'] ) ) {
		return $response;
	}
	if ( current_user_can( CAS_CONTENT_CAP ) && current_user_can( 'upload_files' ) ) {
		$response['cas_hero_media_nonce'] = wp_create_nonce( 'cas_hero_media' );
	}
	return $response;
}
add_filter( 'heartbeat_received', 'cas_content_hero_heartbeat_refresh', 10, 2 );

const CAS_CONTENT_VIDEO_UPLOAD_ERROR = 'Please upload videos via Lesson video or Course Highlights (Bunny Stream) rather than Media Library or Exercise Files.';

/** Known video file extensions blocked for non-administrators even if MIME detection is spoofed or unavailable. */
function cas_content_video_extensions() {
	return array(
		'mp4', 'm4v', 'mov', 'wmv', 'avi', 'mpg', 'mpeg', 'ogv', '3gp', '3g2',
		'webm', 'mkv', 'flv', 'f4v', 'ts', 'mts', 'm2ts', 'asf', 'asx', 'divx', 'vob', 'qt',
	);
}

/** True when an upload array describes a video file by MIME header, filename extension, or file magic bytes. */
function cas_content_is_video_upload( $file ) {
	if ( ! is_array( $file ) ) {
		return false;
	}
	$type = strtolower( trim( (string) ( $file['type'] ?? '' ) ) );
	if ( str_starts_with( $type, 'video/' ) ) {
		return true;
	}
	$name = (string) ( $file['name'] ?? '' );
	if ( '' !== $name ) {
		$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( '' !== $ext && in_array( $ext, cas_content_video_extensions(), true ) ) {
			return true;
		}
		if ( function_exists( 'wp_check_filetype' ) ) {
			$all_mimes = function_exists( 'wp_get_mime_types' ) ? wp_get_mime_types() : null;
			$checked = wp_check_filetype( $name, $all_mimes );
			if ( is_string( $checked['type'] ?? null ) && str_starts_with( strtolower( $checked['type'] ), 'video/' ) ) {
				return true;
			}
		}
	}
	$tmp = (string) ( $file['tmp_name'] ?? '' );
	if ( '' !== $tmp && is_readable( $tmp ) ) {
		$real_mime = '';
		if ( function_exists( 'finfo_open' ) ) {
			$finfo = @finfo_open( FILEINFO_MIME_TYPE );
			if ( $finfo ) {
				$detected = @finfo_file( $finfo, $tmp );
				if ( is_string( $detected ) ) {
					$real_mime = strtolower( trim( $detected ) );
				}
				@finfo_close( $finfo );
			}
		} elseif ( function_exists( 'mime_content_type' ) ) {
			$detected = @mime_content_type( $tmp );
			if ( is_string( $detected ) ) {
				$real_mime = strtolower( trim( $detected ) );
			}
		}
		if ( str_starts_with( $real_mime, 'video/' ) ) {
			return true;
		}
	}
	return false;
}

/** Block video/* uploads to WordPress Media Library and Exercise Files for non-administrators. */
function cas_content_block_video_upload( $file ) {
	if ( current_user_can( 'manage_options' ) || ! is_array( $file ) ) {
		return $file;
	}
	if ( ! empty( $file['error'] ) ) {
		return $file;
	}
	if ( cas_content_is_video_upload( $file ) ) {
		$file['error'] = CAS_CONTENT_VIDEO_UPLOAD_ERROR;
	}
	return $file;
}
add_filter( 'wp_handle_upload_prefilter', 'cas_content_block_video_upload', 10 );
add_filter( 'wp_handle_sideload_prefilter', 'cas_content_block_video_upload', 10 );

/** Exclude video/* MIME types from WordPress upload_mimes for non-administrators. */
function cas_content_filter_upload_mimes( $mimes, $user = null ) {
	$is_admin = $user instanceof WP_User
		? user_can( $user, 'manage_options' )
		: ( is_numeric( $user ) && (int) $user > 0 ? user_can( (int) $user, 'manage_options' ) : current_user_can( 'manage_options' ) );
	if ( $is_admin || ! is_array( $mimes ) ) {
		return $mimes;
	}
	foreach ( $mimes as $ext => $mime ) {
		if ( is_string( $mime ) && str_starts_with( strtolower( $mime ), 'video/' ) ) {
			unset( $mimes[ $ext ] );
		}
	}
	return $mimes;
}
add_filter( 'upload_mimes', 'cas_content_filter_upload_mimes', 10, 2 );
