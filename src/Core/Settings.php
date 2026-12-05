<?php
/**
 * The one place a protection toggle's option key and default are declared.
 *
 * @package Carticy\CheckoutShield\Core
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Option keys and defaults for the protection toggles, read everywhere.
 *
 * A toggle's default used to be typed separately into the activator, the
 * settings field and every get_option() call that read it, and the copies
 * drifted: the settings screen showed a protection as on while the code that
 * enforced it fell back to off. Every reader now asks this class, so a default
 * can only ever be declared once.
 */
final class Settings {

	/**
	 * Master switch for bot protection: checkout, and in Pro, sign-ups and
	 * saved payment methods. Off is what an owner reaches for first when
	 * troubleshooting, so it must stop every protection that turns a visitor
	 * away. The blocklist keeps its own switch: its entries are the owner's
	 * deliberate decisions, not bot detection.
	 */
	public const ENABLED = 'carticy_checkout_shield_enabled';

	/**
	 * Operating mode: learning | permissive | balanced | strict.
	 */
	public const MODE = 'carticy_checkout_shield_mode';

	/**
	 * Sign-up protection on the WooCommerce and WordPress registration forms (Pro).
	 */
	public const REGISTRATION_PROTECTION = 'carticy_checkout_shield_registration_protection';

	/**
	 * Saved payment method protection on My Account (Pro).
	 */
	public const PAYMENT_METHOD_PROTECTION = 'carticy_checkout_shield_payment_method_protection';

	/**
	 * Reject known throwaway email domains at checkout (Pro).
	 */
	public const BLOCK_DISPOSABLE = 'carticy_checkout_shield_block_disposable';

	/**
	 * Refuse permissive-mode leniency to obvious automation user-agents (Pro).
	 */
	public const BLOCK_SUSPICIOUS_UA = 'carticy_checkout_shield_block_suspicious_ua';

	/**
	 * Enforce the customer blocklist (Pro). Independent of the master switch:
	 * its entries are the owner's own decisions, not bot detection.
	 */
	public const BLOCKLIST = 'carticy_checkout_shield_blocklist_enabled';

	/**
	 * Temporarily ban a source that keeps failing payments or keeps trying
	 * cards (Pro). Off until the owner turns it on.
	 */
	public const VELOCITY_BAN = 'carticy_checkout_shield_velocity_ban_enabled';

	/**
	 * Defaults for a fresh install. When the default of an option that already
	 * existed changes, the upgrader first writes the value an existing store was
	 * running with, so changing an entry here never silently flips a protection
	 * a live store already had. A protection that is new in a release has no
	 * earlier value, so it arrives with its default.
	 *
	 * @var array<string, string>
	 */
	private const DEFAULTS = array(
		self::ENABLED                   => 'yes',
		self::MODE                      => 'balanced',
		self::REGISTRATION_PROTECTION   => 'yes',
		self::PAYMENT_METHOD_PROTECTION => 'yes',
		self::BLOCK_DISPOSABLE          => 'yes',
		self::BLOCK_SUSPICIOUS_UA       => 'yes',
		self::BLOCKLIST                 => 'yes',
		self::VELOCITY_BAN              => 'no',
	);

	/**
	 * Every declared default, keyed by option name (for the activator).
	 *
	 * @return array<string, string>
	 */
	public static function defaults(): array {
		return self::DEFAULTS;
	}

	/**
	 * The declared default for one option.
	 *
	 * @param string $key One of the option constants above.
	 * @return string
	 */
	public static function default_for( string $key ): string {
		return self::DEFAULTS[ $key ];
	}

	/**
	 * Whether a yes/no toggle is on, falling back to its declared default.
	 *
	 * @param string $key One of the toggle constants above.
	 * @return bool
	 */
	public static function is_on( string $key ): bool {
		return 'yes' === get_option( $key, self::DEFAULTS[ $key ] );
	}

	/**
	 * The current operating mode, always one of the four known values.
	 *
	 * @return string
	 */
	public static function mode(): string {
		$mode = (string) get_option( self::MODE, self::DEFAULTS[ self::MODE ] );

		return in_array( $mode, array( 'learning', 'permissive', 'balanced', 'strict' ), true )
			? $mode
			: self::DEFAULTS[ self::MODE ];
	}

	/**
	 * Whether the store is in Learning mode, where nothing is ever blocked.
	 *
	 * @return bool
	 */
	public static function is_learning(): bool {
		return 'learning' === self::mode();
	}
}
