<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function wp_mem_reader_template_blocks( array $blocks ): Generator {
	foreach ( $blocks as $block ) {
		$name = $block['blockName'] ?? '';
		if ( in_array( $name, array( 'core/post-content', 'core/post-title' ), true ) ) {
			yield $block;
		} elseif ( in_array( $name, array( 'core/group', 'core/columns', 'core/column', 'core/cover' ), true ) ) {
			yield from wp_mem_reader_template_blocks( $block['innerBlocks'] ?? array() );
		}
	}
}

function wp_mem_reader_layout( WP_Post $post ): array {
	$layout = array( 'fullWidth' => false, 'titleAfter' => false, 'fontFamily' => '', 'fontSize' => '' );
	if ( 'page' !== $post->post_type || ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme()
		|| wp_mem_permissions_record_db_id( $post ) ) {
		return $layout;
	}

	$slug     = get_page_template_slug( $post );
	$template = $slug ? get_block_template( get_stylesheet() . '//' . $slug, 'wp_template' ) : null;
	$content  = null;
	if ( $template && 'publish' === $template->status ) {
		$has_title = false;
		foreach ( wp_mem_reader_template_blocks( parse_blocks( $template->content ) ) as $block ) {
			if ( 'core/post-title' === $block['blockName'] ) {
				if ( ! $has_title && null !== $content ) {
					$layout['titleAfter'] = true;
				}
				$has_title = true;
			} elseif ( null === $content ) {
				$content = $block['attrs'] ?? array();
				$layout['fullWidth'] = 'full' === ( $content['align'] ?? '' ) && 'default' === ( $content['layout']['type'] ?? '' );
			}
		}
	}

	$typography = wp_get_global_styles( array( 'typography' ) );
	foreach ( array( 'fontFamily' => 'font-family', 'fontSize' => 'font-size' ) as $key => $preset ) {
		$value   = $content[ $key ] ?? '';
		$default = $typography[ $key ] ?? '';
		if ( is_string( $value ) && preg_match( '/^[a-z0-9_-]+$/iD', $value ) ) {
			$layout[ $key ] = $value;
		} elseif ( is_string( $default ) && preg_match( '/^var\(--wp--preset--' . $preset . '--([a-z0-9_-]+)\)$/iD', $default, $matches ) ) {
			$layout[ $key ] = $matches[1];
		}
	}
	return $layout;
}

function wp_mem_reader_player( string $html, string $url ): ?array {
	$tags = new WP_HTML_Tag_Processor( $html );
	if ( ! $tags->next_tag( 'iframe' ) ) {
		return null;
	}
	$src = $tags->get_attribute( 'src' );
	if ( ! is_string( $src ) ) {
		return null;
	}

	if ( preg_match( '~^https://(?:www\.)?vimeo\.com/([0-9]+)/?(?:[?#].*)?$~D', $url, $match ) ) {
		$player = 'https://player.vimeo.com/video/' . $match[1];
	} elseif ( preg_match( '~^https://(?:(?:www\.|m\.)?youtube\.com/(?:watch\?v=|shorts/|embed/)|youtu\.be/)([a-zA-Z0-9_-]{11})(?:[?&#].*)?$~D', $url, $match ) ) {
		$player = 'https://www.youtube.com/embed/' . $match[1];
	} else {
		return null;
	}

	$canonical = substr( $src, 0, strcspn( $src, '?#' ) );
	return $canonical === $player ? array( 'player' => $player ) : null;
}

function wp_mem_reader_tab_list( array $block ): ?array {
	$labels = array();
	foreach ( $block['innerBlocks'] ?? array() as $group ) {
		if ( 'core/tab-panels' !== $group['blockName'] ) {
			continue;
		}
		foreach ( $group['innerBlocks'] as $panel ) {
			$label = $panel['attrs']['label'] ?? '';
			if ( 'core/tab-panel' !== $panel['blockName'] || ! is_string( $label ) ) {
				return null;
			}
			$labels[] = html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
	}
	$active = $block['attrs']['activeTabIndex'] ?? 0;
	return $labels ? array( 'labels' => $labels, 'active' => is_int( $active ) && isset( $labels[ $active ] ) ? $active : 0 ) : null;
}

function wp_mem_reader_social_icon( string $service ): ?array {
	if ( ! function_exists( 'block_core_social_link_get_icon' ) ) {
		return null;
	}
	$icon  = new WP_HTML_Tag_Processor( block_core_social_link_get_icon( $service ) );
	$paths = array();
	while ( $icon->next_tag( 'path' ) ) {
		$path = $icon->get_attribute( 'd' );
		if ( is_string( $path ) ) {
			$paths[] = $path;
		}
	}
	return $paths ? array( 'paths' => $paths ) : null;
}

function wp_mem_reader_block_data( array $block, string $html ): ?array {
	$attrs = $block['attrs'] ?? array();
	switch ( $block['blockName'] ?? '' ) {
		case 'core/embed':
			return is_string( $attrs['url'] ?? null ) ? wp_mem_reader_player( $html, $attrs['url'] ) : null;
		case 'core/tabs':
			return wp_mem_reader_tab_list( $block );
		case 'core/social-link':
			return is_string( $attrs['service'] ?? null ) ? wp_mem_reader_social_icon( $attrs['service'] ) : null;
		case 'core/image':
			$ratio = $attrs['aspectRatio'] ?? '';
			$scale = $attrs['scale'] ?? 'cover';
			if ( is_string( $ratio ) && preg_match( '~^[1-9]\d{0,3}(?:/[1-9]\d{0,3})?$~D', $ratio ) && in_array( $scale, array( 'cover', 'contain' ), true ) ) {
				return array( 'ratio' => $ratio, 'scale' => $scale );
			}
			break;
		case 'core/math':
			$allowed = 'math semantics annotation mrow mfrac msqrt mroot mi mn mo mtext ms mspace mstyle merror mpadded mphantom menclose msub msup msubsup munder mover munderover mmultiscripts mprescripts none mtable mtr mtd';
			$math = trim( wp_kses( $html, array_fill_keys( explode( ' ', $allowed ), array() ) ) );
			return str_starts_with( $math, '<math>' ) ? array( 'mathML' => $math ) : null;
	}
	return null;
}

function wp_mem_reader_mark_block( array $block, string $html, array &$slots ): string {
	$data = wp_mem_reader_block_data( $block, $html );
	if ( ! $data ) {
		return $html;
	}
	$tags = new WP_HTML_Tag_Processor( $html );
	if ( ! $tags->next_tag() ) {
		return $html;
	}
	$id = wp_generate_uuid4();
	$tags->set_attribute( 'data-wp-mem-reader', $id );
	$slots[ $id ] = array( 'slotId' => $id, 'type' => $block['blockName'] ) + $data;
	return $tags->get_updated_html();
}

function wp_mem_reader_visible_blocks( string $html, array $slots ): array {
	if ( ! $slots ) {
		return array();
	}
	$visible = array();
	$tags    = new WP_HTML_Tag_Processor( $html );
	while ( $tags->next_tag() ) {
		$id = $tags->get_attribute( 'data-wp-mem-reader' );
		if ( is_string( $id ) && isset( $slots[ $id ] ) ) {
			$visible[] = $slots[ $id ];
		}
	}
	return $visible;
}
