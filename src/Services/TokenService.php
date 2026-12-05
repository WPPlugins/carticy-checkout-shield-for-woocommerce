<?php
/**
 * Issues and verifies the checkout proof token.
 *
 * @package Carticy\CheckoutShield\Services
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Owns the proof token: minting it, planting it, and deciding whether a
 * submitted one is authentic.
 *
 * The token is signed by this site (issued_at.nonce.signature) and verified
 * against that signature. It replaced a double-submit check, where the proof
 * was that a submitted value equalled a cookie the same client sent.
 *
 * That check failed in both directions. It rejected shoppers for things that
 * were not their doing: a browser configured to refuse cookies never stored
 * one, a second checkout tab overwrote the first tab's cookie, and a token
 * minted in JavaScript vanished entirely whenever a script error, an ad
 * blocker, or a content policy stopped that JavaScript from running. And it
 * accepted any client willing to supply both halves, since a script that
 * invents one value and sends it as cookie and form field satisfies an
 * equality test without ever loading the checkout page.
 *
 * A signature fixes both. A shopper's token verifies on its own, so nothing
 * about the cookie matters to the decision; and a value this site never issued
 * cannot be made to verify, so echoing one back proves nothing.
 */
final class TokenService {

	/**
	 * Cookie the token is planted in. Readable by JavaScript on purpose: the
	 * Block Checkout bridge mirrors it into a request header, and the token
	 * carries no authority beyond "this browser was served a checkout page".
	 */
	public const COOKIE_NAME = 'ccs_proof';

	/**
	 * Hidden field name on server-rendered checkout forms.
	 */
	public const FIELD_NAME = 'ccs_proof';

	/**
	 * Request header the Store API bridge sends.
	 */
	public const HEADER_NAME = 'X-CCS-Proof';

	/**
	 * Signing secret, stored as array{key:string,since:int}.
	 *
	 * `since` is load-bearing rather than bookkeeping: see is_within_grace().
	 */
	private const SECRET_OPTION = 'carticy_checkout_shield_signing_secret';

	/**
	 * Nonce length in hex characters.
	 */
	private const NONCE_LENGTH = 32;

	/**
	 * Bounds on the token lifetime. The value itself is derived per store by
	 * get_lifetime(); the floor stops a store with very short sessions from
	 * expiring proof while a shopper is still typing, and the ceiling stops a
	 * store that never expires sessions from making a captured token usable
	 * indefinitely.
	 */
	private const MIN_LIFETIME     = 12 * HOUR_IN_SECONDS;
	private const MAX_LIFETIME     = 7 * DAY_IN_SECONDS;
	private const DEFAULT_LIFETIME = 48 * HOUR_IN_SECONDS;

	/**
	 * Verdicts returned by verify().
	 *
	 * VALID   signed by this site and inside the token lifetime.
	 * EXPIRED signed by this site, but older than the lifetime.
	 * FORGED  well formed, and not signed by this site.
	 * ABSENT  nothing submitted, or a shape this site never issues. The two are
	 *         one verdict on purpose: an unsigned value proves no more than an
	 *         empty field, and giving it a verdict of its own is what let a
	 *         caller excuse it.
	 */
	public const VERDICT_VALID   = 'valid';
	public const VERDICT_EXPIRED = 'expired';
	public const VERDICT_FORGED  = 'forged';
	public const VERDICT_ABSENT  = 'absent';

	/**
	 * Token this request has already sent a Set-Cookie header for. A checkout
	 * page reaches plant() from more than one hook and they all resolve to the
	 * same token, so only the first needs to write a header.
	 *
	 * @var string
	 */
	private string $planted = '';

