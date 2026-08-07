<?php
/**
 * Tracks whether the proof token is actually reaching each checkout surface.
 *
 * @package Carticy\CheckoutShield\Services
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The safety net under enforcement: it answers "is this surface currently
 * carrying proof at all?" so a blocked submission is evidence about the shopper
 * rather than evidence about the site.
 *
 * Blocking rests on the assumption that a real shopper's browser sends the
 * token. A theme that drops the checkout hooks, a page cache serving a stale
 * checkout, a build that ships a broken script, or a security plugin stripping
 * request headers all break that assumption -- and the failure mode is silent
 * and total: every customer rejected, indefinitely, with nothing to tell that
 * apart from an attack. Two independent guards close it.
 *
 * CALIBRATION. A surface is never enforced on until proof has verified there at
 * least once. Switching protection on for a store whose theme cannot carry the
 * token therefore changes nothing, instead of rejecting every buyer from the
 * first minute.
 *
 * CIRCUIT BREAKER. After BREAKER_STREAK consecutive failures with no success in
 * between AND nothing verified for BREAKER_STALE_AFTER, enforcement stands down
 * on that surface. Both halves are required. A streak on its own is what an
 * attack looks like -- a real card-testing run produced seventy-two consecutive
 * failures while genuine buyers kept checking out between them, and each of
 * those successes reset the streak. Staleness on its own is what a quiet night
 * looks like. Together they describe a surface where submissions keep arriving
 * and nothing has verified for hours, which is a broken plant, not traffic.
 *
 * The breaker is self-clearing: the next successful verification resets both
 * halves, so no admin action is needed once the cause is fixed.
 */
final class PlantHealthService {

	/**
	 * Per-surface health, as array{ surface => array{verified_at:int, streak:int} }.
	 *
	 * Non-autoloaded: read only on a checkout submission and on the admin
	 * screens that report degraded surfaces.
	 */
	public const OPTION_KEY = 'carticy_checkout_shield_plant_health';

	/**
	 * Consecutive failures on one surface, with no verification in between,
	 * before the breaker's first half is satisfied.
	 */
	public const BREAKER_STREAK = 25;

	/**
	 * How long a surface must go without a successful verification before the
	 * breaker's second half is satisfied.
	 */
	public const BREAKER_STALE_AFTER = 3 * HOUR_IN_SECONDS;

	/**
	 * Surfaces this plugin intercepts, for the admin-facing report.
	 *
	 * @var string[]
	 */
	public const SURFACES = array( 'classic_ajax', 'store_api' );

	/**
	 * Record what a submission proved about the surface it arrived on.
	 *
	 * @param string $surface  Submission surface.
	 * @param bool   $verified Whether the submission carried valid proof.
	 */
	public function note( string $surface, bool $verified ): void {
		if ( $verified ) {
			$this->note_verified( $surface );
			return;
		}
		$this->note_unverified( $surface );
	}

	/**
	 * Whether a failed submission on this surface may be acted on.
	 *
	 * @param string $surface Submission surface.
	 * @return bool
	 */
	public function is_enforceable( string $surface ): bool {
		$health = $this->health( $surface );

		if ( 0 === $health['verified_at'] ) {
			return false;
		}

		return ! $this->breaker_tripped( $health );
	}

	/**
	 * Whether proof has ever verified on any checkout surface.
	 *
	 * Until it has, nothing is enforced anywhere: the calibration gate below
	 * refuses to act on a surface it has not seen work. That is the correct
	 * default, and it is also indistinguishable from a working install unless
	 * something says so -- a store owner testing a bot submission on a fresh
	 * install sees it sail through and concludes the plugin does nothing. The
	 * admin surfaces use this to say which state they are in.
	 *
	 * Asked across all surfaces rather than per surface on purpose: a store that
	 * only uses the block checkout will never calibrate the classic one, and
	 * reporting that as a problem would be noise.
	 *
	 * @return bool
	 */
	public function has_armed_surface(): bool {
		foreach ( self::SURFACES as $surface ) {
			if ( $this->health( $surface )['verified_at'] > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Surfaces that have verified at least once, for the admin read-out.
	 *
	 * @return string[]
	 */
	public function armed_surfaces(): array {
		$armed = array();
		foreach ( self::SURFACES as $surface ) {
			if ( $this->health( $surface )['verified_at'] > 0 ) {
				$armed[] = $surface;
			}
		}

		return $armed;
	}

	/**
	 * Surfaces whose enforcement is currently suppressed by the breaker, for the
	 * admin notice.
	 *
	 * @return string[]
	 */
	public function degraded_surfaces(): array {
		$degraded = array();
		foreach ( self::SURFACES as $surface ) {
			if ( $this->breaker_tripped( $this->health( $surface ) ) ) {
				$degraded[] = $surface;
			}
		}

		return $degraded;
	}

	/**
	 * Note that a surface carried acceptable proof.
	 *
	 * Writes at most once an hour on a healthy store: this runs on the checkout
	 * hot path, and on a busy store the happy path is every completed order. The
	 * throttle is deliberately skipped while a failure streak stands, because
	 * clearing that streak is the signal that keeps the breaker from firing on a
	 * store that is merely under attack.
	 *
	 * @param string $surface Submission surface.
	 */
	private function note_verified( string $surface ): void {
		$health = $this->health( $surface );

		if ( 0 === $health['streak'] && ( time() - $health['verified_at'] ) < HOUR_IN_SECONDS ) {
			return;
		}

		$this->save(
			$surface,
			array(
				'verified_at' => time(),
				'streak'      => 0,
			)
		);
	}

	/**
	 * Note that a surface failed to carry proof.
	 *
	 * Stops writing once the threshold is reached: past that point the counter
	 * has already said everything it can, and a flood must not keep touching the
	 * option store.
	 *
	 * @param string $surface Submission surface.
	 */
	private function note_unverified( string $surface ): void {
		$health = $this->health( $surface );

		if ( $health['streak'] >= self::BREAKER_STREAK ) {
			return;
		}

		++$health['streak'];
		$this->save( $surface, $health );
	}

	/**
	 * Whether both halves of the breaker are satisfied for a surface.
	 *
	 * @param array{verified_at:int,streak:int} $health Surface health record.
	 * @return bool
	 */
	private function breaker_tripped( array $health ): bool {
		return $health['streak'] >= self::BREAKER_STREAK
			&& ( time() - $health['verified_at'] ) >= self::BREAKER_STALE_AFTER;
	}

	/**
	 * One surface's health record, in its guaranteed shape.
	 *
	 * @param string $surface Submission surface.
	 * @return array{verified_at:int,streak:int}
	 */
	private function health( string $surface ): array {
		$stored = get_option( self::OPTION_KEY, array() );
		$entry  = is_array( $stored ) && isset( $stored[ $surface ] ) && is_array( $stored[ $surface ] )
			? $stored[ $surface ]
			: array();

		return array(
			'verified_at' => isset( $entry['verified_at'] ) ? (int) $entry['verified_at'] : 0,
			'streak'      => isset( $entry['streak'] ) ? (int) $entry['streak'] : 0,
		);
	}

	/**
	 * Persist one surface's health record.
	 *
	 * @param string                            $surface Submission surface.
	 * @param array{verified_at:int,streak:int} $entry   Replacement record.
	 */
	private function save( string $surface, array $entry ): void {
		$stored = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$stored[ $surface ] = $entry;
		update_option( self::OPTION_KEY, $stored, false );
	}
}
