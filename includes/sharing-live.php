<?php
/**
 * Structured live text editing sessions for saved pages.
 *
 * Preserves inline formatting and structured block wrappers while keeping
 * unsupported blocks untouched and explained in the snapshot.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Allowed inline formatting HTML tags mapped to human-readable format names.
 *
 * Only already-persisted server tags in this allowlist are preserved around
 * plain-text live edits. Client input is always escaped as literal text.
 *
 * @return array<string, string>
 */
function wp_mem_live_inline_format_labels() {
	return array(
		'strong' => 'bold',
		'b'      => 'bold',
		'em'     => 'italic',
		'i'      => 'italic',
		'a'      => 'link',
		'code'   => 'code',
		's'      => 'strikethrough',
		'del'    => 'strikethrough',
		'ins'    => 'inserted',
		'u'      => 'underline',
		'sub'    => 'subscript',
		'sup'    => 'superscript',
		'mark'   => 'highlight',
		'kbd'    => 'keyboard',
		'small'  => 'small',
		'abbr'   => 'abbreviation',
		'cite'   => 'citation',
		'q'      => 'quote',
		'span'   => 'styled text',
		'time'   => 'date',
	);
}

/**
 * Split a UTF-8 string into an array of Unicode code points.
 *
 * @param string $text Input text.
 * @return array<int, string>
 */
function wp_mem_live_chars( $text ) {
	$text = (string) $text;
	if ( '' === $text ) {
		return array();
	}
	$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
	return is_array( $chars ) ? $chars : array();
}

/**
 * Escape literal user text for inline HTML without allowing markup or shortcodes.
 *
 * @param string $text             Plain user text.
 * @param bool   $convert_newlines Whether to serialize line breaks as <br>.
 * @return string
 */
function wp_mem_live_escape_text( $text, $convert_newlines = true ) {
	$normalized = str_replace( array( "\r\n", "\r" ), "\n", (string) $text );
	$escaped    = htmlspecialchars( $normalized, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	$escaped    = str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), $escaped );
	if ( $convert_newlines ) {
		$escaped = str_replace( "\n", '<br>', $escaped );
	}
	return $escaped;
}

/**
 * Locate the closing '>' of an HTML tag starting at $start, respecting quoted attributes.
 *
 * @param string $html  HTML fragment.
 * @param int    $start Byte index of '<'.
 * @return int Byte index of '>', or -1 if malformed.
 */
function wp_mem_live_scan_tag_end( $html, $start ) {
	$len   = strlen( $html );
	$quote = '';
	for ( $i = $start + 1; $i < $len; ++$i ) {
		$ch = $html[ $i ];
		if ( '' !== $quote ) {
			if ( $ch === $quote ) {
				$quote = '';
			}
			continue;
		}
		if ( '"' === $ch || "'" === $ch ) {
			$quote = $ch;
			continue;
		}
		if ( '<' === $ch ) {
			return -1;
		}
		if ( '>' === $ch ) {
			return $i;
		}
	}
	return -1;
}

/**
 * Parse an inline HTML fragment into decoded plain text and well-formed formatting spans.
 *
 * Rejects comments, malformed tags, unbalanced nesting, and non-inline elements
 * (such as inline <img> or <svg>) so those blocks fail closed as unsupported.
 *
 * @param string $html Inline HTML fragment.
 * @return array<string, mixed>
 */
