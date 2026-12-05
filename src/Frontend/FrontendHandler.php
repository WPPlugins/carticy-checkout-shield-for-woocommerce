<?php
/**
 * Frontend handler for enqueueing checkout protection scripts.
 *
 * @package Carticy\CheckoutShield\Frontend
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Frontend;

use Carticy\CheckoutShield\Core\Settings;
use Carticy\CheckoutShield\Services\PlantHealthService;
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
	 * Receives the two marks the broken-plant signal is computed from: a
	 * checkout form page being served, and this plugin's proof actually
	 * rendering on it. Only the classic surface is marked, because only its
	 * render is observable from PHP; see PlantHealthService for why.
	 *
	 * @var PlantHealthService
	 */
	private PlantHealthService $plant_health;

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
	 * @param TokenService       $token_service Token service instance.
	 * @param PlantHealthService $plant_health  Plant health service instance.
	 */
	public function __construct( TokenService $token_service, PlantHealthService $plant_health ) {
		$this->token_service = $token_service;
		$this->plant_health  = $plant_health;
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
		if ( ! Settings::is_on( Settings::ENABLED ) || ! $this->resolve_checkout_type() ) {
			return;
		}

		$this->token_service->plant();

		if ( 'classic' === $this->resolve_checkout_type() && $this->serves_classic_form() ) {
			$this->plant_health->note_served( 'classic_ajax' );
		}
	}

	/**
	 * Whether this request will render the classic checkout form.
	 *
	 * This is the "served" half of the broken-plant signal, so it must be true
	 * only when WooCommerce is actually about to render the form the proof
	 * field belongs on. Every excluded case is a page that legitimately renders
	 * without the form, and counting one would let ordinary traffic pull the
	 * served mark ahead of the render mark and fake a broken plant: the
	 * order-received and order-pay endpoints render no checkout form, an empty
	 * cart renders the empty-cart notice (every crawler that hits /checkout/
	 * lands there), and a store that requires login renders a login prompt to
	 * guests. The login condition mirrors the render guard inside
	 * form-checkout.php, read from WooCommerce's own checkout object rather
	 * than retyped.
	 *
	 * @return bool
	 */
	private function serves_classic_form(): bool {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url() ) {
			return false;
		}

		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return false;
		}

		$checkout = WC()->checkout();

		return is_user_logged_in()
			|| $checkout->is_registration_enabled()
			|| ! $checkout->is_registration_required();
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
		if ( ! Settings::is_on( Settings::ENABLED ) || $this->field_rendered ) {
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

		// The "rendered" half of the broken-plant signal, recorded at the only
		// point that proves it: the field just went into checkout markup. This
		// runs for the initial page render and for review-fragment refreshes
		// alike, so a theme carrying either hook keeps the mark fresh -- and a
		// theme carrying neither is exactly the broken plant the mark exists
		// to expose.
		$this->plant_health->note_rendered( 'classic_ajax' );
	}

	/**
	 * Enqueue scripts on checkout pages.
	 */
	public function enqueue_checkout_scripts(): void {
		// Check if protection is enabled first (cheapest check).
		if ( ! Settings::is_on( Settings::ENABLED ) ) {
			return;
		}

		// Determine checkout type and whether to enqueue.
		$checkout_type = $this->resolve_checkout_type();
		if ( ! $checkout_type ) {
			return;
		}

		// The block checkout's requests go through wp.apiFetch, whose middleware
		// must be registered before the block makes them; the script also wraps
		// fetch and XMLHttpRequest, which covers every other page on its own.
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
	 * @return string|false 'classic', 'blocks', 'cart', or false.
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
	 * Returns 'classic', 'blocks', 'cart', or false when this page cannot
	 * submit a checkout. Optimized to avoid expensive has_block() calls on
	 * non-singular pages.
	 *
	 * @return string|false 'classic', 'blocks', 'cart', or false.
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

		// The cart page submits checkouts too: express payment buttons on it,
		// the Cart block's own among them, post the order straight to the Store
		// API without ever opening the checkout page. Serving the proof here
		// costs no caching, because WooCommerce already keeps the cart page out
		// of every page cache.
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			return 'cart';
		}

		// Only check for checkout block on singular pages (posts/pages).
		// This avoids expensive content parsing on archive pages, home, etc.
		if ( is_singular() && function_exists( 'has_block' ) && has_block( 'woocommerce/checkout' ) ) {
			return 'blocks';
		}

		return false;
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
