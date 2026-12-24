<?php
// Run: php tests/test_public_image_captions.php /path/to/wordpress/wp-includes [article.html] [elementor-dir]
// Real HTML processor and hook dispatcher, with synthetic request states; no DB.
$core = $argv[1] ?? '';
if ( ! is_file( $core . '/html-api/class-wp-html-tag-processor.php' ) ) {
	fwrite( STDERR, "Pass a WordPress wp-includes directory.\n" );
	exit( 1 );
}
define( 'ABSPATH', dirname( $core ) . '/' );
foreach ( array( 'compat.php', 'compat-utf8.php', 'utf8.php', 'plugin.php', 'formatting.php' ) as $file ) {
	require $core . '/' . $file;
}
foreach ( glob( $core . '/html-api/class-*.php' ) as $file ) {
	// Only the lexer and its dependencies, no WordPress bootstrap.
	if ( ! str_ends_with( $file, '/class-wp-html-processor.php' ) ) {
		require $file;
	}
}
require $core . '/kses.php';
require $core . '/shortcodes.php';
require $core . '/media.php';

function is_utf8_charset() { return true; }
function current_theme_supports( ...$args ) { return true; }

function is_admin() { return 'admin' === $GLOBALS['context']; }
function wp_doing_ajax() { return 'ajax' === $GLOBALS['context']; }
function is_preview() { return str_contains( $GLOBALS['context'], 'preview' ); }
function get_queried_object_id() { return 517; }
function current_user_can( $cap, $post ) { return 'preview' === $GLOBALS['context'] && 'edit_post' === $cap && 517 === $post; }

require dirname( __DIR__ ) . '/wp-content/themes/hello-elementor-child/inc/cas-public-image-captions.php';

function same( $expected, $actual, $label ) {
	if ( $expected !== $actual ) {
		throw new RuntimeException( "$label\nExpected: $expected\nActual: $actual" );
	}
	echo "PASS $label\n";
}

$context = 'visitor';
$img     = '<img src="IMG_4705.jpg" alt="畫具 &amp; paper" srcset="x.jpg 480w">';
$body    = '<figure class="wp-block-image size-large"><a href="full.jpg">' . $img . '</a>%s</figure>';
$caption = '<figcaption class="wp-element-caption" data-note="1 > 0">{&quot;debug&quot;: true}<em>nested</em></figcaption>';
$wanted  = sprintf( $body, '' );
$input   = sprintf( $body, $caption );
$design  = '<figure class="bc-card bc-card--cert">' . $img . '<figcaption>Approved certificate caption</figcaption></figure>'
	. '<figure class="sw-modal"><figcaption>Student artwork</figcaption></figure>'
	. '<figure><figcaption class="wp-element-caption">Video or table caption</figcaption></figure>'
	. '<script>let text = \'<figure class="wp-block-image"><figcaption>literal</figcaption></figure>\';</script>';

same( $design . $wanted . $wanted, apply_filters( 'the_content', $design . $input . sprintf( $body, '<FIGCAPTION>Old image block markup</FIGCAPTION>' ) ), 'Public content keeps design, links, alt, srcset and removes multiple image captions' );
same( '<figure class="wp-block-gallery">' . $wanted . '<figcaption>Gallery description</figcaption></figure>', cas_without_image_captions( '<figure class="wp-block-gallery">' . $input . '<figcaption>Gallery description</figcaption></figure>' ), 'Nested gallery image caption only' );
same( '<div><img alt="Caption independent" aria-describedby="other"><span id="other">Keep</span></div>', cas_without_image_captions( '<div><img alt="Caption independent" aria-describedby="one other"><p class="wp-caption-text" id="one">Classic caption</p><span id="other">Keep</span></div>' ), 'Classic image removes only its obsolete ARIA reference' );
same( '<dl><dt><img alt="Gallery image" ></dt></dl>', cas_without_image_captions( '<dl><dt><img alt="Gallery image" aria-describedby="gallery-1-2"></dt><dd class="wp-caption-text gallery-caption" id="gallery-1-2">Attachment caption</dd></dl>' ), 'Classic gallery caption and its only ARIA reference are removed' );
$malformed = sprintf( $body, '<figcaption>Missing close' ) . $input;
same( sprintf( $body, '<figcaption>Missing close' ) . $wanted, cas_without_image_captions( $malformed ), 'Malformed caption does not swallow following images' );