function wp_mem_live_parse_inline_html( $html ) {
	$html          = (string) $html;
	$format_labels = wp_mem_live_inline_format_labels();
	$text          = '';
	$char_offset   = 0;
	$stack         = array();
	$spans         = array();
	$formats       = array();
	$order         = 0;
	$pos           = 0;
	$len           = strlen( $html );

	while ( $pos < $len ) {
		$lt = strpos( $html, '<', $pos );
		if ( false === $lt ) {
			$decoded      = html_entity_decode( substr( $html, $pos ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$decoded      = str_replace( array( "\r\n", "\r" ), "\n", $decoded );
			$text        .= $decoded;
			$char_offset += count( wp_mem_live_chars( $decoded ) );
			break;
		}
		if ( $lt > $pos ) {
			$decoded      = html_entity_decode( substr( $html, $pos, $lt - $pos ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$decoded      = str_replace( array( "\r\n", "\r" ), "\n", $decoded );
			$text        .= $decoded;
			$char_offset += count( wp_mem_live_chars( $decoded ) );
		}
		if ( 0 === substr_compare( $html, '<!--', $lt, 4 ) ) {
			return array(
				'supported' => false,
				'reason'    => __( 'Contains inline HTML comments. Open the block editor to edit it.', 'wp-mem' ),
			);
		}
		$gt = wp_mem_live_scan_tag_end( $html, $lt );
		if ( $gt < 0 ) {
			return array(
				'supported' => false,
				'reason'    => __( 'Contains malformed inline markup. Open the block editor to edit it.', 'wp-mem' ),
			);
		}
		$raw_tag = substr( $html, $lt, $gt - $lt + 1 );
		$pos     = $gt + 1;

		if ( preg_match( '/^<\/([a-zA-Z][a-zA-Z0-9]*)\s*>$/D', $raw_tag, $close_m ) ) {
			$close_tag = strtolower( $close_m[1] );
			if ( empty( $stack ) || $stack[ count( $stack ) - 1 ]['tag'] !== $close_tag ) {
				return array(
					'supported' => false,
					'reason'    => __( 'Contains unbalanced inline markup. Open the block editor to edit it.', 'wp-mem' ),
				);
			}
			$opened             = array_pop( $stack );
			$opened['end']      = $char_offset;
			$opened['closeTag'] = $raw_tag;
			if ( $opened['end'] > $opened['start'] ) {
				$spans[] = $opened;
				if ( isset( $format_labels[ $opened['tag'] ] ) ) {
					$formats[ $format_labels[ $opened['tag'] ] ] = true;
				}
			}
			continue;
		}

		if ( ! preg_match( '/^<([a-zA-Z][a-zA-Z0-9]*)((?:\s[\s\S]*?)?)(\/?)>$/D', $raw_tag, $open_m ) ) {
			return array(
				'supported' => false,
				'reason'    => __( 'Contains unsupported inline markup. Open the block editor to edit it.', 'wp-mem' ),
			);
		}
		$tag          = strtolower( $open_m[1] );
		$self_closing = '/' === $open_m[3];
		if ( 'br' === $tag ) {
			$text        .= "\n";
			$char_offset += 1;
			continue;
		}
		if ( $self_closing || ! isset( $format_labels[ $tag ] ) ) {
			return array(
				'supported' => false,
				'reason'    => sprintf(
					/* translators: %s: HTML tag name. */
					__( 'Contains unsupported inline <%s> markup. Open the block editor to edit it.', 'wp-mem' ),
					$tag
				),
			);
		}
		$stack[] = array(
			'tag'      => $tag,
			'openTag'  => $raw_tag,
			'closeTag' => '</' . $open_m[1] . '>',
			'start'    => $char_offset,
			'end'      => $char_offset,
			'order'    => $order++,
		);
	}

	if ( ! empty( $stack ) ) {
		return array(
			'supported' => false,
			'reason'    => __( 'Contains unclosed inline markup. Open the block editor to edit it.', 'wp-mem' ),
		);
	}

	usort( $spans, static fn( $a, $b ) => $a['order'] <=> $b['order'] );

	return array(
		'supported' => true,
		'text'      => $text,
		'spans'     => $spans,
		'formats'   => array_keys( $formats ),
	);
}

/**
 * Compute code-point prefix/suffix trimmed edit between two short strings.
 *
 * @param string $before      Previous text slice.
 * @param string $after       Updated text slice.
 * @param int    $base_offset Code-point offset of $before in the full string.
 * @return array<int, array{index: int, length: int, text: string}>
 */
function wp_mem_live_trim_char_diff( $before, $after, $base_offset ) {
	if ( $before === $after ) {
		return array();
	}
	$a     = wp_mem_live_chars( $before );
	$b     = wp_mem_live_chars( $after );
	$a_len = count( $a );
	$b_len = count( $b );
	$start = 0;
	$end   = 0;

	while ( $start < $a_len && $start < $b_len && $a[ $start ] === $b[ $start ] ) {
		++$start;
	}
	$limit = min( $a_len, $b_len ) - $start;
	while ( $end < $limit && $a[ $a_len - 1 - $end ] === $b[ $b_len - 1 - $end ] ) {
		++$end;
	}

	$del_len = $a_len - $start - $end;
	$ins_str = implode( '', array_slice( $b, $start, $b_len - $start - $end ) );
	if ( 0 === $del_len && '' === $ins_str ) {
		return array();
	}
	return array(
		array(
			'index'  => $base_offset + $start,
			'length' => $del_len,
			'text'   => $ins_str,
		),
	);
}

/**
 * Compute minimal token-aware text edits in UTF-8 code-point coordinates.
 *
 * @param string $before Previous decoded text.
 * @param string $after  Updated decoded text.
 * @return array<int, array{index: int, length: int, text: string}>
 */
function wp_mem_live_diff_text( $before, $after ) {
	$before = str_replace( array( "\r\n", "\r" ), "\n", (string) $before );
	$after  = str_replace( array( "\r\n", "\r" ), "\n", (string) $after );
	if ( $before === $after ) {
		return array();
	}

	$a     = wp_mem_live_chars( $before );
	$b     = wp_mem_live_chars( $after );
	$a_len = count( $a );
	$b_len = count( $b );
	$pre   = 0;
	$suf   = 0;

	while ( $pre < $a_len && $pre < $b_len && $a[ $pre ] === $b[ $pre ] ) {
		++$pre;
	}
	$limit = min( $a_len, $b_len ) - $pre;
	while ( $suf < $limit && $a[ $a_len - 1 - $suf ] === $b[ $b_len - 1 - $suf ] ) {
		++$suf;
	}

	$a_mid_chars = array_slice( $a, $pre, $a_len - $pre - $suf );
	$b_mid_chars = array_slice( $b, $pre, $b_len - $pre - $suf );
	$a_mid       = implode( '', $a_mid_chars );
	$b_mid       = implode( '', $b_mid_chars );

	if ( '' === $a_mid ) {
		return array(
			array(
				'index'  => $pre,
				'length' => 0,
				'text'   => $b_mid,
			),
		);
	}
	if ( '' === $b_mid ) {
		return array(
			array(
				'index'  => $pre,
				'length' => count( $a_mid_chars ),
				'text'   => '',
			),
		);
	}

	preg_match_all( '/[\p{L}\p{N}]+|\s+|[^\p{L}\p{N}\s]/u', $a_mid, $a_matches );
	preg_match_all( '/[\p{L}\p{N}]+|\s+|[^\p{L}\p{N}\s]/u', $b_mid, $b_matches );
	$a_raw = $a_matches[0] ?? array();
	$b_raw = $b_matches[0] ?? array();
	$m     = count( $a_raw );
	$n     = count( $b_raw );

	if ( $m * $n > 160000 ) {
		return array(
			array(
				'index'  => $pre,
				'length' => count( $a_mid_chars ),
				'text'   => $b_mid,
			),
		);
	}

	$a_offsets = array();
	$cursor    = $pre;
	for ( $i = 0; $i < $m; ++$i ) {
		$a_offsets[ $i ] = $cursor;
		$cursor         += count( wp_mem_live_chars( $a_raw[ $i ] ) );
	}
	$a_end_offset = $cursor;

	$dp = array_fill( 0, $m + 1, array_fill( 0, $n + 1, 0 ) );
	for ( $i = $m - 1; $i >= 0; --$i ) {
		for ( $j = $n - 1; $j >= 0; --$j ) {
			if ( $a_raw[ $i ] === $b_raw[ $j ] ) {
				$dp[ $i ][ $j ] = $dp[ $i + 1 ][ $j + 1 ] + 1;
			} else {
				$dp[ $i ][ $j ] = max( $dp[ $i + 1 ][ $j ], $dp[ $i ][ $j + 1 ] );
			}
		}
	}

	$ops = array();
	$i   = 0;
	$j   = 0;
	while ( $i < $m || $j < $n ) {
		if ( $i < $m && $j < $n && $a_raw[ $i ] === $b_raw[ $j ] ) {
			++$i;
			++$j;
			continue;
		}
		$start_i = $i;
		$start_j = $j;
		while ( $i < $m || $j < $n ) {
			if ( $i < $m && $j < $n && $a_raw[ $i ] === $b_raw[ $j ] ) {
				break;
			}
			if ( $i < $m && ( $j === $n || $dp[ $i + 1 ][ $j ] >= $dp[ $i ][ $j + 1 ] ) ) {
				++$i;
			} else {
				++$j;
			}
		}
		$chunk_offset = $start_i < $m ? $a_offsets[ $start_i ] : $a_end_offset;
		$removed      = implode( '', array_slice( $a_raw, $start_i, $i - $start_i ) );
		$inserted     = implode( '', array_slice( $b_raw, $start_j, $j - $start_j ) );
		foreach ( wp_mem_live_trim_char_diff( $removed, $inserted, $chunk_offset ) as $piece ) {
			$ops[] = $piece;
		}
	}

	return $ops;
}

/**
 * Transform inline formatting spans for one code-point edit operation.
 *
 * @param array<int, array<string, mixed>> $spans         Current spans.
 * @param array<int, string>               $current_chars Current text as code-point array.
 * @param array{index: int, length: int, text: string} $edit Edit in current code-point coordinates.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_live_transform_spans( $spans, $current_chars, $edit ) {
	$op_start  = $edit['index'];
	$del_len   = $edit['length'];
	$op_end    = $op_start + $del_len;
	$ins_text  = $edit['text'];
	$ins_len   = count( wp_mem_live_chars( $ins_text ) );
	$delta     = $ins_len - $del_len;

	$prev_char       = ( $op_start > 0 && isset( $current_chars[ $op_start - 1 ] ) ) ? $current_chars[ $op_start - 1 ] : '';
	$can_extend_word = 0 === $del_len
		&& '' !== $prev_char
		&& 1 === preg_match( '/[\p{L}\p{N}_]/u', $prev_char )
		&& '' !== $ins_text
		&& 1 === preg_match( '/^[\p{L}\p{N}_-]+$/u', $ins_text );

	$next_spans      = array();
	$parent_extended = array();

	foreach ( $spans as $idx => $span ) {
		$s               = $span['start'];
		$e               = $span['end'];
		$next_start      = $s;
		$next_end        = $e;
		$extended_at_end = false;

		if ( 0 === $del_len ) {
			if ( $op_start <= $s ) {
				$next_start = $s + $ins_len;
				$next_end   = $e + $ins_len;
			} elseif ( $op_start > $s && $op_start < $e ) {
				$next_end = $e + $ins_len;
			} elseif ( $op_start === $e ) {
				$blocked_by_outer = false;
				foreach ( $parent_extended as $outer_idx => $did_extend ) {
					$outer = $spans[ $outer_idx ];
					if ( $outer['start'] <= $s && $outer['end'] === $e && ! $did_extend ) {
						$blocked_by_outer = true;
						break;
					}
				}
				if ( ! $blocked_by_outer && $can_extend_word && 'a' !== $span['tag'] ) {
					$next_end        = $e + $ins_len;
					$extended_at_end = true;
				}
			}
		} elseif ( $op_end <= $s ) {
			$next_start = $s + $delta;
			$next_end   = $e + $delta;
		} elseif ( $op_start >= $e ) {
			// Strictly after span.
		} elseif ( $op_start >= $s && $op_end <= $e ) {
			$next_start = $s;
			$next_end   = $e + $delta;
		} elseif ( $op_start <= $s && $op_end >= $e ) {
			$next_start = $op_start + $ins_len;
			$next_end   = $next_start;
		} elseif ( $op_start < $s && $op_end > $s && $op_end < $e ) {
			$next_start = $op_start + $ins_len;
			$next_end   = $e + $delta;
		} elseif ( $op_start > $s && $op_start < $e && $op_end > $e ) {
			$next_start = $s;
			$next_end   = $op_start;
		}

		$parent_extended[ $idx ] = $extended_at_end;
		if ( $next_end > $next_start ) {
			$span['start'] = $next_start;
			$span['end']   = $next_end;
			$next_spans[]  = $span;
		}
	}

	return $next_spans;
}

/**
 * Serialize plain text code points and well-formed inline spans back to HTML.
 *
 * @param array<int, string>               $chars            Code-point array of updated text.
 * @param array<int, array<string, mixed>> $spans            Transformed spans.
 * @param bool                             $convert_newlines Whether to render \n as <br>.
 * @return string
 */
function wp_mem_live_serialize_inline_spans( $chars, $spans, $convert_newlines = true ) {
	$total = count( $chars );
	$clean = array();
	foreach ( $spans as $span ) {
		$s = max( 0, min( $total, (int) $span['start'] ) );
		$e = max( 0, min( $total, (int) $span['end'] ) );
		if ( $e > $s ) {
			$span['start'] = $s;
			$span['end']   = $e;
			$clean[]       = $span;
		}
	}

	usort(
		$clean,
		static function ( $a, $b ) {
			if ( $a['start'] !== $b['start'] ) {
				return $a['start'] <=> $b['start'];
			}
			if ( $a['end'] !== $b['end'] ) {
				return $b['end'] <=> $a['end'];
			}
			return $a['order'] <=> $b['order'];
		}
	);

	// Build a strictly nested tree using array indices to avoid reference cycles.
	$nodes = array(
		array(
			'start'    => 0,
			'end'      => $total,
			'openTag'  => '',
			'closeTag' => '',
			'children' => array(),
		),
	);
	$stack = array( 0 );

	foreach ( $clean as $span ) {
		while ( count( $stack ) > 1 && $nodes[ $stack[ count( $stack ) - 1 ] ]['end'] <= $span['start'] ) {
			array_pop( $stack );
		}
		$parent_idx  = $stack[ count( $stack ) - 1 ];
		$clamped_end = min( $span['end'], $nodes[ $parent_idx ]['end'] );
		if ( $clamped_end <= $span['start'] ) {
			continue;
		}
		$node_idx                     = count( $nodes );
		$nodes[ $node_idx ]           = array(
			'start'    => $span['start'],
			'end'      => $clamped_end,
			'openTag'  => $span['openTag'],
			'closeTag' => $span['closeTag'],
			'children' => array(),
		);
		$nodes[ $parent_idx ]['children'][] = $node_idx;
		$stack[]                            = $node_idx;
	}

	$render = static function ( $node_idx ) use ( &$render, &$nodes, &$chars, $convert_newlines ) {
		$node   = $nodes[ $node_idx ];
		$out    = '';
		$cursor = $node['start'];
		foreach ( $node['children'] as $child_idx ) {
			$child = $nodes[ $child_idx ];
			if ( $child['start'] > $cursor ) {
				$slice = implode( '', array_slice( $chars, $cursor, $child['start'] - $cursor ) );
				$out  .= wp_mem_live_escape_text( $slice, $convert_newlines );
			}
			$out   .= $child['openTag'] . $render( $child_idx ) . $child['closeTag'];
			$cursor = $child['end'];
		}
		if ( $node['end'] > $cursor ) {
			$slice = implode( '', array_slice( $chars, $cursor, $node['end'] - $cursor ) );
			$out  .= wp_mem_live_escape_text( $slice, $convert_newlines );
		}
		return $out;
	};

	return $render( 0 );
}

/**
 * Project a plain-text update onto a parsed inline HTML block without dropping formatting.
 *
 * @param array<string, mixed> $parsed           Result of wp_mem_live_parse_inline_html().
 * @param string               $next_text        Updated plain text from the client.
 * @param bool                 $convert_newlines Whether to serialize line breaks as <br>.
 * @return string Updated inline HTML fragment.
 */
function wp_mem_live_apply_inline_text( $parsed, $next_text, $convert_newlines = true ) {
	$next_text = str_replace( array( "\r\n", "\r" ), "\n", (string) $next_text );
	$ops       = wp_mem_live_diff_text( $parsed['text'], $next_text );
	$chars     = wp_mem_live_chars( $parsed['text'] );
	$spans     = $parsed['spans'];
	$shift     = 0;

	foreach ( $ops as $op ) {
		$idx       = $op['index'] + $shift;
		$del_len   = $op['length'];
		$ins_chars = wp_mem_live_chars( $op['text'] );
		$spans     = wp_mem_live_transform_spans(
			$spans,
			$chars,
			array(
				'index'  => $idx,
				'length' => $del_len,
				'text'   => $op['text'],
			)
		);
		array_splice( $chars, $idx, $del_len, $ins_chars );
		$shift += count( $ins_chars ) - $del_len;
	}

	return wp_mem_live_serialize_inline_spans( $chars, $spans, $convert_newlines );
}

/**
 * Describe an unsupported block with a clear human-readable label and reason.
 *
 * @param array<string, mixed> $block     Parsed block array.
 * @param int                  $top_index Zero-based top-level block index.
 * @param string               $reason    Optional override reason.
 * @param string               $label     Optional override label.
 * @return array{index: int, blockName: string, label: string, reason: string}
 */
function wp_mem_live_describe_unsupported_block( $block, $top_index, $reason = '', $label = '' ) {
	$name = is_string( $block['blockName'] ?? null ) && '' !== $block['blockName']
		? $block['blockName']
		: 'core/freeform';

	$catalog = array(
		'core/image'       => array( 'Image', __( 'Media blocks stay unchanged here. Open the block editor to edit them.', 'wp-mem' ) ),
		'core/gallery'     => array( 'Gallery', __( 'Media galleries stay unchanged here. Open the block editor to edit them.', 'wp-mem' ) ),
		'core/video'       => array( 'Video', __( 'Media blocks stay unchanged here. Open the block editor to edit them.', 'wp-mem' ) ),
		'core/audio'       => array( 'Audio', __( 'Media blocks stay unchanged here. Open the block editor to edit them.', 'wp-mem' ) ),
		'core/file'        => array( 'File attachment', __( 'File attachments stay unchanged here. Open the block editor to edit them.', 'wp-mem' ) ),
		'core/embed'       => array( 'Embed', __( 'Embedded content stays unchanged here. Open the block editor to edit it.', 'wp-mem' ) ),
		'core/table'       => array( 'Table', __( 'Tables stay unchanged here so rows and columns remain intact. Open the block editor to edit them.', 'wp-mem' ) ),
		'core/separator'   => array( 'Divider', __( 'Dividers have no editable text and stay unchanged here.', 'wp-mem' ) ),
		'core/spacer'      => array( 'Spacer', __( 'Spacers have no editable text and stay unchanged here.', 'wp-mem' ) ),
		'core/html'        => array( 'Custom HTML', __( 'Raw HTML blocks stay unchanged here. Open the block editor to edit them.', 'wp-mem' ) ),
		'core/shortcode'   => array( 'Shortcode', __( 'Shortcode blocks stay unchanged here. Open the block editor to edit them.', 'wp-mem' ) ),
		'core/buttons'     => array( 'Buttons', __( 'Button blocks stay unchanged here. Open the block editor to edit them.', 'wp-mem' ) ),
		'core/navigation'  => array( 'Page link', __( 'Standalone page link blocks stay unchanged here. Open the block editor to edit them.', 'wp-mem' ) ),
		'wp-mem/database'  => array( 'Embedded database', __( 'Embedded databases stay unchanged here. Edit records directly in the database view.', 'wp-mem' ) ),
		'wp-mem/backlinks' => array( 'Backlinks', __( 'Backlinks update automatically and stay unchanged here.', 'wp-mem' ) ),
		'core/freeform'    => array( 'Classic HTML', __( 'Unstructured HTML blocks stay unchanged here. Open the block editor to edit them.', 'wp-mem' ) ),
	);

	if ( isset( $catalog[ $name ] ) ) {
		$default_label  = $catalog[ $name ][0];
		$default_reason = $catalog[ $name ][1];
	} else {
		$short          = preg_replace( '~^(?:core|wp-mem)/~', '', $name );
		$default_label  = ucfirst( str_replace( array( '-', '_' ), ' ', (string) $short ) );
		$default_reason = __( 'This block type stays unchanged here. Open the block editor to edit it.', 'wp-mem' );
	}

	return array(
		'index'     => $top_index,
		'blockName' => $name,
		'label'     => '' !== $label ? $label : $default_label,
		'reason'    => '' !== $reason ? $reason : $default_reason,
	);
}

/**
 * Rebuild a parsed block's innerHTML by concatenating string chunks of innerContent.
 *
 * @param array<string, mixed> $block Block passed by reference.
 * @return void
 */
function wp_mem_live_rebuild_inner_html( &$block ) {
	$html = '';
	foreach ( (array) ( $block['innerContent'] ?? array() ) as $chunk ) {
		if ( is_string( $chunk ) ) {
			$html .= $chunk;
		}
	}
	$block['innerHTML'] = $html;
}

/**
 * Allocate a strictly unique block slot identifier.
 *
 * @param string              $candidate Proposed ID.
 * @param array<string, bool> $seen_ids  Allocated ID map.
 * @return string
 */
function wp_mem_live_allocate_id( $candidate, &$seen_ids ) {
	$id = (string) $candidate;
	if ( ! isset( $seen_ids[ $id ] ) ) {
		$seen_ids[ $id ] = true;
		return $id;
	}
	$suffix = 2;
	while ( isset( $seen_ids[ $id . '-' . $suffix ] ) ) {
		++$suffix;
	}
	$unique              = $id . '-' . $suffix;
	$seen_ids[ $unique ] = true;
	return $unique;
}

/**
 * Walk a parsed Gutenberg block recursively, collecting editable text rows and
 * unsupported block explanations, and applying any targeted live text updates.
 *
 * @param array<string, mixed>             $block        Block passed by reference.
 * @param int                              $top_index    Top-level block index.
 * @param string                           $base_key     Stable key prefix for this block.
 * @param string                           $label_prefix Contextual label prefix (e.g. 'Quote').
 * @param int                              $list_depth   Nesting depth inside lists.
 * @param array<int, array<string, mixed>> $rows         Output editable rows.
 * @param array<int, array<string, mixed>> $unsupported  Output unsupported blocks.
 * @param array<string, string>            $changes      Remaining client updates (consumed by unset).
 * @param array<string, bool>              $seen_ids     Unique ID tracker.
 * @return void
 */
function wp_mem_live_walk_block(
	&$block,
	$top_index,
	$base_key,
	$label_prefix,
	$list_depth,
	&$rows,
	&$unsupported,
	&$changes,
	&$seen_ids
) {
	$name       = is_string( $block['blockName'] ?? null ) ? $block['blockName'] : '';
	$inner_html = (string) ( $block['innerHTML'] ?? '' );
	$has_inner  = ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] );

	if ( '' === $name && '' === trim( $inner_html ) ) {
		return;
	}

	$make_label = static function ( $label ) use ( $label_prefix ) {
		return '' !== $label_prefix ? $label_prefix . ' · ' . $label : $label;
	};

	// 1. Paragraphs and headings (plain or inline-formatted).
	if ( in_array( $name, array( 'core/paragraph', 'core/heading' ), true ) && ! $has_inner ) {
		if ( preg_match( '~^(\s*<(p|h[1-6])(?:\s[^>]*)?>)(.*)(</\2>\s*)$~isD', $inner_html, $parts ) ) {
			$kind   = strtolower( $parts[2] );
			$label  = 'p' === $kind ? 'Paragraph' : 'Heading ' . substr( $kind, 1 );
			$parsed = wp_mem_live_parse_inline_html( $parts[3] );
			if ( ! $parsed['supported'] ) {
				$unsupported[] = wp_mem_live_describe_unsupported_block( $block, $top_index, $parsed['reason'], $make_label( $label ) );
				return;
			}
			$id   = wp_mem_live_allocate_id( $base_key, $seen_ids );
			$text = $parsed['text'];
			if ( isset( $changes[ $id ] ) ) {
				$updated_inner = wp_mem_live_apply_inline_text( $parsed, $changes[ $id ], true );
				$block['innerHTML']    = $parts[1] . $updated_inner . $parts[4];
				$block['innerContent'] = array( $block['innerHTML'] );
				$parsed                = wp_mem_live_parse_inline_html( $updated_inner );
				$text                  = $parsed['supported'] ? $parsed['text'] : str_replace( array( "\r\n", "\r" ), "\n", $changes[ $id ] );
				unset( $changes[ $id ] );
			}
			$rows[] = array(
				'id'        => $id,
				'index'     => $top_index,
				'kind'      => $kind,
				'blockName' => $name,
				'label'     => $make_label( $label ),
				'text'      => $text,
				'formatted' => ! empty( $parsed['formats'] ),
				'formats'   => $parsed['formats'] ?? array(),
			);
			return;
		}
		$unsupported[] = wp_mem_live_describe_unsupported_block( $block, $top_index );
		return;
	}

	// 2. Lists (modern core/list-item innerBlocks including nested lists, plus legacy <ul>/<ol> lists).
	if ( 'core/list' === $name ) {
		$ordered     = ! empty( $block['attrs']['ordered'] ) || 1 === preg_match( '/^\s*<ol\b/i', $inner_html );
		$item_prefix = $ordered ? 'Numbered list item ' : 'List item ';

		if ( $has_inner ) {
			$item_num = 0;
			foreach ( $block['innerBlocks'] as $ci => &$child ) {
				if ( 'core/list-item' !== ( $child['blockName'] ?? '' ) ) {
					$child_base = ! empty( $child['attrs']['wpMemBlockId'] )
						? (string) $child['attrs']['wpMemBlockId']
						: "{$base_key}/inner-{$ci}";
					wp_mem_live_walk_block( $child, $top_index, $child_base, $label_prefix, $list_depth, $rows, $unsupported, $changes, $seen_ids );
					continue;
				}
				++$item_num;
				$item_base  = ! empty( $child['attrs']['wpMemBlockId'] )
					? (string) $child['attrs']['wpMemBlockId']
					: "{$base_key}/item-{$ci}";
				$item_label = $make_label( $item_prefix . $item_num . ( $list_depth > 0 ? ' (nested)' : '' ) );
				$child_has  = ! empty( $child['innerBlocks'] ) && is_array( $child['innerBlocks'] );

				if ( ! $child_has ) {
					$child_html = (string) ( $child['innerHTML'] ?? '' );
					if ( preg_match( '~^(\s*<li(?:\s[^>]*)?>)(.*)(</li>\s*)$~isD', $child_html, $li_m ) ) {
						$parsed = wp_mem_live_parse_inline_html( $li_m[2] );
						if ( ! $parsed['supported'] ) {
							$unsupported[] = wp_mem_live_describe_unsupported_block( $child, $top_index, $parsed['reason'], $item_label );
						} else {
							$id   = wp_mem_live_allocate_id( $item_base, $seen_ids );
							$text = $parsed['text'];
							if ( isset( $changes[ $id ] ) ) {
								$updated_inner         = wp_mem_live_apply_inline_text( $parsed, $changes[ $id ], true );
								$child['innerHTML']    = $li_m[1] . $updated_inner . $li_m[3];
								$child['innerContent'] = array( $child['innerHTML'] );
								$parsed                = wp_mem_live_parse_inline_html( $updated_inner );
								$text                  = $parsed['supported'] ? $parsed['text'] : str_replace( array( "\r\n", "\r" ), "\n", $changes[ $id ] );
								unset( $changes[ $id ] );
							}
							$rows[] = array(
								'id'        => $id,
								'index'     => $top_index,
								'kind'      => 'li',
								'blockName' => 'core/list-item',
								'label'     => $item_label,
								'text'      => $text,
								'formatted' => ! empty( $parsed['formats'] ),
								'formats'   => $parsed['formats'] ?? array(),
							);
						}
					} else {
						$unsupported[] = wp_mem_live_describe_unsupported_block( $child, $top_index, '', $item_label );
					}
				} else {
					// List item with nested sub-list: text lives in innerContent[0] before the nested block placeholder.
					$first_chunk = ( isset( $child['innerContent'][0] ) && is_string( $child['innerContent'][0] ) )
						? $child['innerContent'][0]
						: '';
					if ( preg_match( '~^(\s*<li(?:\s[^>]*)?>)(.*)$~isD', $first_chunk, $li_m ) ) {
						$parsed = wp_mem_live_parse_inline_html( $li_m[2] );
						if ( ! $parsed['supported'] ) {
							$unsupported[] = wp_mem_live_describe_unsupported_block( $child, $top_index, $parsed['reason'], $item_label );
						} else {
							$id   = wp_mem_live_allocate_id( $item_base, $seen_ids );
							$text = $parsed['text'];
							if ( isset( $changes[ $id ] ) ) {
								$updated_inner            = wp_mem_live_apply_inline_text( $parsed, $changes[ $id ], true );
								$child['innerContent'][0] = $li_m[1] . $updated_inner;
								wp_mem_live_rebuild_inner_html( $child );
								$parsed = wp_mem_live_parse_inline_html( $updated_inner );
								$text   = $parsed['supported'] ? $parsed['text'] : str_replace( array( "\r\n", "\r" ), "\n", $changes[ $id ] );
								unset( $changes[ $id ] );
							}
							$rows[] = array(
								'id'        => $id,
								'index'     => $top_index,
								'kind'      => 'li',
								'blockName' => 'core/list-item',
								'label'     => $item_label,
								'text'      => $text,
								'formatted' => ! empty( $parsed['formats'] ),
								'formats'   => $parsed['formats'] ?? array(),
							);
						}
					} else {
						$unsupported[] = wp_mem_live_describe_unsupported_block( $child, $top_index, '', $item_label );
					}

					foreach ( $child['innerBlocks'] as $ni => &$nested ) {
						$nested_base = ! empty( $nested['attrs']['wpMemBlockId'] )
							? (string) $nested['attrs']['wpMemBlockId']
							: "{$item_base}/sub-{$ni}";
						wp_mem_live_walk_block( $nested, $top_index, $nested_base, $label_prefix, $list_depth + 1, $rows, $unsupported, $changes, $seen_ids );
					}
					unset( $nested );
				}
			}
			unset( $child );
			return;
		}

		// Legacy core/list without innerBlocks: <ul><li>...</li></ul>.
		if ( preg_match( '~^(\s*<(ul|ol)(?:\s[^>]*)?>)(.*)(</\2>\s*)$~isD', $inner_html, $list_m ) ) {
			$body = $list_m[3];
			if ( 1 === preg_match( '~<(?:ul|ol)\b~i', $body ) ) {
				$unsupported[] = wp_mem_live_describe_unsupported_block(
					$block,
					$top_index,
					__( 'Nested legacy lists stay unchanged here. Open the block editor to edit them.', 'wp-mem' ),
					$make_label( $ordered ? 'Numbered list' : 'List' )
				);
				return;
			}
			$matched = preg_match_all( '~(<li(?:\s[^>]*)?>)(.*?)(</li>)~is', $body, $li_matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
			if ( $matched > 0 ) {
				$rebuilt    = '';
				$cursor     = 0;
				$any_change = false;
				$valid_body = true;
				$segments   = array();

				foreach ( $li_matches as $ci => $match ) {
					$full_offset = $match[0][1];
					$between     = substr( $body, $cursor, $full_offset - $cursor );
					if ( '' !== trim( $between ) ) {
						$valid_body = false;
						break;
					}
					$segments[] = array(
						'between' => $between,
						'open'    => $match[1][0],
						'inner'   => $match[2][0],
						'close'   => $match[3][0],
					);
					$cursor     = $full_offset + strlen( $match[0][0] );
				}
				$trailing = substr( $body, $cursor );
				if ( ! $valid_body || '' !== trim( $trailing ) ) {
					$unsupported[] = wp_mem_live_describe_unsupported_block( $block, $top_index, '', $make_label( $ordered ? 'Numbered list' : 'List' ) );
					return;
				}

				foreach ( $segments as $ci => $seg ) {
					$item_label = $make_label( $item_prefix . ( $ci + 1 ) );
					$parsed     = wp_mem_live_parse_inline_html( $seg['inner'] );
					if ( ! $parsed['supported'] ) {
						$unsupported[] = wp_mem_live_describe_unsupported_block( $block, $top_index, $parsed['reason'], $item_label );
						$rebuilt      .= $seg['between'] . $seg['open'] . $seg['inner'] . $seg['close'];
						continue;
					}
					$id        = wp_mem_live_allocate_id( "{$base_key}/item-{$ci}", $seen_ids );
					$text      = $parsed['text'];
					$new_inner = $seg['inner'];
					if ( isset( $changes[ $id ] ) ) {
						$new_inner  = wp_mem_live_apply_inline_text( $parsed, $changes[ $id ], true );
						$parsed     = wp_mem_live_parse_inline_html( $new_inner );
						$text       = $parsed['supported'] ? $parsed['text'] : str_replace( array( "\r\n", "\r" ), "\n", $changes[ $id ] );
						$any_change = true;
						unset( $changes[ $id ] );
					}
					$rebuilt .= $seg['between'] . $seg['open'] . $new_inner . $seg['close'];
					$rows[]   = array(
						'id'        => $id,
						'index'     => $top_index,
						'kind'      => 'li',
						'blockName' => 'core/list',
						'label'     => $item_label,
						'text'      => $text,
						'formatted' => ! empty( $parsed['formats'] ),
						'formats'   => $parsed['formats'] ?? array(),
					);
				}
				if ( $any_change ) {
					$block['innerHTML']    = $list_m[1] . $rebuilt . $trailing . $list_m[4];
					$block['innerContent'] = array( $block['innerHTML'] );
				}
				return;
			}
		}

		$unsupported[] = wp_mem_live_describe_unsupported_block( $block, $top_index, '', $make_label( $ordered ? 'Numbered list' : 'List' ) );
		return;
	}

	// 3. wp-mem/checklist (attribute-backed items preserving id, checked state, and inline formatting).
	if ( 'wp-mem/checklist' === $name ) {
		if ( ! isset( $block['attrs']['items'] ) || ! is_array( $block['attrs']['items'] ) ) {
			$unsupported[] = wp_mem_live_describe_unsupported_block( $block, $top_index, '', $make_label( 'Checklist' ) );
			return;
		}
		foreach ( $block['attrs']['items'] as $ci => &$item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$item_label = $make_label( 'Checklist item ' . ( $ci + 1 ) );
			$raw_id     = isset( $item['id'] ) && is_string( $item['id'] )
				? preg_replace( '/[^a-zA-Z0-9_-]/', '', $item['id'] )
				: '';
			$parsed     = wp_mem_live_parse_inline_html( (string) ( $item['text'] ?? '' ) );
			if ( ! $parsed['supported'] ) {
				$unsupported[] = wp_mem_live_describe_unsupported_block( $block, $top_index, $parsed['reason'], $item_label );
				continue;
			}
			$id   = wp_mem_live_allocate_id( '' !== $raw_id ? "{$base_key}/check-{$raw_id}" : "{$base_key}/check-{$ci}", $seen_ids );
			$text = $parsed['text'];
			if ( isset( $changes[ $id ] ) ) {
				$updated_inner = wp_mem_live_apply_inline_text( $parsed, $changes[ $id ], true );
				$item['text']  = $updated_inner;
				$parsed        = wp_mem_live_parse_inline_html( $updated_inner );
				$text          = $parsed['supported'] ? $parsed['text'] : str_replace( array( "\r\n", "\r" ), "\n", $changes[ $id ] );
				unset( $changes[ $id ] );
			}
			$rows[] = array(
				'id'        => $id,
				'index'     => $top_index,
				'kind'      => 'checklist-item',
				'blockName' => 'wp-mem/checklist',
				'label'     => $item_label,
				'text'      => $text,
				'formatted' => ! empty( $parsed['formats'] ),
				'formats'   => $parsed['formats'] ?? array(),
			);
		}
		unset( $item );
		return;
	}

	// 4. core/quote (modern innerBlocks + optional <cite>, or legacy <blockquote><p>...</p><cite>...</cite></blockquote>).
	if ( 'core/quote' === $name ) {
		if ( $has_inner ) {
			$quote_prefix = $make_label( 'Quote' );
			foreach ( $block['innerBlocks'] as $ci => &$child ) {
				$child_base = ! empty( $child['attrs']['wpMemBlockId'] )
					? (string) $child['attrs']['wpMemBlockId']
					: "{$base_key}/inner-{$ci}";
				wp_mem_live_walk_block( $child, $top_index, $child_base, $quote_prefix, $list_depth, $rows, $unsupported, $changes, $seen_ids );
			}
			unset( $child );

			foreach ( $block['innerContent'] as $chunk_idx => $chunk ) {
				if ( ! is_string( $chunk ) || false === stripos( $chunk, '<cite' ) ) {
					continue;
				}
				if ( preg_match( '~(<cite(?:\s[^>]*)?>)(.*?)(</cite>)~is', $chunk, $cite_m ) ) {
					$cite_label = $make_label( 'Quote citation' );
					$parsed     = wp_mem_live_parse_inline_html( $cite_m[2] );
					if ( ! $parsed['supported'] ) {
						$unsupported[] = wp_mem_live_describe_unsupported_block( $block, $top_index, $parsed['reason'], $cite_label );
					} else {
						$id   = wp_mem_live_allocate_id( "{$base_key}/cite", $seen_ids );
						$text = $parsed['text'];
						if ( isset( $changes[ $id ] ) ) {
							$updated_inner                     = wp_mem_live_apply_inline_text( $parsed, $changes[ $id ], true );
							$block['innerContent'][ $chunk_idx ] = preg_replace_callback(
								'~(<cite(?:\s[^>]*)?>)(.*?)(</cite>)~is',
								static fn( $m ) => $m[1] . $updated_inner . $m[3],
								$chunk,
								1
							);
							wp_mem_live_rebuild_inner_html( $block );
							$parsed = wp_mem_live_parse_inline_html( $updated_inner );
							$text   = $parsed['supported'] ? $parsed['text'] : str_replace( array( "\r\n", "\r" ), "\n", $changes[ $id ] );
							unset( $changes[ $id ] );
						}
						$rows[] = array(
							'id'        => $id,
							'index'     => $top_index,
							'kind'      => 'cite',
							'blockName' => 'core/quote',
							'label'     => $cite_label,
							'text'      => $text,
							'formatted' => ! empty( $parsed['formats'] ),
							'formats'   => $parsed['formats'] ?? array(),
						);
					}
					break;
				}
			}
			return;
		}

		// Legacy core/quote without innerBlocks.
		if ( preg_match( '~^(\s*<blockquote(?:\s[^>]*)?>)(.*)(</blockquote>\s*)$~isD', $inner_html, $q_m ) ) {
			$body    = $q_m[2];
			$matched = preg_match_all( '~(<(p|cite)(?:\s[^>]*)?>)(.*?)(</\2>)~is', $body, $parts_m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
			if ( $matched > 0 ) {
				$cursor     = 0;
				$valid      = true;
				$segments   = array();
				foreach ( $parts_m as $m ) {
					$between = substr( $body, $cursor, $m[0][1] - $cursor );
					if ( '' !== trim( $between ) ) {
						$valid = false;
						break;
					}
					$segments[] = array(
						'between' => $between,
						'open'    => $m[1][0],
						'tag'     => strtolower( $m[2][0] ),
						'inner'   => $m[3][0],
						'close'   => $m[4][0],
					);
					$cursor     = $m[0][1] + strlen( $m[0][0] );
				}
				$trailing = substr( $body, $cursor );
				if ( $valid && '' === trim( $trailing ) ) {
					$rebuilt    = '';
					$any_change = false;
					$p_idx      = 0;
					foreach ( $segments as $seg ) {
						$is_cite   = 'cite' === $seg['tag'];
						$seg_label = $make_label( $is_cite ? 'Quote citation' : 'Quote · Paragraph' );
						$parsed    = wp_mem_live_parse_inline_html( $seg['inner'] );
						if ( ! $parsed['supported'] ) {
							$unsupported[] = wp_mem_live_describe_unsupported_block( $block, $top_index, $parsed['reason'], $seg_label );
							$rebuilt      .= $seg['between'] . $seg['open'] . $seg['inner'] . $seg['close'];
							if ( ! $is_cite ) {
								++$p_idx;
							}
							continue;
						}
						$id        = wp_mem_live_allocate_id( $is_cite ? "{$base_key}/cite" : "{$base_key}/p-{$p_idx}", $seen_ids );
						$text      = $parsed['text'];
						$new_inner = $seg['inner'];
						if ( isset( $changes[ $id ] ) ) {
							$new_inner  = wp_mem_live_apply_inline_text( $parsed, $changes[ $id ], true );
							$parsed     = wp_mem_live_parse_inline_html( $new_inner );
							$text       = $parsed['supported'] ? $parsed['text'] : str_replace( array( "\r\n", "\r" ), "\n", $changes[ $id ] );
							$any_change = true;
							unset( $changes[ $id ] );
						}
						$rebuilt .= $seg['between'] . $seg['open'] . $new_inner . $seg['close'];
						$rows[]   = array(
							'id'        => $id,
							'index'     => $top_index,
							'kind'      => $is_cite ? 'cite' : 'p',
							'blockName' => 'core/quote',
							'label'     => $seg_label,
							'text'      => $text,
							'formatted' => ! empty( $parsed['formats'] ),
							'formats'   => $parsed['formats'] ?? array(),
						);
						if ( ! $is_cite ) {
							++$p_idx;
						}
					}
					if ( $any_change ) {
						$block['innerHTML']    = $q_m[1] . $rebuilt . $trailing . $q_m[3];
						$block['innerContent'] = array( $block['innerHTML'] );
					}
					return;
				}
			}
		}
		$unsupported[] = wp_mem_live_describe_unsupported_block( $block, $top_index, '', $make_label( 'Quote' ) );
		return;
	}

	// 5. wp-mem/callout (HTML-backed <p>...</p> or attribute-backed attrs.text, or innerBlocks).
	if ( 'wp-mem/callout' === $name ) {
		if ( $has_inner ) {
			$callout_prefix = $make_label( 'Callout' );
			foreach ( $block['innerBlocks'] as $ci => &$child ) {
				$child_base = ! empty( $child['attrs']['wpMemBlockId'] )
					? (string) $child['attrs']['wpMemBlockId']
					: "{$base_key}/inner-{$ci}";
				wp_mem_live_walk_block( $child, $top_index, $child_base, $callout_prefix, $list_depth, $rows, $unsupported, $changes, $seen_ids );
			}
			unset( $child );
			return;
		}
		$callout_label = $make_label( 'Callout' );
		if ( preg_match( '~^(\s*<p(?:\s[^>]*)?>)(.*)(</p>\s*)$~isD', $inner_html, $c_m ) ) {
			$parsed = wp_mem_live_parse_inline_html( $c_m[2] );
			if ( ! $parsed['supported'] ) {
				$unsupported[] = wp_mem_live_describe_unsupported_block( $block, $top_index, $parsed['reason'], $callout_label );
				return;
			}
			$id   = wp_mem_live_allocate_id( $base_key, $seen_ids );
			$text = $parsed['text'];
			if ( isset( $changes[ $id ] ) ) {
				$updated_inner         = wp_mem_live_apply_inline_text( $parsed, $changes[ $id ], true );
				$block['innerHTML']    = $c_m[1] . $updated_inner . $c_m[3];
				$block['innerContent'] = array( $block['innerHTML'] );
				$parsed                = wp_mem_live_parse_inline_html( $updated_inner );
				$text                  = $parsed['supported'] ? $parsed['text'] : str_replace( array( "\r\n", "\r" ), "\n", $changes[ $id ] );
				unset( $changes[ $id ] );
			}
			$rows[] = array(
				'id'        => $id,
				'index'     => $top_index,
				'kind'      => 'callout',
				'blockName' => 'wp-mem/callout',
				'label'     => $callout_label,
				'text'      => $text,
				'formatted' => ! empty( $parsed['formats'] ),
				'formats'   => $parsed['formats'] ?? array(),
			);
			return;
		}
		if ( '' === trim( $inner_html ) && isset( $block['attrs']['text'] ) && is_string( $block['attrs']['text'] ) ) {
			$parsed = wp_mem_live_parse_inline_html( $block['attrs']['text'] );
			if ( ! $parsed['supported'] ) {
				$unsupported[] = wp_mem_live_describe_unsupported_block( $block, $top_index, $parsed['reason'], $callout_label );
				return;
			}
			$id   = wp_mem_live_allocate_id( $base_key, $seen_ids );
			$text = $parsed['text'];
			if ( isset( $changes[ $id ] ) ) {
				$updated_inner         = wp_mem_live_apply_inline_text( $parsed, $changes[ $id ], true );
				$block['attrs']['text'] = $updated_inner;
				$parsed                = wp_mem_live_parse_inline_html( $updated_inner );
				$text                  = $parsed['supported'] ? $parsed['text'] : str_replace( array( "\r\n", "\r" ), "\n", $changes[ $id ] );
				unset( $changes[ $id ] );
			}
			$rows[] = array(
				'id'        => $id,
				'index'     => $top_index,
				'kind'      => 'callout',
				'blockName' => 'wp-mem/callout',
				'label'     => $callout_label,
				'text'      => $text,
				'formatted' => ! empty( $parsed['formats'] ),
				'formats'   => $parsed['formats'] ?? array(),
			);
			return;
		}
		$unsupported[] = wp_mem_live_describe_unsupported_block( $block, $top_index, '', $callout_label );
		return;
	}

	// 6. core/details (Toggle summary + nested body blocks).
	if ( 'core/details' === $name ) {
		$summary_handled = false;
		foreach ( $block['innerContent'] as $chunk_idx => $chunk ) {
			if ( ! is_string( $chunk ) || false === stripos( $chunk, '<summary' ) ) {
				continue;
			}
			if ( preg_match( '~(<summary(?:\s[^>]*)?>)(.*?)(</summary>)~is', $chunk, $sum_m ) ) {
				$summary_handled = true;
				$sum_label       = $make_label( 'Toggle summary' );
				$parsed          = wp_mem_live_parse_inline_html( $sum_m[2] );
				if ( ! $parsed['supported'] ) {
					$unsupported[] = wp_mem_live_describe_unsupported_block( $block, $top_index, $parsed['reason'], $sum_label );
				} else {
					$id   = wp_mem_live_allocate_id( "{$base_key}/summary", $seen_ids );
					$text = $parsed['text'];
					if ( isset( $changes[ $id ] ) ) {
						$updated_inner                       = wp_mem_live_apply_inline_text( $parsed, $changes[ $id ], true );
						$block['innerContent'][ $chunk_idx ] = preg_replace_callback(
							'~(<summary(?:\s[^>]*)?>)(.*?)(</summary>)~is',
							static fn( $m ) => $m[1] . $updated_inner . $m[3],
							$chunk,
							1
						);
						wp_mem_live_rebuild_inner_html( $block );
						$parsed = wp_mem_live_parse_inline_html( $updated_inner );
						$text   = $parsed['supported'] ? $parsed['text'] : str_replace( array( "\r\n", "\r" ), "\n", $changes[ $id ] );
						unset( $changes[ $id ] );
					}
					$rows[] = array(
						'id'        => $id,
						'index'     => $top_index,
						'kind'      => 'summary',
						'blockName' => 'core/details',
						'label'     => $sum_label,
						'text'      => $text,
						'formatted' => ! empty( $parsed['formats'] ),
						'formats'   => $parsed['formats'] ?? array(),
					);
				}
				break;
			}
		}
		if ( $has_inner ) {
			$toggle_prefix = $make_label( 'Toggle' );
			foreach ( $block['innerBlocks'] as $ci => &$child ) {
				$child_base = ! empty( $child['attrs']['wpMemBlockId'] )
					? (string) $child['attrs']['wpMemBlockId']
					: "{$base_key}/inner-{$ci}";
				wp_mem_live_walk_block( $child, $top_index, $child_base, $toggle_prefix, $list_depth, $rows, $unsupported, $changes, $seen_ids );
			}
			unset( $child );
		} elseif ( ! $summary_handled ) {
			$unsupported[] = wp_mem_live_describe_unsupported_block( $block, $top_index, '', $make_label( 'Toggle' ) );
		}
		return;
	}

	// 7. core/code (literal escaped text preserving newlines and angle brackets).
	if ( 'core/code' === $name && ! $has_inner ) {
		$code_label = $make_label( 'Code' );
		if ( preg_match( '~^(\s*<pre(?:\s[^>]*)?>\s*<code(?:\s[^>]*)?>)(.*)(</code>\s*</pre>\s*)$~isD', $inner_html, $code_m ) && false === strpos( $code_m[2], '<' ) ) {
			$id   = wp_mem_live_allocate_id( $base_key, $seen_ids );
			$text = html_entity_decode( $code_m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
			if ( isset( $changes[ $id ] ) ) {
				$next_code             = str_replace( array( "\r\n", "\r" ), "\n", $changes[ $id ] );
				$escaped_code          = wp_mem_live_escape_text( $next_code, false );
				$block['innerHTML']    = $code_m[1] . $escaped_code . $code_m[3];
				$block['innerContent'] = array( $block['innerHTML'] );
				$text                  = $next_code;
				unset( $changes[ $id ] );
			}
			$rows[] = array(
				'id'        => $id,
				'index'     => $top_index,
				'kind'      => 'code',
				'blockName' => 'core/code',
				'label'     => $code_label,
				'text'      => $text,
				'formatted' => false,
				'formats'   => array(),
			);
			return;
		}
		$unsupported[] = wp_mem_live_describe_unsupported_block( $block, $top_index, '', $code_label );
		return;
	}

	// 8. Layout container blocks (traverse innerBlocks without hiding nested content).
	if ( in_array( $name, array( 'core/group', 'core/columns', 'core/column' ), true ) && $has_inner ) {
		foreach ( $block['innerBlocks'] as $ci => &$child ) {
			$child_base = ! empty( $child['attrs']['wpMemBlockId'] )
				? (string) $child['attrs']['wpMemBlockId']
				: "{$base_key}/inner-{$ci}";
			wp_mem_live_walk_block( $child, $top_index, $child_base, $label_prefix, $list_depth, $rows, $unsupported, $changes, $seen_ids );
		}
		unset( $child );
		return;
	}

	// 9. All other blocks stay untouched and are explicitly explained to the editor.
	$unsupported[] = wp_mem_live_describe_unsupported_block( $block, $top_index );
}

/**
 * Inspect structured blocks and optionally apply targeted live text edits.
 *
 * @param array<int, array<string, mixed>> $blocks  Parsed blocks (modified in place when $changes is non-empty).
 * @param array<string, string>            $changes Optional map of block slot IDs to updated plain text.
 * @return array{blocks: array<int, array<string, mixed>>, unsupportedBlocks: array<int, array<string, mixed>>}|WP_Error
 */
function wp_mem_live_inspect_blocks( &$blocks, $changes = array() ) {
	$rows        = array();
	$unsupported = array();
	$seen_ids    = array();
	$remaining   = $changes;

	foreach ( $blocks as $index => &$block ) {
		if ( ! is_array( $block ) ) {
			continue;
		}
		$base_key = ! empty( $block['attrs']['wpMemBlockId'] )
			? (string) $block['attrs']['wpMemBlockId']
			: "position-$index";
		wp_mem_live_walk_block( $block, $index, $base_key, '', 0, $rows, $unsupported, $remaining, $seen_ids );
	}
	unset( $block );

	if ( $remaining ) {
		return new WP_Error( 'wp_mem_stale_blocks', __( 'A block has moved or changed formatting.', 'wp-mem' ), array( 'status' => 409 ) );
	}

	return array(
		'blocks'            => $rows,
		'unsupportedBlocks' => $unsupported,
	);
}

/**
 * Extract editable structured text blocks and optionally apply targeted updates.
 *
 * Preserves inline formatting, block attributes, links, inner blocks, and
 * untouched unsupported blocks without ever accepting client-provided markup.
 *
 * @param array<int, array<string, mixed>> $blocks  Parsed blocks (modified in place when $changes is non-empty).
 * @param array<string, string>            $changes Optional map of block slot IDs to updated plain text.
 * @return array<int, array<string, mixed>>|WP_Error
 */
function wp_mem_live_text_blocks( &$blocks, $changes = array() ) {
	$inspected = wp_mem_live_inspect_blocks( $blocks, $changes );
	if ( is_wp_error( $inspected ) ) {
		return $inspected;
	}
	return $inspected['blocks'];
}

/**
 * Build the authoritative live editing snapshot payload for a page.
 *
 * @param WP_Post $post     Document post object.
 * @param bool    $accepted Whether a submitted write operation was applied or acknowledged.
 * @return WP_REST_Response|array<string, mixed>
 */
function wp_mem_live_snapshot( $post, $accepted = false ) {
	$blocks    = parse_blocks( $post->post_content );
	$inspected = wp_mem_live_inspect_blocks( $blocks );
	$rows      = is_wp_error( $inspected ) ? array() : $inspected['blocks'];
	$skipped   = is_wp_error( $inspected ) ? array() : $inspected['unsupportedBlocks'];

	$revision = function_exists( 'wp_mem_sharing_get_revision' )
		? wp_mem_sharing_get_revision( $post->ID )
		: 1;
	$lock     = function_exists( 'wp_mem_sharing_get_post_lock' )
		? wp_mem_sharing_get_post_lock( $post->ID )
		: array(
			'locked'   => false,
			'userId'   => 0,
			'userName' => '',
		);
	$native   = function_exists( 'wp_mem_sharing_native_collab_info' )
		? wp_mem_sharing_native_collab_info()
		: array(
			'supported'      => false,
			'active'         => false,
			'notesSupported' => false,
			'wpVersion'      => '',
		);

	return rest_ensure_response(
		array(
			'version'           => hash( 'sha256', $post->post_content ),
			'revision'          => $revision,
			'blocks'            => $rows,
			'unsupportedBlocks' => $skipped,
			'participants'      => wp_mem_sharing_get_active_presence( $post->ID ),
			'lock'              => $lock,
			'nativeCollab'      => $native,
			'accepted'          => $accepted,
		)
	);
}

/**
 * Verify that the target post is a valid editable document (never a database or trashed post).
 *
 * @param int $id Candidate post ID.
 * @return WP_Post|null
 */
function wp_mem_live_get_editable_post( $id ) {
	if ( function_exists( 'wp_mem_sharing_get_valid_page' ) ) {
		$post = wp_mem_sharing_get_valid_page( $id );
	} else {
		$post = get_post( $id );
	}
	if ( ! $post || ! wp_mem_sharing_can( $id, 'edit' ) ) {
		return null;
	}
	return $post;
}

/**
 * Parse the Unix timestamp prefix from a live-editing lock option value.
 *
 * Accepts both the token-tagged format ("<timestamp>:<token>") and legacy
 * numeric timestamps stored by earlier versions.
 *
 * @param mixed $value Stored option value.
 * @return int
 */
function wp_mem_live_lock_timestamp( $value ) {
	if ( is_int( $value ) || is_float( $value ) ) {
		return (int) $value;
	}
	if ( ! is_string( $value ) || '' === $value ) {
		return 0;
	}
	$colon = strpos( $value, ':' );
	$head  = false === $colon ? $value : substr( $value, 0, $colon );
	return (int) $head;
}

/**
 * Read the raw live-editing lock option value directly from storage when available.
 *
 * @param string $lock Lock option name.
 * @return string
 */
function wp_mem_live_read_lock_value( $lock ) {
	global $wpdb;
	if ( is_object( $wpdb ) && ! empty( $wpdb->options ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'get_var' ) ) {
		$raw = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
				$lock
			)
		);
		return is_string( $raw ) ? $raw : ( is_numeric( $raw ) ? (string) $raw : '' );
	}
	$value = get_option( $lock, '' );
	return is_string( $value ) ? $value : ( is_numeric( $value ) ? (string) $value : '' );
}

/**
 * Atomically acquire a per-page writer lock with a unique ownership token.
 *
 * When a previous lock has expired past $ttl seconds, replaces it via conditional
 * compare-and-swap on the exact stale value so concurrent requests cannot delete
 * another writer's freshly acquired lock.
 *
 * @param string $lock Lock option name.
 * @param int    $now  Current Unix timestamp.
 * @param int    $ttl  Lock expiry window in seconds.
 * @return string|false Acquired lock value ("<now>:<token>") or false if busy.
 */
function wp_mem_live_acquire_lock( $lock, $now, $ttl = 60 ) {
	global $wpdb;
	$value  = $now . ':' . bin2hex( random_bytes( 16 ) );
	$use_db = is_object( $wpdb ) && ! empty( $wpdb->options ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'query' );

	if ( $use_db ) {
		// After concurrent cache misses add_option() can overwrite the winner via ON DUPLICATE KEY UPDATE.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, %s )",
				$lock,
				$value,
				'off'
			)
		);
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $lock, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		if ( false === $inserted ) {
			return false;
		}
		if ( 1 === (int) $inserted ) {
			return $value;
		}
	} elseif ( add_option( $lock, $value, '', false ) ) {
		return $value;
	}

	$existing = wp_mem_live_read_lock_value( $lock );
	if ( '' === $existing || wp_mem_live_lock_timestamp( $existing ) >= $now - $ttl ) {
		return false;
	}

	if ( $use_db ) {
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$value,
				$lock,
				$existing
			)
		);
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $lock, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		return 1 === (int) $updated ? $value : false;
	}

	if ( wp_mem_live_read_lock_value( $lock ) !== $existing ) {
		return false;
	}
	delete_option( $lock );
	return add_option( $lock, $value, '', false ) ? $value : false;
}

