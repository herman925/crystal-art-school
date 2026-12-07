<?php
// Run with `php tests/test_image_help.php`; no WordPress or network needed.
define( 'ABSPATH', __DIR__ );
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function esc_attr( $text ) { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $text ) { return esc_attr( $text ); }
require __DIR__ . '/../wp-content/themes/hello-elementor-child/inc/cas-image-help.php';

function check( $ok, $message ) {
	if ( ! $ok ) { throw new RuntimeException( $message ); }
}
foreach ( array( 'post', 'cas_free_video', 'cas_artwork', 'cas_about_photo', 'cas_showcase', 'cas_certificate', 'page', 'courses', 'lesson' ) as $type ) {
	$text = cas_image_help_text( cas_image_help_featured_slot( $type ) );
	check( str_contains( $text, 'width:height' ) && str_contains( $text, 'width × height' ), 'Missing labels for ' . $type );
}
check( str_contains( cas_image_help_text( 'cas_free_video' ), '9:16 (width:height), e.g. 1080 × 1920' ), 'Shorts must stay portrait' );
check( str_contains( cas_image_help_text( 'lesson' ), 'square (1:1) public syllabus thumbnail and wider 13:8 student lesson-list crop' ), 'Lesson thumbnail crops differ' );
check( str_contains( cas_image_help_text( 'coming-soon' ), 'not the Course Card Cover' ), 'Coming Soon is not a CAS cover' );
check( str_contains( cas_image_help_text( 'cas_artwork' ), 'other shapes are welcome' ), 'Artwork must remain flexible' );
check( cas_image_help_featured_slot( 'unrelated' ) === '', 'Unexpected post type guidance' );
check( cas_image_help_text( 'large' ) !== cas_image_help_text( 'small' ), 'Hero slots must be independent' );
check( cas_image_help_text( 'course-card' ) !== cas_image_help_text( 'lesson' ), 'Course and lesson covers must be independent' );
check( str_contains( cas_image_help_markup( 'Cover "', '<tag>' ), 'type="button" class="cas-image-help-trigger" aria-label="Cover &quot; image guidance">!</button><span class="cas-image-help-note">&lt;tag&gt;</span>' ), 'Icon must be named, non-submitting and escaped' );
echo "PASS: contextual recommendations, roles, portrait Shorts and safe help markup\n";
