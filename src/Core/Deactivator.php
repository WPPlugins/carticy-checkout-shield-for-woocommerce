<?php
/**
 * Plugin deactivation handler.
 *
 * @package Carticy\CheckoutShield\Core
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Core;

use Carticy\CheckoutShield\Services\EventLogService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles plugin deactivation tasks.
 */
final class Deactivator {

	/**
	 * Run deactivation tasks.
	 */
	public static function deactivate(): void {
		// Clear the housekeeping cron so no orphaned schedule survives the plugin
		// being switched off.
		$timestamp = wp_next_scheduled( EventLogService::PRUNE_HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, EventLogService::PRUNE_HOOK );
		}

		// Flush rewrite rules.
		flush_rewrite_rules();

		// Log deactivation.
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->info(
				'Checkout Shield deactivated',
				array( 'source' => 'carticy-checkout-shield' )
			);
		}

		// Note: We don't delete options on deactivation to preserve settings.
		// Options should only be cleaned up on uninstall.
	}
}
