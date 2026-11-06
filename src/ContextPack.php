<?php
/**
 * The context pack: what a new session reads first (design, context_pack).
 *
 * In order: a header with the caller, the time and the flags; a Standing
 * section with every active constraint, standing instruction and commitment,
 * whatever its age (D15); the last three closed dailies; the active memories
 * since the last daily, newest first; and an index of the ids the pack cites
 * (P3). The budget is spent in that order. Older dailies go first, then
 * tail bodies; Standing items and tail decisions are never dropped
 * silently. When they do not fit, the pack says `incomplete` and lists the
 * omitted ids for `get` (O7). The header also says when the dreamer is
 * behind, so a stale pack is never mistaken for a current one.
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem;

use DateTimeImmutable;
use WP_Error;
use WP_Post;
use WpMem\Dream\Extractor;
use WpMem\Dream\Runner;

final class ContextPack {

	public const DEFAULT_BUDGET = 8000;
	public const MIN_BUDGET     = 1000;
	public const MAX_BUDGET     = 32000;

	public const DAILIES        = 3;
	/** What the dailies leave free for the tail; the tail itself may use all that remains. */
	public const TAIL_TOKENS    = 1500;
	public const INDEX_TOKENS   = 200;
	public const BODY_CHARS     = 400;
	public const TAIL_BODY_CHARS = 300;

	/** Below this budget the pack carries no dailies (plan 6.5). */
	public const SMALL_BUDGET = 3000;

	/**
	 * The `memory/context-pack` ability.
	 *
	 * @param array<string, mixed>|null $input
	 */
	public static function execute( mixed $input = null ): string|WP_Error {
		$input = is_array( $input ) ? $input : array();
		$user  = wp_get_current_user();
		$pack  = self::build(
			(int) ( $input['budget_tokens'] ?? self::DEFAULT_BUDGET ),
			array(
				'user'    => (string) ( $user->user_login ?? '' ),
				'session' => Abilities::session_label(),
				'overdue' => Runner::instance()->overdue(),
				'offer'   => '' !== ( Abilities::with_offer( array() )['skill_offer'] ?? '' ),
			)
		);
		return $pack['markdown'];
	}

	/**
	 * @param array{user?: string, session?: string, overdue?: list<string>, offer?: bool, now?: int} $context
	 * @return array{markdown: string, tokens_used: int, incomplete: bool, omitted: list<int>, overdue: list<string>, ids: list<int>}
	 */
	public static function build( int $budget, array $context = array() ): array {
		$budget   = max( self::MIN_BUDGET, min( self::MAX_BUDGET, $budget ) );
		$timezone = wp_timezone();
		$now      = ( new DateTimeImmutable( '@' . ( $context['now'] ?? time() ) ) )->setTimezone( $timezone );
		$today    = $now->format( 'Y-m-d' );
		$overdue  = $context['overdue'] ?? array();

		$omitted    = array();
		$incomplete = false;
		$cited      = array();
		$titles     = array();
		$used       = 300;

		// Standing: never dropped silently.
		$standing = array();
		foreach ( self::standing() as $post ) {
			$line = self::item( $post, self::BODY_CHARS, true );
			$cost = Extractor::estimate_tokens( $line );
			if ( $used + $cost > $budget ) {
				$omitted[]  = (int) $post->ID;
				$incomplete = true;
				continue;
			}
			$standing[]               = $line;
			$used                    += $cost;
			$cited[]                  = (int) $post->ID;
			$titles[ (int) $post->ID ] = $post->post_title;
		}

		// The tail and the index keep a reserve; dailies use what is left, newest first.
		$reserve = min( self::TAIL_TOKENS, (int) ( ( $budget - $used ) / 3 ) ) + self::INDEX_TOKENS;
		$dailies  = array();
		$last     = null;
		$rejected = array();
		foreach ( self::dailies( $today ) as $post ) {
			$period = (string) get_post_meta( $post->ID, Model::meta_key( 'period' ), true );
			$last ??= $period;
			if ( '' !== (string) get_post_meta( $post->ID, Model::meta_key( 'redream_rejected' ), true ) ) {
				$rejected[] = $period;
			}
			$text   = self::mark_superseded( (string) preg_replace( '/^(#{1,4}) /m', '##$1 ', trim( $post->post_content ) ) );
			$cost   = Extractor::estimate_tokens( $text );
			if ( $budget < self::SMALL_BUDGET || $used + $cost > $budget - $reserve ) {
				$omitted[] = (int) $post->ID;
				continue;
			}
			array_unshift( $dailies, $text . "\n\nDaily id: [[m:" . $post->ID . ']]' );
			$used                    += $cost;
			$titles[ (int) $post->ID ] = $post->post_title;
			preg_match_all( '/\[\[m:(\d+)\]\]/', $text, $matches );
			array_push( $cited, ...array_map( 'intval', $matches[1] ) );
		}

		// The raw tail: bodies while they fit, then titles, ids always.
		$since     = null === $last ? $now->modify( '-48 hours' ) : DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $last . ' 23:59:59', $timezone );
		$tail      = array();
		$tail_used = 0;
		// The tail may use whatever the dailies left: a busy day must not hide its decisions while budget remains.
		$tail_cap  = max( 0, $budget - $used - self::INDEX_TOKENS );
		$in_standing = array_flip( $cited );
		foreach ( self::tail( false === $since ? $now->modify( '-48 hours' ) : $since ) as $post ) {
			if ( isset( $in_standing[ (int) $post->ID ] ) ) {
				continue; // Already in Standing.
			}
			$full  = self::item( $post, self::TAIL_BODY_CHARS, false );
			$short = self::item( $post, 0, false );
			$line  = $tail_used + Extractor::estimate_tokens( $full ) <= $tail_cap ? $full : $short;
			$cost  = Extractor::estimate_tokens( $line );
			if ( $tail_used + $cost > $tail_cap ) {
				$omitted[]   = (int) $post->ID;
				$incomplete  = $incomplete || 'decision' === get_post_meta( $post->ID, Model::meta_key( 'kind' ), true );
				continue;
			}
			$tail[]                   = $line;
			$tail_used               += $cost;
			$cited[]                  = (int) $post->ID;
			$titles[ (int) $post->ID ] = $post->post_title;
		}
		$used += $tail_used;

		$index = array();
		$size  = 0;
		foreach ( array_values( array_unique( $cited ) ) as $id ) {
			$title = $titles[ $id ] ?? (string) get_the_title( $id );
			$line  = sprintf( '- [[m:%d]] %s', $id, $title );
			$size += Extractor::estimate_tokens( $line );
			if ( $size > self::INDEX_TOKENS ) {
				break;
			}
			$index[] = $line;
		}

		$header = array(
			'# wp-mem context pack',
			'',
			sprintf(
				'Space %s · %s %s%s · wp-mem %s',
				Model::DEFAULT_SPACE,
				$now->format( 'Y-m-d H:i' ),
				$timezone->getName(),
				'' === ( $context['user'] ?? '' ) ? '' : ' · for ' . $context['user'] . ( '' === ( $context['session'] ?? '' ) ? '' : ' (' . $context['session'] . ')' ),
				VERSION
			),
			'Overdue: ' . ( array() === $overdue ? 'no' : 'yes, ' . implode( '; ', $overdue ) . '. Recent work may be missing from this pack.' ),
			'Incomplete: ' . ( $incomplete ? 'yes, items the pack must carry did not fit the budget; get them by id.' : 'no' ),
		);
		if ( array() !== $rejected ) {
			$header[] = 'Re-dream rejected for ' . implode( ', ', array_reverse( $rejected ) ) . ': each daily shown is the last valid one, and memories since may be missing from it.';
		}
		if ( array() !== $omitted ) {
			// Titles let an agent choose what to `get`.
			$header[] = 'Not included for size: ' . implode(
				' · ',
				array_map(
					static fn ( int $id ): string => '[[m:' . $id . ']] ' . mb_strimwidth( (string) get_the_title( $id ), 0, 80, '…' ),
					array_values( array_unique( $omitted ) )
				)
			);
		}
		$header[] = 'Read a memory with `get` before you act on it. A superseded memory appears only where a daily cites it, marked with the memory that replaced it.';
		if ( ! empty( $context['offer'] ) ) {
			$header[] = Abilities::SKILL_OFFER;
		}

		$sections = array(
			implode( "\n", $header ),
			"## Standing\n\nConstraints, standing instructions and commitments, whatever their age.\n\n" . ( array() === $standing ? 'none' : implode( "\n", $standing ) ),
			"## Recent days\n\n" . ( array() === $dailies ? 'none' : implode( "\n\n", $dailies ) ),
			"## Since the last daily\n\n" . ( array() === $tail ? 'none' : implode( "\n", $tail ) ),
			"## Index\n\n" . ( array() === $index ? 'none' : implode( "\n", $index ) ),
		);
		$markdown = implode( "\n\n", $sections ) . "\n";

		return array(
			'markdown'    => $markdown,
			'tokens_used' => Extractor::estimate_tokens( $markdown ),
			'incomplete'  => $incomplete,
			'omitted'     => array_values( array_unique( $omitted ) ),
			'overdue'     => $overdue,
			'ids'         => array_values( array_unique( $cited ) ),
		);
	}

	/**
	 * Marks every citation of a memory superseded since the daily was written, with the
	 * memory that replaced it, so an agent reading an older daily never follows it.
	 */
	private static function mark_superseded( string $text ): string {
		preg_match_all( '/\[\[m:(\d+)\]\]/', $text, $matches );
		$ids = array_values( array_unique( array_map( 'intval', $matches[1] ) ) );
		if ( array() === $ids ) {
			return $text;
		}
		$superseded = get_posts(
			array(
				'post_type'        => Model::POST_TYPE,
				'post_status'      => 'superseded',
				'post__in'         => $ids,
				'fields'           => 'ids',
				'numberposts'      => count( $ids ),
				'no_found_rows'    => true,
				'suppress_filters' => false,
			)
		);
		$by = array();
		foreach ( array_map( 'intval', $superseded ) as $id ) {
			$by[ $id ] = (int) get_post_meta( $id, Model::meta_key( 'superseded_by' ), true );
		}
		if ( array() === $by ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/\[\[m:(\d+)\]\](?! \(superseded)/',
			static fn ( array $match ): string => isset( $by[ (int) $match[1] ] ) ? $match[0] . ' (superseded' . ( $by[ (int) $match[1] ] > 0 ? ' by [[m:' . $by[ (int) $match[1] ] . ']]' : '' ) . ')' : $match[0],
			$text
		);
	}

	/**
	 * One memory as a pack line: title, labels, citation, and a cut body.
	 */
	private static function item( WP_Post $post, int $body_chars, bool $with_date ): string {
		$meta   = static fn ( string $name ): string => (string) get_post_meta( $post->ID, Model::meta_key( $name ), true );
		$class  = $meta( 'use_class' );
		$labels = array_filter( array( $meta( 'kind' ), $meta( 'content_origin' ), 'fact' === $class ? '' : $class, $with_date ? substr( $post->post_date, 0, 10 ) : substr( $post->post_date, 11, 5 ) ) );
		$line   = sprintf( '- **%s** (%s) [[m:%d]]', $post->post_title, implode( ', ', $labels ), $post->ID );
		$body   = trim( $post->post_content );
		if ( $body_chars > 0 && '' !== $body && $body !== $post->post_title ) {
			$body  = mb_strlen( $body ) > $body_chars ? mb_substr( $body, 0, $body_chars ) . '…' : $body;
			$line .= "\n  " . str_replace( "\n", "\n  ", $body );
		}
		return $line;
	}

	/**
	 * @return list<WP_Post>
	 */
	private static function standing(): array {
		return self::posts(
			array(
				'numberposts' => 200,
				'orderby'     => 'date',
				'order'       => 'DESC',
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'relation' => 'AND',
					array(
						'key'     => Model::meta_key( 'kind' ),
						'value'   => Model::MACHINE_KINDS,
						'compare' => 'NOT IN',
					),
					array(
						'relation' => 'OR',
						array(
							'key'     => Model::meta_key( 'use_class' ),
							'value'   => Model::AUTHORITY_CLASSES,
							'compare' => 'IN',
						),
						array(
							'key'   => Model::meta_key( 'kind' ),
							'value' => 'commitment',
						),
					),
				),
			)
		);
	}

	/**
	 * The last closed dailies, newest first.
	 *
	 * @return list<WP_Post>
	 */
	private static function dailies( string $today ): array {
		return self::posts(
			array(
				'numberposts' => self::DAILIES,
				'meta_key'    => Model::meta_key( 'period' ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'orderby'     => 'meta_value',
				'order'       => 'DESC',
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => Model::meta_key( 'kind' ),
						'value' => 'summary',
					),
					array(
						'key'     => Model::meta_key( 'period' ),
						'value'   => $today,
						'compare' => '<',
					),
				),
			)
		);
	}

	/**
	 * Active memories written after the last closed day, newest first.
	 *
	 * @return list<WP_Post>
	 */
	private static function tail( DateTimeImmutable $since ): array {
		return self::posts(
			array(
				'numberposts' => 80,
				'orderby'     => 'date',
				'order'       => 'DESC',
				'date_query'  => array(
					array(
						'after'     => $since->format( 'Y-m-d H:i:s' ),
						'inclusive' => false,
					),
				),
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => Model::meta_key( 'kind' ),
						'value'   => Model::MACHINE_KINDS,
						'compare' => 'NOT IN',
					),
				),
			)
		);
	}

	/**
	 * @param array<string, mixed> $args
	 * @return list<WP_Post>
	 */
	private static function posts( array $args ): array {
		$posts = get_posts(
			$args + array(
				'post_type'        => Model::POST_TYPE,
				'post_status'      => 'publish',
				'no_found_rows'    => true,
				'suppress_filters' => false,
			)
		);
		return array_values( array_filter( $posts, static fn ( $post ): bool => $post instanceof WP_Post ) );
	}
}
