<?php
/**
 * Version-keyed upgrade routine, run on every load and on activation.
 *
 * @package Carticy\CheckoutShield\Core
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Core;

use Carticy\CheckoutShield\Services\EventLogService;
use Carticy\CheckoutShield\Services\LoggingService;
use Carticy\CheckoutShield\Services\StatsService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Brings the schema and stored options up to date with the running version.
 *
 * WordPress does not run activation hooks when a plugin is updated, so anything
 * an update needs written has to happen here, on the first load of the new
 * version. The routine is keyed on the version it last completed, which makes
 * it a single option read on every load after that.
 *
 * Whether a site is a fresh install or an existing one is decided before the
 * schema upgrade runs, because that upgrade is what first records a schema
 * version.
 */
final class Upgrader {

	/**
	 * Option holding the plugin version whose upgrade last completed.
	 */
	public const VERSION_OPTION = 'carticy_checkout_shield_version';

	/**
	 * Option holding when the plugin was first installed (unix timestamp).
	 */
	public const INSTALLED_AT_OPTION = 'carticy_checkout_shield_installed_at';

	/**
	 * Option the activator writes on every activation (unix timestamp).
	 */
	private const ACTIVATED_OPTION = 'carticy_checkout_shield_activated';

	/**
	 * Run any pending upgrade.
	 */
	public static function run(): void {
		$completed = (string) get_option( self::VERSION_OPTION, '' );
		$is_fresh  = '' === $completed && ! Database::is_installed();

		Database::maybe_upgrade();

		if ( CARTICY_CHECKOUT_SHIELD_VERSION === $completed ) {
			return;
		}

		if ( $is_fresh ) {
			// Nothing to migrate: a new store takes every declared default.
			add_option( self::INSTALLED_AT_OPTION, time(), '', false );
		} elseif ( version_compare( '' === $completed ? '0' : $completed, '1.5.0', '<' ) ) {
			self::upgrade_to_1_5_0();
		}

		update_option( self::VERSION_OPTION, CARTICY_CHECKOUT_SHIELD_VERSION );
	}

	/**
	 * When the plugin was first installed, as a unix timestamp.
	 *
	 * @return int
	 */
	public static function installed_at(): int {
		return (int) get_option( self::INSTALLED_AT_OPTION, 0 );
	}

	/**
	 * 1.5.0: pin existing behaviour before defaults change, and start the
	 * lifetime count.
	 *
	 * Registration protection becomes on by default for new stores, and the two
	 * Pro checkout hardening toggles now read the default their settings screen
	 * always showed. A store that never saved these options was running with
	 * them off, so that is what gets written for it here; the new defaults only
	 * ever reach new installs.
	 */
	private static function upgrade_to_1_5_0(): void {
		foreach ( array( Settings::REGISTRATION_PROTECTION, Settings::BLOCK_DISPOSABLE, Settings::BLOCK_SUSPICIOUS_UA ) as $option ) {
			if ( false === get_option( $option ) ) {
				add_option( $option, 'no' );
			}
		}

		// The first activation time is not recorded anywhere; the last one is
		// the closest thing to it, and it only ever makes the store look newer.
		$activated = (int) get_option( self::ACTIVATED_OPTION, 0 );
		add_option( self::INSTALLED_AT_OPTION, $activated > 0 ? $activated : time(), '', false );

		// Start the lifetime count from what is still on record: the 30-day
		// timeline, or the 30-day checkout stats where those are larger.
		$stats = ( new StatsService() )->get_totals( 30 );
		( new EventLogService( new LoggingService() ) )->seed_lifetime_blocked( (int) ( $stats['blocked'] ?? 0 ) );
	}
}