/**
 * Verify that the current request still owns the per-page writer lock.
 *
 * @param string $lock           Lock option name.
 * @param string $expected_value Lock value returned by wp_mem_live_acquire_lock().
 * @return bool
 */
function wp_mem_live_owns_lock( $lock, $expected_value ) {
	return '' !== $expected_value && wp_mem_live_read_lock_value( $lock ) === $expected_value;
}

/**
 * Verify ownership and atomically renew the per-page writer lock for a fresh TTL window.
 *
 * Uses a fresh random token so MySQL reports 1 affected row even when renewed within
 * the same Unix second. Returns the new lock value on success or false if the lock
 * was already stolen by another writer.
 *
 * @param string $lock           Lock option name.
 * @param string $expected_value Lock value returned by wp_mem_live_acquire_lock().
 * @param int    $now            Current Unix timestamp.
 * @return string|false Renewed lock value or false if ownership was lost.
 */
function wp_mem_live_renew_lock( $lock, $expected_value, $now ) {
	global $wpdb;
	if ( '' === $expected_value ) {
		return false;
	}
	$next_value = $now . ':' . bin2hex( random_bytes( 16 ) );
	if ( is_object( $wpdb ) && ! empty( $wpdb->options ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'query' ) ) {
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$next_value,
				$lock,
				$expected_value
			)
		);
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $lock, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		return 1 === (int) $updated ? $next_value : false;
	}
	if ( wp_mem_live_read_lock_value( $lock ) !== $expected_value ) {
		return false;
	}
	delete_option( $lock );
	return add_option( $lock, $next_value, '', false ) ? $next_value : false;
}

