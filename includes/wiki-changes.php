<?php

defined( 'ABSPATH' ) || exit;


function wp_mem_wiki_change_threshold(): int {
	return (int) filter_var(
		get_option( 'wp_mem_verification_change_threshold', 0 ),
		FILTER_VALIDATE_INT,
		array( 'options' => array( 'min_range' => 0, 'max_range' => 100 ) )
	);
}


function wp_mem_wiki_exceeds_threshold( string $base, string $current, int $percent ): bool {
	if ( $base === $current ) {
		return false;
	}
	$old = strlen( $base );
	$new = strlen( $current );
	if ( ! $percent || ! $old ) {
		return true;
	}
	if ( $old === $new ) {
		$changed = $old - count_chars( $base ^ $current )[0];
	} else {
		$limit = min( $old, $new );
		$start = 0;
		while ( $start < $limit && $base[ $start ] === $current[ $start ] ) {
			++$start;
		}
		$end = 0;
		while ( $start + $end < $limit && $base[ $old - $end - 1 ] === $current[ $new - $end - 1 ] ) {
			++$end;
		}
		$changed = max( $old, $new ) - $start - $end;
	}
	return 100 * $changed > $percent * $old;
}

/** Never use an autosave or another page's revision, including after an import. */
function wp_mem_wiki_verified_revision( mixed $id ): mixed {
	$revision_id = (int) get_post_meta( $id, '_wp_mem_verified_revision', true );
	$revision    = $revision_id ? wp_get_post_revision( $revision_id ) : null;
	return $revision && (int) $revision->post_parent === $id && ! wp_is_post_autosave( $revision ) ? $revision : null;
}


function wp_mem_wiki_record_baseline( mixed $post, string $status ): void {
	$id = (int) $post->ID;
	delete_post_meta( $id, '_wp_mem_wiki_review_reason' );
	delete_post_meta( $id, '_wp_mem_verified_revision' );
	if ( 'verified' !== $status ) {
		return;
	}

	// New pages may not yet have a revision. A competing edit may already
	// be newer, so look for the exact title and content the reviewer saw.
	wp_save_post_revision( $id );
	foreach ( wp_get_post_revisions( $id ) as $revision ) {
		if ( wp_is_post_autosave( $revision ) ) {
			continue;
		}
		if ( $post->post_title === $revision->post_title && $post->post_content === $revision->post_content ) {
			update_post_meta( $id, '_wp_mem_verified_revision', $revision->ID );
			break;
		}
	}
}


function wp_mem_wiki_confirm_verification( mixed $post ): void {
	$id = (int) $post->ID;
	wp_mem_wiki_expiry_refresh_post_cache( $id );
	$current = get_post( $id );
	if ( $current ) {
		wp_mem_wiki_check_page_change( $id, $current, $post );
	}
}


function wp_mem_wiki_invalidate_verification( mixed $id ): void {
	if ( update_post_meta( $id, '_wp_mem_wiki_review_status', 'needs_review', 'verified' ) ) {
		update_post_meta( $id, '_wp_mem_wiki_review_reason', 'content_changed' );
		wp_mem_wiki_expiry_clear_page( $id );
	}
}


function wp_mem_wiki_check_page_change( mixed $id, mixed $after, mixed $before ): void {
	if ( 'page' !== $after->post_type || ( $after->post_title === $before->post_title && $after->post_content === $before->post_content ) ) {
		return;
	}
	if ( 'verified' !== wp_mem_wiki_expiry_get_page_state( $id )['effectiveStatus'] ) {
		return;
	}
	$threshold = wp_mem_wiki_change_threshold();
	$baseline  = $threshold ? wp_mem_wiki_verified_revision( $id ) : null;
	if ( ! $baseline
		|| wp_mem_wiki_exceeds_threshold( $baseline->post_title, $after->post_title, $threshold )
		|| wp_mem_wiki_exceeds_threshold( $baseline->post_content, $after->post_content, $threshold ) ) {
		wp_mem_wiki_invalidate_verification( $id );
	}
}
add_action( 'post_updated', 'wp_mem_wiki_check_page_change', 20, 3 );
