<?php
/** Per-placement frames; the native media fields still own the attachment IDs. */
defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/cas-image-frame.php';

const CAS_COURSE_FRAMES_FORM = '_cas_course_frames_form';
const CAS_COURSE_HOME_FRAME = '_cas_course_home_frame';

function cas_course_frame_meta_key( $slot ) {
	return 'home' === $slot ? CAS_COURSE_HOME_FRAME : $slot . '_frame';
}

function cas_course_frame_read( $course, $slot, $attachment, $source = '' ) {
	if ( ! $attachment || ! wp_attachment_is_image( $attachment ) || 'trash' === get_post_status( $attachment )
		|| ( function_exists( 'cas_private_is' ) && cas_private_is( $attachment ) ) ) { return ''; }
	$value = get_post_meta( $course, cas_course_frame_meta_key( $slot ), true );
	$prefix = $attachment . ':' . $source . ':';
	if ( ! is_string( $value ) || ! str_starts_with( $value, $prefix ) ) { return ''; }
	$crop = substr( $value, strlen( $prefix ) );
	return cas_image_frame_values( $crop ) ? $crop : '';
}

/** Resolve the actual Home image, preserving its existing custom-to-gallery fallback. */
function cas_course_home_frame_image( $course, $source ) {
	if ( ! isset( cas_home_course_image_sources()[ $source ] ) ) { return 0; }
	$gallery = array_keys( cas_course_photo_fields() );
	$keys = 'custom' === $source ? array( '_cas_home_course_image', $gallery[0] ) : array( $gallery[ (int) substr( $source, -1 ) - 1 ] );
	foreach ( $keys as $key ) {
		$id = (int) get_post_meta( $course, $key, true );
		if ( $id && wp_attachment_is_image( $id ) && 'trash' !== get_post_status( $id )
			&& ( ! function_exists( 'cas_private_is' ) || ! cas_private_is( $id ) ) ) { return $id; }
	}
	return 0;
}

function cas_course_frames_form_value( $course ) {
	$data = array();
	$source = cas_home_course_image_source( $course );
	foreach ( array_merge( array_keys( cas_course_photo_fields() ), array( 'home' ) ) as $slot ) {
		$home = 'home' === $slot;
		$id = $home ? cas_course_home_frame_image( $course, $source ) : (int) get_post_meta( $course, $slot, true );
		$crop = cas_course_frame_read( $course, $slot, $id, $home ? $source : '' );
		if ( ! $crop ) { continue; }
		$url = wp_get_attachment_image_url( $id, 'large' );
		if ( $url ) { $data[ $slot ] = array( 'id' => $id, 'url' => $url, 'source' => $home ? $source : '', 'crop' => $crop ); }
	}
	return base64_encode( wp_json_encode( (object) $data ) );
}

function cas_course_frames_param( $params ) {
	if ( ! array_key_exists( CAS_COURSE_FRAMES_FORM, $params ) ) { return null; }
	$value = $params[ CAS_COURSE_FRAMES_FORM ];
	if ( is_string( $value ) && strlen( $value ) <= 12000 ) {
		// Tutor sanitizes text fields and strips percent escapes; transport the JSON as ASCII.
		$json = base64_decode( $value, true );
		$data = false === $json ? null : json_decode( $json );
		if ( $data instanceof stdClass ) {
			foreach ( $data as $slot => $frame ) {
				if ( ! ( 'home' === $slot || isset( cas_course_photo_fields()[ $slot ] ) ) || ! ( $frame instanceof stdClass )
					|| ! is_string( $frame->url ?? null ) || '' === $frame->url || strlen( $frame->url ) > 1000
					|| ( isset( $frame->id ) && ( ! is_int( $frame->id ) || $frame->id <= 0 ) )
					|| ! cas_image_frame_values( $frame->crop ?? null )
					|| ( 'home' === $slot ? ! is_string( $frame->source ?? null ) || ! isset( cas_home_course_image_sources()[ $frame->source ] ) : '' !== ( $frame->source ?? null ) ) ) {
					return new WP_Error( 'cas_course_frames', 'Invalid image framing. Please reopen Reposition and try again.' );
				}
			}
			return (array) $data;
		}
	}
	return new WP_Error( 'cas_course_frames', 'Invalid image framing. Please reopen Reposition and try again.' );
}

/** Compare the preview to the current native selection; never save or fetch a posted URL. */
function cas_save_course_frames( $course, $frames ) {
	$source = cas_home_course_image_source( $course );
	foreach ( array_merge( array_keys( cas_course_photo_fields() ), array( 'home' ) ) as $slot ) {
		$home = 'home' === $slot;
		$id = $home ? cas_course_home_frame_image( $course, $source ) : (int) get_post_meta( $course, $slot, true );
		$placement_source = $home ? $source : '';
		$key = cas_course_frame_meta_key( $slot );
		$old = get_post_meta( $course, $key, true );
		$crop = null === $frames ? cas_course_frame_read( $course, $slot, $id, $placement_source ) : '';
		$frame = $frames[ $slot ] ?? null;
		if ( $frame && $id && ( ! isset( $frame->id ) || $id === $frame->id ) && $placement_source === $frame->source && current_user_can( 'read_post', $id )
			&& wp_attachment_is_image( $id ) && 'trash' !== get_post_status( $id )
			&& ( ! function_exists( 'cas_private_is' ) || ! cas_private_is( $id ) )
			&& in_array( $frame->url, array( wp_get_attachment_image_url( $id, 'large' ), wp_get_attachment_url( $id ) ), true ) ) {
			$crop = $frame->crop;
		}
		$value = $crop ? $id . ':' . $placement_source . ':' . $crop : '';
		if ( $old === $value ) { continue; }
		if ( '' === $value ) { delete_post_meta( $course, $key ); }
		else { update_post_meta( $course, $key, $value ); }
	}
}