$neighbor = '<figure class="wp-block-image">' . $img . '</figure><p>Independent prose</p>';
$classic  = '<div class="wp-caption">' . $img . '<p class="wp-caption-text">Caption <em>with markup</em></div>';
same( '<div class="wp-caption">' . $img . '</div>' . $neighbor . '</p>', cas_without_image_captions( $classic . $neighbor . '</p>' ), 'Optional P close stops at wrapper, even with orphan closer later' );
$legacy_gallery = '<dl><div class="gallery-item"><dt>' . $img . '</dt><dd class="wp-caption-text gallery-caption">Caption</div></dl>';
same( '<dl><div class="gallery-item"><dt>' . $img . '</dt></div></dl>' . $neighbor . '</dd>', cas_without_image_captions( $legacy_gallery . $neighbor . '</dd>' ), 'Optional DD close stops at wrapper, even with orphan closer later' );
$inside = '<div><p class="wp-caption-text">Ambiguous ' . $img . ' content</p></div>';
same( $inside . $wanted, cas_without_image_captions( $inside . $input ), 'Unexpected image inside caption is preserved; later valid captions still removed' );

$linked = '<a href="full.jpg">' . $img . '</a>';
$stored = '[caption width="600"]' . $linked . 'Legacy caption <em>text</em>[/caption]';
$core_caption = do_shortcode( $stored );
same( '<figure style="width: 600px" class="wp-caption alignnone">' . $linked . '</figure>', apply_filters( 'the_content', $core_caption ), 'Real Core shortcode output loses its caption but not its link or image' );
same( $linked . '<p>Next paragraph</p>', cas_raw_content_without_image_captions( $stored . '<p>Next paragraph</p>' ), 'Raw template strips both legacy delimiters and caption text' );
same( $img, cas_raw_content_without_image_captions( '[wp_caption width="600" caption="Old attribute"]' . $img . '[/wp_caption]' ), 'Raw template supports the classic attribute and shortcode alias' );
$ambiguous = '[caption width="600"]' . $img . ' caption? ' . $neighbor . '[/caption]';
same( $ambiguous, cas_raw_content_without_image_captions( $ambiguous ), 'Ambiguous shortcode with extra structural content is unchanged' );
same( '<img title="[caption]" alt="[/caption]" data-other="1 > 0">' . $linked, cas_raw_content_without_image_captions( '<img title="[caption]" alt="[/caption]" data-other="1 > 0">' . $stored ), 'Caption-like text in image attributes is not rewritten' );
foreach ( array(
	'Use [caption], [/caption], and [caption /] in the instructions.',
	'[caption width="600"]Example without an image[/caption]',
	'[caption width="600"]' . $img . 'Unclosed example',
	'[caption]' . $img . 'Example without a width[/caption]',
	'[[caption width="600"]]' . $img . 'Escaped[/caption]',
	'[[caption]] [unrelated]x[/unrelated]',
	'<pre><code>' . $stored . '</code></pre><textarea>' . $stored . '</textarea>',
	'<!-- ' . $stored . ' --> <script>' . $stored . '</script>',
	'[caption width="600"]' . $img . ' Before [unrelated]text[/unrelated][/caption]',
	'[caption width="600"]<a href="image.jpg">A real label ' . $img . '</a> Caption[/caption]',
	'[caption width="600" caption="Old"]' . $img . 'Independent text[/caption]',
) as $index => $literal ) {
	same( $literal, cas_raw_content_without_image_captions( $literal ), "Uncertain or literal example $index remains untouched" );
}
same( $linked . $linked, cas_raw_content_without_image_captions( $stored . $stored ), 'Two adjacent valid captions are independently removed' );

