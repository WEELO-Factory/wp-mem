<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function wp_mem_notion_options( mixed $input ): array|WP_Error {
	if ( null === $input || '' === $input ) {
		return array();
	}
	if ( is_string( $input ) && strlen( $input ) <= 262144 ) {
		$input = json_decode( $input, true, 16 );
	}
	if ( ! is_array( $input ) || in_array( null, $input, true ) || array_diff( array_keys( $input ), array( 'roots', 'databases', 'metadata', 'inventory', 'audience' ) )
		|| ! in_array( $input['audience'] ?? 'standard', array( 'standard', 'draft' ), true ) ) {
		return wp_mem_notion_invalid( 'notionOptions' );
	}
	foreach ( array( 'databases', 'metadata', 'inventory', 'roots' ) as $key ) {
		if ( isset( $input[ $key ] ) && ! is_array( $input[ $key ] ) ) {
			return wp_mem_notion_invalid( $key );
		}
	}
	foreach ( $input['inventory'] ?? array() as $id => $state ) {
		if ( ! preg_match( '/^[a-f0-9]{32}$/D', (string) $id ) || ! in_array( $state, array( 'expected', 'directory', 'agent', 'excluded', 'inaccessible', 'deleted' ), true ) ) {
			return wp_mem_notion_invalid( 'inventory' );
		}
	}
	return $input;
}

