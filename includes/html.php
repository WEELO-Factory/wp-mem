<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function wp_mem_html_can_tokenize(): bool {
	if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
		return false;
	}
	if ( isset( $GLOBALS['wp_version'] ) && is_string( $GLOBALS['wp_version'] ) && version_compare( $GLOBALS['wp_version'], '6.5', '<' ) ) {
		return false;
	}
	return true;
}

function wp_mem_html_tag_is( ?string $actual, string $wanted ): bool {
	return is_string( $actual ) && strtoupper( $wanted ) === strtoupper( $actual );
}

function wp_mem_html_serialize_current_tag( WP_HTML_Tag_Processor $processor ): string {
	$tag = strtolower( (string) $processor->get_tag() );
	if ( $processor->is_tag_closer() ) {
		return '</' . $tag . '>';
	}

	$html  = '<' . $tag;
	$names = $processor->get_attribute_names_with_prefix( '' );
	if ( is_array( $names ) ) {
		foreach ( $names as $name ) {
			$value = $processor->get_attribute( $name );
			if ( true === $value ) {
				$html .= ' ' . $name;
			} elseif ( is_string( $value ) ) {
				$html .= ' ' . $name . '="' . htmlspecialchars( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . '"';
			}
		}
	}
	if ( $processor->has_self_closing_flag() ) {
		$html .= ' /';
	}

	return $html . '>';
}

function wp_mem_html_serialize_current_token( WP_HTML_Tag_Processor $processor ): string {
	$type = $processor->get_token_type();
	if ( '#tag' === $type ) {
		return wp_mem_html_serialize_current_tag( $processor );
	}
	if ( '#text' === $type || '#cdata-section' === $type ) {
		return htmlspecialchars( $processor->get_modifiable_text(), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
	if ( '#comment' === $type || '#funky-comment' === $type ) {
		return '<!--' . $processor->get_full_comment_text() . '-->';
	}
	if ( '#processing-instruction' === $type ) {
		return '<?' . $processor->get_tag() . ' ' . $processor->get_modifiable_text() . '?>';
	}

	return '';
}

function wp_mem_html_dom_first_element( string $html, string $tag_name ): ?DOMElement {
	if ( ! class_exists( 'DOMDocument' ) ) {
		return null;
	}

	$dom      = new DOMDocument( '1.0', 'UTF-8' );
	$previous = libxml_use_internal_errors( true );
	$wrapped  = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body><div id="wp-mem-html-root">' . $html . '</div></body></html>';
	$dom->loadHTML( $wrapped );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );

	$root = $dom->getElementById( 'wp-mem-html-root' );
	if ( ! ( $root instanceof DOMElement ) ) {
		return null;
	}

	$wanted = strtolower( $tag_name );
	$stack  = array( $root );
	while ( $stack ) {
		$node = array_shift( $stack );
		if ( $node !== $root && strtolower( $node->tagName ) === $wanted ) {
			return $node;
		}
		foreach ( $node->childNodes as $child ) {
			if ( $child instanceof DOMElement ) {
				$stack[] = $child;
			}
		}
	}

	return null;
}

function wp_mem_html_dom_inner_html( DOMElement $element ): string {
	$html = '';
	$dom  = $element->ownerDocument;
	if ( ! ( $dom instanceof DOMDocument ) ) {
		return '';
	}
	foreach ( $element->childNodes as $child ) {
		$html .= $dom->saveHTML( $child );
	}

	return $html;
}

function wp_mem_html_inner_html( string $html, string $tag_name ): ?string {
	$wanted = strtoupper( $tag_name );
	if ( wp_mem_html_can_tokenize() ) {
		$processor = new WP_HTML_Tag_Processor( $html );
		$depth     = 0;
		$inner     = '';
		$found     = false;
		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();
			if ( '#tag' === $type && wp_mem_html_tag_is( $processor->get_tag(), $wanted ) ) {
				if ( $processor->is_tag_closer() ) {
					if ( $found ) {
						--$depth;
						if ( 0 === $depth ) {
							return $inner;
						}
						$inner .= wp_mem_html_serialize_current_tag( $processor );
					}
					continue;
				}
				if ( ! $found ) {
					$found = true;
					$depth = 1;
					continue;
				}
				++$depth;
			}
			if ( $found ) {
				$inner .= wp_mem_html_serialize_current_token( $processor );
			}
		}

		return $found ? $inner : null;
	}

	$element = wp_mem_html_dom_first_element( $html, $tag_name );
	return $element instanceof DOMElement ? wp_mem_html_dom_inner_html( $element ) : null;
}

function wp_mem_html_inner_text( string $html, string $tag_name, bool $br_as_newline = false ): ?string {
	$wanted = strtoupper( $tag_name );
	if ( wp_mem_html_can_tokenize() ) {
		$processor = new WP_HTML_Tag_Processor( $html );
		$depth     = 0;
		$text      = '';
		$found     = false;
		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();
			if ( '#tag' === $type && wp_mem_html_tag_is( $processor->get_tag(), $wanted ) ) {
				if ( $processor->is_tag_closer() ) {
					if ( $found ) {
						--$depth;
						if ( 0 === $depth ) {
							return $text;
						}
					}
					continue;
				}
				if ( ! $found ) {
					$found = true;
					$depth = 1;
					continue;
				}
				++$depth;
				continue;
			}
			if ( ! $found ) {
				continue;
			}
			if ( '#text' === $type || '#cdata-section' === $type ) {
				$text .= $processor->get_modifiable_text();
			} elseif ( $br_as_newline && '#tag' === $type && wp_mem_html_tag_is( $processor->get_tag(), 'BR' ) && ! $processor->is_tag_closer() ) {
				$text .= "\n";
			}
		}

		return $found ? $text : null;
	}

	$element = wp_mem_html_dom_first_element( $html, $tag_name );
	if ( ! ( $element instanceof DOMElement ) ) {
		return null;
	}
	if ( $br_as_newline ) {
		$inner = wp_mem_html_dom_inner_html( $element );
		$inner = wp_mem_html_br_to_newlines( $inner );
		return html_entity_decode( wp_strip_all_tags( $inner ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	return (string) $element->textContent;
}

function wp_mem_html_br_to_newlines( string $html ): string {
	if ( ! wp_mem_html_can_tokenize() ) {
		$element = wp_mem_html_dom_first_element( '<div>' . $html . '</div>', 'div' );
		if ( ! ( $element instanceof DOMElement ) ) {
			return $html;
		}
		$out = '';
		foreach ( $element->childNodes as $child ) {
			if ( $child instanceof DOMElement && 'br' === strtolower( $child->tagName ) && ! $child->hasAttributes() ) {
				$out .= "\n";
			} elseif ( $child->ownerDocument instanceof DOMDocument ) {
				$out .= $child->ownerDocument->saveHTML( $child );
			}
		}
		return $out;
	}

	$processor = new WP_HTML_Tag_Processor( $html );
	$out       = '';
	while ( $processor->next_token() ) {
		if ( '#tag' === $processor->get_token_type() && wp_mem_html_tag_is( $processor->get_tag(), 'BR' ) && ! $processor->is_tag_closer() ) {
			$names = $processor->get_attribute_names_with_prefix( '' );
			if ( ! is_array( $names ) || array() === $names ) {
				$out .= "\n";
				continue;
			}
		}
		$out .= wp_mem_html_serialize_current_token( $processor );
	}

	return $out;
}

function wp_mem_html_first_tag_attribute( string $html, string $tag_name, string $attribute ): ?string {
	if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
		return null;
	}
	$processor = new WP_HTML_Tag_Processor( $html );
	if ( ! $processor->next_tag( strtoupper( $tag_name ) ) ) {
		return null;
	}
	$value = $processor->get_attribute( $attribute );
	if ( true === $value ) {
		return '';
	}

	return is_string( $value ) ? $value : null;
}

function wp_mem_html_has_tag( string $html, string $tag_name ): bool {
	if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
		$processor = new WP_HTML_Tag_Processor( $html );
		return $processor->next_tag( strtoupper( $tag_name ) );
	}

	return wp_mem_html_dom_first_element( $html, $tag_name ) instanceof DOMElement;
}

function wp_mem_html_heading_level( string $html ): ?int {
	if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
		$processor = new WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag() ) {
			$tag = strtoupper( (string) $processor->get_tag() );
			if ( in_array( $tag, array( 'H1', 'H2', 'H3', 'H4', 'H5', 'H6' ), true ) ) {
				return (int) substr( $tag, 1 );
			}
		}
		return null;
	}

	foreach ( array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ) as $tag ) {
		if ( wp_mem_html_dom_first_element( $html, $tag ) instanceof DOMElement ) {
			return (int) substr( $tag, 1 );
		}
	}

	return null;
}

