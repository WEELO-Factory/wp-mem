<?php
defined( 'ABSPATH' ) || exit;

/**
 * Calendar uses the same Sunday-to-Saturday grid as buildCalendarMonth.
 * A board has a separate cursor for each lane, including the unassigned lane.
 */
function wp_mem_record_window( $view, $schema, $args, $export ) {
	$layout = $export ? 'table' : wp_mem_databases_resolve_layout( ( $args['layout'] ?? '' ) ?: ( $view['layout'] ?? 'table' ), $schema );
	$window = array( 'layout' => $layout, 'field' => '', 'lanes' => array() );
	if ( ! in_array( $layout, array( 'calendar', 'board' ), true ) ) {
		return $window;
	}
	$type = 'calendar' === $layout ? 'date' : 'status';
	$key  = $type . 'Field';
	$preferred = ! empty( $args[ $key ] ) ? $args[ $key ] : ( $view[ $key ] ?? '' );
	foreach ( $schema as $field ) {
		if ( $type === $field['type'] && ( ! $window['field'] || $field['id'] === $preferred ) ) {
			$window['field'] = $field['id'];
			$window['lanes'] = $field['options'] ?? array();
		}
	}
	if ( 'calendar' === $layout ) {
		$month = ( $args['month'] ?? '' ) ?: gmdate( 'Y-m' );
		if ( ! wp_mem_databases_is_valid_date( $month . '-01' ) ) {
			return new WP_Error( 'invalid_month', __( 'Use a calendar month in YYYY-MM format.', 'wp-mem' ), array( 'status' => 422 ) );
		}
		$first = new DateTimeImmutable( $month . '-01', new DateTimeZone( 'UTC' ) );
		$last = $first->modify( 'last day of this month' );
		$window['start'] = $first->modify( '-' . $first->format( 'w' ) . ' days' )->format( 'Y-m-d' );
		$window['end'] = $last->modify( '+' . ( 6 - (int) $last->format( 'w' ) ) . ' days' )->format( 'Y-m-d' );
	}
	return $window;
}

/** Slice only after authorization. Keep full exports independent of display windows. */
function wp_mem_record_page( $matches, $window, $args, $view, $export ) {
	$size = (int) ( $args['perPage'] ?? 0 );
	$size = min( 100, max( 1, $size > 0 ? $size : (int) ( $view['pageSize'] ?? 25 ) ) );
	$page = max( 1, (int) ( $args['page'] ?? 1 ) );
	$pages = 1;
	$lanes = array();
	$ids = array();
	if ( 'board' === $window['layout'] ) {
		$groups = array_fill_keys( $window['lanes'], array() );
		foreach ( $matches as $id => $label ) {
			$groups[ isset( $groups[ $label ] ) ? $label : '' ][] = $id;
		}
		foreach ( $groups as $label => $group ) {
			$total = count( $group );
			$pages = max( 1, (int) ceil( $total / $size ) );
			$current = min( $pages, max( 1, (int) ( $args['lanePages'][ $label ] ?? 1 ) ) );
			$lanes[] = array( 'key' => (string) $label, 'page' => $current, 'total' => $total, 'totalPages' => $pages );
			array_push( $ids, ...array_slice( $group, ( $current - 1 ) * $size, $size ) );
		}
	} elseif ( 'calendar' === $window['layout'] ) {
		$undated = array();
		foreach ( $matches as $id => $date ) {
			if ( ! wp_mem_databases_is_valid_date( $date ) ) {
				$undated[] = $id;
			} elseif ( $date >= $window['start'] && $date <= $window['end'] ) {
				$ids[] = $id;
			}
		}
		$total = count( $undated );
		$pages = max( 1, (int) ceil( $total / $size ) );
		$current = min( $pages, $page );
		$lanes[] = array( 'key' => '', 'page' => $current, 'total' => $total, 'totalPages' => $pages );
		array_push( $ids, ...array_slice( $undated, ( $current - 1 ) * $size, $size ) );
	} else {
		$total = count( $matches );
		if ( $export ) {
			$size = max( 1, $total );
			$page = 1;
		}
		$pages = max( 1, (int) ceil( $total / $size ) );
		$page = min( $page, $pages );
		$ids = array_slice( array_keys( $matches ), ( $page - 1 ) * $size, $size );
	}
	$pagination = array(
		'page'       => $lanes ? 1 : $page,
		'perPage'    => $size,
		'total'      => count( $matches ),
		'totalPages' => $lanes ? 1 : $pages,
		'hasMore'    => ! $lanes && $page < $pages,
		'lanes'      => $lanes,
	);
	return array( $ids, $pagination );
}

/**
 * Compile only a fixed set of operators. Field ids, values and patterns are
 * parameters. Multi-value comparisons use EXISTS so a tag cannot duplicate a row.
 */