/**
 * Release the per-page writer lock only if this request still owns it.
 *
 * @param string $lock           Lock option name.
 * @param string $expected_value Lock value returned by wp_mem_live_acquire_lock().
 * @return void
 */
function wp_mem_live_release_lock( $lock, $expected_value ) {
	global $wpdb;
	if ( '' === $expected_value ) {
		return;
	}
	if ( is_object( $wpdb ) && ! empty( $wpdb->options ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'query' ) ) {
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				$lock,
				$expected_value
			)
		);
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $lock, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		return;
	}
	if ( wp_mem_live_read_lock_value( $lock ) === $expected_value ) {
		delete_option( $lock );
	}
}

function wp_mem_live_session( $request ) {
	$id   = absint( $request['id'] );
	$post = wp_mem_live_get_editable_post( $id );
	if ( ! $post ) {
		return wp_mem_sharing_forbidden();
	}
	if ( 'GET' === $request->get_method() ) {
		return wp_mem_live_snapshot( $post );
	}

	$changes = $request->get_param( 'changes' );
	$key     = $request->get_param( 'operation' );
	if ( ! is_string( $key ) || ! preg_match( '/^[a-zA-Z0-9_-]{12,100}$/D', $key ) || ! is_array( $changes ) || ! $changes ) {
		return new WP_Error( 'wp_mem_invalid_edit', __( 'Expected a named set of text changes.', 'wp-mem' ), array( 'status' => 400 ) );
	}
	foreach ( $changes as $value ) {
		if ( ! is_string( $value ) || strlen( $value ) > 100000 ) {
			return new WP_Error( 'wp_mem_invalid_text', __( 'Invalid text block.', 'wp-mem' ), array( 'status' => 400 ) );
		}
	}
	// Only one live writer may compare and save a given page at a time.
	$lock       = 'wp_mem_live_lock_' . $id;
	$now        = time();
	$lock_value = wp_mem_live_acquire_lock( $lock, $now, 60 );
	if ( false === $lock_value ) {
		return new WP_Error( 'wp_mem_busy', __( 'Another edit is saving. Retry shortly.', 'wp-mem' ), array( 'status' => 503 ) );
	}
	try {
		clean_post_cache( $id );
		$post = wp_mem_live_get_editable_post( $id );
		if ( ! $post ) {
			return wp_mem_sharing_forbidden();
		}
		$ack      = get_current_user_id() . ':' . $key;
		$raw_seen = get_post_meta( $id, '_wp_mem_live_acks', true );
		$seen     = is_array( $raw_seen ) ? $raw_seen : array();
		if ( in_array( $ack, $seen, true ) ) {
			return wp_mem_live_snapshot( $post, true );
		}
		if ( hash( 'sha256', $post->post_content ) !== $request->get_param( 'version' ) ) {
			return wp_mem_live_snapshot( $post );
		}
		$blocks = parse_blocks( $post->post_content );
		$next   = wp_mem_live_inspect_blocks( $blocks, $changes );
		if ( is_wp_error( $next ) ) {
			return $next;
		}
		// Atomically verify ownership and renew the 60s lease immediately before committing
		// so a slow writer whose lock expired aborts without overwriting a newer revision.
		$renewed_lock = wp_mem_live_renew_lock( $lock, $lock_value, time() );
		if ( false === $renewed_lock ) {
			return new WP_Error( 'wp_mem_busy', __( 'Another edit is saving. Retry shortly.', 'wp-mem' ), array( 'status' => 503 ) );
		}
		$lock_value = $renewed_lock;
		// Client values are strictly entity- and shortcode-escaped; only existing
		// server-saved block wrappers remain. Keep KSES from stripping untouched
		// structured blocks when a page-scoped guest editor saves text.
		$suspend_kses = function_exists( 'current_user_can' )
			&& ! current_user_can( 'unfiltered_html' )
			&& function_exists( 'kses_remove_filters' )
			&& function_exists( 'kses_init_filters' );
		if ( $suspend_kses ) {
			kses_remove_filters();
		}
		try {
			$saved = wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => serialize_blocks( $blocks ) ) ), true );
		} finally {
			if ( $suspend_kses ) {
				kses_init_filters();
			}
		}
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $id, 'post_meta' );
		}
		$fresh_seen = get_post_meta( $id, '_wp_mem_live_acks', true );
		$seen       = is_array( $fresh_seen ) ? $fresh_seen : array();
		if ( ! in_array( $ack, $seen, true ) ) {
			$seen[] = $ack;
		}
		update_post_meta( $id, '_wp_mem_live_acks', array_slice( $seen, -100 ) );
		update_post_meta( $id, '_edit_last', get_current_user_id() );
		clean_post_cache( $id );
		return wp_mem_live_snapshot( get_post( $id ), true );
	} finally {
		wp_mem_live_release_lock( $lock, $lock_value );
	}
}

add_action( 'rest_api_init', static function () {
	register_rest_route( 'wp-mem/v1', '/sharing/pages/(?P<id>\d+)/live', array(
		'methods'             => array( 'GET', 'POST' ),
		'callback'            => 'wp_mem_live_session',
		'permission_callback' => 'wp_mem_sharing_perm_logged_in',
	) );
} );