function wp_mem_html_details_is_open( string $html ): bool {
	if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
		$processor = new WP_HTML_Tag_Processor( $html );
		if ( $processor->next_tag( 'DETAILS' ) ) {
			return null !== $processor->get_attribute( 'open' );
		}
		return false;
	}

	$element = wp_mem_html_dom_first_element( $html, 'details' );
	return $element instanceof DOMElement && $element->hasAttribute( 'open' );
}

function wp_mem_html_first_matching_element( string $html, string $tag_name, callable $accept ): ?array {
	$wanted = strtoupper( $tag_name );
	if ( wp_mem_html_can_tokenize() ) {
		$processor = new WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( $wanted ) ) {
			if ( ! $accept( $processor ) ) {
				continue;
			}
			$open = wp_mem_html_serialize_current_tag( $processor );
			$depth = 1;
			$inner = '';
			$text  = '';
			while ( $processor->next_token() ) {
				$type = $processor->get_token_type();
				if ( '#tag' === $type && wp_mem_html_tag_is( $processor->get_tag(), $wanted ) ) {
					if ( $processor->is_tag_closer() ) {
						--$depth;
						if ( 0 === $depth ) {
							return array(
								'html'  => $open . $inner . '</' . strtolower( $wanted ) . '>',
								'inner' => $inner,
								'text'  => $text,
							);
						}
					} else {
						++$depth;
					}
				}
				$inner .= wp_mem_html_serialize_current_token( $processor );
				if ( '#text' === $type || '#cdata-section' === $type ) {
					$text .= $processor->get_modifiable_text();
				}
			}

			return array(
				'html'  => $open . $inner,
				'inner' => $inner,
				'text'  => $text,
			);
		}

		return null;
	}

	if ( ! class_exists( 'DOMDocument' ) ) {
		return null;
	}
	$element = wp_mem_html_dom_first_element( $html, $tag_name );
	if ( ! ( $element instanceof DOMElement ) ) {
		return null;
	}

	return array(
		'html'  => $element->ownerDocument instanceof DOMDocument ? $element->ownerDocument->saveHTML( $element ) : '',
		'inner' => wp_mem_html_dom_inner_html( $element ),
		'text'  => (string) $element->textContent,
	);
}

