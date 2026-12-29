<?php
/**
 * Apply the private-by-default policy to existing sites.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Move existing public and scheduled content to core's Private status.
 * The explicitly selected public front page and deliberate publication
 * decisions made in wp-mem survive reactivation.
 */
function wp_mem_privacy_migrate_site() {
	global $wpdb;

	// Legacy database rows belong to their private post type. Changing their
	// status would also change which database members can see them.
	if ( ! wp_mem_migrate_record_pages() ) {
		return false;
	}

	$front_id = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
	$front    = $front_id ? get_post( $front_id ) : null;
	if ( $front && 'page' === $front->post_type && 'publish' === $front->post_status && '' === $front->post_password ) {
		update_post_meta( $front_id, '_wp_mem_explicit_public', '1' );
	}

	$last_id = 0;
	do {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched migration scan of public posts lacking the explicit-public meta flag.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_status FROM {$wpdb->posts}
				WHERE post_type IN ('page', 'post') AND post_status IN ('publish', 'future')
				AND NOT EXISTS (
					SELECT 1 FROM {$wpdb->postmeta}
					WHERE post_id = {$wpdb->posts}.ID AND meta_key = '_wp_mem_explicit_public' AND meta_value = '1'
				)
				AND ID > %d ORDER BY ID LIMIT 100",
				$last_id
			)
		);
		if ( $wpdb->last_error ) {
			return false;
		}
		if ( ! $rows ) {
			break;
		}
		$last_id = (int) end( $rows )->ID;

		// A restricted schedule is already safe. Preserve the date and restore
		// its event if WP-Cron ran while the plugin was inactive.
		foreach ( $rows as $index => $row ) {
			if ( 'future' === $row->post_status && in_array( get_post_meta( $row->ID, '_wp_mem_audience', true ), array( 'private', 'internal' ), true ) ) {
				$post = get_post( $row->ID );
				$args = array( $post->ID );
				if ( false === wp_clear_scheduled_hook( 'publish_future_post', $args ) ) {
					return false;
				}
				if ( ! wp_next_scheduled( 'wp_mem_publish_restricted', $args )
					&& ! wp_schedule_single_event( strtotime( $post->post_date_gmt . ' GMT' ), 'wp_mem_publish_restricted', $args ) ) {
					return false;
				}
				unset( $rows[ $index ] );
			}
		}
		if ( ! $rows ) {
			continue;
		}

		// Limit the write to the status column. A full wp_update_post() on an
		// upgrade would rewrite timestamps and refilter other authors' content.
		$ids          = array_map( 'intval', wp_list_pluck( $rows, 'ID' ) );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dynamic %d placeholders match $ids; status-only bulk UPDATE avoids wp_update_post() rewriting timestamps.
		$updated      = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_status = 'private' WHERE ID IN ($placeholders) AND post_type IN ('page', 'post') AND post_status IN ('publish', 'future') AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = {$wpdb->posts}.ID AND meta_key = '_wp_mem_explicit_public' AND meta_value = '1' )", $ids ) );
		if ( ! $updated ) {
			return false;
		}

		// Use core's transitions to update term counts, invalidate caches and
		// remove pending publish_future_post events for scheduled posts.
		foreach ( $rows as $row ) {
			clean_post_cache( $row->ID );
			$post = get_post( $row->ID );
			if ( $post && 'private' === $post->post_status ) {
				wp_transition_post_status( 'private', $row->post_status, $post );
			}
		}
	} while ( true );

	update_option( 'wp_mem_privacy_version', 1, true );
	return 1 === (int) get_option( 'wp_mem_privacy_version' );
}

/** Updates can skip activation hooks. Finish before front-end, feed or REST queries. */
function wp_mem_privacy_ensure_site( bool $activating = false ): void {
	if ( ! $activating && 1 === (int) get_option( 'wp_mem_privacy_version' ) ) {
		return;
	}
	if ( ! wp_mem_privacy_migrate_site() ) {
		delete_option( 'wp_mem_privacy_version' );
		wp_die(
			esc_html__( 'wp-mem could not finish making this site private. Please retry after checking the database.', 'wp-mem' ),
			'',
			array( 'response' => 503 )
		);
	}
}
add_action( 'init', 'wp_mem_privacy_ensure_site', 11, 0 );

/** Recheck content created while the plugin was inactive, once per site. */
function wp_mem_privacy_activate( bool $network_wide = false ): void {
	if ( ! $network_wide || ! is_multisite() ) {
		wp_mem_privacy_ensure_site( true );
		return;
	}

	$offset = 0;
	do {
		$sites = get_sites(
			array(
				'network_id' => get_current_network_id(),
				'fields'     => 'ids',
				'number'     => 50,
				'offset'     => $offset,
				'orderby'    => 'id',
				'order'      => 'ASC',
			)
		);
		foreach ( $sites as $site_id ) {
			if ( ! wp_is_site_initialized( $site_id ) ) {
				continue;
			}
			switch_to_blog( $site_id );
			try {
				wp_mem_privacy_ensure_site( true );
			} finally {
				restore_current_blog();
			}
		}
		$offset += count( $sites );
	} while ( count( $sites ) === 50 );
}
