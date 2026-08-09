<?php
/**
 * Detection service for double-submit cookie validation.
 *
 * @package Carticy\CheckoutShield\Services
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles the core detection logic: verifying the site-signed proof token that
 * a checkout submission carries.
 */
final class DetectionService {

	/**
	 * Server header carrying the Store API proof.
	 */
	private const HEADER_KEY = 'HTTP_X_CCS_PROOF';

	/**
	 * What this submission's WooCommerce session could be established to be.
	 *
	 * UNKNOWN is a first-class answer, not a synonym for "no session". The Store
	 * API is intercepted at rest_pre_dispatch, which runs before WooCommerce
	 * loads the session for the request, so WC()->session is absent there for
	 * every caller alike -- shopper and bot. Reading that as "no session" would
	 * reject every Block Checkout order, a signed-in shopper with a full cart and
	 * a token this site had just issued included.
	 *
	 * The rule both consumers follow: an UNKNOWN session never moves the decision
	 * away from what the same submission would get in balanced mode. Strict does
	 * not block on it -- WooCommerce refuses to build an order from an empty cart
	 * on its own, so nothing is lost -- and permissive does not excuse on it.
	 */
	public const SESSION_WITH_CART = 'with_cart';
	public const SESSION_EMPTY     = 'empty';
	public const SESSION_UNKNOWN   = 'unknown';

	/**
	 * Logging service.
	 *
	 * @var LoggingService
	 */
	private LoggingService $logging_service;

	/**
	 * Token service that owns minting and verification.
	 *
	 * @var TokenService
	 */
	private TokenService $token_service;

	/**
	 * Tracks whether proof is reaching each checkout surface at all.
	 *
	 * @var PlantHealthService
	 */
	private PlantHealthService $plant_health;

	/**
	 * Counts checkouts that failed payment, per checkout visit.
	 *
	 * @var DeclineClusterService
	 */
	private DeclineClusterService $declines;

	/**
	 * Constructor.
	 *
	 * @param LoggingService        $logging_service Logging service instance.
	 * @param TokenService          $token_service   Token service instance.
	 * @param PlantHealthService    $plant_health    Plant health service instance.
	 * @param DeclineClusterService $declines        Decline cluster service instance.
	 */
	public function __construct(
		LoggingService $logging_service,
		TokenService $token_service,
		PlantHealthService $plant_health,
		DeclineClusterService $declines
	) {
		$this->logging_service = $logging_service;
		$this->token_service   = $token_service;
		$this->plant_health    = $plant_health;
		$this->declines        = $declines;
	}

	/**
	 * Validate that this submission carries proof this site issued.
	 *
	 * One question, not two. The previous rule compared the submitted token
	 * against a cookie from the same client, which proved nothing about either:
	 * a script that invents a value and sends it as both passed without ever
	 * loading the checkout page, while shoppers whose browser refused the
	 * cookie, or who submitted from a second tab, were rejected while holding a
	 * token this site had itself issued.
	 *
	 * @return bool True when the submitted token bears this site's signature
	 *              and is inside the token lifetime.
	 */
	public function validate_proof(): bool {
		return TokenService::VERDICT_VALID === $this->get_verdict();
	}

	/**
	 * The token verdict for this submission, for the mode ladder and the log.
	 *
	 * @return string One of the TokenService::VERDICT_* constants.
	 */
	public function get_verdict(): string {
		return $this->token_service->verify( $this->get_submitted_token() );
	}

	/**
	 * Record what this submission proved about the surface it arrived on.
	 *
	 * Called on every evaluated submission, in every mode. Learning mode counts
	 * on purpose: it is how a store calibrates before it ever blocks anything.
	 *
	 * @param string $surface Submission surface.
	 * @param bool   $passed  Whether the submission carried valid proof.
	 */
	public function note_outcome( string $surface, bool $passed ): void {
		$this->plant_health->note( $surface, $passed );
	}

	/**
	 * Whether a failed check is safe to act on yet.
	 *
	 * Two independent questions, and both must say yes.
	 *
	 * IS THE VERDICT TRUSTWORTHY? Submitting nothing usable is evidence
	 * regardless of any secret, so it always counts — and that includes a value
	 * in a shape this site never issues, which is why the sanitizer recognises
	 * exactly one. Every other verdict rests on a signature, and a signature
	 * verdict is meaningless until the signing secret has outlived any token
	 * that could predate it. Acting sooner would let a restore that dropped the
	 * secret reject shoppers holding a checkout page that was perfectly valid
	 * when it was rendered.
	 *
	 * IS THE SURFACE CARRYING PROOF AT ALL? A verdict of "no token" is only
	 * evidence about the shopper if the site is known to be planting one here.
	 * Without that check, a theme that drops the checkout hooks or a cache that
	 * serves a stale checkout turns this plugin into a store outage. See
	 * PlantHealthService.
	 *
	 * @param string $surface Submission surface.
	 * @return bool
	 */
	public function is_failure_actionable( string $surface ): bool {
		if ( ! $this->plant_health->is_enforceable( $surface ) ) {
			return false;
		}

		if ( TokenService::VERDICT_ABSENT === $this->get_verdict() ) {
			return true;
		}

		return ! $this->token_service->is_within_grace();
	}

