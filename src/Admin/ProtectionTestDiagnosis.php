<?php
/**
 * Works out why the one-click protection test came back the way it did.
 *
 * @package Carticy\CheckoutShield\Admin
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Admin;

use Carticy\CheckoutShield\Core\Settings;
use Carticy\CheckoutShield\Services\PlantHealthService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns the loopback test's response into the one reason that explains it.
 *
 * The test can only attack the Store API. WooCommerce checks the classic
 * checkout's own nonce before this plugin's classic hook runs, so a scriptless
 * classic submission is turned away by WooCommerce and proves nothing either
 * way. A result that is not a block therefore has several possible causes, and
 * the old reply asked only "is any surface armed?" and told owners to leave a
 * Learning mode they were not in. The reason is decided here, from the facts
 * the server holds, so the owner is told what is actually true instead of a
 * list of things to check.
 */
final class ProtectionTestDiagnosis {

	/** Checkout Shield answered the request with its own block. */
	public const BLOCKED = 'blocked';

	/** Protection is switched off. */
	public const PROTECTION_OFF = 'protection_off';

	/** Protection is on, in Learning mode, which logs and never blocks. */
	public const LEARNING = 'learning';

	/**
	 * The request never reached this plugin's gate: a firewall, a security
	 * plugin, a redirect to another address, or the Store API being switched
	 * off answered first.
	 */
	public const NOT_REACHED = 'not_reached';

	/** No checkout surface has verified proof yet, so nothing is enforced. */
	public const WARMING_UP = 'warming_up';

	/**
	 * The classic checkout is armed, but the store has a Cart or Checkout block
	 * and no order has verified through the Store API yet, so the route the test
	 * hits is not enforced. A store whose cart and checkout are both classic
	 * never lands here: its Store API is covered by the classic calibration
	 * (PlantHealthService).
	 */
	public const STORE_API_UNARMED = 'store_api_unarmed';

	/** The request reached the gate with every precondition for a block met. */
	public const GOT_THROUGH = 'got_through';

	/**
	 * Plant-health service.
	 *
	 * @var PlantHealthService
	 */
	private PlantHealthService $plant_health;

	/**
	 * Constructor.
	 *
	 * @param PlantHealthService $plant_health Plant-health service.
	 */
	public function __construct( PlantHealthService $plant_health ) {
		$this->plant_health = $plant_health;
	}

	/**
	 * The reason for a test response.
	 *
	 * Settings come first because they are definitive: with protection off or
	 * learning, nothing this plugin does could have blocked the request. Next
	 * is whether the request reached the gate at all, as the gate itself
	 * reported it (ProtectionTestProbe). The response cannot answer that:
	 * WordPress replies with rest_* codes both from plugins in front of the
	 * REST API and from its own argument checks behind this plugin. Only a
	 * request the gate saw is read against calibration.
	 *
	 * @param int    $status  HTTP status of the loopback response.
	 * @param string $code    The `code` field of the JSON body, '' when absent.
	 * @param bool   $reached Whether the gate saw the request.
	 * @return string One of the class constants.
	 */
	public function diagnose( int $status, string $code, bool $reached ): string {
		if ( 403 === $status && 'ccs_blocked' === $code ) {
			return self::BLOCKED;
		}

		if ( ! Settings::is_on( Settings::ENABLED ) ) {
			return self::PROTECTION_OFF;
		}

		if ( 'learning' === Settings::mode() ) {
			return self::LEARNING;
		}

		if ( ! $reached ) {
			return self::NOT_REACHED;
		}

		if ( ! $this->plant_health->is_enforceable( 'store_api' ) ) {
			return $this->plant_health->has_armed_surface() ? self::STORE_API_UNARMED : self::WARMING_UP;
		}

		return self::GOT_THROUGH;
	}
}
