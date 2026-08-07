<?php
/**
 * Frontend handler for enqueueing checkout protection scripts.
 *
 * @package Carticy\CheckoutShield\Frontend
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Frontend;

use Carticy\CheckoutShield\Services\TokenService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles frontend script enqueuing for checkout pages.
 */
final class FrontendHandler {

	/**
	 * Token service.
	 *
	 * @var TokenService
	 */
	private TokenService $token_service;

	/**
	 * Resolved checkout type for this request, or null before it is resolved.
	 *
	 * Memoized because resolving it can parse post content looking for the
	 * checkout block, and three hooks now ask the same question about the same
	 * request: the planting hook, the enqueue, and the script config.
	 *
	 * @var string|false|null
	 */
	private $checkout_type = null;

	/**
	 * Whether the hidden proof field has already been written this request.
	 *
	 * @var bool
	 */
	private bool $field_rendered = false;

	/**
	 * Constructor.
	 *
	 * @param TokenService $token_service Token service instance.
	 */
	public function __construct( TokenService $token_service ) {
		$this->token_service = $token_service;
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		// Plant before the theme emits a byte, so the Set-Cookie header is
		// always reachable. Doing it later leaves visitors of any theme that
		// flushes its output early with no cookie at all.
		add_action( 'template_redirect', array( $this, 'plant_proof' ), 5 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_checkout_scripts' ) );

		// Render the proof into server-rendered checkout forms. The script
		// below still mirrors it into Store API requests, but the classic form
		// no longer depends on any script running: a JavaScript error from an
		// unrelated plugin, an ad blocker, or a strict content policy used to
		// leave the shopper with no proof and get them rejected.
		add_action( 'woocommerce_after_order_notes', array( $this, 'render_proof_field' ) );
		add_action( 'woocommerce_review_order_before_submit', array( $this, 'render_proof_field' ) );
	}

	/**
	 * Issue the visitor's proof token when this request renders a checkout.
	 */
	public function plant_proof(): void {
		if ( $this->is_enabled() && $this->resolve_checkout_type() ) {
			$this->token_service->plant();
		}
	}

	/**
	 * Output the proof as a hidden field.
	 *
	 * Both hooks stay registered because either one can be the only one a theme
	 * renders, but a theme that renders both needs one field, not two identical
	 * ones. The flag is per request, which is what makes the review-order
	 * fragment still carry the field when WooCommerce re-renders it over AJAX:
	 * that refresh is its own request and starts with the flag clear.
	 */
	public function render_proof_field(): void {
		if ( ! $this->is_enabled() || $this->field_rendered ) {
			return;
		}

		$this->field_rendered = true;

		$token = $this->token_service->get_current();
		if ( '' === $token ) {
			$token = $this->token_service->plant();
		}

		printf(
			'<input type="hidden" name="%s" value="%s" />',
			esc_attr( TokenService::FIELD_NAME ),
			esc_attr( $token )
		);
	}

	/**
	 * Enqueue scripts on checkout pages.
	 */
	public function enqueue_checkout_scripts(): void {
		// Check if protection is enabled first (cheapest check).
		if ( ! $this->is_enabled() ) {
			return;
		}

		// Determine checkout type and whether to enqueue.
		$checkout_type = $this->resolve_checkout_type();
		if ( ! $checkout_type ) {
			return;
		}

		// For blocks checkout, we need wp-api-fetch to register our middleware.
		$deps = ( 'blocks' === $checkout_type ) ? array( 'wp-api-fetch' ) : array();

		// Enqueue the checkout shield script.
		wp_enqueue_script(
			'carticy-checkout-shield',
			CARTICY_CHECKOUT_SHIELD_URL . 'assets/js/checkout-shield.js',
			$deps,
			CARTICY_CHECKOUT_SHIELD_VERSION,
			array(
				'in_footer' => false, // Load in head for early execution.
				'strategy'  => 'defer', // Defer to not block rendering.
			)
		);

		// Add inline configuration if needed.
		wp_add_inline_script(
			'carticy-checkout-shield',
			$this->get_inline_config(),
			'before'
		);
	}

	/**
	 * Checkout type for this request, resolved once.
	 *
	 * @return string|false 'classic', 'blocks', or false.
	 */
	private function resolve_checkout_type() {
		if ( null === $this->checkout_type ) {
			$this->checkout_type = $this->get_checkout_type();
		}

		return $this->checkout_type;
	}

	/**
	 * Get the checkout type for the current page.
	 *
	 * Returns 'classic', 'blocks', or false if not a checkout page.
	 * Optimized to avoid expensive has_block() calls on non-singular pages.
	 *
	 * @return string|false 'classic', 'blocks', or false.
	 */
	private function get_checkout_type() {
		// Check for WooCommerce checkout page (fast - uses page ID comparison).
		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			// Could be classic or blocks - check if it has the checkout block.
			if ( is_singular() && function_exists( 'has_block' ) && has_block( 'woocommerce/checkout' ) ) {
				return 'blocks';
			}
			return 'classic';
		}

		// Also check for checkout pay page (fast - uses page ID comparison).
		if ( function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() ) {
			return 'classic';
		}

		// Only check for checkout block on singular pages (posts/pages).
		// This avoids expensive content parsing on archive pages, home, etc.
		if ( is_singular() && function_exists( 'has_block' ) && has_block( 'woocommerce/checkout' ) ) {
			return 'blocks';
		}

		return false;
	}

	/**
	 * Check if protection is enabled.
	 *
	 * @return bool
	 */
	private function is_enabled(): bool {
		return get_option( 'carticy_checkout_shield_enabled', 'yes' ) === 'yes';
	}

	/**
	 * Get inline configuration for the script.
	 *
	 * @return string
	 */
	private function get_inline_config(): string {
		// The token travels in the config, not only in the cookie. Reading
		// document.cookie was the only source before, so a browser configured to
		// refuse cookies sent no proof and its Block Checkout submission looked
		// exactly like a script that never loaded the page.
		$config = array(
			// The script only has work to do where the server cannot render the
			// field: the Block Checkout builds its form in the browser.
			'checkoutType' => $this->resolve_checkout_type(),
			'cookieName'   => TokenService::COOKIE_NAME,
			'fieldName'    => TokenService::FIELD_NAME,
			'headerName'   => TokenService::HEADER_NAME,
			'token'        => $this->token_service->get_current(),
		);

		return 'window.carticyCheckoutShieldConfig = ' . wp_json_encode( $config ) . ';';
	}
}