function wp_mem_html_collect_tag_inners( string $html, string $tag_name ): array {
	$wanted = strtoupper( $tag_name );
	$inners = array();
	if ( wp_mem_html_can_tokenize() ) {
		$processor = new WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( $wanted ) ) {
			$depth = 1;
			$inner = '';
			while ( $processor->next_token() ) {
				$type = $processor->get_token_type();
				if ( '#tag' === $type && wp_mem_html_tag_is( $processor->get_tag(), $wanted ) ) {
					if ( $processor->is_tag_closer() ) {
						--$depth;
						if ( 0 === $depth ) {
							$inners[] = $inner;
							break;
						}
					} else {
						++$depth;
					}
				}
				$inner .= wp_mem_html_serialize_current_token( $processor );
			}
		}

		return $inners;
	}

	if ( ! class_exists( 'DOMDocument' ) ) {
		return array();
	}
	$dom      = new DOMDocument( '1.0', 'UTF-8' );
	$previous = libxml_use_internal_errors( true );
	$dom->loadHTML( '<!DOCTYPE html><html><body><div id="wp-mem-html-root">' . $html . '</div></body></html>' );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );
	$root = $dom->getElementById( 'wp-mem-html-root' );
	if ( ! ( $root instanceof DOMElement ) ) {
		return array();
	}
	foreach ( $root->getElementsByTagName( strtolower( $tag_name ) ) as $element ) {
		$inners[] = wp_mem_html_dom_inner_html( $element );
	}

	return $inners;
}

