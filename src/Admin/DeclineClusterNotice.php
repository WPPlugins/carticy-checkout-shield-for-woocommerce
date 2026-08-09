<?php
/**
 * Admin notice for repeated payment failures from a single checkout visit.
 *
 * @package Carticy\CheckoutShield\Admin
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Admin;

use Carticy\CheckoutShield\Services\DeclineClusterService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tells the store owner while an attack is still running.
 *
 * The dashboard widget carries the same figure, and a widget is not enough on
 * its own: card testing is worked through in hours, and a merchant who happens
 * not to open their dashboard that day learns about it from their payment
 * processor instead. This puts it on whichever admin screen they are already
 * looking at.
 *
 * Deliberately not dismissible, and it clears itself once the failures age out
 * of the window. The condition is live rather than informational, so a dismiss
 * button would only ever hide an attack in progress.
 */
final class DeclineClusterNotice {

	/**
	 * Decline cluster service.
	 *
	 * @var DeclineClusterService
	 */
	private DeclineClusterService $declines;

	/**
	 * Constructor.
	 *
	 * @param DeclineClusterService $declines Decline cluster service instance.
	 */
	public function __construct( DeclineClusterService $declines ) {
		$this->declines = $declines;
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Render the notice while a visit is above the alert threshold.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$clusters = $this->declines->alerting_clusters();
		if ( empty( $clusters ) ) {
			return;
		}

		$worst = (int) $clusters[0]['failures'];

		/* translators: %d: highest number of failed payments from one checkout visit. */
		$headline = _n(
			'%d payment has failed from a single checkout visit',
			'%d payments have failed from a single checkout visit',
			$worst,
			'carticy-checkout-shield-for-woocommerce'
		);

		$action = 0 === $this->declines->block_threshold()
			? __( 'Checkout Shield is reporting this, not blocking it. If this is not your own testing, you can set a limit under WooCommerce, Settings, Advanced, Checkout Shield, and submissions from a visit past that limit will be turned away.', 'carticy-checkout-shield-for-woocommerce' )
			: __( 'Submissions from that visit are being turned away, using the limit you set under WooCommerce, Settings, Advanced, Checkout Shield.', 'carticy-checkout-shield-for-woocommerce' );

		printf(
			'<div class="notice notice-warning"><p><strong>%s</strong></p><p>%s</p><p>%s</p></div>',
			esc_html( sprintf( $headline, $worst ) ),
			esc_html__( 'Shoppers fail once or twice and then succeed or leave. Repeated failures from one visit inside a day is what card testing looks like: the attacker loads your checkout page once, which satisfies the proof, and then works through stolen card numbers.', 'carticy-checkout-shield-for-woocommerce' ),
			esc_html( $action )
		);
	}
}
