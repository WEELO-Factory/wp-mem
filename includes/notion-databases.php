<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function wp_mem_notion_invalid( string $detail ): WP_Error {
	return new WP_Error( 'wp_mem_invalid_notion_options', __( 'Check the Notion import settings.', 'wp-mem' ) . ' ' . sanitize_text_field( $detail ), array( 'status' => 400 ) );
}

function wp_mem_notion_wrappers( array &$pages, array &$databases, array &$warnings ): void {
	$paths = array();
	$counts = array_count_values( array_filter( array_column( $pages, 'notionId' ) ) );
	foreach ( $databases as $key => $db ) {
		foreach ( $db['aliasPaths'] as $alias ) {
			$paths[ $alias ] = $key;
		}
	}
	foreach ( $pages as $i => $page ) {
		$id = $page['notionId'];
		if ( ! $id ) {
			continue;
		}
		$parts = explode( "\n", trim( $page['bodyMarkdown'] ), 2 );
		$link = wp_mem_transfer_md_parse_link_at( trim( $parts[0] ), 0 );
		$target = $link ? wp_mem_transfer_resolve_archive_target( $page['path'], $link['url'] ) : null;
		if ( ! isset( $paths[ $target ] ) || ! $link || strlen( trim( $parts[0] ) ) !== $link['end'] ) {
			continue;
		}
		$key = $paths[ $target ];
		$db = $databases[ $key ];
		if ( $id !== $db['notionId'] || 1 !== $counts[ $id ] || $page['parentDir'] !== $db['parentDir'] || $link['label'] !== $page['title'] ) {
			if ( $id === $db['notionId'] || $page['baseName'] === $db['baseName'] ) {
				wp_mem_transfer_push_warning( $warnings, 'wrapper_conflict', __( 'Database identity was ambiguous. Kept the document separately.', 'wp-mem' ), array( 'path' => $page['path'] ) );
			}
			continue;
		}
		$settings = trim( $parts[1] ?? '' );
		if ( '' !== $settings && ( ! preg_match( '/^(?:sort|filter):/i', $settings ) || preg_match( '/\n\s*\n(?!sort:|filter:)\S/i', $settings ) ) ) {
			wp_mem_transfer_push_warning( $warnings, 'wrapper_content', __( 'Kept the additional document content as a separate page.', 'wp-mem' ), array( 'path' => $page['path'] ) );
			continue;
		}
		$databases[ $key ]['aliasPaths'][] = $page['path'];
		$databases[ $key ]['sourceSettings'] = $settings;
		unset( $pages[ $i ] );
	}
}

function wp_mem_notion_properties( array &$db, int $index, array $properties, string $path, array &$warnings ): void {
	foreach ( $properties as $column => $text ) {
		if ( '' === $text || $column === $db['columns'][0] ) {
			continue;
		}
		$csv = trim( (string) ( $db['rows'][ $index ][ $column ] ?? '' ) );
		if ( '' === $csv ) {
			$db['rows'][ $index ][ $column ] = $text;
			$db['recovered'][ $column ][ $index ] = $path;
		} elseif ( $csv !== $text ) {
			wp_mem_transfer_push_warning( $warnings, 'property_conflict', __( 'The Markdown value disagrees. Kept the CSV value.', 'wp-mem' ), array( 'path' => $path, 'row' => $index + 2, 'column' => $column ) );
		}
	}
}

function wp_mem_notion_scalar( string $value ): array {
	$text = trim( $value );
	if ( preg_match( '/^[A-Za-z]+ [0-9]{1,2}, [0-9]{4}$/D', $text ) ) {
		$date = DateTimeImmutable::createFromFormat( '!F j, Y', $text, new DateTimeZone( 'UTC' ) );
		if ( $date && '0000' !== $date->format( 'Y' ) && in_array( $text, array( $date->format( 'F j, Y' ), $date->format( 'F d, Y' ) ), true ) ) {
			return array( 'date', $date->format( 'Y-m-d' ), 'long' );
		}
	} elseif ( preg_match( '/^€((?:0|[1-9]\d{0,11}|[1-9]\d{0,2}(?:,\d{3}){1,3})(?:\.\d{2})?)$/D', $text, $match ) ) {
		return array( 'number', str_replace( ',', '', $match[1] ), 'EUR' );
	} elseif ( preg_match( '/^-?(0|[1-9]\d*)(?:\.\d+)?$/D', $text ) && strlen( $text ) <= 15 ) {
		return array( 'number', $text, '' );
	} elseif ( preg_match( '/^(true|false|yes|no)$/iD', $text ) ) {
		return array( 'boolean', $text, '' );
	} elseif ( wp_mem_transfer_convert_csv_cell( $text, 'date' )['ok'] && '' !== $text ) {
		return array( 'date', $text, 'ISO' );
	}
	return array( 'text', $value, '' );
}

