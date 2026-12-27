<?php
/**
 * Bind page verification to a saved WordPress revision (#38, #495).
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/** A missing or invalid site option defaults to review on any edit. */
function wp_mem_wiki_change_threshold() {
	return (int) filter_var(
		get_option( 'wp_mem_verification_change_threshold', 0 ),
		FILTER_VALIDATE_INT,
		array( 'options' => array( 'min_range' => 0, 'max_range' => 100 ) )
	);
}

/**
 * Linear comparison of saved bytes, including markup and block attributes.
 * Count substitutions at equal length. For insertions/deletions measure the
 * longer changed span between the common prefix and non-overlapping suffix.
 */
function wp_mem_wiki_exceeds_threshold( $base, $current, $percent ) {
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
function wp_mem_wiki_verified_revision( $id ) {
	$revision_id = (int) get_post_meta( $id, '_wp_mem_verified_revision', true );
	$revision    = $revision_id ? wp_get_post_revision( $revision_id ) : null;
	return $revision && (int) $revision->post_parent === $id && ! wp_is_post_autosave( $revision ) ? $revision : null;
}

/** Only an explicit, authorized review may advance the baseline. */
function wp_mem_wiki_record_baseline( $post, $status ) {
	$id = (int) $post->ID;
	delete_post_meta( $id, '_wp_mem_wiki_review_reason' );
	delete_post_meta( $id, '_wp_mem_verified_revision' );
	if ( 'verified' !== $status ) {
		return;
	}

	// New pages may not yet have a revision. Core skips duplicate revisions.
	wp_save_post_revision( $id );
	foreach ( wp_get_post_revisions( $id ) as $revision ) {
		if ( wp_is_post_autosave( $revision ) ) {
			continue;
		}
		if ( $post->post_title === $revision->post_title && $post->post_content === $revision->post_content ) {
			update_post_meta( $id, '_wp_mem_verified_revision', $revision->ID );
		}
		break;
	}
}

/** Also check saves which landed after the reviewer read the page but before the status write. */
function wp_mem_wiki_confirm_verification( $post ) {
	$id = (int) $post->ID;
	wp_mem_wiki_expiry_refresh_post_cache( $id );
	$current = get_post( $id );
	if ( $current && ( $post->post_title !== $current->post_title || $post->post_content !== $current->post_content ) ) {
		wp_mem_wiki_invalidate_verification( $id );
	}
}

/** Retain the last human review and attribution, retiring only its deadline. */
function wp_mem_wiki_invalidate_verification( $id ) {
	if ( update_post_meta( $id, '_wp_mem_wiki_review_status', 'needs_review', 'verified' ) ) {
		update_post_meta( $id, '_wp_mem_wiki_review_reason', 'content_changed' );
		wp_mem_wiki_expiry_clear_page( $id );
	}
}

/** post_updated sees the actual saved page, including restores and collaborative edits. */
function wp_mem_wiki_check_page_change( $id, $after, $before ) {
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
