<?php
/**
 * Counts checkouts that failed payment, grouped by the checkout visit they came from.
 *
 * WHY FAILURES AND NOT ORDERS
 *
 * A proof token establishes that whatever submitted the checkout form had first
 * loaded the checkout page. A script that loads the page once and submits many
 * times satisfies that proof every time, so counting orders per visit looked
 * like the way to see it. It is not: the one legitimate high-volume case is a
 * trade counter or phone-order desk, where staff place orders for many
 * customers from a single browser, and those orders SUCCEED. Counting orders
 * would have pointed straight at the busiest, most valuable merchants.
 *
 * Repeated payment failure has no such twin. Card testing is defined by
 * declines: the point of the exercise is to learn which stolen numbers still
 * work. A shopper fails once, occasionally twice, then succeeds or leaves.
 * Several failures from one checkout visit inside a day is a different
 * population, and it is the population this exists to make visible.
 *
 * Only orders WooCommerce itself marked failed are counted. Pending is not a
 * failure: it is the ordinary resting state for bank transfer and cheque, and
 * counting it would accuse every store that takes offline payment.
 *
 * WHY A COUNTER AND NOT A QUERY
 *
 * The blocking check, when a merchant turns it on, runs on the checkout request
 * itself. Grouping order meta by value there would scan every order this plugin
 * has ever labelled, and on the legacy order tables meta_value is not indexed,
 * so a large store would pay for it on the one request that must stay fast.
 * The count is therefore maintained where the fact is created, and read in O(1).
 *
 * Concurrent failures can lose an increment, which undercounts. That direction
 * is deliberate: undercounting delays a block, overcounting invents one.
 *
 * @package Carticy\CheckoutShield\Services
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Services;

use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tracks failed checkouts per proof within a rolling window.
 */
final class DeclineClusterService {

	/**
	 * Option holding the rolling counts. Not autoloaded: it is read on the
	 * checkout request only when blocking is switched on, and in the admin.
	 */
	public const OPTION_KEY = 'carticy_checkout_shield_decline_clusters';

	/**
	 * Merchant-set number of failures from one checkout visit that blocks
	 * further submissions. Zero is off, and off is the default.
	 */
	public const BLOCK_THRESHOLD_OPTION = 'carticy_checkout_shield_decline_block_threshold';

	/**
	 * How long a failure stays counted.
	 *
	 * The signal is a rate, not a total. A buyer placing many orders over a
	 * month on one long-lived session is unremarkable; the same count inside a
	 * day is not.
	 */
	public const WINDOW = DAY_IN_SECONDS;

	/**
	 * Failures from one visit before the store owner is told.
	 *
	 * Below this the ordinary explanations still hold: a mistyped card, an
	 * expiry that has passed, a bank declining once before the shopper switches
	 * card. Reporting there would train the reader to ignore this.
	 */
	public const ALERT_FROM = 5;

