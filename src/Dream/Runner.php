<?php
/**
 * The dreamer's clock and bookkeeping (D6, R7).
 *
 * Stage 1 runs every 15 minutes as a WP-Cron event over lines not yet
 * digested: per capture, in line order, one unit per day and at most about
 * 20,000 filtered tokens, so a decision is in the raw tail within half an
 * hour of the turn that made it. The daily runs at 03:05 site time: it
 * finishes stage 1 for the closed days, then summarizes each of the last
 * three. `wp memory dream --due` runs the same path from WP-CLI.
 *
 * Every unit has a row in the units table, which is also its lease: the row
 * is claimed atomically, a failed unit is retried by the next run, and a
 * unit that failed three times is skipped and listed for the owner. Stage 1
 * stops for the day at a budget of 1,000,000 provider-reported input tokens,
 * accrued across runs (A8); the day goes on once the owner raises the
 * budget, and gets its daily when stage 1 has read it all. A unit's
 * supersessions are recorded on its row, with the values they replace,
 * before they are made, and made only as it commits; a unit that failed or
 * died is re-run after those changes are reverted and what it wrote is
 * retired (O3).
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Dream;

use Closure;
use DateTimeImmutable;
use WP_Error;
use WpMem\AiClient;
use WpMem\Capture;
use WpMem\Model;
use WpMem\Store\ChunkStore;
use WpMem\Store\UnitStore;
use WpMem\Store\WpdbUnitStore;
use WpMem\Transcript;

final class Runner {

	public const STAGE1_HOOK = 'wpmem_stage1';
	public const DAILY_HOOK  = 'wpmem_daily';
	public const INTERVAL    = 'wpmem_fifteen_minutes';

	public const LEASE_SECONDS     = 600;
	public const MAX_UNITS_PER_RUN = 6;
	public const MAX_RUN_SECONDS   = 240;
	public const MAX_ATTEMPTS      = 3;

	/**
	 * Budgets (design, Budgets). Stage 1 per day, re-set from the PR3 backfill and the live
	 * days after it (planning/acceptance.md); the daily per call, provisional.
	 */
	public const STAGE1_BUDGET = 1000000;
	public const DAILY_BUDGET  = 50000;

	public const DAILY_HOUR   = 3;
	public const DAILY_MINUTE = 5;

	/** Closed days the 03:05 run checks; an unchanged day costs no call. */
	public const DAYS_BACK = 3;

	/** Closed days status checks for a valid daily: the coverage watermark. */
	public const COVERAGE_DAYS = 30;

	public const BUDGET_OPTION   = 'wpmem_budget_exceeded';
	public const LAST_RUN_OPTION = 'wpmem_last_daily_run';

	/** Closed days whose memories changed after, or without, their daily: day => cause, since, attempts. */
	public const DIRTY_OPTION = 'wpmem_dirty_days';

	/** Failed attempts at a day's daily (quarantined, or a rejected re-dream) before it waits for the owner. */
	public const DAILY_ATTEMPTS = 2;

	/** Raw transcript bytes one unit may span: a day of large tool results ends its unit early. */
	private const PLAN_BYTES = 64 * 1024 * 1024;

	/** Lines before a unit read for its context. */
	private const CONTEXT_LINES = 40;

	/**
	 * Provider input tokens per estimated token of a unit's filtered text, overhead included,
	 * until the site has its own done units to measure: 25 units on 2026-11-06 gave 2.24.
	 */
	public const DEFAULT_TOKEN_RATIO = 2.24;

	/** Output tokens a stage-1 unit used on average in the same run. */
	public const DEFAULT_OUTPUT_PER_UNIT = 2800;

	/** What status and packs say while no model is connected. */
	public const DREAMING_OFF = 'dreaming is off until an AI provider is connected in Settings, Connectors';

	private static ?self $instance = null;

	/** Whether a model is connected, asked once per run. */
	private ?bool $is_ready = null;

	/**
	 * @param Closure      $extract   fn( array $unit, array $parts, array $context ): array|WP_Error, Extractor::extract by default.
	 * @param Closure      $summarize fn( string $day, int $budget, bool $accept_loss ): array|WP_Error, Daily::summarize by default.
	 * @param Closure|null $ready     fn(): bool, whether a model can generate text; null means it always can.
	 */
	public function __construct(
		private ChunkStore $chunks,
		private UnitStore $units,
		private Closure $extract,
		private Closure $summarize,
		private ?Closure $ready = null
	) {}

	public static function instance(): self {
		if ( null === self::$instance ) {
			$ai             = AiClient::make();
			$extractor      = new Extractor( $ai );
			$daily          = new Daily( $ai );
			self::$instance = new self(
				Capture::instance()->chunks(),
				new WpdbUnitStore(),
				static fn ( array $unit, array $parts, array $context ): array|WP_Error => $extractor->extract( $unit, $parts, $context ),
				static fn ( string $day, int $budget, bool $accept_loss = false ): array|WP_Error => $daily->summarize( $day, $budget, $accept_loss ),
				static fn (): bool => $ai->ready()
			);
		}
		return self::$instance;
	}

	/**
	 * Without a connected model every unit would fail and spend one of its
	 * attempts, so stage 1 and the daily wait instead, and say why.
	 */
	private function ready(): bool {
		if ( null === $this->is_ready ) {
			$this->is_ready = null === $this->ready || true === ( $this->ready )();
		}
		return $this->is_ready;
	}

	private function has_backlog(): bool {
		return array() !== $this->backlog();
	}

	/**
	 * Captures with lines stage 1 has not read, and may: a capture a backfill holds waits for the owner.
	 *
	 * @return array<int, array{from: int, held: int}> Capture id => first undigested line and last line held.
	 */
	private function backlog(): array {
		$digested = $this->units->digested_by_capture();
		$backlog  = array();
		foreach ( $this->chunks->held_by_capture() as $capture_id => $held ) {
			$from = ( $digested[ $capture_id ] ?? 0 ) + 1;
			if ( $from <= $held && ! Capture::on_hold( (int) $capture_id ) ) {
				$backlog[ (int) $capture_id ] = array(
					'from' => $from,
					'held' => (int) $held,
				);
			}
		}
		return $backlog;
	}

	public static function use( ?self $runner ): void {
		self::$instance = $runner;
	}

	public static function register(): void {
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected
		add_action( self::STAGE1_HOOK, array( self::class, 'cron_stage1' ) );
		add_action( self::DAILY_HOOK, array( self::class, 'cron_daily' ) );
		add_action( 'init', array( self::class, 'schedule' ), 30 );
	}

	/**
	 * @param array<string, array<string, mixed>> $schedules
	 * @return array<string, array<string, mixed>>
	 */
	public static function schedules( array $schedules ): array {
		$schedules[ self::INTERVAL ] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => 'Every 15 minutes (wp-mem stage 1)',
		);
		return $schedules;
	}

	/**
	 * Schedules both events when missing: deploys never run the activation hook.
	 */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::STAGE1_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::INTERVAL, self::STAGE1_HOOK );
		}
		if ( false === wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_single_event( self::next_daily_time( time() ), self::DAILY_HOOK );
		}
	}

	/**
	 * The next 03:05 in the site's timezone, as a single event each day, so a
	 * daylight-saving change never moves it.
	 */
	public static function next_daily_time( int $now ): int {
		$local = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() );
		$next  = $local->setTime( self::DAILY_HOUR, self::DAILY_MINUTE );
		if ( $next->getTimestamp() <= $now ) {
			$next = $local->modify( '+1 day' )->setTime( self::DAILY_HOUR, self::DAILY_MINUTE );
		}
		return $next->getTimestamp();
	}

	public static function cron_stage1(): void {
		self::instance()->stage1();
	}

	public static function cron_daily(): void {
		try {
			self::instance()->due();
		} finally {
			wp_schedule_single_event( self::next_daily_time( time() + MINUTE_IN_SECONDS ), self::DAILY_HOOK );
		}
	}

	/**
	 * Digests undigested lines in the order they happened, across captures: each step runs
	 * the unit, of any capture, whose first turn is the earliest. So a later reversal is read
	 * after the statement it reverses even when the two are in different sessions, and can
	 * supersede it (O4). A unit that fails or is busy ends the run, so the next run retries it
	 * before anything later; a unit that keeps failing is skipped after three attempts.
	 *
	 * @param string|null $until_day Stop at units of later days (the daily's own catch-up).
	 * @return array{units: list<array<string, mixed>>, budget_exceeded: list<string>, waiting?: string}
	 */
	public function stage1( int $max_units = self::MAX_UNITS_PER_RUN, ?string $until_day = null ): array {
		$started = time();
		$report  = array(
			'units'           => array(),
			'budget_exceeded' => array(),
		);
		$backlog = $this->backlog();
		if ( array() === $backlog ) {
			return $report;
		}
		if ( ! $this->ready() ) {
			return $report + array( 'waiting' => 'no_model' );
		}
		$heads = array();
		while ( count( $report['units'] ) < $max_units && time() - $started <= self::MAX_RUN_SECONDS ) {
			foreach ( $backlog as $capture_id => $range ) {
				if ( ! array_key_exists( $capture_id, $heads ) ) {
					$heads[ $capture_id ] = $this->plan( $capture_id, $range['from'], $range['held'] );
				}
			}
			$next = self::earliest( $heads, $until_day );
			if ( null === $next ) {
				break;
			}
			$capture_id = (int) $next['capture_id'];
			$window     = (string) get_post_meta( $capture_id, Model::meta_key( 'dream_from' ), true );
			if ( '' !== $window && $next['day'] < $window ) {
				$outcome = $this->skip_before_window( $next, $backlog[ $capture_id ]['held'], $window );
			} elseif ( $this->units->tokens_on( 'extract', $next['day'] ) >= self::budget( 'stage1' ) ) {
				// The day waits for the owner; this capture's later units wait with it.
				$this->exceeded( $next['day'], 'extract' );
				$report['budget_exceeded'][] = $next['day'];
				unset( $backlog[ $capture_id ], $heads[ $capture_id ] );
				continue;
			} else {
				// A day that had stopped is under the budget again: the owner raised it.
				$this->lift( $next['day'], 'extract' );
				$outcome = $this->run_unit( $next );
			}
			$report['units'][] = $outcome;
			if ( ! in_array( $outcome['status'], UnitStore::DIGESTED, true ) ) {
				break;
			}
			unset( $heads[ $capture_id ] );
			$backlog[ $capture_id ]['from'] = (int) $outcome['last_line'] + 1;
			if ( $backlog[ $capture_id ]['from'] > $backlog[ $capture_id ]['held'] ) {
				unset( $backlog[ $capture_id ] );
			}
		}
		$report['budget_exceeded'] = array_values( array_unique( $report['budget_exceeded'] ) );
		return $report;
	}

	/**
	 * The planned unit whose first turn happened first; ties go to the older capture.
	 *
	 * @param array<int, array<string, mixed>|null> $heads Capture id => its next unit.
	 * @return array<string, mixed>|null
	 */
	private static function earliest( array $heads, ?string $until_day ): ?array {
		$next = null;
		foreach ( $heads as $plan ) {
			if ( null === $plan || ( null !== $until_day && $plan['day'] > $until_day ) ) {
				continue;
			}
			if ( null === $next || array( $plan['start'], $plan['capture_id'] ) < array( $next['start'], $next['capture_id'] ) ) {
				$next = $plan;
			}
		}
		return $next;
	}

	/**
	 * The 03:05 run: a regular stage-1 pass, then the last closed days and every dirty day,
	 * oldest first. A day that failed twice waits for the owner.
	 *
	 * @return array<string, mixed>
	 */
	public function due( ?int $now = null ): array {
		$now    = $now ?? time();
		$local  = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() );
		$report = array(
			'stage1' => $this->stage1(),
			'days'   => array(),
		);
		$days = array_keys( $this->dirty() );
		for ( $back = self::DAYS_BACK; $back >= 1; $back-- ) {
			$days[] = $local->modify( "-{$back} day" )->format( 'Y-m-d' );
		}
		$days = array_values( array_unique( $days ) );
		sort( $days );
		foreach ( $days as $day ) {
			if ( $this->waiting_for_owner( $day ) ) {
				$report['days'][] = array(
					'day'    => $day,
					'status' => 'waiting_for_owner',
				);
				continue;
			}
			$report['days'][] = $this->dream_day( $day, $now );
		}
		update_option( self::LAST_RUN_OPTION, gmdate( 'Y-m-d\TH:i:s\Z', $now ), false );
		return $report;
	}

	/**
	 * @return array<string, array{cause: string, since: string, attempts: int}>
	 */
	public function dirty(): array {
		return (array) get_option( self::DIRTY_OPTION, array() );
	}

	/**
	 * Marks a closed day for the next 03:05 run: memories of it changed after its daily, or
	 * it has none yet. Today is never dirty; its daily comes after it closes.
	 */
	public function mark_dirty( string $day, string $cause, ?int $now = null ): void {
		$today = ( new DateTimeImmutable( '@' . ( $now ?? time() ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' );
		$dirty = $this->dirty();
		if ( $day >= $today || isset( $dirty[ $day ] ) ) {
			return;
		}
		$dirty[ $day ] = array(
			'cause'    => $cause,
			'since'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'attempts' => 0,
		);
		update_option( self::DIRTY_OPTION, $dirty, false );
	}

	private function waiting_for_owner( string $day ): bool {
		return (int) ( $this->dirty()[ $day ]['attempts'] ?? 0 ) >= self::DAILY_ATTEMPTS;
	}

	/**
	 * Settles a day's dirty mark after an attempt at its daily: a valid daily clears it, a
	 * quarantined daily or a rejected re-dream counts as a failed attempt.
	 */
	private function after_daily( string $day, string $status ): void {
		$dirty = $this->dirty();
		if ( in_array( $status, array( 'inserted', 'updated', 'unchanged', 'quiet' ), true ) ) {
			if ( isset( $dirty[ $day ] ) ) {
				unset( $dirty[ $day ] );
				update_option( self::DIRTY_OPTION, $dirty, false );
			}
			return;
		}
		if ( in_array( $status, array( 'quarantined', 'rejected' ), true ) ) {
			$dirty[ $day ] = array(
				'cause'    => $status,
				'since'    => (string) ( $dirty[ $day ]['since'] ?? gmdate( 'Y-m-d\TH:i:s\Z' ) ),
				'attempts' => (int) ( $dirty[ $day ]['attempts'] ?? 0 ) + 1,
			);
			update_option( self::DIRTY_OPTION, $dirty, false );
		}
	}

	/**
	 * Finishes stage 1 for the day, then writes or refreshes its daily. The owner's run
	 * (`wp memory dream --day`) starts the day's attempts over, and may accept a re-dream
	 * the 25% guard would reject.
	 *
	 * @return array<string, mixed>
	 */
	public function dream_day( string $day, ?int $now = null, bool $owner = false, bool $accept_loss = false ): array {
		if ( $owner && isset( $this->dirty()[ $day ] ) ) {
			$dirty                       = $this->dirty();
			$dirty[ $day ]['attempts'] = 0;
			update_option( self::DIRTY_OPTION, $dirty, false );
		}
		$today = ( new DateTimeImmutable( '@' . ( $now ?? time() ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' );
		if ( $day >= $today ) {
			return array(
				'day'    => $day,
				'status' => 'not_closed',
			);
		}
		if ( ! $this->ready() && ( $this->backlog_through( $day ) || Daily::has_inputs( $day ) ) ) {
			return array(
				'day'    => $day,
				'status' => 'no_model',
			);
		}
		$stage1 = $this->stage1( 50, $day );
		$report = array(
			'day'          => $day,
			'stage1_units' => count( $stage1['units'] ),
		);
		if ( $this->backlog_through( $day ) ) {
			$stopped = 'extract' === ( ( (array) get_option( self::BUDGET_OPTION, array() ) )[ $day ]['stage'] ?? '' );
			return $report + array( 'status' => $stopped ? 'budget_exceeded' : 'waiting_for_stage1' );
		}
		// Stage 1 has read the whole day, so its stop no longer holds. The daily's own budget
		// is checked again by the summary, before any call, in case the owner raised it.
		$this->lift( $day, 'extract' );
		$row = $this->units->claim( 'daily', 0, $day, 0, 0, self::LEASE_SECONDS, true );
		if ( null === $row ) {
			return $report + array( 'status' => 'busy' );
		}
		$result = ( $this->summarize )( $day, self::budget( 'daily' ), $accept_loss );
		if ( $result instanceof WP_Error ) {
			$this->units->finish( (int) $row['id'], (string) $row['lease_token'], array( 'status' => 'failed', 'error' => self::error_text( $result ) ) );
			return $report + array(
				'status' => 'failed',
				'error'  => $result->get_error_code(),
			);
		}
		if ( 'budget_exceeded' === $result['status'] ) {
			$this->exceeded( $day, 'daily', (int) ( $result['tokens'] ?? 0 ) );
		} else {
			$this->lift( $day );
		}
		$this->after_daily( $day, (string) $result['status'] );
		$this->units->finish(
			(int) $row['id'],
			(string) $row['lease_token'],
			array(
				'status'         => 'done',
				'model'          => (string) ( $result['model'] ?? '' ),
				'prompt_version' => Daily::PROMPT_VERSION,
				'input_hash'     => (string) ( $result['input_hash'] ?? '' ),
				// A re-dream adds to what the day already cost; an unchanged day adds nothing.
				'tokens_in'      => (int) $row['tokens_in'] + (int) ( $result['tokens_in'] ?? 0 ),
				'tokens_out'     => (int) $row['tokens_out'] + (int) ( $result['tokens_out'] ?? 0 ),
				'cost_usd'       => $result['cost_usd'] ?? null,
				'output_ids'     => (string) wp_json_encode( isset( $result['id'] ) ? array( (int) $result['id'] ) : array() ),
				'error'          => 'budget_exceeded' === $result['status'] ? 'budget_exceeded' : null,
			)
		);
		return $report + array_intersect_key( $result, array_flip( array( 'status', 'id', 'inputs', 'tokens_in', 'tokens_out', 'failures', 'revision' ) ) );
	}

	/**
	 * Lets stage 1 read captures again from their first line: the owner's re-dream, after a
	 * prompt or rule change. Each extract unit is marked reset, which counts as not digested;
	 * the status changes it made are reverted and what it wrote is retired, never deleted;
	 * the days it covered become dirty; the capture's running digest starts over.
	 *
	 * @param list<int> $capture_ids
	 * @return array<int, array{units: int, retired: int}> Capture id => what was reset.
	 */
	public function reset( array $capture_ids ): array {
		$report = array();
		foreach ( $capture_ids as $capture_id ) {
			$rows    = $this->units->reset_capture( $capture_id );
			$retired = 0;
			foreach ( $rows as $row ) {
				$this->revert_changes( $row );
				$retired += $this->retire_outputs( (int) $row['id'] );
				$this->mark_dirty( (string) $row['day'], 'reset' );
			}
			if ( array() !== $rows ) {
				wp_update_post(
					wp_slash(
						array(
							'ID'           => $capture_id,
							'post_content' => 'Digest pending: stage 1 has not read this session yet.',
						)
					)
				);
			}
			$report[ $capture_id ] = array(
				'units'   => count( $rows ),
				'retired' => $retired,
			);
		}
		return $report;
	}

	/**
	 * What `wp memory status` prints: backlog and gaps per capture, the chunk
	 * store, units, the last week of dailies, budgets and the schedule.
	 *
	 * @return array<string, mixed>
	 */
	public function status( ?int $now = null ): array {
		$now      = $now ?? time();
		$local    = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() );
		$held     = $this->chunks->held_by_capture();
		$digested = $this->units->digested_by_capture();

		$attention = array();
		$oldest    = null;
		foreach ( $held as $capture_id => $through ) {
			if ( Capture::on_hold( (int) $capture_id ) ) {
				continue; // Listed under held_for_review.
			}
			$done = $digested[ $capture_id ] ?? 0;
			$gap  = (string) get_post_meta( $capture_id, Model::meta_key( 'last_gap' ), true );
			$seen = '' === $gap ? false : strtotime( (string) ( json_decode( $gap, true )['reported_gmt'] ?? '' ) );
			if ( false === $seen || $seen < $now - 7 * DAY_IN_SECONDS ) {
				$gap = ''; // Gap reports older than a week are history.
			}
			if ( $through <= $done && '' === $gap ) {
				continue;
			}
			$entry = array(
				'capture_id'       => $capture_id,
				'capture_key'      => (string) get_post_meta( $capture_id, Model::meta_key( 'capture_key' ), true ),
				'held_through'     => $through,
				'digested_through' => $done,
			);
			if ( $through > $done ) {
				$rows                       = $this->chunks->rows( $capture_id, array( 'stored' ), $done + 1 );
				$entry['backlog_since_gmt'] = $rows[0]['created_gmt'] ?? null;
				if ( null !== $entry['backlog_since_gmt'] && ( null === $oldest || $entry['backlog_since_gmt'] < $oldest ) ) {
					$oldest = $entry['backlog_since_gmt'];
				}
			}
			if ( '' !== $gap ) {
				$entry['failed_attempts'] = (int) get_post_meta( $capture_id, Model::meta_key( 'failed_attempts' ), true );
				$entry['last_gap']        = json_decode( $gap, true );
			}
			$attention[] = $entry;
		}

		$dailies = array();
		$tokens  = array();
		for ( $back = 1; $back <= 7; $back++ ) {
			$day       = $local->modify( "-{$back} day" )->format( 'Y-m-d' );
			$id     = Daily::find( $day );
			$status = null === $id ? ( Daily::has_inputs( $day ) ? 'missing' : 'quiet' ) : (string) get_post_status( $id );
			if ( null !== $id && '' !== (string) get_post_meta( $id, Model::meta_key( 'redream_rejected' ), true ) ) {
				$status = $this->waiting_for_owner( $day ) ? 're-dream rejected, waiting for the owner' : 're-dream rejected, retry pending';
			} elseif ( 'quarantine' === $status && $this->waiting_for_owner( $day ) ) {
				$status = 'quarantine, waiting for the owner';
			}
			$dailies[] = array(
				'day'    => $day,
				'daily'  => $id,
				'status' => $status,
			);
		}
		for ( $back = 0; $back <= self::DAYS_BACK; $back++ ) {
			$day            = $local->modify( "-{$back} day" )->format( 'Y-m-d' );
			$tokens[ $day ] = array(
				'extract' => $this->units->tokens_on( 'extract', $day ),
				'daily'   => $this->units->tokens_on( 'daily', $day ),
			);
		}

		// Coverage: every closed day with memories needs a valid daily; a quarantined one is no coverage.
		$uncovered = array();
		$last      = null;
		for ( $back = self::COVERAGE_DAYS; $back >= 1; $back-- ) {
			$day = $local->modify( "-{$back} day" )->format( 'Y-m-d' );
			$id  = Daily::find( $day );
			if ( null !== $id && 'publish' === get_post_status( $id ) ) {
				$last = $day;
			} elseif ( Daily::has_inputs( $day ) ) {
				$uncovered[] = $day;
			}
		}
		$midnight = $local->setTime( 0, 0 )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );

		$next = static function ( string $hook ): ?string {
			$time = wp_next_scheduled( $hook );
			return false === $time ? null : gmdate( 'Y-m-d\TH:i:s\Z', (int) $time );
		};
		return array(
			'generated_gmt'        => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
			'timezone'             => wp_timezone()->getName(),
			'dreaming'             => $this->ready() ? 'on' : self::DREAMING_OFF,
			'captures'             => count( $held ),
			'attention'            => $attention,
			'held_for_review'      => $this->held_for_review(),
			'oldest_backlog_gmt'   => $oldest,
			'chunks'               => $this->chunks->totals(),
			'stored_bytes_30_days' => $this->chunks->stored_bytes_since( gmdate( 'Y-m-d H:i:s', $now - 30 * DAY_IN_SECONDS ) ),
			'units'                => $this->units->counts(),
			'failed_units'         => array_map(
				static fn ( array $row ): array => array_intersect_key( $row, array_flip( array( 'id', 'stage', 'capture_id', 'day', 'first_line', 'last_line', 'status', 'attempts', 'error' ) ) ),
				$this->units->recent( array( 'failed', 'skipped' ), 10 )
			),
			'dailies'              => $dailies,
			'last_dreamed_day'     => $last,
			'coverage'             => array(
				'watermark' => $uncovered[0] ?? null,
				'uncovered' => $uncovered,
			),
			'daily_problems'       => Daily::problems(),
			'contradictions'       => Daily::contradictions(),
			'redactions'           => array_sum( array_column( $this->chunks->totals(), 'redactions' ) ),
			'spent_today'          => $this->units->spent_since( $midnight ),
			'tokens'               => $tokens,
			'budgets'              => array(
				'stage1' => self::budget( 'stage1' ),
				'daily'  => self::budget( 'daily' ),
			),
			'dirty_days'           => $this->dirty(),
			'budget_exceeded'      => (array) get_option( self::BUDGET_OPTION, array() ),
			'last_daily_run'       => (string) get_option( self::LAST_RUN_OPTION, '' ),
			'next'                 => array(
				'stage1' => $next( self::STAGE1_HOOK ),
				'daily'  => $next( self::DAILY_HOOK ),
			),
		);
	}

	/**
	 * Why a context pack should say it may be stale: no daily for yesterday
	 * after 04:00, or stage 1 more than an hour behind.
	 *
	 * @return list<string>
	 */
	public function overdue( ?int $now = null ): array {
		$now     = $now ?? time();
		$local   = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() );
		$reasons = array();
		$day     = $local->modify( '-1 day' )->format( 'Y-m-d' );
		if ( (int) $local->format( 'G' ) >= self::DAILY_HOUR + 1 && null === Daily::find( $day ) && Daily::has_inputs( $day ) ) {
			$reasons[] = "no daily for {$day} yet";
		}
		foreach ( $this->backlog() as $capture_id => $range ) {
			if ( ! $this->ready() ) {
				$reasons[] = self::DREAMING_OFF;
				break;
			}
			$rows = $this->chunks->rows( $capture_id, array( 'stored' ), $range['from'] );
			if ( isset( $rows[0]['created_gmt'] ) && strtotime( $rows[0]['created_gmt'] . ' UTC' ) < $now - HOUR_IN_SECONDS ) {
				$reasons[] = 'stage 1 is more than an hour behind';
				break;
			}
		}
		return $reasons;
	}

	/**
	 * The next unit of a capture from $from: the lines of one day, within the slice budget,
	 * with up to CONTEXT_LINES earlier lines as context. Chunks are read one at a time and
	 * only as far as the unit goes. A line without a timestamp belongs to the day of the
	 * line before it; lines before the capture's first timestamp, to the first day seen.
	 *
	 * @return array<string, mixed>|null Null when the capture cannot be read from $from.
	 */
	private function plan( int $capture_id, int $from, int $held ): ?array {
		$harness = (string) get_post_meta( $capture_id, Model::meta_key( 'harness' ), true );
		if ( ! in_array( $harness, Transcript::HARNESSES, true ) ) {
			return null;
		}
		$timezone    = wp_timezone();
		$agent_lines = Capture::agent_lines( $capture_id );
		$program     = Capture::program_run( $capture_id );
		$day         = null;
		$time        = null;
		$before      = array();
		$waiting     = array();
		$unit_day    = null;
		$start       = null;
		$slice       = array();
		$tokens      = 0;
		$last        = null;
		$bytes       = 0;
		$expected    = max( 1, $from - self::CONTEXT_LINES );
		foreach ( $this->stream( $capture_id, $expected, $held ) as $number => $raw ) {
			if ( $number !== $expected ) {
				break; // A gap in what the capture holds: the unit stops before it.
			}
			++$expected;
			$entry_time = '' === $raw ? null : Transcript::time_of( json_decode( $raw ) );
			if ( null !== $entry_time ) {
				$time = $entry_time;
				$day  = wp_date( 'Y-m-d', $entry_time, $timezone );
			}
			$parts = '' === $raw ? array() : Transcript::parts( $harness, array( $raw ), $number, $agent_lines, $program );
			if ( $number < $from ) {
				$before[ $number ] = $parts;
				continue;
			}
			$waiting[ $number ] = $parts;
			if ( null === $day ) {
				continue; // Its day is the first day seen.
			}
			if ( null === $unit_day ) {
				$unit_day = $day;
				$start    = $time;
			}
			if ( $day !== $unit_day ) {
				break;
			}
			foreach ( $waiting as $line => $line_parts ) {
				$cost = self::tokens( $line_parts );
				if ( null !== $last && ( $tokens + $cost > Extractor::SLICE_TOKENS || $bytes > self::PLAN_BYTES ) ) {
					break 2;
				}
				array_push( $slice, ...$line_parts );
				$tokens += $cost;
				$last    = $line;
			}
			$bytes  += strlen( $raw );
			$waiting = array();
		}
		if ( null === $unit_day ) {
			if ( array() === $waiting ) {
				return null;
			}
			// No timestamp anywhere yet: the lines belong to today until one arrives.
			$unit_day = wp_date( 'Y-m-d', time(), $timezone );
			$start    = time();
			foreach ( $waiting as $line => $line_parts ) {
				if ( null !== $last && $tokens + self::tokens( $line_parts ) > Extractor::SLICE_TOKENS ) {
					break;
				}
				array_push( $slice, ...$line_parts );
				$tokens += self::tokens( $line_parts );
				$last    = $line;
			}
		}
		if ( null === $last ) {
			return null;
		}

		$context = array();
		$budget  = Extractor::CONTEXT_TOKENS;
		for ( $number = $from - 1; isset( $before[ $number ] ); $number-- ) {
			$cost = self::tokens( $before[ $number ] );
			if ( $cost > $budget ) {
				break;
			}
			$context = array_merge( $before[ $number ], $context );
			$budget -= $cost;
		}

		return array(
			'capture_id' => $capture_id,
			'harness'    => $harness,
			'session_id' => (string) get_post_meta( $capture_id, Model::meta_key( 'session_id' ), true ),
			'source'     => (string) get_post_meta( $capture_id, Model::meta_key( 'source' ), true ),
			'day'        => $unit_day,
			'start'      => (int) $start,
			'first_line' => $from,
			'last_line'  => $last,
			'est_tokens' => $tokens,
			'parts'      => $slice,
			'context'    => $context,
		);
	}

	/**
	 * A capture's raw lines from $from through $to, by line number, one chunk in memory at a
	 * time; a line too large to upload reads as an empty line.
	 *
	 * @return \Generator<int, string>
	 */
	private function stream( int $capture_id, int $from, int $to ): \Generator {
		foreach ( $this->chunks->rows( $capture_id, ChunkStore::HELD, $from ) as $row ) {
			if ( $row['first_line'] > $to ) {
				return;
			}
			if ( 'oversize' === $row['status'] ) {
				for ( $number = max( $from, (int) $row['first_line'] ); $number <= min( $to, (int) $row['last_line'] ); $number++ ) {
					yield $number => '';
				}
				continue;
			}
			$text = $this->chunks->text( (int) $row['id'] );
			if ( null === $text ) {
				return;
			}
			foreach ( Capture::lines( $text ) as $offset => $raw ) {
				$number = (int) $row['first_line'] + $offset;
				if ( $number > $to ) {
					return;
				}
				if ( $number >= $from ) {
					yield $number => $raw;
				}
			}
		}
	}

	/**
	 * @param array<string, mixed> $plan
	 * @return array<string, mixed>
	 */
	private function run_unit( array $plan ): array {
		$outcome = array_intersect_key( $plan, array_flip( array( 'capture_id', 'day', 'first_line', 'last_line' ) ) );
		$row     = $this->units->claim( 'extract', $plan['capture_id'], $plan['day'], $plan['first_line'], $plan['last_line'], self::LEASE_SECONDS );
		if ( null === $row ) {
			return $outcome + array( 'status' => 'busy' );
		}
		$id    = (int) $row['id'];
		$token = (string) $row['lease_token'];
		if ( (int) $row['attempts'] > 1 ) {
			// An earlier attempt failed or died: undo what it changed, then retire what it wrote (O3).
			$this->revert_changes( $row );
			$this->retire_outputs( $id );
			$this->units->update( $id, $token, array( 'changes' => null ) );
		}
		if ( (int) $row['attempts'] > self::MAX_ATTEMPTS ) {
			$this->units->finish( $id, $token, array( 'status' => 'skipped', 'error' => sprintf( 'gave up after %d failed attempts', self::MAX_ATTEMPTS ) ) );
			return $outcome + array( 'status' => 'skipped' );
		}

		$unit   = $plan;
		unset( $unit['parts'], $unit['context'], $unit['start'], $unit['est_tokens'] );
		$result = ( $this->extract )( $unit + array( 'unit_id' => $id ), $plan['parts'], $plan['context'] );
		if ( $result instanceof WP_Error ) {
			$this->units->finish( $id, $token, array( 'status' => 'failed', 'error' => self::error_text( $result ) ) );
			return $outcome + array(
				'status' => 'failed',
				'error'  => $result->get_error_code(),
			);
		}
		// The unit commits: its status changes are recorded first, then made, then the unit is done.
		$changes = $this->plan_changes( (array) ( $result['supersessions'] ?? array() ) );
		if ( array() !== $changes ) {
			$this->units->update( $id, $token, array( 'changes' => (string) wp_json_encode( $changes ) ) );
			$this->apply_changes( $changes );
		}
		$this->mark_dirty( (string) $plan['day'], 'late_turns' );
		$this->units->finish(
			$id,
			$token,
			array(
				'status'         => 'done',
				'model'          => $result['model'],
				'prompt_version' => Extractor::PROMPT_VERSION,
				'input_hash'     => $result['input_hash'],
				'tokens_in'      => (int) $row['tokens_in'] + $result['tokens_in'],
				'tokens_out'     => (int) $row['tokens_out'] + $result['tokens_out'],
				'est_tokens'     => (int) $plan['est_tokens'],
				'cost_usd'       => $result['cost_usd'],
				'output_ids'     => (string) wp_json_encode( $result['memory_ids'] ),
			)
		);
		return $outcome + array(
			'status'         => 'done',
			'memories'       => count( $result['memory_ids'] ),
			'tokens_in'      => $result['tokens_in'],
			'superseded'     => count( $changes ),
			'contradictions' => (int) ( $result['contradictions'] ?? 0 ),
		);
	}

	/**
	 * What each supersession will change, with the values it replaces: the earlier memory
	 * becomes superseded by the later, valid until the later one's own time. A pair whose
	 * memories are no longer both active is left alone.
	 *
	 * @param array<int, mixed> $pairs list<array{earlier: int, later: int}>
	 * @return list<array<string, mixed>>
	 */
	private function plan_changes( array $pairs ): array {
		$changes = array();
		$rank    = array_flip( Model::ORIGINS );
		foreach ( $pairs as $pair ) {
			$earlier = get_post( (int) ( $pair['earlier'] ?? 0 ) );
			$later   = get_post( (int) ( $pair['later'] ?? 0 ) );
			if ( ! $earlier instanceof \WP_Post || ! $later instanceof \WP_Post || 'publish' !== $earlier->post_status || 'publish' !== $later->post_status ) {
				continue;
			}
			// One memory is superseded once: by the later memory with the strongest provenance, the first on a tie.
			$strength = $rank[ (string) get_post_meta( $later->ID, Model::meta_key( 'content_origin' ), true ) ] ?? 0;
			if ( isset( $changes[ $earlier->ID ] ) && $changes[ $earlier->ID ]['strength'] >= $strength ) {
				continue;
			}
			$changes[ $earlier->ID ] = array(
				'strength'            => $strength,
				'earlier'             => (int) $earlier->ID,
				'later'               => (int) $later->ID,
				'valid_until'         => (string) get_post_meta( $later->ID, Model::meta_key( 'valid_from' ), true ),
				'prior_status'        => $earlier->post_status,
				'prior_valid_until'   => (string) get_post_meta( $earlier->ID, Model::meta_key( 'valid_until' ), true ),
				'prior_superseded_by' => (int) get_post_meta( $earlier->ID, Model::meta_key( 'superseded_by' ), true ),
				'prior_supersedes'    => (int) get_post_meta( $later->ID, Model::meta_key( 'supersedes' ), true ),
			);
		}
		return array_values(
			array_map(
				static function ( array $change ): array {
					unset( $change['strength'] );
					return $change;
				},
				$changes
			)
		);
	}

	/**
	 * @param list<array<string, mixed>> $changes
	 */
	private function apply_changes( array $changes ): void {
		foreach ( $changes as $change ) {
			wp_update_post(
				array(
					'ID'          => $change['earlier'],
					'post_status' => 'superseded',
				)
			);
			update_post_meta( $change['earlier'], Model::meta_key( 'valid_until' ), $change['valid_until'] );
			update_post_meta( $change['earlier'], Model::meta_key( 'superseded_by' ), $change['later'] );
			update_post_meta( $change['later'], Model::meta_key( 'supersedes' ), $change['earlier'] );
			$earlier = get_post( (int) $change['earlier'] );
			if ( $earlier instanceof \WP_Post && '' !== (string) $earlier->post_date ) {
				$this->mark_dirty( substr( (string) $earlier->post_date, 0, 10 ), 'superseded' );
			}
		}
	}

	/**
	 * Undoes the status changes an attempt recorded, newest first, and only where its own
	 * values still stand: a later unit may have changed the memory since.
	 *
	 * @param array<string, mixed> $row The unit's row as claimed.
	 */
	private function revert_changes( array $row ): void {
		$changes = json_decode( (string) ( $row['changes'] ?? '' ), true );
		foreach ( array_reverse( is_array( $changes ) ? $changes : array() ) as $change ) {
			if ( (int) $change['later'] === (int) get_post_meta( (int) $change['earlier'], Model::meta_key( 'superseded_by' ), true ) ) {
				wp_update_post(
					array(
						'ID'          => (int) $change['earlier'],
						'post_status' => (string) $change['prior_status'],
					)
				);
				update_post_meta( (int) $change['earlier'], Model::meta_key( 'valid_until' ), (string) $change['prior_valid_until'] );
				update_post_meta( (int) $change['earlier'], Model::meta_key( 'superseded_by' ), (int) $change['prior_superseded_by'] );
			}
			if ( (int) $change['earlier'] === (int) get_post_meta( (int) $change['later'], Model::meta_key( 'supersedes' ), true ) ) {
				update_post_meta( (int) $change['later'], Model::meta_key( 'supersedes' ), (int) $change['prior_supersedes'] );
			}
		}
	}

	/**
	 * Retires what an earlier attempt of the unit wrote: originals are never deleted.
	 */
	private function retire_outputs( int $unit_id ): int {
		$ids = get_posts(
			array(
				'post_type'     => Model::POST_TYPE,
				'post_status'   => array( 'publish', 'quarantine', 'superseded' ),
				'fields'        => 'ids',
				'numberposts'   => 100,
				'no_found_rows' => true,
				'meta_query'    => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => Model::meta_key( 'dream_unit' ),
						'value' => $unit_id,
					),
				),
			)
		);
		foreach ( array_map( 'intval', $ids ) as $memory_id ) {
			wp_update_post(
				array(
					'ID'          => $memory_id,
					'post_status' => 'retired',
				)
			);
		}
		return count( $ids );
	}

	/**
	 * Marks a capture's lines before its backfill window digested, with no model call: one
	 * unit up to the last line before the window's first day.
	 *
	 * @param array<string, mixed> $plan The capture's next unit, on a day before the window.
	 * @return array<string, mixed>
	 */
	private function skip_before_window( array $plan, int $held, string $window ): array {
		$last = $this->last_line_before( (int) $plan['capture_id'], (int) $plan['first_line'], $held, $window );
		$row  = $this->units->claim( 'extract', (int) $plan['capture_id'], (string) $plan['day'], (int) $plan['first_line'], $last, self::LEASE_SECONDS );
		$out  = array(
			'capture_id' => $plan['capture_id'],
			'day'        => $plan['day'],
			'first_line' => $plan['first_line'],
			'last_line'  => $last,
		);
		if ( null === $row ) {
			return $out + array( 'status' => 'busy' );
		}
		$this->units->finish( (int) $row['id'], (string) $row['lease_token'], array( 'status' => 'skipped', 'error' => 'before_window: the backfill dreams from ' . $window ) );
		return $out + array( 'status' => 'skipped' );
	}

	/**
	 * The last line before the first line dated on or after the day, in the site's timezone.
	 * A chunk whose last turn is older is passed over without reading its body.
	 */
	private function last_line_before( int $capture_id, int $from, int $held, string $day ): int {
		$timezone = wp_timezone();
		$last     = $from;
		foreach ( $this->chunks->rows( $capture_id, ChunkStore::HELD, $from ) as $row ) {
			if ( $row['first_line'] > $held ) {
				break;
			}
			$end = isset( $row['last_gmt'] ) && null !== $row['last_gmt'] ? strtotime( $row['last_gmt'] . ' UTC' ) : false;
			if ( ( false !== $end && wp_date( 'Y-m-d', $end, $timezone ) < $day ) || 'oversize' === $row['status'] ) {
				$last = min( $held, (int) $row['last_line'] );
				continue;
			}
			foreach ( Capture::lines( (string) $this->chunks->text( (int) $row['id'] ) ) as $offset => $raw ) {
				$number = (int) $row['first_line'] + $offset;
				if ( $number < $from ) {
					continue;
				}
				$time = Transcript::time_of( json_decode( $raw ) );
				if ( ( null !== $time && wp_date( 'Y-m-d', $time, $timezone ) >= $day ) || $number > $held ) {
					return max( $from, $number - 1 );
				}
				$last = $number;
			}
		}
		return $last;
	}

	/**
	 * Whether a capture still has undigested lines on or before the day.
	 */
	private function backlog_through( string $day ): bool {
		foreach ( $this->backlog() as $capture_id => $range ) {
			$plan = $this->plan( $capture_id, $range['from'], $range['held'] );
			if ( null !== $plan && $plan['day'] <= $day ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What stage 1 has left to read, per day, before any of it is dreamed: the plugin's
	 * estimate of the filtered tokens of every capture's undigested lines, held captures
	 * included, and the input and output tokens the provider would likely count, calibrated
	 * by the units already done. Days before a capture's backfill window are counted apart,
	 * since they are never dreamed.
	 *
	 * @return array<string, mixed>
	 */
	public function token_estimate(): array {
		$calibration = $this->units->calibration();
		$ratio       = $calibration['units'] >= 5 && $calibration['est_tokens'] > 0 ? $calibration['tokens_in'] / $calibration['est_tokens'] : self::DEFAULT_TOKEN_RATIO;
		$output      = $calibration['units'] >= 5 ? (int) round( $calibration['tokens_out'] / $calibration['units'] ) : self::DEFAULT_OUTPUT_PER_UNIT;
		$timezone    = wp_timezone();
		$digested    = $this->units->digested_by_capture();
		$days        = array();
		$skipped     = array(
			'captures' => 0,
			'lines'    => 0,
		);
		foreach ( $this->chunks->held_by_capture() as $capture_id => $held ) {
			$from    = ( $digested[ $capture_id ] ?? 0 ) + 1;
			$harness = (string) get_post_meta( $capture_id, Model::meta_key( 'harness' ), true );
			if ( $from > $held || ! in_array( $harness, Transcript::HARNESSES, true ) ) {
				continue;
			}
			$window      = (string) get_post_meta( $capture_id, Model::meta_key( 'dream_from' ), true );
			$agent_lines = Capture::agent_lines( $capture_id );
			$program     = Capture::program_run( $capture_id );
			$day         = null;
			$per_day     = array();
			$before      = 0;
			if ( '' !== $window ) {
				$boundary = $this->last_line_before( $capture_id, $from, $held, $window );
				$plan     = $this->plan( $capture_id, $from, $held );
				if ( null !== $plan && $plan['day'] < $window ) {
					$before = $boundary - $from + 1;
					$from   = $boundary + 1;
				}
			}
			foreach ( $this->stream( $capture_id, $from, $held ) as $number => $raw ) {
				$time = '' === $raw ? null : Transcript::time_of( json_decode( $raw ) );
				$day  = null === $time ? $day : wp_date( 'Y-m-d', $time, $timezone );
				$key  = $day ?? 'undated';
				$per_day[ $key ] = ( $per_day[ $key ] ?? 0 ) + ( '' === $raw ? 0 : self::tokens( Transcript::parts( $harness, array( $raw ), $number, $agent_lines, $program ) ) );
			}
			if ( $before > 0 ) {
				++$skipped['captures'];
				$skipped['lines'] += $before;
			}
			foreach ( array_filter( $per_day ) as $key => $estimate ) {
				$entry                = $days[ $key ] ?? array(
					'captures'   => 0,
					'units'      => 0,
					'est_tokens' => 0,
				);
				$entry['captures']   += 1;
				$entry['units']      += max( 1, (int) ceil( $estimate / Extractor::SLICE_TOKENS ) );
				$entry['est_tokens'] += $estimate;
				$days[ $key ]         = $entry;
			}
		}
		ksort( $days );
		$budget = self::budget( 'stage1' );
		$total  = array(
			'units'      => 0,
			'est_tokens' => 0,
			'tokens_in'  => 0,
			'tokens_out' => 0,
		);
		foreach ( $days as $key => $entry ) {
			$spent                       = $this->units->tokens_on( 'extract', $key );
			$days[ $key ]['tokens_in']   = (int) round( $entry['est_tokens'] * $ratio );
			$days[ $key ]['tokens_out']  = $entry['units'] * $output;
			$days[ $key ]['over_budget'] = $spent + $days[ $key ]['tokens_in'] > $budget;
			foreach ( array( 'units', 'est_tokens', 'tokens_in', 'tokens_out' ) as $field ) {
				$total[ $field ] += $days[ $key ][ $field ];
			}
		}
		return array(
			'ratio'             => round( $ratio, 3 ),
			'ratio_source'      => $calibration['units'] >= 5 ? sprintf( 'measured over %d done units', $calibration['units'] ) : 'default, measured on 2026-11-06',
			'output_per_unit'   => $output,
			'stage1_budget'     => $budget,
			'days'              => $days,
			'total'             => $total,
			'before_window'     => $skipped,
		);
	}

	/**
	 * Captures a backfill created that wait for the owner.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function held_for_review(): array {
		$digested = $this->units->digested_by_capture();
		$held     = array();
		foreach ( $this->chunks->held_by_capture() as $capture_id => $through ) {
			if ( ! Capture::on_hold( (int) $capture_id ) ) {
				continue;
			}
			$held[] = array(
				'capture_id'       => (int) $capture_id,
				'capture_key'      => (string) get_post_meta( $capture_id, Model::meta_key( 'capture_key' ), true ),
				'held_through'     => $through,
				'digested_through' => $digested[ $capture_id ] ?? 0,
				'dream_from'       => (string) get_post_meta( $capture_id, Model::meta_key( 'dream_from' ), true ),
			);
		}
		return $held;
	}

	/**
	 * Lets stage 1 read held captures: all of them, or the ids given.
	 *
	 * @param list<int>|null $ids
	 * @return list<int> The captures released.
	 */
	public function release( ?array $ids = null ): array {
		$released = array();
		foreach ( $this->held_for_review() as $capture ) {
			if ( null === $ids || in_array( $capture['capture_id'], $ids, true ) ) {
				delete_post_meta( $capture['capture_id'], Model::meta_key( 'hold' ) );
				$released[] = $capture['capture_id'];
			}
		}
		return $released;
	}

	/**
	 * Marks a day stopped at a budget, for status: the stage, its tokens (stage 1's spend,
	 * or the daily's estimate) and the budget they reached. A mark of the same stage is kept,
	 * so it shows when the day first stopped.
	 */
	private function exceeded( string $day, string $stage, ?int $tokens = null ): void {
		$exceeded = (array) get_option( self::BUDGET_OPTION, array() );
		if ( $stage !== ( $exceeded[ $day ]['stage'] ?? '' ) ) {
			$exceeded[ $day ] = array(
				'stage'  => $stage,
				'tokens' => $tokens ?? $this->units->tokens_on( $stage, $day ),
				'budget' => self::budget( 'extract' === $stage ? 'stage1' : 'daily' ),
				'at'     => gmdate( 'Y-m-d\TH:i:s\Z' ),
			);
			update_option( self::BUDGET_OPTION, $exceeded, false );
		}
	}

	/**
	 * Clears a day's budget mark, of one stage or of either, once the stop no longer holds.
	 */
	private function lift( string $day, ?string $stage = null ): void {
		$exceeded = (array) get_option( self::BUDGET_OPTION, array() );
		if ( isset( $exceeded[ $day ] ) && ( null === $stage || $stage === ( $exceeded[ $day ]['stage'] ?? '' ) ) ) {
			unset( $exceeded[ $day ] );
			update_option( self::BUDGET_OPTION, $exceeded, false );
		}
	}

	public static function budget( string $stage ): int {
		/**
		 * The token budgets: stage1 per day, daily per call.
		 *
		 * @param int $budget
		 */
		return (int) apply_filters( 'wpmem_budget_' . $stage, 'stage1' === $stage ? self::STAGE1_BUDGET : self::DAILY_BUDGET );
	}

	/**
	 * @param list<array{line: int, time: ?int, kind: string, text: string}> $parts
	 */
	private static function tokens( array $parts ): int {
		$sum = 0;
		foreach ( $parts as $part ) {
			$sum += Extractor::estimate_tokens( $part['text'] ) + 8;
		}
		return $sum;
	}

	private static function error_text( WP_Error $error ): string {
		return mb_substr( $error->get_error_code() . ': ' . $error->get_error_message(), 0, 1000 );
	}
}
