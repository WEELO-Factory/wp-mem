<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function wp_mem_notion_language( string $label ): string {
	return preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9_+#.-]{0,47}$/D', $label ) ? $label : '';
}

function wp_mem_notion_container( array $lines, int &$i, ?callable $rewrite, array &$warnings, array $context ): ?string {
	if ( ( $context['depth'] ?? 0 ) >= 12 ) {
		return null;
	}
	$line = $lines[ $i ];
	$end = $i + 1;
	$body = array();
	$attrs = array();
	$start = '';
	$close = '';
	$tones = array(
		'<aside>' => '',
		'<aside data-tone="info">' => 'info',
		'<aside data-tone="warning">' => 'warning',
		'<aside data-tone="success">' => 'success',
		'<aside data-tone="neutral">' => 'neutral',
	);
	if ( isset( $tones[ trim( $line ) ] ) ) {
		while ( isset( $lines[ $end ] ) && $end - $i <= 256 && '</aside>' !== trim( $lines[ $end ] ) ) {
			if ( str_starts_with( trim( $lines[ $end ] ), '<aside' ) || preg_match( '/^(?:`{3}|~{3})/', trim( $lines[ $end ] ) ) ) {
				return null;
			}
			$body[] = $lines[ $end++ ];
		}
		if ( '</aside>' !== trim( $lines[ $end ] ?? '' ) || ! trim( implode( "\n", $body ) ) ) {
			return null;
		}
		++$end;
		$name = 'wp-mem/callout';
		$attrs['tone'] = $tones[ trim( $line ) ] ?: 'info';
		if ( '' === $tones[ trim( $line ) ] ) {
			wp_mem_transfer_push_warning( $warnings, 'callout_tone', __( 'Callout color was unavailable. Used the Info style and kept its text and icon.', 'wp-mem' ) );
		}
	} elseif ( preg_match( '/^[-*+] +(.+)$/D', $line, $m ) && ! wp_mem_transfer_md_match_task_line( $line ) ) {
		while ( isset( $lines[ $end ] ) && ( '' === trim( $lines[ $end ] ) || str_starts_with( $lines[ $end ], '    ' ) ) ) {
			$body[] = substr( $lines[ $end++ ], 4 );
		}
		$confirmed = in_array( $m[1], $context['toggles'] ?? array(), true );
		if ( ! $body || ! trim( implode( "\n", $body ) ) || ( ! $confirmed && ! preg_match( '/^(?:#{1,6}\s|[-*+] +\[[ xX]\] )/m', implode( "\n", $body ) ) ) ) {
			return null;
		}
		$inline_warnings = array();
		$title = wp_kses_post( wp_mem_transfer_markdown_inline( $m[1], $rewrite, $inline_warnings ) );
		$warnings = array_merge( $warnings, $inline_warnings ?? array() );
		if ( $confirmed ) {
			$name = 'core/details';
			$start = '<details class="wp-block-details"><summary>' . $title . '</summary>';
			$close = '</details>';
		} else {
			$name = 'core/group';
			$start = '<div class="wp-block-group">' . get_comment_delimited_block_content( 'core/paragraph', array(), '<p>' . $title . '</p>' );
			$close = '</div>';
			wp_mem_transfer_push_warning( $warnings, 'possible_toggle', __( 'Kept nested content in an editable group. Confirm toggle titles to use Details.', 'wp-mem' ) );
		}
	} else {
		return null;
	}
	$i = $end;
	$context['depth'] = ( $context['depth'] ?? 0 ) + 1;
	unset( $context['children'] );
	$inner = wp_mem_transfer_markdown_to_blocks( implode( "\n", $body ), $rewrite, $context );
	foreach ( $inner['warnings'] as $warning ) {
		$warnings[] = $warning;
	}
	return get_comment_delimited_block_content( $name, $attrs, $start . $inner['blocks'] . $close );
}

final class WP_Mem_Notion_Links {
	private array $mentions = array();

	public function __construct( private mixed $rewrite, array $mentions, array $destinations ) {
		foreach ( $mentions as $mention ) {
			$label = $mention['text'];
			if ( isset( $mention['date'] ) ) {
				$id = esc_attr( $mention['date'] );
				$html = '<time class="wp-mem-mention--date" data-wp-mem-mention-kind="date" data-wp-mem-mention-id="' . $id . '" datetime="' . $id . '">' . esc_html( $label ) . '</time>';
			} elseif ( isset( $destinations[ $mention['page'] ] ) ) {
				$html = '<span class="wp-mem-mention--page" data-wp-mem-mention-kind="page" data-wp-mem-mention-id="' . (int) $destinations[ $mention['page'] ] . '">' . esc_html( $label ) . '</span>';
			} else {
				continue;
			}
			$this->mentions[ $label[0] ][] = array( $label, $html );
		}
	}

	public function __invoke( string $url, bool $image ): string {
		return ( $this->rewrite )( $url, $image );
	}

	public function at( string $text, int &$index ): ?string {
		foreach ( $this->mentions[ $text[ $index ] ] ?? array() as list( $label, $html ) ) {
			if ( 0 === substr_compare( $text, $label, $index, strlen( $label ) ) ) {
				$index += strlen( $label );
				return $html;
			}
		}
		return null;
	}
}

function wp_mem_notion_children( array &$pages, array &$databases, array $records, array &$warnings ): void {
	$children = array();
	foreach ( array_merge( $pages, $databases ) as $child ) {
		if ( null === $child['parentPath'] ) {
			continue;
		}
		foreach ( $child['aliasPaths'] ?? array( $child['path'] ) as $alias ) {
			$children[ $child['parentPath'] ][ $alias ] = array( 'title' => $child['title'], 'path' => $child['path'] );
		}
	}
	$order = array();
	foreach ( array( &$pages, &$records ) as &$collection ) {
		foreach ( $collection as &$page ) {
			$path = $page['path'];
			$page['source']['children'] = $children[ $path ] ?? array();
			$page['source']['path'] = $path;
			$preview = wp_mem_transfer_markdown_to_blocks( $page['bodyMarkdown'], null, $page['source'] );
			foreach ( $preview['warnings'] as $warning ) {
				$warnings[] = $warning + array( 'path' => $path );
			}
			foreach ( $preview['childLinks'] as $position => $child ) {
				$order[ $child ] = $position + 1;
			}
		}
		unset( $page );
	}
	unset( $collection );
	foreach ( array( &$pages, &$databases ) as &$collection ) {
		foreach ( $collection as &$item ) {
			$item['order'] = $order[ $item['path'] ] ?? ( isset( $children[ $item['parentPath'] ] ) ? count( $children[ $item['parentPath'] ] ) + 1 : 0 );
		}
		unset( $item );
	}
	unset( $collection );
}

function wp_mem_notion_convert( array $item, callable $rewrite, array $destinations ): string {
	$context = $item['source'];
	$links = new WP_Mem_Notion_Links( $rewrite, $context['mentions'] ?? array(), $destinations );
	return wp_mem_transfer_markdown_to_blocks( $item['bodyMarkdown'], $links, $context )['blocks'];
}
