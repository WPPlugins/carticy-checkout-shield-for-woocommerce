<?php
/**
 * Stats service for daily detection statistics tracking.
 *
 * @package Carticy\CheckoutShield\Services
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles daily statistics tracking for checkout shield detection events.
 *
 * Stores stats by date with automatic 30-day retention.
 *
 * @phpstan-type DayStats array{blocked: int, passed: int, excused: int, learning: int, bypassed: int}
 * @phpstan-type Totals array{blocked: int, passed: int, excused: int, learning: int, bypassed: int, total: int}
 */
final class StatsService {

	/**
	 * Option key for daily stats storage.
	 */
	public const OPTION_KEY = 'carticy_checkout_shield_daily_stats';

	/**
	 * Number of days to retain stats.
	 */
	private const RETENTION_DAYS = 30;

	/**
	 * Valid status types.
	 *
	 * `excused` is a pass, but not the same kind of pass. It counts a submission
	 * that failed the proof check and was let through anyway because enforcement
	 * was not yet trustworthy -- the signing key too new to judge a signature by,
	 * or the surface not yet calibrated. Folding those into `passed` told a store
	 * owner that a bot-shaped submission was a legitimate customer.
	 */
	private const VALID_STATUSES = array( 'blocked', 'passed', 'excused', 'learning', 'bypassed' );

	/**
	 * Cached stats array.
	 *
	 * @var array<string, DayStats>|null
	 */
	private ?array $stats_cache = null;

	/**
	 * Record a detection event for today.
	 *
	 * @param string $status The detection status (blocked, passed, excused, learning, bypassed).
	 */
	public function record_event( string $status ): void {
		if ( ! in_array( $status, self::VALID_STATUSES, true ) ) {
			return;
		}

		$stats = $this->load_stats();
		$today = $this->get_today();

		// Initialize today's entry if it doesn't exist.
		if ( ! isset( $stats[ $today ] ) ) {
			$stats[ $today ] = $this->day_from( array() );
		}

		// Increment the counter.
		++$stats[ $today ][ $status ];

		// Cleanup old data before saving.
		$this->cleanup_old_data( $stats );

		$this->save_stats( $stats );
	}

	/**
	 * Get daily stats for the specified number of days.
	 *
	 * Returns an array with dates as keys, ordered from oldest to newest.
	 *
	 * @param int $days Number of days to retrieve (default 7).
	 * @return array<string, DayStats>
	 */
	public function get_daily_stats( int $days = 7 ): array {
		$stats  = $this->load_stats();
		$result = array();

		// Generate dates from oldest to newest.
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$date            = gmdate( 'Y-m-d', strtotime( "-{$i} days" ) );
			$result[ $date ] = $stats[ $date ] ?? $this->day_from( array() );
		}

		return $result;
	}

	/**
	 * Get aggregated totals for the specified number of days.
	 *
	 * @param int $days Number of days to aggregate (default 30).
	 * @return Totals
	 */
	public function get_totals( int $days = 30 ): array {
		$daily_stats = $this->get_daily_stats( $days );
		$totals      = array(
			'blocked'  => 0,
			'passed'   => 0,
			'excused'  => 0,
			'learning' => 0,
			'bypassed' => 0,
		);

		foreach ( $daily_stats as $day_stats ) {
			foreach ( self::VALID_STATUSES as $status ) {
				$totals[ $status ] += $day_stats[ $status ];
			}
		}

		$totals['total'] = array_sum( $totals );

		return $totals;
	}

	/**
	 * Get the maximum daily total across the specified days.
	 *
	 * Useful for calculating chart scale.
	 *
	 * @param int $days Number of days to check.
	 * @return int
	 */
	public function get_max_daily_total( int $days = 7 ): int {
		$daily_stats = $this->get_daily_stats( $days );
		$max         = 0;

		foreach ( $daily_stats as $day_stats ) {
			$day_total = array_sum( $day_stats );
			if ( $day_total > $max ) {
				$max = $day_total;
			}
		}

		return $max;
	}

	/**
	 * Get today's date in Y-m-d format.
	 *
	 * @return string
	 */
	private function get_today(): string {
		return gmdate( 'Y-m-d' );
	}

	/**
	 * One day's counters from a stored entry, every status present.
	 *
	 * Days recorded before a status existed lack its key (the excused count came
	 * later), so a missing counter reads as zero instead of being an undefined
	 * offset when the day is counted or incremented.
	 *
	 * @param array<mixed> $stored Stored counters for the day.
	 * @return DayStats
	 */
	private function day_from( array $stored ): array {
		return array(
			'blocked'  => (int) ( $stored['blocked'] ?? 0 ),
			'passed'   => (int) ( $stored['passed'] ?? 0 ),
			'excused'  => (int) ( $stored['excused'] ?? 0 ),
			'learning' => (int) ( $stored['learning'] ?? 0 ),
			'bypassed' => (int) ( $stored['bypassed'] ?? 0 ),
		);
	}

	/**
	 * Load stats from the database.
	 *
	 * @return array<string, DayStats>
	 */
	private function load_stats(): array {
		if ( null !== $this->stats_cache ) {
			return $this->stats_cache;
		}

		$stored = get_option( self::OPTION_KEY, array() );
		$stats  = array();

		foreach ( is_array( $stored ) ? $stored : array() as $date => $day ) {
			if ( is_string( $date ) && is_array( $day ) ) {
				$stats[ $date ] = $this->day_from( $day );
			}
		}

		$this->stats_cache = $stats;

		return $stats;
	}

	/**
	 * Save stats to the database.
	 *
	 * @param array<string, DayStats> $stats The stats array to save.
	 */
	private function save_stats( array $stats ): void {
		$this->stats_cache = $stats;
		update_option( self::OPTION_KEY, $stats, false );
	}

	/**
	 * Remove stats older than the retention period.
	 *
	 * @param array<string, DayStats> $stats Stats array (passed by reference).
	 */
	private function cleanup_old_data( array &$stats ): void {
		$cutoff_date = gmdate( 'Y-m-d', strtotime( '-' . self::RETENTION_DAYS . ' days' ) );

		foreach ( array_keys( $stats ) as $date ) {
			if ( $date < $cutoff_date ) {
				unset( $stats[ $date ] );
			}
		}
	}

	/**
	 * Reset all stats (for testing or admin action).
	 */
	public function reset_stats(): void {
		$this->stats_cache = null;
		delete_option( self::OPTION_KEY );
	}
}
