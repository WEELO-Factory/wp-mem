<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function wp_mem_html_tag_is( ?string $actual, string $wanted ): bool {
	return is_string( $actual ) && strtoupper( $wanted ) === strtoupper( $actual );
}

function wp_mem_html_processor( string $html ): ?WP_HTML_Processor {
	$processor = WP_HTML_Processor::create_fragment( $html );
	return $processor instanceof WP_HTML_Processor ? $processor : null;
}

function wp_mem_html_processor_aborted( WP_HTML_Processor $processor ): bool {
	return null !== $processor->get_last_error();
}

function wp_mem_html_inner_html( string $html, string $tag_name ): ?string {
	$processor = wp_mem_html_processor( $html );
	if ( ! $processor instanceof WP_HTML_Processor ) {
		return null;
	}

	$wanted = strtoupper( $tag_name );
	while ( $processor->next_tag( $wanted ) ) {
		$depth = 1;
		$inner = '';
		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();
			if ( '#tag' === $type && wp_mem_html_tag_is( $processor->get_tag(), $wanted ) ) {
				if ( $processor->is_tag_closer() ) {
					--$depth;
					if ( 0 === $depth ) {
						return $inner;
					}
				} else {
					++$depth;
				}
			}
			$inner .= $processor->serialize_token();
		}

		if ( wp_mem_html_processor_aborted( $processor ) ) {
			return null;
		}

		return $inner;
	}

	return null;
}

function wp_mem_html_inner_text( string $html, string $tag_name, bool $br_as_newline = false ): ?string {
	$processor = wp_mem_html_processor( $html );
	if ( ! $processor instanceof WP_HTML_Processor ) {
		return null;
	}

	$wanted = strtoupper( $tag_name );
	while ( $processor->next_tag( $wanted ) ) {
		$depth = 1;
		$text  = '';
		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();
			if ( '#tag' === $type && wp_mem_html_tag_is( $processor->get_tag(), $wanted ) ) {
				if ( $processor->is_tag_closer() ) {
					--$depth;
					if ( 0 === $depth ) {
						return $text;
					}
				} else {
					++$depth;
				}
				continue;
			}
			if ( '#text' === $type || '#cdata-section' === $type ) {
				$text .= $processor->get_modifiable_text();
			} elseif ( $br_as_newline && '#tag' === $type && wp_mem_html_tag_is( $processor->get_tag(), 'BR' ) && ! $processor->is_tag_closer() ) {
				$text .= "\n";
			}
		}

		if ( wp_mem_html_processor_aborted( $processor ) ) {
			return null;
		}

		return $text;
	}

	return null;
}

function wp_mem_html_br_to_newlines( string $html ): string {
	$processor = wp_mem_html_processor( $html );
	if ( ! $processor instanceof WP_HTML_Processor ) {
		return $html;
	}

	$out = '';
	while ( $processor->next_token() ) {
		if ( '#tag' === $processor->get_token_type() && wp_mem_html_tag_is( $processor->get_tag(), 'BR' ) && ! $processor->is_tag_closer() ) {
			$names = $processor->get_attribute_names_with_prefix( '' );
			if ( ! is_array( $names ) || array() === $names ) {
				$out .= "\n";
				continue;
			}
		}
		$out .= $processor->serialize_token();
	}

	if ( wp_mem_html_processor_aborted( $processor ) ) {
		return $html;
	}

	return $out;
}

function wp_mem_html_first_tag_attribute( string $html, string $tag_name, string $attribute ): ?string {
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
	$processor = new WP_HTML_Tag_Processor( $html );
	return $processor->next_tag( strtoupper( $tag_name ) );
}

function wp_mem_html_heading_level( string $html ): ?int {
	$processor = new WP_HTML_Tag_Processor( $html );
	while ( $processor->next_tag() ) {
		$tag = strtoupper( (string) $processor->get_tag() );
		if ( in_array( $tag, array( 'H1', 'H2', 'H3', 'H4', 'H5', 'H6' ), true ) ) {
			return (int) substr( $tag, 1 );
		}
	}

	return null;
}