function wp_mem_index_predicate( $rule, $type ) {
	global $wpdb;
	$table = $wpdb->prefix . 'wp_mem_values';
	$op = $rule['op'];
	$value = $rule['value'] ?? '';
	$condition = $wpdb->prepare( 'v.db_id=m.db_id AND v.record_id=m.record_id AND v.field_key=%s', $rule['field'] );
	$negative = in_array( $op, array( 'not_contains', 'not_in', 'is_not_me', 'is_empty' ), true );
	if ( ! in_array( $op, array( 'is_empty', 'is_not_empty' ), true ) ) {
		if ( in_array( $op, array( 'is_me', 'is_not_me' ), true ) ) {
			$value = get_current_user_id();
			if ( $value <= 0 ) {
				if ( 'is_me' === $op ) {
					return '0=1';
				}
				return "EXISTS (SELECT 1 FROM $table v WHERE $condition)";
			}
		}
		if ( 'in' === $op || 'not_in' === $op ) {
			$list = is_array( $value ) ? $value : array_map( 'trim', explode( ',', (string) $value ) );
			$list = array_values( array_filter( array_map( 'strval', $list ), static fn( $item ) => '' !== $item ) );
			if ( ! $list ) {
				return 'in' === $op ? '0=1' : '1=1';
			}
			$in_sql     = implode( ',', array_map( static fn( $item ) => $wpdb->prepare( '%s', $item ), $list ) );
			$condition .= ' AND v.text_value IN (' . $in_sql . ')';
		} elseif ( in_array( $type, array( 'text', 'status' ), true ) && in_array( $op, array( 'eq', 'neq', 'contains', 'not_contains' ), true ) && '' === (string) $value ) {
			if ( 'contains' === $op ) {
				return '1=1';
			}
			if ( 'not_contains' === $op ) {
				return '0=1';
			}
			// Empty values are omitted from the index, so eq "" matches empty rows and neq "" matches non-empty rows.
			$negative = 'eq' === $op;
			return ( $negative ? 'NOT ' : '' ) . "EXISTS (SELECT 1 FROM $table v WHERE $condition)";
		} elseif ( 'number' === $type && ( is_bool( $value ) || ! is_numeric( $value ) || ! is_finite( (float) $value ) ) ) {
			return '0=1';
		} elseif ( 'date' === $type && ( ! is_scalar( $value ) || '' === (string) $value ) ) {
			return '0=1';
		} elseif ( 'person' === $type && in_array( $op, array( 'eq', 'neq' ), true ) && ( ! is_numeric( $value ) || (int) $value <= 0 ) ) {
			$negative = 'eq' === $op;
			return ( $negative ? 'NOT ' : '' ) . "EXISTS (SELECT 1 FROM $table v WHERE $condition)";
		} elseif ( 'text' === $type && in_array( $op, array( 'contains', 'not_contains' ), true ) ) {
			$condition .= $wpdb->prepare( ' AND LOWER(v.text_value) LIKE LOWER(%s)', '%' . $wpdb->esc_like( $value ) . '%' );
		} else {
			$ops = array( 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<=', 'before' => '<', 'after' => '>', 'on_or_before' => '<=', 'on_or_after' => '>=' );
			$operator = $ops[ $op ] ?? '=';
			if ( 'neq' === $op ) {
				if ( in_array( $type, array( 'boolean', 'number' ), true ) ) {
					$operator = '<>';
				} else {
					$negative = true;
				}
			}
			if ( 'boolean' === $type ) {
				$bool_val = is_string( $value ) ? strtolower( trim( $value ) ) : $value;
				if ( in_array( $bool_val, array( 'true', '1', true, 1 ), true ) ) {
					$value = 1;
				} elseif ( in_array( $bool_val, array( 'false', '0', false, 0 ), true ) ) {
					$value = 0;
				} else {
					return '0=1';
				}
			}
			if ( in_array( $type, array( 'number', 'boolean', 'person', 'relation' ), true ) ) {
				$numeric = sprintf( '%.17F', (float) $value );
				if ( '>' === $operator ) {
					$condition .= $wpdb->prepare( ' AND v.num_value > %s', $numeric );
				} elseif ( '>=' === $operator ) {
					$condition .= $wpdb->prepare( ' AND v.num_value >= %s', $numeric );
				} elseif ( '<' === $operator ) {
					$condition .= $wpdb->prepare( ' AND v.num_value < %s', $numeric );
				} elseif ( '<=' === $operator ) {
					$condition .= $wpdb->prepare( ' AND v.num_value <= %s', $numeric );
				} elseif ( '<>' === $operator ) {
					$condition .= $wpdb->prepare( ' AND v.num_value <> %s', $numeric );
				} else {
					$condition .= $wpdb->prepare( ' AND v.num_value = %s', $numeric );
				}
			} elseif ( 'text' === $type ) {
				$condition .= $wpdb->prepare( ' AND LOWER(v.text_value)=LOWER(%s)', $value );
			} elseif ( '>' === $operator ) {
				$condition .= $wpdb->prepare( ' AND v.text_value > %s', $value );
			} elseif ( '>=' === $operator ) {
				$condition .= $wpdb->prepare( ' AND v.text_value >= %s', $value );
			} elseif ( '<' === $operator ) {
				$condition .= $wpdb->prepare( ' AND v.text_value < %s', $value );
			} elseif ( '<=' === $operator ) {
				$condition .= $wpdb->prepare( ' AND v.text_value <= %s', $value );
			} else {
				$condition .= $wpdb->prepare( ' AND v.text_value = %s', $value );
			}
		}
	}
	return ( $negative ? 'NOT ' : '' ) . "EXISTS (SELECT 1 FROM $table v WHERE $condition)";
}

/**
 * Only project IDs and the active date/status. Keep object-level checks (including
 * grants supplied by other plugins) ahead of pagination and all reported totals.
 */
function wp_mem_index_matches( $db_id, $schema, $filters, $sort, $search, $window ) {
	global $wpdb;
	$table = $wpdb->prefix . 'wp_mem_values';
	$map = wp_mem_databases_schema_map( $schema );
	$where = array( $wpdb->prepare( "m.db_id=%d AND m.field_key='' AND p.post_type='wp_mem_record' AND p.post_status IN ('publish','private','draft','pending','future')", $db_id ) );
	$joins = array();
	$order = array();
	$private_filters = array();
	foreach ( $filters as $rule ) {
		$type = $map[ $rule['field'] ]['type'] ?? '';
		if ( 'relation' === $type ) {
			// A hidden target must behave as if no relationship exists.
			if ( in_array( $rule['op'], array( 'contains', 'not_contains' ), true ) ) {
				$target = (int) $rule['value'];
				if ( $target > 0 && (int) get_post_meta( $target, '_wp_mem_db', true ) === (int) $map[ $rule['field'] ]['targetDb']
					&& wp_mem_databases_can_read_post( $target ) ) {
					$where[] = wp_mem_index_predicate( $rule, $type );
				} elseif ( 'contains' === $rule['op'] ) {
					return array();
				}
			} else {
				// Emptiness depends on which targets this viewer can read.
				$private_filters[] = $rule;
			}
		} elseif ( $type ) {
			$where[] = wp_mem_index_predicate( $rule, $type );
		}
	}
	$label = "''";
	if ( $window['field'] ) {
		$joins[] = $wpdb->prepare( 'LEFT JOIN %i b ON b.record_id=m.record_id AND b.slot=0 AND b.field_key=%s', $table, $window['field'] );
		$label = 'b.text_value';
		if ( 'calendar' === $window['layout'] ) {
			$where[] = $wpdb->prepare( '(b.text_value IS NULL OR b.text_value BETWEEN %s AND %s)', $window['start'], $window['end'] );
		}
	}
	if ( '' !== $search ) {
		$like           = '%' . $wpdb->esc_like( $search ) . '%';
		$search_clauses = array(
			$wpdb->prepare( 'LOWER(p.post_title) LIKE LOWER(%s)', $like ),
			$wpdb->prepare( 'LOWER(p.post_content) LIKE LOWER(%s)', $like ),
			$wpdb->prepare( 'EXISTS (SELECT 1 FROM %i v WHERE v.db_id=m.db_id AND v.record_id=m.record_id AND LOWER(v.text_value) LIKE LOWER(%s))', $table, $like ),
		);
		$rel_fields    = array();
		$person_fields = array();
		foreach ( $schema as $field ) {
			$ftype = (string) ( $field['type'] ?? '' );
			if ( 'relation' === $ftype && ! empty( $field['id'] ) ) {
				$rel_fields[] = (string) $field['id'];
			} elseif ( 'person' === $ftype && ! empty( $field['id'] ) ) {
				$person_fields[] = (string) $field['id'];
			}
		}
		if ( ! empty( $rel_fields ) ) {
			$rel_in = implode( ',', array_fill( 0, count( $rel_fields ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic %s placeholders match the relation field ID list passed to prepare().
			$search_clauses[] = $wpdb->prepare( "EXISTS (SELECT 1 FROM %i rv INNER JOIN {$wpdb->posts} rp ON rp.ID=rv.num_value WHERE rv.db_id=m.db_id AND rv.record_id=m.record_id AND rv.field_key IN ($rel_in) AND rv.num_value>0 AND rp.post_type IN ('wp_mem_record','page') AND rp.post_status IN ('publish','private','draft','pending','future') AND LOWER(rp.post_title) LIKE LOWER(%s))", array_merge( array( $table ), $rel_fields, array( $like ) ) );
		}
		if ( ! empty( $person_fields ) ) {
			$person_in = implode( ',', array_fill( 0, count( $person_fields ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic %s placeholders match the person field ID list passed to prepare().
			$search_clauses[] = $wpdb->prepare( "EXISTS (SELECT 1 FROM %i pv INNER JOIN {$wpdb->users} pu ON pu.ID=pv.num_value WHERE pv.db_id=m.db_id AND pv.record_id=m.record_id AND pv.field_key IN ($person_in) AND pv.num_value>0 AND LOWER(pu.display_name) LIKE LOWER(%s))", array_merge( array( $table ), $person_fields, array( $like ) ) );
		}
		$where[] = '(' . implode( ' OR ', $search_clauses ) . ')';
	}
	$has_relation_sort = false;
	foreach ( $sort as $rule ) {
		$field = $rule['field'] ?? '';
		if ( isset( $map[ $field ] ) && 'relation' === $map[ $field ]['type'] ) {
			$has_relation_sort = true;
			break;
		}
	}
	if ( ! $has_relation_sort ) {
		$core = array( 'title' => 'p.post_title', 'createdAt' => 'p.post_date_gmt', 'modifiedAt' => 'p.post_modified_gmt', 'id' => 'p.ID' );
		foreach ( array_values( $sort ) as $i => $rule ) {
			$field = $rule['field'];
			if ( 'modifiedAt' === $field ) {
				$joins[] = "LEFT JOIN $wpdb->postmeta t$i ON t$i.post_id=m.record_id AND t$i.meta_key='_wp_mem_modified_at'";
				$column = "COALESCE(t$i.meta_value,p.post_modified_gmt)";
			} elseif ( isset( $core[ $field ] ) ) {
				$column = $core[ $field ];
			} elseif ( isset( $map[ $field ] ) ) {
				$alias   = 's' . $i;
				$joins[] = $wpdb->prepare( 'LEFT JOIN %i %i ON %i.record_id=m.record_id AND %i.slot=0 AND %i.field_key=%s', $table, $alias, $alias, $alias, $alias, $field );
				$column = "s$i." . ( in_array( $map[ $field ]['type'], array( 'number', 'person', 'boolean' ), true ) ? 'num_value' : 'text_value' );
				$order[] = "CASE WHEN $column IS NULL THEN 1 ELSE 0 END";
			} else {
				continue;
			}
			$order[] = $column . ( 'desc' === $rule['direction'] ? ' DESC' : ' ASC' );
		}
	}
	$order[] = 'p.ID ASC';
	$sql = "SELECT p.ID,$label AS bucket FROM $table m INNER JOIN $wpdb->posts p ON p.ID=m.record_id "
		. implode( ' ', $joins ) . ' WHERE ' . implode( ' AND ', $where ) . ' ORDER BY ' . implode( ',', $order );

	// Run the ordered lookup once. Repeating it with OFFSET re-sorts the same
	// candidates for every cache batch and can skip records during concurrent edits.
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Built exclusively from $wpdb->prepare() fragments, $wpdb->prefix table, and allowlisted sort identifiers.
	$rows = $wpdb->get_results( $sql );
	if ( $wpdb->last_error ) {
		return null; // Fall back to authoritative metadata.
	}

	// Retain only the ordered ID-to-bucket map while priming WordPress caches.
	$candidates = array_column( $rows, 'bucket', 'ID' );
	unset( $rows );
	$matches = array();
	$records = array();
	$buckets = array();
	foreach ( array_chunk( $candidates, 200, true ) as $batch ) {
		_prime_post_caches( array_keys( $batch ), false, true );
		foreach ( $batch as $id => $bucket ) {
			if ( (int) get_post_meta( $id, '_wp_mem_db', true ) !== (int) $db_id || ! wp_mem_databases_can_read_post( $id ) ) {
				continue;
			}
			if ( $private_filters || '' !== $search || $has_relation_sort ) {
				$record = wp_mem_databases_format_record( get_post( $id ), $db_id, $schema );
				if ( ( $private_filters || '' !== $search ) && ! wp_mem_record_matches( $record, $private_filters, $map, $search ) ) {
					continue;
				}
				if ( $has_relation_sort ) {
					$records[]      = $record;
					$buckets[ $id ] = (string) $bucket;
					continue;
				}
			}
			$matches[ $id ] = (string) $bucket;
		}
	}
	if ( $has_relation_sort ) {
		// Relation targets are permission-filtered per viewer; sort after authorization to match fallback.
		wp_mem_databases_sort_records( $records, $sort, $map );
		foreach ( $records as $record ) {
			$id             = $record['id'];
			$matches[ $id ] = $buckets[ $id ];
		}
	}
	return $matches;
}
