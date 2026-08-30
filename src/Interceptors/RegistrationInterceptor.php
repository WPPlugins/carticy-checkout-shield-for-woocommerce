<?php
/**
 * Registration interceptor, extends proof protection to account sign-up.
 *
 * Fake-account creation is a common precursor to fraud, and the register form
 * is a scriptable endpoint just like checkout. This applies the same no-CAPTCHA
 * proof (a submission that never loaded the register form carries no valid
 * token), blocks known disposable-email domains, and rate-limits sign-ups per
 * IP. It is a Pro feature and off until the merchant enables it.
 *
 * @package Carticy\CheckoutShield\Interceptors
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Interceptors;

use Carticy\CheckoutShield\Services\DisposableEmailService;
use Carticy\CheckoutShield\Services\EventLogService;
use Carticy\CheckoutShield\Services\TokenService;
use Carticy\CheckoutShield\Services\WhitelistService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Protects the WordPress and WooCommerce registration forms.
 */
final class RegistrationInterceptor {

	/**
	 * Option gating the whole feature.
	 */
	public const OPTION_ENABLED = 'carticy_checkout_shield_registration_protection';

	/**
	 * Max sign-up attempts per IP per window before rate-limiting kicks in.
	 * Deliberately generous so shared office / campus / CGNAT IPs are not tripped
	 * by ordinary use.
	 */
	private const MAX_ATTEMPTS = 10;

	/**
	 * Rate-limit window in seconds.
	 */
	private const WINDOW = HOUR_IN_SECONDS;

	/**
	 * Token service.
	 *
	 * @var TokenService
	 */
	private TokenService $token_service;

	/**
	 * Disposable email service.
	 *
	 * @var DisposableEmailService
	 */
	private DisposableEmailService $disposable;

	/**
	 * Event log service.
	 *
	 * @var EventLogService
	 */
	private EventLogService $events;

	/**
	 * Whitelist service.
	 *
	 * @var WhitelistService
	 */
	private WhitelistService $whitelist;

	/**
	 * Constructor.
	 *
	 * @param TokenService           $token_service Token service.
	 * @param DisposableEmailService $disposable    Disposable email service.
	 * @param EventLogService        $events        Event log service.
	 * @param WhitelistService       $whitelist     Whitelist service.
	 */
	public function __construct(
		TokenService $token_service,
		DisposableEmailService $disposable,
		EventLogService $events,
		WhitelistService $whitelist
	) {
		$this->token_service = $token_service;
		$this->disposable    = $disposable;
		$this->events        = $events;
		$this->whitelist     = $whitelist;
	}

	/**
	 * Register hooks (only when the feature is enabled).
	 */
	public function register(): void {
		if ( 'yes' !== get_option( self::OPTION_ENABLED, 'no' ) ) {
			return;
		}

		// Plant the proof into both registration forms.
		add_action( 'register_form', array( $this, 'render_proof_field' ) );
		add_action( 'woocommerce_register_form', array( $this, 'render_proof_field' ) );

		// Validate on submit.
		add_filter( 'registration_errors', array( $this, 'validate_wp' ), 10, 3 );
		add_filter( 'woocommerce_process_registration_errors', array( $this, 'validate_woo' ), 10, 4 );
	}

	/**
	 * Output the proof token as a hidden field on a registration form.
	 */
	public function render_proof_field(): void {
		$token = $this->token_service->plant();

		printf(
			'<input type="hidden" name="%s" value="%s" />',
			esc_attr( TokenService::FIELD_NAME ),
			esc_attr( $token )
		);
	}

	/**
	 * Validate a core WordPress registration.
	 *
	 * @param \WP_Error $errors     Registration errors.
	 * @param string    $login      Sanitized login (unused).
	 * @param string    $user_email Submitted email.
	 * @return \WP_Error
	 */
	public function validate_wp( \WP_Error $errors, $login, $user_email ): \WP_Error {
		return $this->validate( $errors, (string) $user_email );
	}