function wp_mem_notion_source( array $item, array $metadata, array $identities, array &$warnings ): array|WP_Error {
	$id = $item['notionId'];
	if ( ! $id || ! isset( $metadata[ $id ] ) ) {
		return array();
	}
	$info = $metadata[ $id ];
	if ( ! is_array( $info ) || in_array( null, $info, true ) || array_diff( array_keys( $info ), array( 'path', 'icon', 'editedAt', 'toggles', 'mentions' ) )
		|| ! wp_mem_notion_names( $info['toggles'] ?? array() ) || ! is_array( $info['mentions'] ?? array() ) || ! array_is_list( $info['mentions'] ?? array() ) || count( $info['mentions'] ?? array() ) > 100 ) {
		return wp_mem_notion_invalid( $item['path'] );
	}
	if ( 1 !== $identities[ $id ] || ( $info['path'] ?? $item['path'] ) !== $item['path'] ) {
		wp_mem_transfer_push_warning( $warnings, 'metadata_mismatch', __( 'Ignored stale or ambiguous source metadata.', 'wp-mem' ), array( 'path' => $item['path'] ) );
		return array();
	}
	if ( isset( $info['icon'] ) && ( ! is_string( $info['icon'] ) || strlen( $info['icon'] ) > 48 || ! preg_match( '/^\X$/uD', $info['icon'] ) || sanitize_text_field( $info['icon'] ) !== $info['icon'] ) ) {
		return wp_mem_notion_invalid( 'icon' );
	}
	if ( isset( $info['editedAt'] ) && ( ! is_string( $info['editedAt'] ) || ! preg_match( '/^(\d{4})-(\d\d)-(\d\d)(?:T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?Z)?$/D', $info['editedAt'], $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) ) {
		return wp_mem_notion_invalid( 'editedAt' );
	}
	$labels = array();
	foreach ( $info['mentions'] ?? array() as $i => $mention ) {
		if ( ! is_array( $mention ) || array_diff( array_keys( $mention ), array( 'page', 'date', 'text' ) ) || ! is_string( $mention['text'] ?? null ) || '' === trim( $mention['text'] ) || strlen( $mention['text'] ) > 512 || isset( $labels[ $mention['text'] ] ) || isset( $mention['date'] ) === isset( $mention['page'] ) ) {
			return wp_mem_notion_invalid( 'mentions' );
		}
		$labels[ $mention['text'] ] = true;
		if ( isset( $mention['date'] ) && ( ! is_string( $mention['date'] ) || '' === $mention['date'] || ! wp_mem_transfer_convert_csv_cell( $mention['date'], 'date' )['ok'] ) ) {
			return wp_mem_notion_invalid( 'date' );
		}
		if ( isset( $mention['page'] ) && ( ! is_string( $mention['page'] ) || 1 !== ( $identities[ $mention['page'] ] ?? 0 ) ) ) {
			wp_mem_transfer_push_warning( $warnings, 'missing_mention', __( 'A confirmed mention has no unique destination. Kept its text.', 'wp-mem' ), array( 'path' => $item['path'] ) );
			unset( $info['mentions'][ $i ] );
		}
	}
	return $info;
}

function wp_mem_notion_select( array &$pages, array &$databases, array &$records, array &$assets, array $links, array $options, array &$warnings, string $status ): array|WP_Error {
	$inventory = $options['inventory'] ?? array();
	$metadata = $options['metadata'] ?? array();
	$roots = array();
	$coverage = array();
	$allowed = array();
	$selected_ids = array();
	$selected_targets = array();
	$all = array_merge( $pages, $databases, $records );
	$identities = array_count_values( array_filter( array_column( $all, 'notionId' ) ) );
	foreach ( $all as $item ) {
		$path = $item['path'];
		$id = $item['notionId'];
		$state = $inventory[ $id ] ?? 'expected';
		$parent = isset( $item['dbIndex'] ) ? $databases[ $item['dbIndex'] ]['path'] : $item['parentPath'];
		$available = ! in_array( $state, array( 'excluded', 'deleted', 'inaccessible' ), true );
		if ( null === $parent ) {
			$roots[] = array( 'path' => $path, 'available' => $available, 'kind' => $state );
			$available = $available && ( ! isset( $options['roots'] ) || in_array( $path, $options['roots'], true ) );
		}
		$allowed[ $path ] = $available && ( null === $parent || ! empty( $allowed[ $parent ] ) );
		if ( $allowed[ $path ] ) {
			$selected_targets += $links[ $path ] ?? array();
			if ( null !== $id && 1 === ( $identities[ $id ] ?? 0 ) ) {
				$selected_ids[ $id ] = true;
			}
		}
		if ( isset( $inventory[ $id ] ) ) {
			$coverage[ $id ] = 'inaccessible' === $state ? 'inaccessible' : ( $allowed[ $path ] ? 'present' : 'excluded' );
		}
	}
	if ( isset( $options['roots'] ) && ( ! array_is_list( $options['roots'] ) || array_filter( $options['roots'], static fn( $p ) => ! is_string( $p ) ) || array_diff( $options['roots'], array_column( $roots, 'path' ) ) ) ) {
		return wp_mem_notion_invalid( 'roots' );
	}
	foreach ( $inventory as $id => $state ) {
		$coverage[ $id ] ??= 'inaccessible' === $state ? 'inaccessible' : ( in_array( $state, array( 'deleted', 'excluded' ), true ) ? 'excluded' : 'absent' );
	}
	foreach ( array_diff_key( $metadata, $identities ) as $id => $unused ) {
		wp_mem_transfer_push_warning( $warnings, 'metadata_missing', __( 'No matching source for supplied metadata.', 'wp-mem' ), array( 'path' => sanitize_text_field( (string) $id ) ) );
	}
	$partial = in_array( false, $allowed, true ) || array() === ( $options['roots'] ?? null );
	foreach ( $assets as $i => $asset ) {
		$owner = $asset['ownerPagePath'] ?? $asset['ownerRecordPath'] ?? null;
		$include = null !== $owner ? ! empty( $allowed[ $owner ] ) : ! $partial || isset( $selected_targets[ $asset['path'] ] );
		if ( ! $include ) {
			unset( $assets[ $i ] );
		}
	}
	$assets = array_values( $assets );
	foreach ( $pages as $i => $item ) {
		if ( ! $allowed[ $item['path'] ] ) {
			unset( $pages[ $i ] );
		}
	}
	foreach ( $records as $i => $item ) {
		if ( ! $allowed[ $item['path'] ] ) {
			unset( $databases[ $item['dbIndex'] ]['rows'][ $item['rowIndex'] ], $records[ $i ] );
		}
	}
	foreach ( array( &$pages, &$records ) as &$collection ) {
		$collection = array_values( $collection );
		foreach ( $collection as &$item ) {
			$info = wp_mem_notion_source( $item, $metadata, $identities, $warnings );
			if ( is_wp_error( $info ) ) {
				return $info;
			}
			foreach ( $info['mentions'] ?? array() as $key => $mention ) {
				if ( isset( $mention['page'] ) && ! isset( $selected_ids[ $mention['page'] ] ) ) {
					unset( $info['mentions'][ $key ] );
					wp_mem_transfer_push_warning( $warnings, 'excluded_mention', __( 'Mention target is outside the selection.', 'wp-mem' ), array( 'path' => $item['path'] ) );
				}
			}
			$item['source'] = $info;
		}
		unset( $item );
	}
	unset( $collection );
	$draft = 'draft' === ( $options['audience'] ?? 'standard' );
	$db_status = ! $draft && current_user_can( 'publish_pages' ) ? 'private' : 'draft';
	$status = $draft ? 'draft' : $status;
	$settings = $options['databases'] ?? array();
	if ( array_diff( array_keys( $settings ), array_column( $databases, 'path' ) ) ) {
		return wp_mem_notion_invalid( 'databases' );
	}
	foreach ( $databases as $key => &$db ) {
		if ( ! $allowed[ $db['path'] ] ) {
			unset( $databases[ $key ] );
			continue;
		}
		$db['dbStatus'] = $db_status;
		$db['rowCount'] = count( $db['rows'] );
		$choices = $settings[ $db['path'] ] ?? array();
		if ( ! is_array( $choices ) ) {
			return wp_mem_notion_invalid( $db['path'] );
		}
		$result = wp_mem_notion_database( $db, $choices, $warnings );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
	}
	unset( $db );
	return array(
		'roots' => $roots,
		'records' => wp_mem_notion_record_paths( $databases, $records ),
		'coverage' => $coverage,
		'audience' => array( 'pages' => $status, 'databases' => $db_status, 'records' => $status ),
		'notice' => __( 'Only this archive and any supplied inventory can be checked. Directory and agent pages are static copies. No accounts, invitations or automations are created. Source permissions, original authors, icons, edit dates, mentions and view settings cannot be inferred. WordPress records the importer and local dates. Unconfirmed links and dates stay ordinary text or links. Email, URL, people and system properties remain text. Choice lists, colors and groups require confirmation.', 'wp-mem' ),
		'access' => ( 'draft' === $status
			? __( 'In the workspace, draft pages and records are visible to the importer and accounts with a grant. Administrators and Editors can still edit drafts through WordPress and see database names and field definitions.', 'wp-mem' )
			: __( 'The importer, Administrators and Editors with permission to read private content can see private pages, database definitions and records.', 'wp-mem' ) )
			. ' ' . __( 'Records require database and row access. Subscribers and signed-out visitors receive no access by default. Nothing is published. WordPress roles prevent a guarantee of author-only access.', 'wp-mem' ),
	);
}

function wp_mem_notion_record_paths( array $databases, array $records ): array {
	$paths = array();
	foreach ( $records as $record ) {
		$paths[ $record['dbIndex'] ][ $record['rowIndex'] ] = $record['path'];
	}
	$items = array();
	foreach ( $databases as $key => $db ) {
		foreach ( array_keys( $db['rows'] ) as $index ) {
			$items[] = $paths[ $key ][ $index ] ?? $db['path'] . ' · ' . sprintf( __( 'Row %d', 'wp-mem' ), wp_mem_transfer_csv_source_line( $index ) );
		}
	}
	return $items;
}

function wp_mem_notion_store_source( int $post_id, array $item ): void {
	if ( isset( $item['source']['icon'] ) ) {
		update_post_meta( $post_id, '_wp_mem_icon', wp_slash( $item['source']['icon'] ) );
	}
	if ( isset( $item['source']['editedAt'] ) ) {
		update_post_meta( $post_id, '_wp_mem_notion_edited_at', $item['source']['editedAt'] );
	}
}

function wp_mem_notion_totals( array $pages, array $databases, array $assets ): array {
	$records = 0;
	$rejected = 0;
	foreach ( $databases as $db ) {
		$records += $db['importedCount'] ?? $db['rowCount'];
		$rejected += $db['rejectedCount'] ?? 0;
	}
	return array( 'pages' => count( $pages ), 'databases' => count( $databases ), 'records' => $records, 'attachments' => count( $assets ), 'rejected' => $rejected );
}

function wp_mem_notion_warnings( array $warnings ): array {
	$grouped = array();
	foreach ( $warnings as $warning ) {
		$count = $warning['count'] ?? 1;
		unset( $warning['count'] );
		$key = (string) wp_json_encode( $warning );
		if ( isset( $grouped[ $key ] ) ) {
			$grouped[ $key ]['count'] += $count;
		} else {
			$grouped[ $key ] = $warning + array( 'count' => $count );
		}
	}
	return array_values( $grouped );
}