function wp_mem_html_details_is_open( string $html ): bool {
	$processor = new WP_HTML_Tag_Processor( $html );
	if ( $processor->next_tag( 'DETAILS' ) ) {
		return null !== $processor->get_attribute( 'open' );
	}

	return false;
}

function wp_mem_html_first_matching_element( string $html, string $tag_name, callable $accept ): ?array {
	$processor = wp_mem_html_processor( $html );
	if ( ! $processor instanceof WP_HTML_Processor ) {
		return null;
	}

	$wanted = strtoupper( $tag_name );
	while ( $processor->next_tag( $wanted ) ) {
		if ( ! $accept( $processor ) ) {
			continue;
		}
		$open  = $processor->serialize_token();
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
							'html'  => $open . $inner . $processor->serialize_token(),
							'inner' => $inner,
							'text'  => $text,
						);
					}
				} else {
					++$depth;
				}
			}
			$inner .= $processor->serialize_token();
			if ( '#text' === $type || '#cdata-section' === $type ) {
				$text .= $processor->get_modifiable_text();
			}
		}

		if ( wp_mem_html_processor_aborted( $processor ) ) {
			return null;
		}

		return array(
			'html'  => $open . $inner,
			'inner' => $inner,
			'text'  => $text,
		);
	}

	return null;
}

function wp_mem_html_collect_tag_inners( string $html, string $tag_name ): array {
	$processor = wp_mem_html_processor( $html );
	if ( ! $processor instanceof WP_HTML_Processor ) {
		return array();
	}

	$wanted = strtoupper( $tag_name );
	$inners = array();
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
			$inner .= $processor->serialize_token();
		}
		if ( wp_mem_html_processor_aborted( $processor ) ) {
			return array();
		}
	}

	if ( wp_mem_html_processor_aborted( $processor ) ) {
		return array();
	}

	return $inners;
}

function wp_mem_html_unwrap_single( string $html, array $tag_names ): ?array {
	$processor = wp_mem_html_processor( $html );
	if ( ! $processor instanceof WP_HTML_Processor ) {
		return null;
	}

	$wanted = array();
	foreach ( $tag_names as $tag_name ) {
		$wanted[ strtoupper( (string) $tag_name ) ] = true;
	}

	$prefix   = '';
	$seen_tag = false;
	$open_tag = '';
	$inner    = '';
	$depth    = 0;
	$suffix   = '';
	$closed   = false;

	while ( $processor->next_token() ) {
		$type = $processor->get_token_type();
		if ( ! $seen_tag ) {
			if ( '#text' === $type ) {
				$text = $processor->get_modifiable_text();
				if ( '' !== trim( $text ) ) {
					return null;
				}
				$prefix .= $processor->serialize_token();
				continue;
			}
			if ( '#tag' !== $type || $processor->is_tag_closer() || ! isset( $wanted[ strtoupper( (string) $processor->get_tag() ) ] ) ) {
				return null;
			}
			$seen_tag = true;
			$open_tag = strtoupper( (string) $processor->get_tag() );
			$depth    = 1;
			$prefix  .= $processor->serialize_token();
			continue;
		}

		if ( $closed ) {
			if ( '#text' === $type && '' === trim( $processor->get_modifiable_text() ) ) {
				$suffix .= $processor->serialize_token();
				continue;
			}
			return null;
		}

		if ( '#tag' === $type && wp_mem_html_tag_is( $processor->get_tag(), $open_tag ) ) {
			if ( $processor->is_tag_closer() ) {
				--$depth;
				if ( 0 === $depth ) {
					$closed  = true;
					$suffix .= $processor->serialize_token();
					continue;
				}
			} else {
				++$depth;
			}
		}
		$inner .= $processor->serialize_token();
	}

	if ( wp_mem_html_processor_aborted( $processor ) || ! $seen_tag || ! $closed ) {
		return null;
	}

	return array(
		'prefix' => $prefix,
		'inner'  => $inner,
		'suffix' => $suffix,
	);
}

