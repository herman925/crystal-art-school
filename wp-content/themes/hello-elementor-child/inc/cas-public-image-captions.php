<?php
/** Suppress uploaded-image captions in visitor-facing HTML, not in saved content. */

defined( 'ABSPATH' ) || exit;

function cas_public_image_caption_context() {
	return ! is_admin()
		&& ! wp_doing_ajax()
		&& ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
		&& ! ( is_preview() && current_user_can( 'edit_post', get_queried_object_id() ) )
		&& ! ( class_exists( '\Elementor\Plugin', false ) && isset( \Elementor\Plugin::$instance->preview ) && \Elementor\Plugin::$instance->preview->is_preview_mode() );
}

// Locate caption byte ranges without reserializing surrounding images or markup.
class CAS_Image_Caption_Processor extends WP_HTML_Tag_Processor {
	public function current_span() {
		$this->set_bookmark( 'caption' );
		$span = $this->bookmarks['caption'];
		$this->release_bookmark( 'caption' );
		return $span;
	}
}

function cas_without_image_captions( $html ) {
	if ( false === stripos( $html, 'caption' ) || ! cas_public_image_caption_context() ) {
		return $html;
	}

	$tags    = new CAS_Image_Caption_Processor( $html );
	$figures = array();
	$ranges  = array();
	$ids     = array();
	$caption = null;
	while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
		$tag     = $tags->get_tag();
		$closing = $tags->is_tag_closer();
		if ( $caption ) {
			if ( cas_caption_inline_tag( $tag ) ) {
				continue;
			}
			list( $type, $start, $id ) = $caption;
			$caption = null;
			$explicit = $closing && $type === $tag;
			// P and DD have optional end tags. Never scan past the next structural tag or image.
			$implicit = cas_optional_caption_end( $type, $tag, $closing );
			if ( $explicit || $implicit ) {
				$end      = $tags->current_span();
				$ranges[] = array( $start, $end->start + ( $explicit ? $end->length : 0 ) );
				if ( is_string( $id ) && '' !== $id ) {
					$ids[] = $id;
				}
			}
		}
		if ( 'FIGURE' === $tag ) {
			if ( $closing ) {
				array_pop( $figures );
			} else {
				$figures[] = $tags->has_class( 'wp-block-image' );
			}
		}
		if ( $closing || ! in_array( $tag, array( 'FIGCAPTION', 'P', 'DD' ), true ) ) {
			continue;
		}

		$is_caption = $tags->has_class( 'wp-caption-text' ) && ! $tags->has_class( 'widget-image-caption' );
		if ( 'FIGCAPTION' === $tag ) {
			$is_caption = $is_caption || end( $figures ) || $tags->has_class( 'blocks-gallery-item__caption' );
		}
		if ( $is_caption ) {
			$caption = array( $tag, $tags->current_span()->start, $tags->get_attribute( 'id' ) );
		}
	}

	foreach ( array_reverse( $ranges ) as list( $start, $end ) ) {
		$html = substr_replace( $html, '', $start, $end - $start );
	}
	if ( $ids ) {
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			$ref = $tags->get_attribute( 'aria-describedby' );
			if ( ! is_string( $ref ) ) {
				continue;
			}
			$tokens = preg_split( '/\s+/', trim( $ref ), -1, PREG_SPLIT_NO_EMPTY );
			$kept   = array_diff( $tokens, $ids );
			if ( $tokens !== $kept ) {
				if ( $kept ) {
					$tags->set_attribute( 'aria-describedby', implode( ' ', $kept ) );
				} else {
					$tags->remove_attribute( 'aria-describedby' );
				}
			}
		}
		$html = $tags->get_updated_html();
	}
	return $html;
}

function cas_optional_caption_end( $type, $tag, $closing ) {
	if ( 'P' === $type ) {
		return in_array( $tag, array( 'ADDRESS', 'ARTICLE', 'ASIDE', 'BLOCKQUOTE', 'DIV', 'DL',
			'FIELDSET', 'FIGCAPTION', 'FIGURE', 'FOOTER', 'FORM', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6',
			'HEADER', 'HGROUP', 'HR', 'MAIN', 'MENU', 'NAV', 'OL', 'P', 'PRE', 'SEARCH', 'SECTION', 'TABLE', 'UL' ), true );
	}
	return 'DD' === $type && ( $closing ? in_array( $tag, array( 'DL', 'DIV' ), true ) : in_array( $tag, array( 'DD', 'DT' ), true ) );
}

// Only ordinary inline text markup can be consumed as a caption; not media or structural tags.
function cas_caption_inline_tag( $tag ) {
	return in_array( $tag, array( 'A', 'ABBR', 'B', 'BDI', 'BDO', 'BR', 'CITE', 'CODE', 'DEL', 'EM', 'I', 'INS', 'KBD', 'MARK', 'Q', 'RP', 'RT', 'RUBY', 'S', 'SAMP', 'SMALL', 'SPAN', 'STRONG', 'SUB', 'SUP', 'TIME', 'U', 'VAR', 'WBR' ), true );
}

