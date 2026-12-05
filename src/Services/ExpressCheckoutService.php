<?php
/**
 * Recognises express checkout orders (Apple Pay, Google Pay) placed from a
 * product or cart page.
 *
 * @package Carticy\CheckoutShield\Services
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Services;

use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Accepts a gateway's own express checkout nonce in place of the proof.
 *
 * Express checkout buttons place the order from a product or cart page,
 * straight to the Store API checkout route. A product page is never served the
 * proof: planting it there would make every product page uncacheable. (The
 * cart page is, and the proof reaches the Store API from it, but a gateway's
 * nonce is accepted there all the same.) Without this, a store whose Store API
 * is enforced would turn away every real Apple Pay or Google Pay order placed
 * from those buttons on a product page.
 *
 * The gateways send a WordPress nonce of their own with these requests, printed
 * into the page that shows the button. A request carrying a valid one has loaded
 * a page of this store, which is what the proof establishes, so it is accepted
 * on the same terms. The nonce is verified here rather than trusted, because the
 * header names are public; a script that never loaded a page cannot produce one.
 *
 * This is the one place to update when a gateway changes its express headers.
 * Filterable through `carticy_checkout_shield_express_checkout_nonces` so
 * another gateway can be added:
 *
 *     add_filter( 'carticy_checkout_shield_express_checkout_nonces', function ( $gateways ) {
 *         $gateways[] = array(
 *             'gateway'      => 'my_gateway',
 *             'flag_header'  => 'X-My-Gateway-Express',
 *             'nonce_header' => 'X-My-Gateway-Express-Nonce',
 *             'nonce_action' => 'my_gateway_express_checkout',
 *         );
 *         return $gateways;
 *     } );
 */
final class ExpressCheckoutService {

	/**
	 * Built-in gateways, verified against WooCommerce Stripe Gateway 10.8
	 * (class-wc-stripe-express-checkout-helper.php, is_express_checkout_context)
	 * and WooPayments 10.9 (class-wc-payments-express-checkout-ajax-handler.php).
	 *
	 * @var array<int, array{gateway:string, flag_header:string, nonce_header:string, nonce_action:string}>
	 */
	private const BUILT_IN = array(
		array(
			'gateway'      => 'stripe',
			'flag_header'  => 'X-WCSTRIPE-EXPRESS-CHECKOUT',
			'nonce_header' => 'X-WCSTRIPE-EXPRESS-CHECKOUT-NONCE',
			'nonce_action' => 'wc_store_api_express_checkout',
		),
		array(
			'gateway'      => 'woocommerce_payments',
			'flag_header'  => 'X-WooPayments-Tokenized-Cart',
			'nonce_header' => 'X-WooPayments-Tokenized-Cart-Nonce',
			'nonce_action' => 'woopayments_tokenized_cart_nonce',
		),
	);

	/**
	 * Whether this request carries a valid express checkout nonce, and if so,
	 * which gateway issued it and which visit to count it under.
	 *
	 * An express order has no proof, so it has no proof label for the decline
	 * limit and the auto-ban to group failures under. It gets one here instead.
	 * The nonce alone cannot be that label: for a logged-out visitor WordPress
	 * issues the same nonce to every guest for up to a day, so it would pool
	 * every shopper's declines into one visit. Joined with the client address
	 * it separates shoppers while still collecting everything one source sends
	 * with the nonce it harvested.
	 *
	 * @param WP_REST_Request $request Store API checkout request.
	 * @param string          $ip      Client IP address.
	 * @return array{gateway:string, proof_id:string}|null Null when the request carries none.
	 */
	public function vouch( WP_REST_Request $request, string $ip ): ?array {
		foreach ( $this->gateways() as $gateway ) {
			if ( 'true' !== (string) $request->get_header( $gateway['flag_header'] ) ) {
				continue;
			}

			$nonce = sanitize_text_field( (string) $request->get_header( $gateway['nonce_header'] ) );
			if ( '' !== $nonce && false !== wp_verify_nonce( $nonce, $gateway['nonce_action'] ) ) {
				return array(
					'gateway'  => $gateway['gateway'],
					// Same shape as TokenService::proof_id(): 16 hex characters.
					'proof_id' => substr( hash( 'sha256', 'express|' . $gateway['gateway'] . '|' . $nonce . '|' . $ip ), 0, 16 ),
				);
			}
		}

		return null;
	}

	/**
	 * Every gateway to recognise, with filtered entries kept only when complete.
	 *
	 * @return array<int, array{gateway:string, flag_header:string, nonce_header:string, nonce_action:string}>
	 */
	private function gateways(): array {
		$entries = apply_filters( 'carticy_checkout_shield_express_checkout_nonces', self::BUILT_IN );

		$valid = array();
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$complete = true;
			foreach ( array( 'gateway', 'flag_header', 'nonce_header', 'nonce_action' ) as $field ) {
				if ( empty( $entry[ $field ] ) || ! is_string( $entry[ $field ] ) ) {
					$complete = false;
					break;
				}
			}

			if ( $complete ) {
				$valid[] = array(
					'gateway'      => $entry['gateway'],
					'flag_header'  => $entry['flag_header'],
					'nonce_header' => $entry['nonce_header'],
					'nonce_action' => $entry['nonce_action'],
				);
			}
		}

		return $valid;
	}
}