function wp_mem_html_insert_after_first_tag( string $html, string $tag_name, string $insertion ): string {
	$processor = wp_mem_html_processor( $html );
	if ( ! $processor instanceof WP_HTML_Processor ) {
		return $insertion . $html;
	}

	$out      = '';
	$inserted = false;
	while ( $processor->next_token() ) {
		$out .= $processor->serialize_token();
		if ( ! $inserted && '#tag' === $processor->get_token_type() && ! $processor->is_tag_closer() && wp_mem_html_tag_is( $processor->get_tag(), $tag_name ) ) {
			$out     .= $insertion;
			$inserted = true;
		}
	}

	if ( wp_mem_html_processor_aborted( $processor ) ) {
		return $html;
	}

	return $inserted ? $out : $insertion . $html;
}

function wp_mem_html_replace_first_element( string $html, string $tag_name, string $replacement ): string {
	$processor = wp_mem_html_processor( $html );
	if ( ! $processor instanceof WP_HTML_Processor ) {
		return $html;
	}

	$out      = '';
	$skipping = 0;
	$replaced = false;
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
		$out .= $processor->serialize_token();
	}

	if ( wp_mem_html_processor_aborted( $processor ) ) {
		return $html;
	}

	return $replaced ? $out : $html;
}

function wp_mem_html_replace_first_inner_html( string $html, string $tag_name, string $inner_html ): string {
	$processor = wp_mem_html_processor( $html );
	if ( ! $processor instanceof WP_HTML_Processor ) {
		return $html;
	}

	$out      = '';
	$depth    = 0;
	$replaced = false;
	while ( $processor->next_token() ) {
		$type = $processor->get_token_type();
		if ( $depth > 0 ) {
			if ( '#tag' === $type && wp_mem_html_tag_is( $processor->get_tag(), $tag_name ) ) {
				if ( $processor->is_tag_closer() ) {
					--$depth;
					if ( 0 === $depth ) {
						$out .= $processor->serialize_token();
					}
				} else {
					++$depth;
				}
			}
			continue;
		}
		$out .= $processor->serialize_token();
		if ( ! $replaced && '#tag' === $type && ! $processor->is_tag_closer() && wp_mem_html_tag_is( $processor->get_tag(), $tag_name ) ) {
			$out     .= $inner_html;
			$depth    = 1;
			$replaced = true;
		}
	}

	if ( wp_mem_html_processor_aborted( $processor ) ) {
		return $html;
	}

	return $replaced ? $out : $html;
}

function wp_mem_html_remove_empty_elements( string $html, string $tag_name ): string {
	$processor = wp_mem_html_processor( $html );
	if ( ! $processor instanceof WP_HTML_Processor ) {
		return $html;
	}

	$out    = '';
	$buffer = '';
	$depth  = 0;
	while ( $processor->next_token() ) {
		$type  = $processor->get_token_type();
		$token = $processor->serialize_token();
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
	if ( wp_mem_html_processor_aborted( $processor ) ) {
		return $html;
	}
	if ( '' !== $buffer ) {
		$out .= $buffer;
	}

	return $out;
}

function wp_mem_html_count_tags( string $html, string $tag_name, bool $closers = false ): int {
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
	$processor = new WP_HTML_Tag_Processor( $html );
	while ( $processor->next_tag() ) {
		$names = $processor->get_attribute_names_with_prefix( 'on' );
		if ( ! is_array( $names ) || array() !== $names ) {
			return true;
		}
	}

	return false;
}

function wp_mem_html_url_is_unsafe( string $url ): bool {
	return wp_kses_bad_protocol( $url, wp_allowed_protocols() ) !== $url;
}

function wp_mem_html_has_unsafe_url_attribute( string $html ): bool {
	$attrs     = array( 'href', 'src', 'action', 'formaction', 'data', 'xlink:href' );
	$processor = new WP_HTML_Tag_Processor( $html );
	while ( $processor->next_tag() ) {
		foreach ( $attrs as $attr ) {
			$value = $processor->get_attribute( $attr );
			if ( is_string( $value ) && wp_mem_html_url_is_unsafe( $value ) ) {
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
	$processor = new WP_HTML_Tag_Processor( $html );
	while ( $processor->next_tag( 'A' ) ) {
		$target = $processor->get_attribute( 'target' );
		if ( is_string( $target ) && '_blank' === strtolower( trim( $target ) ) ) {
			$processor->set_attribute( 'rel', 'noopener noreferrer' );
		}
	}

	return $processor->get_updated_html();
}
