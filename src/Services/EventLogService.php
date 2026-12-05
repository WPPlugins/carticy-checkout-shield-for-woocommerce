<?php
/**
 * Event log service, the enforcement timeline.
 *
 * Persists a lean, self-pruning record of blocks, velocity trips, auto-bans
 * and registration blocks. This is what the Activity tab reads and what the
 * live "protected right now" panel counts. Routine passes are never recorded;
 * verified/passed totals continue to come from StatsService daily aggregates,
 * which keeps this table small no matter how large a flood gets.
 *
 * Every row is stored pre-masked: no full IP address and no raw email address
 * is ever written here.
 *
 * @package Carticy\CheckoutShield\Services
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Services;

use Carticy\CheckoutShield\Core\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes the events (attack timeline) table.
 */
final class EventLogService {

	/**
	 * Cron hook that prunes aged rows.
	 */
	public const PRUNE_HOOK = 'carticy_checkout_shield_prune_events';

	/**
	 * Days of history to retain. Older rows are pruned daily so the table
	 * never grows without bound.
	 */
	private const RETENTION_DAYS = 30;

	/**
	 * Recognised surfaces.
	 */
	public const SURFACE_STORE_API      = 'store_api';
	public const SURFACE_CLASSIC        = 'classic';
	public const SURFACE_REGISTRATION   = 'registration';
	public const SURFACE_PAYMENT_METHOD = 'payment_method';

	/**
	 * Reason recorded when a source is banned for a while. A ban follows the
	 * attempts that caused it, so it is never counted as an attempt itself.
	 */
	public const REASON_IP_BAN = 'velocity_ip_ban';

	/**
	 * Saved payment method reasons. Declared here, with the rest of the event
	 * vocabulary, because the admin screens that label them ship in every build
	 * while the protection that records them is Pro only.
	 */
	public const REASON_NO_PAID_ORDER         = 'no_paid_order';
	public const REASON_PAYMENT_ACCOUNT_LIMIT = 'payment_method_account_limit';
	public const REASON_PAYMENT_IP_LIMIT      = 'payment_method_ip_limit';
	public const REASON_BLOCKLISTED_IP        = 'blocklisted_ip';

	/**
	 * Option holding the number of attempts blocked since install.
	 *
	 * Kept apart from the timeline, which is pruned after RETENTION_DAYS, so the
	 * figure keeps growing for the life of the install. A plain read-and-write,
	 * so two blocks landing in the same instant can count as one; it is a figure
	 * to show the owner, never something enforcement reads.
	 */
	public const LIFETIME_OPTION = 'carticy_checkout_shield_lifetime_blocked';

	/**
	 * Logging service, used for proxy-aware, masked IP resolution.
	 *
	 * @var LoggingService
	 */
	private LoggingService $logging_service;

	/**
	 * Constructor.
	 *
	 * @param LoggingService $logging_service Logging service.
	 */
	public function __construct( LoggingService $logging_service ) {
		$this->logging_service = $logging_service;
	}

	/**
	 * Record an enforcement event.
	 *
	 * @param string                                                                            $surface One of the SURFACE_* constants.
	 * @param string                                                                            $reason  Short reason code (e.g. no_token, velocity_ip_ban).
	 * @param array{email?: string, payment_method?: string, proof_group?: string, ip?: string} $data    Optional details of the attempt.
	 */
	public function record( string $surface, string $reason, array $data = array() ): void {
		global $wpdb;

		$ip_masked = isset( $data['ip'] )
			? $this->mask_ip( (string) $data['ip'] )
			: $this->logging_service->get_client_ip( true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			Database::get_events_table(),
			array(
				'created_at'     => gmdate( 'Y-m-d H:i:s' ),
				'surface'        => substr( $surface, 0, 20 ),
				'reason'         => substr( $reason, 0, 40 ),
				'email_masked'   => ! empty( $data['email'] ) ? $this->mask_email( (string) $data['email'] ) : null,
				'ip_masked'      => '' !== $ip_masked ? substr( $ip_masked, 0, 64 ) : null,
				'payment_method' => ! empty( $data['payment_method'] ) ? substr( (string) $data['payment_method'], 0, 50 ) : null,
				'proof_group'    => ! empty( $data['proof_group'] ) ? substr( (string) $data['proof_group'], 0, 16 ) : null,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( self::REASON_IP_BAN !== $reason ) {
			update_option( self::LIFETIME_OPTION, $this->lifetime_blocked() + 1, false );
		}
	}

	/**
	 * Attempts blocked since the plugin was installed.
	 *
	 * @return int
	 */
	public function lifetime_blocked(): int {
		return (int) get_option( self::LIFETIME_OPTION, 0 );
	}

	/**
	 * Start the lifetime count on an install that predates it.
	 *
	 * Uses whatever is still on record: the timeline's own attempts, or a larger
	 * figure the caller has from elsewhere. Does nothing once a count exists.
	 *
	 * @param int $floor Lowest acceptable starting figure.
	 */
	public function seed_lifetime_blocked( int $floor ): void {
		if ( false !== get_option( self::LIFETIME_OPTION ) ) {
			return;
		}

		global $wpdb;
		$table = Database::get_events_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is a safe internal constant; the reason is prepared.
		$recorded = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE reason != %s", self::REASON_IP_BAN ) );

		add_option( self::LIFETIME_OPTION, max( $recorded, $floor ), '', false );
	}

	/**
	 * Get the most recent events, newest first.
	 *
	 * @param int $limit Max rows.
	 * @return array<int, object>
	 */
	public function recent( int $limit = 10 ): array {
		global $wpdb;

		$limit = max( 1, min( 100, $limit ) );
		$table = Database::get_events_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is a safe internal constant; limit is prepared.
			$wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit )
		);
	}