	/**
	 * Validate a WooCommerce registration.
	 *
	 * @param \WP_Error $errors   Validation errors.
	 * @param string    $username Username (unused).
	 * @param string    $password Password (unused).
	 * @param string    $email    Submitted email.
	 * @return \WP_Error
	 */
	public function validate_woo( \WP_Error $errors, $username, $password, $email ): \WP_Error {
		return $this->validate( $errors, (string) $email );
	}

	/**
	 * Shared registration validation.
	 *
	 * @param \WP_Error $errors Errors object to add to.
	 * @param string    $email  Submitted email.
	 * @return \WP_Error
	 */
	private function validate( \WP_Error $errors, string $email ): \WP_Error {
		// Trusted IPs skip every check, exactly as at checkout.
		$ip = $this->whitelist->get_client_ip();
		if ( $ip && $this->whitelist->is_whitelisted_ip( $ip ) ) {
			return $errors;
		}

		// Learning mode never blocks, record nothing here, mirroring checkout.
		$learning = 'learning' === get_option( 'carticy_checkout_shield_mode', 'balanced' );

		// Establish whether this submission carried proof that the form was loaded.
		//
		// Only a genuinely missing (a script that never loaded the form) or forged
		// token counts as "no proof". An EXPIRED token is treated as loaded: it
		// proves a real proof was served, just long enough ago that a full-page
		// cache could be involved, the case that must never cost a genuine
		// customer their sign-up. A real browser therefore always reads as loaded.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce is verified by WordPress/WooCommerce before these filters run; the token is reduced to a known shape by TokenService::sanitize().
		$submitted     = isset( $_POST[ TokenService::FIELD_NAME ] ) ? $this->token_service->sanitize( wp_unslash( $_POST[ TokenService::FIELD_NAME ] ) ) : '';
		$verdict       = $this->token_service->verify( $submitted );
		$proof_missing = in_array( $verdict, array( TokenService::VERDICT_ABSENT, TokenService::VERDICT_FORGED ), true );

		// 1) Disposable email, applies to everyone, since a real-browser bot with
		// valid proof still gives itself away with a throwaway inbox. The list is
		// curated and the check fails open, so a genuine customer is not at risk.
		if ( '' !== $email && $this->disposable->is_disposable( $email ) ) {
			if ( ! $learning ) {
				$this->events->record(
					EventLogService::SURFACE_REGISTRATION,
					'disposable_email',
					array(
						'email' => $email,
						'ip'    => $ip,
					)
				);
				$errors->add( 'ccs_registration_email', __( 'This email domain is not allowed for registration.', 'carticy-checkout-shield-for-woocommerce' ) );
			}
			return $errors;
		}

		// A submission that carried proof came from a real browser that loaded the
		// form. Nothing below it, neither the proof block nor the per-IP rate
		// limit, may touch it, so a shared office / CDN / CGNAT address can never
		// cause a legitimate customer to be rate-limited.
		if ( ! $proof_missing ) {
			return $errors;
		}

		// 2) Scriptless / forged sign-up. Rate-limit the offending IP (only ever
		// reached by proof-less traffic) and block, unless the signing secret is
		// still too young to act on.
		if ( ! $this->token_service->is_within_grace() ) {
			if ( ! $learning ) {
				$reason = $this->over_rate_limit( $ip ) ? 'registration_rate' : 'registration_no_proof';
				$this->events->record(
					EventLogService::SURFACE_REGISTRATION,
					$reason,
					array(
						'email' => $email,
						'ip'    => $ip,
					)
				);
				$errors->add( 'ccs_registration_proof', __( 'Unable to process your registration. Please refresh the page and try again.', 'carticy-checkout-shield-for-woocommerce' ) );
			}
		}

		return $errors;
	}

	/**
	 * Increment and test the per-IP attempt counter.
	 *
	 * @param string $ip Client IP.
	 * @return bool True when the IP is over the limit for this window.
	 */
	private function over_rate_limit( string $ip ): bool {
		if ( '' === $ip ) {
			return false;
		}

		$key      = 'ccs_reg_' . md5( $ip );
		$attempts = (int) get_transient( $key );

		if ( $attempts >= self::MAX_ATTEMPTS ) {
			return true;
		}

		set_transient( $key, $attempts + 1, self::WINDOW );

		return false;
	}
}