function wp_mem_notion_names( mixed $names ): bool {
	if ( ! is_array( $names ) || ! array_is_list( $names ) ) {
		return false;
	}
	foreach ( $names as $name ) {
		if ( ! is_string( $name ) || '' === $name || strlen( $name ) > 512 || sanitize_text_field( $name ) !== $name ) {
			return false;
		}
	}
	return count( $names ) === count( array_unique( $names ) );
}

function wp_mem_notion_choices( array $mapping, array $values, string $column ): array|WP_Error {
	$options = $mapping['options'] ?? array();
	$observed = array();
	$tags = 'tags' === $mapping['type'];
	if ( ! wp_mem_notion_names( $options ) || ! is_array( $mapping['values'] ?? array() ) || ( ! $tags && isset( $mapping['values'] ) ) ) {
		return wp_mem_notion_invalid( $column );
	}
	$converted = array();
	foreach ( $values as $index => $raw ) {
		if ( '' === $raw ) {
			$converted[ $index ] = $tags ? array() : '';
			continue;
		}
		$names = $tags ? ( $mapping['values'][ $raw ] ?? array( $raw ) ) : array( $raw );
		if ( ! wp_mem_notion_names( $names ) || ! $names || ( $options && array_diff( $names, $options ) ) ) {
			return wp_mem_notion_invalid( $column );
		}
		if ( $tags && str_contains( $raw, ',' ) && ! isset( $mapping['values'][ $raw ] ) && ! in_array( $raw, $options, true ) ) {
			return wp_mem_notion_invalid( $column . ' — ' . __( 'Confirm how to split comma labels in values.', 'wp-mem' ) );
		}
		$converted[ $index ] = $tags ? $names : $raw;
		foreach ( $names as $name ) {
			$observed[ $name ] = $name;
		}
	}
	$options = $options ? $options : array_values( $observed );
	if ( isset( $mapping['default'] ) ) {
		$defaults = $tags ? $mapping['default'] : array( $mapping['default'] );
		if ( ! wp_mem_notion_names( $defaults ) || array_diff( $defaults, $options ) ) {
			return wp_mem_notion_invalid( $column );
		}
	}
	foreach ( array( 'colors', 'groups' ) as $key ) {
		$labels = $mapping[ $key ] ?? array();
		if ( ! is_array( $labels ) || array_diff( array_keys( $labels ), $options ) ) {
			return wp_mem_notion_invalid( $column );
		}
		if ( ! $labels ) {
			unset( $mapping[ $key ] );
		}
		foreach ( $labels as $label ) {
			if ( ! wp_mem_notion_names( array( $label ) ) ) {
				return wp_mem_notion_invalid( $column );
			}
		}
	}
	unset( $mapping['values'] );
	$mapping['options'] = $options;
	return array( $mapping, $converted );
}