$gallery = '<div class="elementor-widget-image-gallery">' . $img . '<dd class="wp-caption-text gallery-caption">Cached caption</dd></div>';
$filtered_gallery = '<div class="elementor-widget-image-gallery">' . $img . '</div>';
same( $filtered_gallery, apply_filters( 'elementor/frontend/the_content', $gallery ), 'Cached Elementor document Gallery is filtered after rendering' );
same( '', has_filter( 'elementor/widget/render_content' ) ? 'registered' : '', 'The theme never filters widget HTML before it may be cached' );
$elementor = '<figure class="wp-caption">' . $img . '<figcaption class="widget-image-caption wp-caption-text">Caption</figcaption></figure>';
$carousel = '<figure>' . $img . '<figcaption class="elementor-image-carousel-caption">Attachment caption</figcaption></figure>';
same( $elementor . $carousel, apply_filters( 'the_content', apply_filters( 'elementor/frontend/the_content', $elementor . $carousel ) ), 'Image and Carousel are left alone, including attachment or authored captions' );

foreach ( array( 'admin', 'ajax', 'preview' ) as $context ) {
	same( $input, apply_filters( 'the_content', $input ), "Unchanged in $context" );
	same( $stored, cas_raw_content_without_image_captions( $stored ), "Raw stored caption unchanged in $context" );
}
$context = 'visitor-preview';
same( $wanted, apply_filters( 'the_content', $input ), 'A visitor cannot bypass suppression with a preview flag' );
$context = 'visitor';
$legacy = '<figure>' . $img . '<figcaption class="blocks-gallery-item__caption">Old gallery image caption</figcaption></figure>';
same( '<figure>' . $img . '</figure>', cas_without_image_captions( $legacy ), 'Legacy Gutenberg gallery item caption suppressed' );
if ( ! empty( $argv[2] ) ) {
	$live = file_get_contents( $argv[2] );
	preg_match( '~<figure[^>]*>(?:(?!</figure>).)*IMG_4705(?:(?!</figure>).)*</figure>~s', $live, $match );
	$figure = $match[0] ?? '';
	preg_match( '~<img[^>]+>~s', $figure, $image );
	if ( empty( $image[0] ) || ! str_contains( $figure, '<figcaption' ) ) {
		throw new RuntimeException( 'Expected the affected image and caption in the baseline response.' );
	}
	$updated = apply_filters( 'the_content', $figure );
	same( 'preserved', str_contains( $updated, $image[0] ) ? 'preserved' : 'changed', 'Live HTML fixture: affected full img tag preserved' );
	same( '', str_contains( $updated, '<figcaption' ) ? 'retained' : '', 'Live HTML fixture: affected caption removed' );
}
class CAS_Fixture_Elementor_Plugin {
	public static $instance;
}
class_alias( CAS_Fixture_Elementor_Plugin::class, 'Elementor\\Plugin' );
CAS_Fixture_Elementor_Plugin::$instance = (object) array( 'preview' => new class() {
	public function is_preview_mode() { return 'elementor-editor' === $GLOBALS['context']; }
} );
$context = 'elementor-editor';
same( $gallery, apply_filters( 'elementor/frontend/the_content', $gallery ), 'Authorized Elementor preview keeps Gallery caption in final output' );
same( $input, apply_filters( 'elementor/frontend/the_content', $input ), 'Authorized Elementor preview bypasses document-level removal' );
$context = 'visitor';

$theme = dirname( __DIR__ ) . '/wp-content/themes/hello-elementor-child/inc/';
foreach ( array(
	'cas-blog-templates.php' => 'strip_shortcodes( cas_raw_content_without_image_captions(',
	'cas-course-single.php' => 'wp_kses_post( cas_raw_content_without_image_captions(',
	'cas-lesson.php' => 'strip_shortcodes( cas_raw_content_without_image_captions(',
	'cas-home-course-overview.php' => 'wp_kses_post( cas_raw_content_without_image_captions(',
	'cas-editable.php' => 'wp_strip_all_tags( cas_raw_content_without_image_captions(',
	'cas-gallery.php' => 'wptexturize( cas_raw_content_without_image_captions( do_blocks(',
	'cas-free-videos.php' => 'wp_strip_all_tags( cas_raw_content_without_image_captions( do_blocks(',
) as $file => $call ) {
	same( 'wired', str_contains( file_get_contents( $theme . $file ), $call ) ? 'wired' : 'missing', "Raw template normalizes captions: $file" );
}