	/**
	 * Most visits tracked at once.
	 *
	 * An attack concentrates failures on few proofs, so the store stays small
	 * under the case this is for. The cap exists for the opposite shape, a site
	 * with a broken gateway failing every genuine checkout, where growth would
	 * otherwise follow shopper count.
	 */
	private const MAX_TRACKED = 500;

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_order_status_failed', array( $this, 'record_failed_order' ), 10, 2 );
	}

	/**
	 * Count a checkout that failed payment against the visit that submitted it.
	 *
	 * @param int           $order_id Order that failed.
	 * @param WC_Order|null $order    Order object, when WooCommerce passes one.
	 */
	public function record_failed_order( int $order_id, $order = null ): void {
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$proof = (string) $order->get_meta( OrderAttributionService::META_PROOF_ID );
		if ( '' === $proof ) {
			// Placed before this plugin was active, or through a surface that
			// carries no proof. Nothing to group it under.
			return;
		}

		$now      = time();
		$clusters = $this->load( $now );

		$existing = $clusters[ $proof ] ?? array(
			'failures' => 0,
			'first'    => $now,
		);

		$clusters[ $proof ] = array(
			'failures' => (int) $existing['failures'] + 1,
			'first'    => (int) $existing['first'],
			'last'     => $now,
		);

		$this->save( $clusters );
	}

	/**
	 * Failures recorded against one checkout visit inside the window.
	 *
	 * @param string $proof_id Proof label, as written to the order.
	 * @return int
	 */
	public function failures_for( string $proof_id ): int {
		if ( '' === $proof_id ) {
			return 0;
		}

		$clusters = $this->load( time() );

		return (int) ( $clusters[ $proof_id ]['failures'] ?? 0 );
	}

	/**
	 * Visits at or above the alert threshold, worst first.
	 *
	 * @return array<int, array{proof: string, failures: int, first: int, last: int}>
	 */
	public function alerting_clusters(): array {
		$out = array();
		foreach ( $this->load( time() ) as $proof => $row ) {
			if ( (int) $row['failures'] < self::ALERT_FROM ) {
				continue;
			}
			$out[] = array(
				'proof'    => (string) $proof,
				'failures' => (int) $row['failures'],
				'first'    => (int) $row['first'],
				'last'     => (int) $row['last'],
			);
		}

		usort( $out, static fn( array $a, array $b ): int => $b['failures'] <=> $a['failures'] );

		return $out;
	}

	/**
	 * Total failures still inside the window, across every visit.
	 *
	 * @return int
	 */
	public function total_failures(): int {
		$total = 0;
		foreach ( $this->load( time() ) as $row ) {
			$total += (int) $row['failures'];
		}

		return $total;
	}

	/**
	 * The number of failures a merchant chose to block at, or zero when off.
	 *
	 * Floored at the alert threshold when set: blocking sooner than the store is
	 * told would reject shoppers over a pattern nobody had seen yet.
	 *
	 * @return int
	 */
	public function block_threshold(): int {
		$configured = (int) get_option( self::BLOCK_THRESHOLD_OPTION, 0 );
		if ( $configured < 1 ) {
			return 0;
		}

		return max( $configured, self::ALERT_FROM );
	}

	/**
	 * Whether this visit has failed enough times for the merchant's own limit.
	 *
	 * @param string $proof_id Proof label carried by the submission.
	 * @return bool
	 */
	public function is_over_block_threshold( string $proof_id ): bool {
		$threshold = $this->block_threshold();
		if ( 0 === $threshold ) {
			return false;
		}

		return $this->failures_for( $proof_id ) >= $threshold;
	}

	/**
	 * Forget everything recorded. Used when the merchant resolves an alert.
	 */
	public function reset(): void {
		delete_option( self::OPTION_KEY );
	}

	/**
	 * Read the store, dropping anything that has aged out of the window.
	 *
	 * @param int $now Current timestamp.
	 * @return array<string, array{failures: int, first: int, last: int}>
	 */
	private function load( int $now ): array {
		$stored = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$live = array();
		foreach ( $stored as $proof => $row ) {
			if ( ! is_array( $row ) || ! isset( $row['last'] ) ) {
				continue;
			}
			if ( ( $now - (int) $row['last'] ) > self::WINDOW ) {
				continue;
			}
			$live[ (string) $proof ] = array(
				'failures' => (int) ( $row['failures'] ?? 0 ),
				'first'    => (int) ( $row['first'] ?? $row['last'] ),
				'last'     => (int) $row['last'],
			);
		}

		return $live;
	}

	/**
	 * Write the store back, keeping the most recent entries when over the cap.
	 *
	 * @param array<string, array{failures: int, first: int, last: int}> $clusters Rolling counts.
	 */
	private function save( array $clusters ): void {
		if ( count( $clusters ) > self::MAX_TRACKED ) {
			uasort( $clusters, static fn( array $a, array $b ): int => $b['last'] <=> $a['last'] );
			$clusters = array_slice( $clusters, 0, self::MAX_TRACKED, true );
		}

		update_option( self::OPTION_KEY, $clusters, false );
	}
}