	/**
	 * Ensure this visitor holds a proof token, and return it.
	 *
	 * Reuses the token the browser already has while it is still valid rather
	 * than minting one per page load. Minting per load is what broke a second
	 * tab and the back button: the form rendered earlier kept a token the
	 * cookie no longer matched.
	 *
	 * @return string The token to render and to mirror into the header.
	 */
	public function plant(): string {
		$existing = $this->read_cookie();
		$token    = self::VERDICT_VALID === $this->verify( $existing ) ? $existing : $this->mint();

		// Prime the superglobal unconditionally. The rendered field and the
		// Block Checkout config both read the token from here, so a response
		// whose headers already went out still ships a usable token; it simply
		// cannot also be echoed as a cookie, which the signature makes optional.
		$_COOKIE[ self::COOKIE_NAME ] = $token;

		if ( $this->planted === $token ) {
			return $token;
		}
		$this->planted = $token;

		// A per-visitor token makes this response per-visitor, so it must never
		// be served from a full-page cache. A cached copy skips this code, the
		// visitor gets no token, and protection then rejects everyone the cache
		// serves.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Ecosystem-wide cache-exclusion contract read by WP Super Cache, W3TC, LiteSpeed and hosts; a prefixed name would be invisible to them.
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();

		if ( headers_sent() ) {
			return $token;
		}

		setcookie(
			self::COOKIE_NAME,
			$token,
			array(
				'expires'  => time() + $this->get_lifetime(),
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => false,
				// Lax rather than Strict: a shopper returning from an off-site
				// payment provider arrives on a cross-site navigation, and
				// Strict would withhold the cookie at exactly that moment.
				'samesite' => 'Lax',
			)
		);

		return $token;
	}

	/**
	 * A token for a form whose page may be served from a full-page cache.
	 *
	 * Unlike plant(), this sends no cookie and does not mark the page as
	 * uncacheable. It is for forms that treat an EXPIRED proof as "loaded"
	 * (the sign-up forms), where a token baked into a cached page still proves
	 * what it needs to: that the form was loaded from this site. Those forms
	 * can appear on every page (a login/register popup in a theme header), so
	 * planting there would switch off page caching for the whole storefront.
	 *
	 * @return string
	 */
	public function issue(): string {
		$existing = $this->read_cookie();

		return self::VERDICT_VALID === $this->verify( $existing ) ? $existing : $this->mint();
	}

	/**
	 * The token this request holds, without planting a new one.
	 *
	 * @return string Empty when nothing usable is present.
	 */
	public function get_current(): string {
		return $this->read_cookie();
	}

	/**
	 * Decide whether a submitted token is authentically this site's.
	 *
	 * Stateless: everything needed sits inside the token plus one option, so
	 * there is no lookup table to grow, purge, or race, and no query on the
	 * checkout path.
	 *
	 * @param string $candidate Token from a form field, header, or cookie.
	 * @return string One of the VERDICT_* constants.
	 */
	public function verify( string $candidate ): string {
		if ( '' === $candidate ) {
			return self::VERDICT_ABSENT;
		}

		$parts = array();
		if ( 1 !== preg_match( $this->signed_pattern(), $candidate, $parts ) ) {
			return self::VERDICT_ABSENT;
		}

		if ( ! hash_equals( $this->sign( $parts[1], $parts[2] ), $parts[3] ) ) {
			return self::VERDICT_FORGED;
		}

		return ( time() - (int) $parts[1] ) > $this->get_lifetime()
			? self::VERDICT_EXPIRED
			: self::VERDICT_VALID;
	}

	/**
	 * Whether signature verdicts are still too young to act on.
	 *
	 * True for one token lifetime after the signing secret was minted, and
	 * whenever no secret could be stored at all. Both mean a token issued
	 * under circumstances that no longer exist, a checkout page open across
	 * the update that introduced signing, or a restore that dropped the option
	 * would read as forged through no fault of the shopper.
	 *
	 * @return bool
	 */
	public function is_within_grace(): bool {
		$stored = $this->read_secret();
		$since  = $stored['since'];

		// No secret could be stored at all. Signing is unkeyed, so a signature
		// proves nothing and no verdict resting on one may be acted on.
		if ( 0 === $since ) {
			return true;
		}

		// Nothing can predate a key minted on an install with no history, so
		// there is no shopper holding a page signed by an older one and nothing
		// to forgive. Skipping the window here is what stops a brand-new install
		// spending its first two days excusing forged signatures -- which is
		// most of the time anyone spends evaluating the plugin.
		if ( ! $stored['predated'] ) {
			return false;
		}

		return ( time() - $since ) < $this->get_lifetime();
	}