// Raw templates recognize a paired classic caption only in text, never in HTML tags or code.
function cas_raw_content_without_image_captions( $html ) {
	if ( false === strpos( $html, '[' ) || false === stripos( $html, 'caption' ) || ! cas_public_image_caption_context() ) {
		return cas_without_image_captions( $html );
	}

	// Mask bracket bytes without changing offsets or decoding literal entities.
	$masked = $html;
	$tags   = new CAS_Image_Caption_Processor( $html );
	$code   = array();
	while ( $tags->next_token() ) {
		$tag = $tags->get_tag();
		if ( in_array( $tag, array( 'CODE', 'PRE', 'KBD', 'SAMP', 'PLAINTEXT' ), true ) ) {
			if ( ! $tags->is_tag_closer() ) {
				$code[] = $tag;
			} elseif ( end( $code ) === $tag ) {
				array_pop( $code );
			}
		}
		if ( $code || '#text' !== $tags->get_token_type() ) {
			$span  = $tags->current_span();
			$token = substr( $html, $span->start, $span->length );
			for ( $at = strcspn( $token, '[]' ); $at < $span->length; $at += 1 + strcspn( $token, '[]', $at + 1 ) ) {
				$masked[ $span->start + $at ] = ' ';
			}
		}
	}
	if ( $tags->paused_at_incomplete_token() ) {
		return cas_without_image_captions( $html );
	}
	preg_match_all( '/' . get_shortcode_regex( array( 'caption', 'wp_caption' ) ) . '/s', $masked, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
	foreach ( array_reverse( $matches ) as $match ) {
		if ( '' !== $match[1][0] || '' !== $match[6][0] || empty( $match[5][0] ) ) {
			continue;
		}
		$atts = shortcode_parse_atts( substr( $html, $match[3][1], strlen( $match[3][0] ) ) );
		if ( ! isset( $atts['width'] ) || ! ctype_digit( $atts['width'] ) || (int) $atts['width'] < 1 ) {
			continue;
		}
		$inner = substr( $html, $match[5][1], strlen( $match[5][0] ) );
		$image = cas_classic_caption_image( $inner, isset( $atts['caption'] ) );
		if ( null !== $image ) {
			$html = substr_replace( $html, $image, $match[0][1], strlen( $match[0][0] ) );
		}
	}
	return cas_without_image_captions( $html );
}

function cas_classic_caption_image( $html, $caption_in_attribute ) {
	$tags = new CAS_Image_Caption_Processor( $html );
	if ( ! $tags->next_tag() || '' !== trim( substr( $html, 0, $tags->current_span()->start ) ) ) {
		return null;
	}
	$linked = 'A' === $tags->get_tag();
	if ( $linked && ! cas_caption_next_adjacent_tag( $tags, $html ) ) {
		return null;
	}
	if ( 'IMG' !== $tags->get_tag() || $tags->is_tag_closer() ) {
		return null;
	}
	if ( $linked && ( ! cas_caption_next_adjacent_tag( $tags, $html ) || 'A' !== $tags->get_tag() || ! $tags->is_tag_closer() ) ) {
		return null;
	}
	$end  = $tags->current_span();
	$tail = substr( $html, $end->start + $end->length );
	if ( ( $caption_in_attribute && '' !== trim( $tail ) ) || strpbrk( $tail, '[]' ) ) {
		return null; // Do not remove unrelated or nested shortcodes or bracketed prose.
	}
	while ( $tags->next_token() ) {
		if ( '#text' === $tags->get_token_type() ) {
			continue;
		}
		if ( in_array( $tags->get_tag(), array( 'CODE', 'KBD', 'SAMP' ), true ) || ! cas_caption_inline_tag( $tags->get_tag() ) ) {
			return null;
		}
	}
	return $tags->paused_at_incomplete_token() ? null : substr( $html, 0, $end->start + $end->length );
}

function cas_caption_next_adjacent_tag( $tags, $html ) {
	$previous = $tags->current_span();
	$end = $previous->start + $previous->length;
	return $tags->next_tag( array( 'tag_closers' => 'visit' ) )
		&& '' === trim( substr( $html, $end, $tags->current_span()->start - $end ) );
}

// After blocks, shortcodes and Elementor; only WordPress-specific image markup is removed.
add_filter( 'the_content', 'cas_without_image_captions', 99 );
// Filter the document response, not the widget HTML Elementor may store for previews.
add_filter( 'elementor/frontend/the_content', 'cas_without_image_captions', 99 );
