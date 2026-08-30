<?php
/**
 * Disposable / throwaway email detection.
 *
 * Card-testing and fake-signup runs lean heavily on throwaway inboxes. This
 * service answers one question, is this address on a known disposable domain,
 * from a bundled, plugin-managed list sourced from a maintained upstream
 * database. The list is not merchant-editable and is never surfaced in the UI:
 * a curated set is what keeps the check reliable and free of false positives.
 *
 * Performance: the list is read once per request, and only when a disposable
 * check actually runs (i.e. on a checkout or registration submission with the
 * feature enabled), never on ordinary page loads. It is held as a hash map for
 * O(1) membership tests. If the data file is ever missing, the service fails
 * open (reports nothing as disposable), so a packaging problem can never turn
 * into a wave of rejected genuine customers.
 *
 * @package Carticy\CheckoutShield\Services
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Matches email addresses against the bundled disposable-domain list.
 */
final class DisposableEmailService {

	/**
	 * Bundled data file, relative to the plugin root.
	 */
	private const DATA_FILE = 'assets/data/disposable-domains.txt';

	/**
	 * Absolute path to the domain list, or null to use the bundled file.
	 *
	 * @var string|null
	 */
	private ?string $data_file;

	/**
	 * Resolved lookup map (domain => true), built once and then reused.
	 *
	 * Instance-level rather than static: the container holds a single shared
	 * instance, so this is still one file load per request, and keeping it off
	 * the class means each instance (including a test with a fixture list) is
	 * isolated.
	 *
	 * @var array<string,bool>|null
	 */
	private ?array $lookup = null;

	/**
	 * Constructor.
	 *
	 * @param string|null $data_file Optional absolute path to a domain list;
	 *                               defaults to the bundled file. Provided so the
	 *                               loader can be exercised against a fixture or a
	 *                               deliberately missing file in tests.
	 */
	public function __construct( ?string $data_file = null ) {
		$this->data_file = $data_file;
	}

	/**
	 * Whether an email address is on a known disposable domain.
	 *
	 * @param string $email The email address to test.
	 * @return bool
	 */
	public function is_disposable( string $email ): bool {
		$email = strtolower( trim( sanitize_email( $email ) ) );
		if ( '' === $email || ! str_contains( $email, '@' ) ) {
			return false;
		}

		$domain = substr( strrchr( $email, '@' ), 1 );
		if ( '' === $domain ) {
			return false;
		}

		return isset( $this->lookup()[ $domain ] );
	}

	/**
	 * Build (once) the domain lookup map from the list file.
	 *
	 * @return array<string,bool>
	 */
	private function lookup(): array {
		if ( null !== $this->lookup ) {
			return $this->lookup;
		}

		$this->lookup = array();
		$path         = $this->resolve_path();

		if ( '' === $path || ! is_readable( $path ) ) {
			// Fail open: no list means nothing is treated as disposable.
			return $this->lookup;
		}

		$lines = file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		if ( false === $lines ) {
			return $this->lookup;
		}

		foreach ( $lines as $line ) {
			$line = strtolower( trim( $line ) );
			// Skip comments and anything that is not a plain domain.
			if ( '' === $line || '#' === $line[0] || ! str_contains( $line, '.' ) ) {
				continue;
			}
			$this->lookup[ $line ] = true;
		}

		return $this->lookup;
	}

	/**
	 * Resolve the absolute path to the domain list.
	 *
	 * @return string
	 */
	private function resolve_path(): string {
		if ( null !== $this->data_file ) {
			return $this->data_file;
		}

		return defined( 'CARTICY_CHECKOUT_SHIELD_PATH' )
			? CARTICY_CHECKOUT_SHIELD_PATH . self::DATA_FILE
			: '';
	}
}