	/**
	 * How long an issued token stays meaningful, for this store.
	 *
	 * Derived from the shopping session rather than chosen. A token that dies
	 * before the cart does turns away a shopper whose order could still have
	 * completed; one that outlives the cart protects nothing, because the order
	 * cannot complete either way. WooCommerce resolves its own session lifetime
	 * through `wc_session_expiration`, so reading it the same way keeps the two
	 * in step on stores that change it.
	 *
	 * @return int Seconds.
	 */
	public function get_lifetime(): int {
		/** This filter is documented in WooCommerce: WC_Session_Handler::__construct(). */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, read rather than defined; a prefixed name would resolve to nothing.
		$session = (int) apply_filters( 'wc_session_expiration', self::DEFAULT_LIFETIME );

		return max( self::MIN_LIFETIME, min( self::MAX_LIFETIME, $session ) );
	}

	/**
	 * Reduce an untrusted value to the one shape this site issues, or to ''.
	 *
	 * There is deliberately no second shape. An unsigned value cannot be told
	 * apart from one an attacker made up, so every shape accepted here is one
	 * enforcement then has to reason about, and an unsignable one, excused
	 * while the signing secret is new, is a bypass that costs a request
	 * parameter to walk through.
	 *
	 * Expects an already-unslashed value: unslashing belongs at the read site,
	 * next to the superglobal it came from.
	 *
	 * @param mixed $raw Untrusted, unslashed candidate from a cookie, field, or header.
	 * @return string
	 */
	public function sanitize( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}

		$candidate = strtolower( trim( $raw ) );

