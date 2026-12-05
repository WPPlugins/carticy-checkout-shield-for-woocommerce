<?php
/**
 * Plugin activation handler.
 *
 * @package Carticy\CheckoutShield\Core
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Core;

use Carticy\CheckoutShield\Services\EventLogService;
use Carticy\CheckoutShield\Services\StatsService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles plugin activation tasks.
 */
final class Activator {

	/**
	 * Run activation tasks.
	 */
	public static function activate(): void {
		// Upgrade first: an install from an earlier version, reactivated after
		// an update, must have its existing behaviour pinned before any new
		// default fills the gaps below.
		Upgrader::run();

		// Set default options if they don't exist.
		self::set_default_options();

		// Create database tables.
		Database::create_tables();

		// Schedule the daily housekeeping cron that prunes aged timeline rows
		// and expired blocklist entries, so neither table grows without bound.
		if ( ! wp_next_scheduled( EventLogService::PRUNE_HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', EventLogService::PRUNE_HOOK );
		}

		// Flush rewrite rules.
		flush_rewrite_rules();

		// Set activation timestamp.
		update_option( 'carticy_checkout_shield_activated', time() );

		// Log activation.
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->info(
				'Checkout Shield activated',
				array( 'source' => 'carticy-checkout-shield' )
			);
		}
	}

	/**
	 * Set default plugin options.
	 */
	private static function set_default_options(): void {
		// The master switch, mode and protection toggles come from Settings, the
		// one place their defaults are declared.
		$defaults = Settings::defaults() + array(
			'carticy_checkout_shield_proxy_support'        => 'no',
			'carticy_checkout_shield_whitelisted_ips'      => array(),
			'carticy_checkout_shield_api_keys'             => array(),
			'carticy_checkout_shield_log_level'            => 'basic', // Logging level (off/basic/detailed).
			'carticy_checkout_shield_velocity_ban_minutes' => 60, // Auto-ban duration in minutes.
			StatsService::OPTION_KEY                       => array(), // Daily stats storage.
		);

		foreach ( $defaults as $option_name => $default_value ) {
			if ( false === get_option( $option_name ) ) {
				add_option( $option_name, $default_value );
			}
		}
	}
}