	/**
	 * Query events for the timeline, with optional filters and paging.
	 *
	 * @param array{surface?: string, reason?: string, exclude_reason?: string, since?: int} $filters  Filters; since is a unix timestamp.
	 * @param int                                                                            $page     1-based page number.
	 * @param int                                                                            $per_page Rows per page.
	 * @return array<int, object>
	 */
	public function query( array $filters = array(), int $page = 1, int $per_page = 25 ): array {
		global $wpdb;

		$per_page = max( 1, min( 100, $per_page ) );
		$page     = max( 1, $page );
		$offset   = ( $page - 1 ) * $per_page;
		$table    = Database::get_events_table();

		[ $where_sql, $where_args ] = $this->build_where( $filters );

		$args = array_merge( $where_args, array( $per_page, $offset ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table name and WHERE fragment are internal; the WHERE placeholders and their values are built together in build_where().
			$wpdb->prepare( "SELECT * FROM {$table} {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d", $args )
		);
	}

	/**
	 * Count events matching the given filters (for pagination).
	 *
	 * @param array{surface?: string, reason?: string, exclude_reason?: string, since?: int} $filters Filters; since is a unix timestamp.
	 * @return int
	 */
	public function count( array $filters = array() ): int {
		global $wpdb;

		$table                      = Database::get_events_table();
		[ $where_sql, $where_args ] = $this->build_where( $filters );

		if ( empty( $where_args ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- No user input in this branch; table name and empty WHERE are internal constants.
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} {$where_sql}" );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table name is internal; the WHERE fragment's placeholders and values are built together in build_where().
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} {$where_sql}", $where_args ) );
	}

	/**
	 * Count blocked attempts since a given unix timestamp (used by the live
	 * panel). Bans are left out, exactly as in the lifetime count, because a
	 * ban follows the attempts already counted.
	 *
	 * @param int $since Unix timestamp.
	 * @return int
	 */
	public function count_since( int $since ): int {
		return $this->count(
			array(
				'since'          => $since,
				'exclude_reason' => self::REASON_IP_BAN,
			)
		);
	}

	/**
	 * Delete rows older than the retention window. Bound to a daily cron.
	 */
	public function prune(): void {
		global $wpdb;

		$table  = Database::get_events_table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( self::RETENTION_DAYS * DAY_IN_SECONDS ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is a safe internal constant; cutoff is prepared.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) );
	}

	/**
	 * Build a WHERE clause and its bound args from a filter array.
	 *
	 * @param array{surface?: string, reason?: string, exclude_reason?: string, since?: int} $filters Filters; since is a unix timestamp.
	 * @return array{0: string, 1: list<string>}
	 */
	private function build_where( array $filters ): array {
		$clauses = array();
		$args    = array();

		if ( ! empty( $filters['surface'] ) ) {
			$clauses[] = 'surface = %s';
			$args[]    = (string) $filters['surface'];
		}

		if ( ! empty( $filters['reason'] ) ) {
			$clauses[] = 'reason = %s';
			$args[]    = (string) $filters['reason'];
		}

		if ( ! empty( $filters['exclude_reason'] ) ) {
			$clauses[] = 'reason != %s';
			$args[]    = (string) $filters['exclude_reason'];
		}

		if ( ! empty( $filters['since'] ) ) {
			$clauses[] = 'created_at >= %s';
			$args[]    = gmdate( 'Y-m-d H:i:s', (int) $filters['since'] );
		}

		$where_sql = $clauses ? 'WHERE ' . implode( ' AND ', $clauses ) : '';

		return array( $where_sql, $args );
	}

	/**
	 * Mask an email to "jo***@domain.tld" so the timeline never stores the raw
	 * address while remaining recognisable to the owner.
	 *
	 * @param string $email Raw email.
	 * @return string
	 */
	private function mask_email( string $email ): string {
		$email = sanitize_email( $email );
		if ( '' === $email || ! str_contains( $email, '@' ) ) {
			return '';
		}

		[ $local, $domain ] = explode( '@', $email, 2 );
		$visible            = mb_substr( $local, 0, 2 );

		return $visible . '***@' . $domain;
	}

	/**
	 * Mask a raw IP the same way LoggingService masks for display.
	 *
	 * @param string $ip Raw IP.
	 * @return string
	 */
	private function mask_ip( string $ip ): string {
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$parts    = explode( '.', $ip );
			$parts[3] = 'xxx';
			return implode( '.', $parts );
		}

		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$parts = explode( ':', $ip );
			return implode( ':', array_slice( $parts, 0, 4 ) ) . '::xxxx';
		}

		return $ip;
	}
}