		return 1 === preg_match( $this->signed_pattern(), $candidate ) ? $candidate : '';
	}

	/**
	 * A short, stable, one-way label for the token a submission carried.
	 *
	 * Exists so the same proof can be recognised across orders WITHOUT keeping
	 * the token itself. A stored token is a live credential: anything that could
	 * read the orders table would be able to replay it for the rest of its
	 * lifetime, so the raw value never lands anywhere durable.
	 *
	 * Derived from the nonce alone, not the whole token. `plant()` reuses one
	 * token for the life of a session, so the nonce is what stays constant while
	 * a shopper places an order, retries a declined card, or comes back from a
	 * payment gateway -- which is exactly the grouping this is for.
	 *
	 * Observation only. Nothing in the enforcement path reads this.
	 *
	 * @param string $token A token already reduced by sanitize().
	 * @return string Sixteen hex characters, or '' when there was no token.
	 */
	public function proof_id( string $token ): string {
		if ( 1 !== preg_match( $this->signed_pattern(), $token, $parts ) ) {
			return '';
		}

		return substr( hash( 'sha256', $parts[2] ), 0, 16 );
	}

	/**
	 * Mint a fresh signed token. The nonce is what makes two tokens minted in
	 * the same second differ, the timestamp is what lets an age be checked with
	 * no stored state, and the signature is what makes both unforgeable.
	 *
	 * @return string
	 */
	private function mint(): string {
		$issued_at = (string) time();
		$nonce     = bin2hex( random_bytes( self::NONCE_LENGTH / 2 ) );

		return $issued_at . '.' . $nonce . '.' . $this->sign( $issued_at, $nonce );
	}

	/**
	 * HMAC over the token's own public fields.
	 *
	 * @param string $issued_at Decimal unix timestamp segment.
	 * @param string $nonce     Hex nonce segment.
	 * @return string
	 */
	private function sign( string $issued_at, string $nonce ): string {
		return hash_hmac( 'sha256', $issued_at . '.' . $nonce, $this->get_secret() );
	}

	/**
	 * The per-site signing secret, created on first use.
	 *
	 * Creation is atomic through add_option(), and the re-read makes every
	 * caller sign with the winner of a concurrent first write; signing with a
	 * lost candidate would mint tokens no later request could verify.
	 *
	 * Deliberately not wp_salt(): salts can be rotated, which would invalidate
	 * every checkout page open at that moment.
	 *
	 * Degraded mode: if the option store refuses the write this returns '' and
	 * signing continues unkeyed. Tokens still round-trip, so shoppers are
	 * unaffected, and is_within_grace() stays true so nothing is enforced on a
	 * signature anyone could reproduce.
	 *
	 * @return string
	 */
	private function get_secret(): string {
		$stored = $this->read_secret();
		if ( '' !== $stored['key'] ) {
			return $stored['key'];
		}

		add_option(
			self::SECRET_OPTION,
			array(
				'key'      => bin2hex( random_bytes( 32 ) ),
				'since'    => time(),
				'predated' => $this->install_has_history(),
			),
			'',
			false
		);

		return $this->read_secret()['key'];
	}

	/**
	 * Whether this install was already working before the current key existed.
	 *
	 * Decided once, at the only moment it can be: the key is minted lazily the
	 * first time a signature is needed.
	 *
	 * The question is specifically whether a checkout has ever VERIFIED here,
	 * not whether the plugin has recorded anything. Those are not the same, and
	 * the difference is a hole: a submission carrying no token is answered
	 * without ever minting a key, but the interceptor still records the failure.
	 * Keying on "has recorded something" therefore let one junk POST from a bot,
	 * sent before the merchant first opened their own checkout, mark a brand-new
	 * install as pre-existing and reopen the very window this is meant to close.
	 * An attacker cannot manufacture a verification, so this signal cannot be
	 * pushed either way from outside.
	 *
	 * A verified checkout also means what the window actually protects: shoppers
	 * were being served signed pages, so one of them can be holding a page from
	 * a key that a restore has since dropped. Without one, no such shopper
	 * exists, and enforcement is withheld anyway until the calibration gate in
	 * PlantHealthService sees a surface work.
	 *
	 * Constructed here rather than injected. It answers a one-shot creation-time
	 * question and the service holds no state, so a constructor dependency would
	 * outlive its only use.
	 *
	 * @return bool
	 */
	private function install_has_history(): bool {
		return ( new PlantHealthService() )->has_armed_surface();
	}

	/**
	 * Read the secret option into its guaranteed shape.
	 *
	 * @return array{key: string, since: int, predated: bool}
	 */
	private function read_secret(): array {
		$stored = get_option( self::SECRET_OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array(
				'key'      => '',
				'since'    => 0,
				'predated' => true,
			);
		}

		return array(
			'key'      => isset( $stored['key'] ) && is_string( $stored['key'] ) ? $stored['key'] : '',
			'since'    => isset( $stored['since'] ) ? (int) $stored['since'] : 0,
			// A key stored before this field existed came from an install that
			// was already running, so it gets the grace window it was minted
			// under. Absent means older, never means newer.
			'predated' => ! isset( $stored['predated'] ) || (bool) $stored['predated'],
		);
	}

	/**
	 * The token the browser sent back, reduced to a shape this site issues.
	 *
	 * @return string
	 */
	private function read_cookie(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reduced to a shape this site issues by sanitize(), which rejects anything else outright.
		return isset( $_COOKIE[ self::COOKIE_NAME ] ) ? $this->sanitize( wp_unslash( $_COOKIE[ self::COOKIE_NAME ] ) ) : '';
	}

	/**
	 * Shape of a signed token.
	 *
	 * @return string
	 */
	private function signed_pattern(): string {
		return '/^([0-9]{10,11})\.([a-f0-9]{' . self::NONCE_LENGTH . '})\.([a-f0-9]{64})$/';
	}
}