function get_option( $name, $default ) { return $default; }
function has_blocks( $content ) { return false; }
function __return_true() { return true; }
class CAS_Fixture_Elementor_Cache {
	public $cache = false;
	public $widget_html;
	public $renders = 0;
	protected function get_document_cache() { return $this->cache; }
	protected function set_document_cache( $data ) { $this->cache = $data; }
	protected function should_store_cache_elements() { return cas_public_image_caption_context(); }
	protected function do_print_elements( $data ) {
		++$this->renders;
		echo apply_filters( 'elementor/widget/render_content', $this->widget_html, new stdClass() );
	}
}

if ( ! empty( $argv[3] ) ) {
	$el = $argv[3];
	$doc = file_get_contents( $el . '/core/base/document.php' );
	$frontend = file_get_contents( $el . '/includes/frontend.php' );
	$start = strpos( $doc, 'public function print_elements(' );
	$bypass = strpos( $doc, "'disable' !== get_option( 'elementor_element_cache_ttl'", $start );
	$read = strpos( $doc, '$cached_data = $this->get_document_cache();', $start );
	$render = strpos( $doc, '$this->do_print_elements( $elements_data );', $start );
	same( 'bypasses', ( $bypass && $render && $read && $bypass < $render && $render < $read ) ? 'bypasses' : 'missing', 'Elementor 4.3.5 Disable setting reaches live rendering before cache lookup (source)' );
	$render = strpos( $frontend, '$document->print_elements_with_wrapper( $data );' );
	$filter = strpos( $frontend, "apply_filters( 'elementor/frontend/the_content'", $render );
	same( 'after', ( $render && $filter && $render < $filter ) ? 'after' : 'missing', 'Elementor document filter runs after cached or fresh markup (source)' );

	// Execute the unmodified vendor method against a synthetic document/cache.
	// The actual frontend supplies the final output filter in this order.
	$end = strpos( $doc, "\n\tprivate function get_cached_asset_handles(", $start );
	if ( false === $start || false === $end ) {
		throw new RuntimeException( 'Expected the Elementor 4.3.5 document method.' );
	}
	$method = substr( $doc, $start, $end - $start );
	eval( 'class CAS_Fixture_Cached_Elementor_Document extends CAS_Fixture_Elementor_Cache { ' . $method . ' }' );
	$document = new CAS_Fixture_Cached_Elementor_Document();
	$document->widget_html = $gallery;
	$display = static function () use ( $document ) {
		ob_start();
		$document->print_elements( array() );
		return apply_filters( 'elementor/frontend/the_content', ob_get_clean() );
	};
	same( $filtered_gallery, $display(), 'Cold public Gallery response drops caption after Elementor cache write' );
	same( $gallery, $document->cache['content'], 'Cold public render stores original Gallery markup' );
	same( $filtered_gallery, $display(), 'Warm public Gallery response drops caption after Elementor cache read' );
	same( '1', (string) $document->renders, 'Warm public render did not revisit widget hook' );
	$context = 'elementor-editor';
	same( $gallery, $display(), 'Authorized preview reuses warm cache and retains original caption' );
	same( '1', (string) $document->renders, 'Authorized preview did not revisit widget hook' );
	$document->cache = false;
	same( $gallery, $display(), 'Cold authorized preview also retains caption' );
	same( 'not stored', $document->cache === false ? 'not stored' : 'stored', 'Cold authorized preview did not populate document cache' );
	$context = 'visitor';
}
define( 'REST_REQUEST', true );
same( $stored, cas_raw_content_without_image_captions( $stored ), 'Raw stored caption unchanged for REST' );
same( $input, apply_filters( 'the_content', $input ), 'REST representation is unchanged' );