function wp_mem_notion_fields( array &$db, array $mappings, array &$warnings ): bool|WP_Error {
	if ( array_diff( array_keys( $mappings ), $db['columns'] ) ) {
		return wp_mem_notion_invalid( $db['path'] );
	}
	foreach ( $db['columns'] as $position => $column ) {
		$mapping = $mappings[ $column ] ?? array();
		$mapping = is_string( $mapping ) ? array( 'type' => $mapping ) : $mapping;
		if ( ! is_array( $mapping ) || array_diff( array_keys( $mapping ), array( 'type', 'options', 'default', 'groups', 'colors', 'values' ) ) ) {
			return wp_mem_notion_invalid( $column );
		}
		$types = array();
		$formats = array();
		$values = array();
		$normalized = array();
		$uncertain = false;
		foreach ( $db['rows'] as $index => $row ) {
			$raw = (string) ( $row[ $column ] ?? '' );
			$values[ $index ] = $raw;
			if ( '' === trim( $raw ) ) {
				continue;
			}
			list( $type, $value, $format ) = wp_mem_notion_scalar( $raw );
			$types[ $type ] = true;
			$formats[ $format ] = true;
			$normalized[ $index ] = $value;
			$uncertain = $uncertain || ( 'text' === $type && preg_match( '/^(?:[€$£]|-?\d+[.,\/\d-]|[A-Za-z]+ \d+, )/u', $raw ) );
		}
		$guess = 1 === count( $types ) && ! ( isset( $formats['EUR'] ) && count( $formats ) > 1 ) ? array_key_first( $types ) : 'text';
		$type = $mapping['type'] ?? ( $position ? $guess : 'text' );
		if ( ! in_array( $type, array( 'text', 'number', 'boolean', 'date', 'tags', 'status' ), true ) || ( ! $position && in_array( $type, array( 'tags', 'status' ), true ) ) ) {
			return wp_mem_notion_invalid( $column );
		}
		$field = array( 'id' => ! $position && 'text' === $type ? 'title' : 'csv_' . ( $position + 1 ), 'name' => $column, 'type' => $type, 'default' => null, 'options' => array() );
		if ( in_array( $type, array( 'tags', 'status' ), true ) ) {
			$choices = wp_mem_notion_choices( $mapping, $values, $column );
			if ( is_wp_error( $choices ) ) {
				return $choices;
			}
			list( $settings, $normalized ) = $choices;
			$field = $settings + $field;
		} elseif ( array_diff( array_keys( $mapping ), array( 'type' ) ) ) {
			return wp_mem_notion_invalid( $column );
		} elseif ( 'text' !== $type ) {
			if ( $types && $type !== $guess ) {
				return wp_mem_notion_invalid( $column );
			}
			$field['format'] = implode( '/', array_filter( array_keys( $formats ) ) );
		} elseif ( ( count( $types ) > 1 || $uncertain || isset( $formats['EUR'] ) ) && ! $mapping ) {
			wp_mem_transfer_push_warning( $warnings, 'ambiguous_format', __( 'Kept the entire column as text to preserve mixed or ambiguous values.', 'wp-mem' ), array( 'path' => $db['path'], 'column' => $column ) );
			foreach ( $db['recovered'][ $column ] ?? array() as $row => $path ) {
				wp_mem_transfer_push_warning( $warnings, 'property_text', __( 'Kept the recovered Markdown value as text.', 'wp-mem' ), array( 'path' => $path, 'column' => $column, 'row' => $row + 2 ) );
			}
		}
		if ( 'text' !== $type ) {
			foreach ( $normalized as $index => $value ) {
				$db['rows'][ $index ][ $column ] = $value;
			}
		}
		$db['fields'][ $column ] = $field;
		$db['types'][ $column ] = $type;
	}
	return true;
}

