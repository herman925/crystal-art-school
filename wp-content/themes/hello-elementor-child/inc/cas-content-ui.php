<?php
/** The site's existing materials and type, scoped to the content workspace. */
defined( 'ABSPATH' ) || exit;

function cas_content_ui_screen() {
	$page = $_GET['page'] ?? null;

	if ( ! is_string( $page ) || ! current_user_can( CAS_CONTENT_CAP ) ) {
		return false;
	}

	$pages = array(
		'cas-content-hub', 'cas-bunny-dashboard', 'cas-content-home-page', 'cas-content-about-page', 'cas-content-site-details',
		'cas-content-about', 'cas-content-blog', 'cas-content-free-videos', 'cas-content-home',
		'cas-content-contact', 'cas-content-hero', 'cas-content-home-images', 'cas-content-about-image', 'cas-content-brand-images',
	);

	/* The two About photograph strips. Derived from the same registry the screens use, so a
	   new strip does not have to be added here as well. Function-guarded because this file
	   loads before that module and a stripped-down test harness may not define it. */
	if ( function_exists( 'cas_about_managed_strips' ) && function_exists( 'cas_about_photos_page_slug' ) ) {
		$pages = array_merge( $pages, array_map( 'cas_about_photos_page_slug', cas_about_managed_strips() ) );
	}

	return in_array( $page, $pages, true );
}

function cas_content_ui_fonts() {
	return 'https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600&family=Arizonia&family=Bodoni+Moda:wght@500;600;700&family=Oswald:wght@500;600&display=swap';
}

function cas_content_ui_stylesheet( $name ) {
	return get_stylesheet_directory_uri() . '/css/' . $name . '.css?ver=' . filemtime( get_stylesheet_directory() . '/css/' . $name . '.css' );
}

function cas_content_ui_is_hub_styled() {
	$page = $_GET['page'] ?? '';
	return is_string( $page ) && in_array( $page, array( 'cas-content-hub', 'cas-bunny-dashboard' ), true );
}

add_action( 'admin_enqueue_scripts', function () {
	if ( ! cas_content_ui_screen() ) { return; }
	if ( ! cas_content_ui_is_hub_styled() ) {
		wp_enqueue_style( 'cas-content-editor-nav', cas_content_ui_stylesheet( 'cas-content-editor-nav' ), array(), null );
		return;
	}
	wp_enqueue_style( 'cas-content-fonts', cas_content_ui_fonts(), array(), null );
	wp_enqueue_style( 'cas-content-materials', cas_content_ui_stylesheet( 'cas-content-materials' ), array(), null );
	wp_enqueue_style( 'cas-content-ui', cas_content_ui_stylesheet( 'cas-content-ui' ), array( 'cas-content-materials', 'cas-content-fonts' ), null );
} );

add_filter( 'admin_body_class', function ( $classes ) {
	return cas_content_ui_screen() && cas_content_ui_is_hub_styled() ? $classes . ' cas-content-screen' : $classes;
} );

/** Inner editors intentionally keep the native WordPress appearance. */
function cas_content_ui_tinymce( $settings, $editor_id ) { return $settings; }