	/**
	 * Whether this checkout visit has already failed payment too many times.
	 *
	 * Off unless the merchant sets a limit, and deliberately so. The signal is
	 * strong but not certain: a shopper whose bank declines repeatedly looks the
	 * same from here as somebody working through stolen numbers, and only the
	 * merchant knows whether their store has a trade counter, a phone-order desk
	 * or a gateway that fails honest cards. A wrong block costs a sale, so the
	 * decision belongs to the person who can tell those apart.
	 *
	 * Separate from the proof check above. That one asks whether the submission
	 * proved it loaded the checkout page; this one asks what the visit that
	 * proved it has been doing since.
	 *
	 * @return bool
	 */
	public function is_over_decline_limit(): bool {
		// Asked before the label is derived, so a store that has not set a limit
		// pays one option read on its checkout requests rather than a hash of
		// the submitted token as well.
		if ( 0 === $this->declines->block_threshold() ) {
			return false;
		}

		return $this->declines->is_over_block_threshold(
			$this->token_service->proof_id( $this->get_submitted_token() )
		);
	}

	/**
	 * The token this submission carried, from the form field or the header.
	 *
	 * @return string
	 */
	private function get_submitted_token(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WooCommerce verifies its own checkout nonce; this is an anti-bot proof, and the value is reduced to an issued shape by sanitize().
		if ( ! empty( $_POST[ TokenService::FIELD_NAME ] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			return $this->token_service->sanitize( wp_unslash( $_POST[ TokenService::FIELD_NAME ] ) );
		}

		if ( ! empty( $_SERVER[ self::HEADER_KEY ] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reduced to an issued shape by sanitize().
			return $this->token_service->sanitize( wp_unslash( $_SERVER[ self::HEADER_KEY ] ) );
		}

		return '';
	}

	/**
	 * Get detection context for logging/attribution.
	 *
	 * The pass/fail flag is not repeated in here: every consumer already
	 * receives it as its own argument, and a second copy under another name is
	 * a second thing to keep in step.
	 *
	 * @return array
	 */
	public function get_detection_context(): array {
		return array(
			'verdict'       => $this->get_verdict(),
			'has_cookie'    => '' !== $this->token_service->get_current(),
			'has_submitted' => '' !== $this->get_submitted_token(),
			'session'       => $this->wc_session_state(),
			'user_agent'    => $this->get_user_agent_summary(),
			'referrer'      => $this->has_referrer(),
			// One-way label for the proof this submission carried, so orders
			// placed with the same one can be counted later. Attribution moves
			// it to a meta key of its own, because a value buried in this array
			// cannot be grouped by the database. Never read by enforcement.
			'proof_id'      => $this->token_service->proof_id( $this->get_submitted_token() ),
		);
	}

	/**
	 * What can be established about this submission's WooCommerce session.
	 *
	 * Reports UNKNOWN rather than guessing when the session has not been loaded
	 * for the request yet. Deliberately does not load it: WooCommerce swaps its
	 * own session handler from inside the Store API route
	 * (AbstractCartRoute::load_cart_session) when a Cart-Token is present, so
	 * bootstrapping one early would leave a second handler registered against
	 * shutdown for exactly the guest checkouts this plugin must not disturb.
	 *
	 * @return string One of the SESSION_* constants.
	 */
	private function wc_session_state(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return self::SESSION_UNKNOWN;
		}

		return empty( WC()->session->get( 'cart' ) ) ? self::SESSION_EMPTY : self::SESSION_WITH_CART;
	}

	/**
	 * Get a summary of the user agent for logging.
	 *
	 * @return string
	 */
	private function get_user_agent_summary(): string {
		$ua = sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) );

		if ( empty( $ua ) ) {
			return 'empty';
		}

		// Check for common bot patterns.
		$suspicious_patterns = array(
			'curl',
			'python',
			'bot',
			'spider',
			'headless',
			'phantom',
			'selenium',
		);

		foreach ( $suspicious_patterns as $pattern ) {
			if ( stripos( $ua, $pattern ) !== false ) {
				return 'suspicious:' . $pattern;
			}
		}

		return 'normal';
	}

	/**
	 * Check if HTTP referer is present and valid.
	 *
	 * @return bool
	 */
	private function has_referrer(): bool {
		$referrer = sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ?? '' ) );

		if ( empty( $referrer ) ) {
			return false;
		}

		// Check if referrer is from the same site.
		$site_host     = wp_parse_url( get_site_url(), PHP_URL_HOST );
		$referrer_host = wp_parse_url( $referrer, PHP_URL_HOST );

		return $site_host === $referrer_host;
	}
}