function wp_mem_html_unwrap_single( string $html, array $tag_names ): ?array {
	$wanted = array();
	foreach ( $tag_names as $tag_name ) {
		$wanted[ strtoupper( (string) $tag_name ) ] = true;
	}

	if ( wp_mem_html_can_tokenize() ) {
		$processor = new WP_HTML_Tag_Processor( $html );
		$prefix    = '';
		$seen_tag  = false;
		$open_tag  = '';
		$inner     = '';
		$depth     = 0;
		$suffix    = '';
		$closed    = false;

		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();
			if ( ! $seen_tag ) {
				if ( '#text' === $type ) {
					$text = $processor->get_modifiable_text();
					if ( '' !== trim( $text ) ) {
						return null;
					}
					$prefix .= $text;
					continue;
				}
				if ( '#tag' !== $type || $processor->is_tag_closer() || ! isset( $wanted[ strtoupper( (string) $processor->get_tag() ) ] ) ) {
					return null;
				}
				$seen_tag = true;
				$open_tag = strtoupper( (string) $processor->get_tag() );
				$depth    = 1;
				$prefix  .= wp_mem_html_serialize_current_tag( $processor );
				continue;
			}

			if ( $closed ) {
				if ( '#text' === $type && '' === trim( $processor->get_modifiable_text() ) ) {
					$suffix .= $processor->get_modifiable_text();
					continue;
				}
				return null;
			}

			if ( '#tag' === $type && wp_mem_html_tag_is( $processor->get_tag(), $open_tag ) ) {
				if ( $processor->is_tag_closer() ) {
					--$depth;
					if ( 0 === $depth ) {
						$closed  = true;
						$suffix .= wp_mem_html_serialize_current_tag( $processor );
						continue;
					}
				} else {
					++$depth;
				}
			}
			$inner .= wp_mem_html_serialize_current_token( $processor );
		}

		if ( ! $seen_tag || ! $closed ) {
			return null;
		}

		return array(
			'prefix' => $prefix,
			'inner'  => $inner,
			'suffix' => $suffix,
		);
	}

	return null;
}

function wp_mem_html_insert_after_first_tag( string $html, string $tag_name, string $insertion ): string {
	if ( ! wp_mem_html_can_tokenize() ) {
		return $insertion . $html;
	}

	$processor = new WP_HTML_Tag_Processor( $html );
	$out       = '';
	$inserted  = false;
	while ( $processor->next_token() ) {
		$out .= wp_mem_html_serialize_current_token( $processor );
		if ( ! $inserted && '#tag' === $processor->get_token_type() && ! $processor->is_tag_closer() && wp_mem_html_tag_is( $processor->get_tag(), $tag_name ) ) {
			$out     .= $insertion;
			$inserted = true;
		}
	}

	return $inserted ? $out : $insertion . $html;
}

function wp_mem_html_replace_first_element( string $html, string $tag_name, string $replacement ): string {
	if ( ! wp_mem_html_can_tokenize() ) {
		return $html;
	}

	$processor = new WP_HTML_Tag_Processor( $html );
	$out       = '';
	$skipping  = 0;
	$replaced  = false;
	while ( $processor->next_token() ) {
		$type = $processor->get_token_type();
		if ( $skipping > 0 ) {
			if ( '#tag' === $type && wp_mem_html_tag_is( $processor->get_tag(), $tag_name ) ) {
				$skipping += $processor->is_tag_closer() ? -1 : 1;
			}
			continue;
		}
		if ( ! $replaced && '#tag' === $type && ! $processor->is_tag_closer() && wp_mem_html_tag_is( $processor->get_tag(), $tag_name ) ) {
			$out     .= $replacement;
			$skipping = 1;
			$replaced = true;
			continue;
		}
		$out .= wp_mem_html_serialize_current_token( $processor );
	}

	return $replaced ? $out : $html;
}

function wp_mem_html_replace_first_inner_html( string $html, string $tag_name, string $inner_html ): string {
	if ( ! wp_mem_html_can_tokenize() ) {
		return $html;
	}

	$processor = new WP_HTML_Tag_Processor( $html );
	$out       = '';
	$depth     = 0;
	$replaced  = false;
	while ( $processor->next_token() ) {
		$type = $processor->get_token_type();
		if ( $depth > 0 ) {
			if ( '#tag' === $type && wp_mem_html_tag_is( $processor->get_tag(), $tag_name ) ) {
				if ( $processor->is_tag_closer() ) {
					--$depth;
					if ( 0 === $depth ) {
						$out .= wp_mem_html_serialize_current_tag( $processor );
					}
				} else {
					++$depth;
				}
			}
			continue;
		}
		$out .= wp_mem_html_serialize_current_token( $processor );
		if ( ! $replaced && '#tag' === $type && ! $processor->is_tag_closer() && wp_mem_html_tag_is( $processor->get_tag(), $tag_name ) ) {
			$out     .= $inner_html;
			$depth    = 1;
			$replaced = true;
		}
	}

	return $replaced ? $out : $html;
}

