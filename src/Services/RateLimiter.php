<?php
/**
 * Attempt counter shared by the protections that cap how often something can
 * be tried.
 *
 * @package Carticy\CheckoutShield\Services
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Counts attempts per key in a transient.
 *
 * Every attempt, counted or refused, restarts the key's window, so a source
 * that keeps trying stays limited until it stops for a full window. That suits
 * the callers here: an occasional real attempt never comes close to a limit,
 * while a script working through a list keeps its own lock-out alive.
 *
 * Keys must start with "ccs_" so uninstall clears them with the plugin's other
 * transients.
 */
final class RateLimiter {

	/**
	 * Count one attempt against a key, unless the key is already at its limit.
	 *
	 * @param string $key    Transient key, prefixed "ccs_".
	 * @param int    $max    Attempts allowed inside the window.
	 * @param int    $window Window length in seconds.
	 * @return bool True when this attempt is over the limit (and was not counted).
	 */
	public function hit( string $key, int $max, int $window ): bool {
		$attempts = (int) get_transient( $key );

		if ( $attempts >= $max ) {
			// Restart the window on every refused attempt too, so a source that
			// keeps trying stays limited until it stops for a full window.
			set_transient( $key, $attempts, $window );
			return true;
		}

		set_transient( $key, $attempts + 1, $window );

		return false;
	}
}