function wp_mem_notion_database( array &$db, array $settings, array &$warnings ): bool|WP_Error {
	if ( array_diff( array_keys( $settings ), array( 'fields', 'view', 'description' ) ) || ! is_array( $settings['fields'] ?? array() ) || ! is_array( $settings['view'] ?? array() ) || ! is_string( $settings['description'] ?? '' ) ) {
		return wp_mem_notion_invalid( $db['path'] );
	}
	$mapped = wp_mem_notion_fields( $db, $settings['fields'] ?? array(), $warnings );
	if ( is_wp_error( $mapped ) ) {
		return $mapped;
	}
	$db['description'] = sanitize_text_field( $settings['description'] ?? '' );
	$view = $settings['view'] ?? array();
	$hints = $db['sourceSettings'] ?? '';
	$ids = array_column( $db['fields'], 'id', 'name' );
	if ( '' !== $hints ) {
		$remaining = $hints;
		if ( 1 === preg_match_all( '/^sort:[ \t]*\n([^:\n]+):[ \t]*(ascending|descending)[ \t]*$/im', $hints, $matches, PREG_SET_ORDER ) ) {
			$match = $matches[0];
			if ( isset( $ids[ $match[1] ] ) ) {
				$view['sort'] ??= array( 'field' => $match[1], 'direction' => 'descending' === strtolower( $match[2] ) ? 'desc' : 'asc' );
				$remaining = trim( str_replace( $match[0], '', $hints ) );
			}
		}
		if ( '' !== $remaining ) {
			wp_mem_transfer_push_warning( $warnings, 'unresolved_view', __( 'Saved the original view notes. Confirm the full sort and filter rules before using them.', 'wp-mem' ), array( 'path' => $db['path'] ) );
		}
	}
	$layout = $view['layout'] ?? 'table';
	$columns = $view['columns'] ?? array_keys( $ids );
	$sort = $view['sort'] ?? array( 'field' => 'id', 'direction' => 'asc' );
	$filters = $view['filters'] ?? array();
	if ( array_diff( array_keys( $view ), array( 'name', 'layout', 'groupBy', 'columns', 'sort', 'filters', 'dateField' ) )
		|| ! in_array( $layout, array( 'table', 'list', 'grid', 'board', 'calendar' ), true ) || ! wp_mem_notion_names( $columns ) || array_diff( $columns, array_keys( $ids ) )
		|| ! is_array( $sort ) || ! is_string( $sort['field'] ?? null ) || ! in_array( $sort['direction'] ?? null, array( 'asc', 'desc' ), true )
		|| ! is_array( $filters ) || ! array_is_list( $filters ) || ! is_string( $view['groupBy'] ?? '' ) || ! is_string( $view['dateField'] ?? '' )
		|| ! wp_mem_notion_names( array( $view['name'] ?? 'Table' ) ) ) {
		return wp_mem_notion_invalid( $db['path'] );
	}
	if ( isset( $view['sort'] ) ) {
		if ( ! isset( $ids[ $sort['field'] ] ) ) {
			return wp_mem_notion_invalid( $sort['field'] );
		}
		$sort = array( 'field' => $ids[ $sort['field'] ], 'direction' => $sort['direction'] );
	}
	$group = $view['groupBy'] ?? '';
	$date = $view['dateField'] ?? '';
	if ( ( $group && ! isset( $ids[ $group ] ) ) || ( 'board' === $layout && 'status' !== ( $db['types'][ $group ] ?? '' ) ) ||
		( ( $date || 'calendar' === $layout ) && 'date' !== ( $db['types'][ $date ] ?? '' ) ) ) {
		return wp_mem_notion_invalid( $db['path'] );
	}
	foreach ( $filters as $i => $filter ) {
		if ( ! is_array( $filter ) || ! is_string( $filter['field'] ?? null ) || ! isset( $ids[ $filter['field'] ] ) || ! is_string( $filter['op'] ?? null ) || ! isset( $filter['value'] )
			|| ( ! is_scalar( $filter['value'] ) && ! wp_mem_notion_names( $filter['value'] ) ) ) {
			return wp_mem_notion_invalid( $db['path'] );
		}
		$filters[ $i ]['field'] = $ids[ $filter['field'] ];
	}
	$schema = array_values( array_filter( $db['fields'], static fn( $f ) => 'title' !== $f['id'] ) );
	if ( $filters ) {
		if ( ! function_exists( 'wp_mem_databases_validate_filters' ) ) {
			return wp_mem_notion_invalid( $db['path'] );
		}
		$filters = wp_mem_databases_validate_filters( $filters, $schema );
		if ( is_wp_error( $filters ) ) {
			return $filters;
		}
	}
	$db['view'] = array(
		'origin' => $view ? 'imported' : 'generated',
		'name' => $view['name'] ?? ucfirst( $layout ),
		'layout' => $layout,
		'groupBy' => $ids[ $group ] ?? '',
		'dateField' => $ids[ $date ] ?? '',
		'visibleFields' => array_values( array_diff( array_map( static fn( $col ) => $ids[ $col ], $columns ), array( 'title' ) ) ),
		'sort' => $sort,
		'filters' => $filters,
	);
	return true;
}

function wp_mem_notion_save_view( int $db_id, array $db, array $schema ): void {
	if ( ! empty( $db['sourceSettings'] ) ) {
		update_post_meta( $db_id, '_wp_mem_notion_view_source', wp_slash( $db['sourceSettings'] ) );
	}
	if ( ! function_exists( 'wp_mem_databases_default_views' ) ) {
		return;
	}
	$views = wp_mem_databases_default_views( $schema, get_current_user_id() );
	$view = $db['view'];
	$view['sort'] = array( $view['sort'] );
	$view['id'] = 'view_notion';
	if ( ! $view['dateField'] ) {
		unset( $view['dateField'] );
	}
	if ( 'board' === $view['layout'] ) {
		$view['statusField'] = $view['groupBy'];
	}
	$view += $views[0];
	if ( 'table' === $view['layout'] ) {
		$views[0] = $view;
	} else {
		array_unshift( $views, $view );
	}
	update_post_meta( $db_id, '_wp_mem_db_views', wp_slash( $views ) );
	update_post_meta( $db_id, '_wp_mem_db_default_view', $view['id'] );
}
