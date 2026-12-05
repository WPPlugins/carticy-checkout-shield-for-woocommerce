<?php
/**
 * Admin notice for a checkout surface that has stopped carrying proof.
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
 * Tells the store owner when their checkout is serving form pages without the
 * proof this plugin plants on them.
 *
 * This is not an outage: shoppers holding the proof cookie are excused and let
 * through, so the store keeps selling. But until the render is restored a bot
 * that loads the checkout page cannot be told apart from a shopper, so the
 * owner should fix the cause -- almost always a theme update or a checkout
 * rebuilt by a page builder that dropped the standard WooCommerce form hooks.
 * Without a notice the degradation is silent.
 *
 * Deliberately not dismissible. The condition is live, not informational, and
 * it clears itself the moment the proof renders on the checkout again, so a
 * dismiss button would only ever hide a real problem.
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
	 * Render the notice when at least one surface is serving checkout forms
	 * without the proof field on them.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( ! Settings::is_on( Settings::ENABLED ) ) {
			return;
		}

		$degraded = $this->plant_health->degraded_surfaces();
		if ( empty( $degraded ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p><strong>%s</strong></p><p>%s</p><p>%s</p></div>',
			esc_html__( 'Carticy Checkout Shield: your checkout page has stopped carrying its proof', 'carticy-checkout-shield-for-woocommerce' ),
			esc_html(
				sprintf(
					/* translators: %s: comma-separated checkout surface names. */
					__( 'On %s, checkout pages are being served without the hidden proof this plugin places on the order form. Real shoppers are still recognised by the cookie their browser holds and let through, so nobody is turned away, but until this is fixed, a bot that loads your checkout page cannot be told apart from a shopper.', 'carticy-checkout-shield-for-woocommerce' ),
					implode( ', ', array_map( array( $this, 'label' ), $degraded ) )
				)
			),
			esc_html__( 'This usually means a theme update or a checkout page rebuilt with a page builder removed the standard WooCommerce checkout form hooks. It clears itself as soon as the proof renders on your checkout again, with nothing for you to switch back on.', 'carticy-checkout-shield-for-woocommerce' )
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
