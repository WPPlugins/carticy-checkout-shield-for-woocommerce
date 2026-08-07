<?php
/**
 * Admin notice for a checkout surface that has stopped carrying proof.
 *
 * @package Carticy\CheckoutShield\Admin
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Admin;

use Carticy\CheckoutShield\Services\PlantHealthService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tells the store owner when protection has stood itself down.
 *
 * The circuit breaker exists so a broken proof plant cannot reject every
 * customer. That is the right behaviour and the wrong silence: without this
 * notice the store would simply be unprotected, indefinitely, with the settings
 * screen still reading "enabled". A capability that can switch itself off has to
 * say so.
 *
 * Deliberately not dismissible. The condition is live, not informational, and it
 * clears itself the moment one checkout verifies again — so a dismiss button
 * would only ever hide a real outage.
 */
final class PlantHealthNotice {

	/**
	 * Plant health service.
	 *
	 * @var PlantHealthService
	 */
	private PlantHealthService $plant_health;

	/**
	 * Constructor.
	 *
	 * @param PlantHealthService $plant_health Plant health service instance.
	 */
	public function __construct( PlantHealthService $plant_health ) {
		$this->plant_health = $plant_health;
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Render the notice when at least one surface has stood down.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( 'yes' !== get_option( 'carticy_checkout_shield_enabled', 'yes' ) ) {
			return;
		}

		$degraded = $this->plant_health->degraded_surfaces();
		if ( empty( $degraded ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p><strong>%s</strong></p><p>%s</p><p>%s</p></div>',
			esc_html__( 'Carticy Checkout Shield has paused blocking', 'carticy-checkout-shield-for-woocommerce' ),
			esc_html(
				sprintf(
					/* translators: %s: comma-separated checkout surface names. */
					__( 'Checkout submissions on %s have stopped carrying their proof, and none has verified for hours. Rather than turn every customer away, blocking is paused on that checkout until one succeeds again.', 'carticy-checkout-shield-for-woocommerce' ),
					implode( ', ', array_map( array( $this, 'label' ), $degraded ) )
				)
			),
			esc_html__( 'This usually means a theme update, a caching layer serving a stored checkout page, or another plugin removing the field. It clears itself as soon as one checkout verifies, with nothing for you to switch back on.', 'carticy-checkout-shield-for-woocommerce' )
		);
	}

	/**
	 * Human name for a surface.
	 *
	 * @param string $surface Internal surface key.
	 * @return string
	 */
	private function label( string $surface ): string {
		if ( 'store_api' === $surface ) {
			return __( 'the block checkout', 'carticy-checkout-shield-for-woocommerce' );
		}

		if ( 'classic_ajax' === $surface ) {
			return __( 'the classic checkout', 'carticy-checkout-shield-for-woocommerce' );
		}

		return $surface;
	}
}