function wp_mem_html_remove_empty_elements( string $html, string $tag_name ): string {
	if ( ! wp_mem_html_can_tokenize() ) {
		return $html;
	}

	$processor = new WP_HTML_Tag_Processor( $html );
	$out       = '';
	$buffer    = '';
	$depth     = 0;
	while ( $processor->next_token() ) {
		$type  = $processor->get_token_type();
		$token = wp_mem_html_serialize_current_token( $processor );
		if ( $depth > 0 ) {
			$buffer .= $token;
			if ( '#tag' === $type && wp_mem_html_tag_is( $processor->get_tag(), $tag_name ) ) {
				$depth += $processor->is_tag_closer() ? -1 : 1;
				if ( 0 === $depth ) {
					$inner = wp_mem_html_inner_html( $buffer, $tag_name );
					if ( null === $inner || '' !== trim( $inner ) ) {
						$out .= $buffer;
					}
					$buffer = '';
				}
			}
			continue;
		}
		if ( '#tag' === $type && ! $processor->is_tag_closer() && wp_mem_html_tag_is( $processor->get_tag(), $tag_name ) ) {
			$depth  = 1;
			$buffer = $token;
			continue;
		}
		$out .= $token;
	}
	if ( '' !== $buffer ) {
		$out .= $buffer;
	}

	return $out;
}

function wp_mem_html_count_tags( string $html, string $tag_name, bool $closers = false ): int {
	if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
		return 0;
	}
	$processor = new WP_HTML_Tag_Processor( $html );
	$count     = 0;
	$query     = array(
		'tag_name'    => strtoupper( $tag_name ),
		'tag_closers' => 'visit',
	);
	while ( $processor->next_tag( $query ) ) {
		if ( $processor->is_tag_closer() === $closers ) {
			++$count;
		}
	}

	return $count;
}

function wp_mem_html_has_event_handler_attribute( string $html ): bool {
	if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
		return false;
	}
	$processor = new WP_HTML_Tag_Processor( $html );
	while ( $processor->next_tag() ) {
		$names = $processor->get_attribute_names_with_prefix( 'on' );
		if ( is_array( $names ) && array() !== $names ) {
			return true;
		}
	}

	return false;
}

function wp_mem_html_has_unsafe_url_attribute( string $html ): bool {
	if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
		return false;
	}
	$attrs     = array( 'href', 'src', 'action', 'formaction', 'data', 'xlink:href' );
	$processor = new WP_HTML_Tag_Processor( $html );
	while ( $processor->next_tag() ) {
		foreach ( $attrs as $attr ) {
			$value = $processor->get_attribute( $attr );
			if ( ! is_string( $value ) ) {
				continue;
			}
			$trimmed = strtolower( ltrim( $value ) );
			if ( str_starts_with( $trimmed, 'javascript:' ) || str_starts_with( $trimmed, 'vbscript:' ) || str_starts_with( $trimmed, 'data:' ) ) {
				return true;
			}
		}
	}

	return false;
}

function wp_mem_html_has_any_tag( string $html, array $tag_names ): bool {
	foreach ( $tag_names as $tag_name ) {
		if ( wp_mem_html_has_tag( $html, (string) $tag_name ) ) {
			return true;
		}
	}

	return false;
}

function wp_mem_html_secure_blank_links( string $html ): string {
	if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
		return $html;
	}
	$processor = new WP_HTML_Tag_Processor( $html );
	while ( $processor->next_tag( 'A' ) ) {
		$target = $processor->get_attribute( 'target' );
		if ( is_string( $target ) && '_blank' === strtolower( trim( $target ) ) ) {
			$processor->set_attribute( 'rel', 'noopener noreferrer' );
		}
	}

	return $processor->get_updated_html();
}
