<?php
/**
 * Tells the one-click protection test whether its request reached this
 * plugin's Store API gate.
 *
 * @package Carticy\CheckoutShield\Services
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Services;

use WP_HTTP_Response;
use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A one-time marker the protection test sends with its loopback request, and
 * that the gate hands back on the response when it sees it.
 *
 * When the test is not blocked, the owner needs to know whether the request
 * was let through by this plugin or never got to it, because the two call for
 * opposite advice. The response code cannot say: WordPress answers with rest_*
 * codes both from plugins that sit in front of the REST API and from its own
 * argument checks behind this plugin, and a firewall can answer with anything.
 *
 * The answer travels back on the response rather than through storage. The
 * test's own request already holds the marker in its in-memory cache from
 * creating it, so a stored "seen" written by the loopback request would be
 * read back stale. Only the marker itself is stored, for the gate to check a
 * request against, so nothing but the running test ever gets the echo.
 *
 * The marker only records that the request was seen; it never changes how the
 * request is judged.
 */
final class ProtectionTestProbe {

	/**
	 * Header the test sends the marker in, and the gate echoes it back in.
	 */
	public const HEADER = 'X-CCS-Selftest';

	/**
	 * Transient holding the running probe's marker.
	 */
	private const TRANSIENT = 'carticy_checkout_shield_selftest';

	/**
	 * Long enough for a slow loopback, short enough that a stale probe never
	 * outlives the test that started it.
	 */
	private const LIFETIME = 2 * MINUTE_IN_SECONDS;

	/**
	 * Marker this request carried and the gate saw, '' when none.
	 *
	 * @var string
	 */
	private string $seen = '';

	/**
	 * Start a probe and return the marker to send with the test request.
	 *
	 * @return string
	 */
	public function start(): string {
		$token = bin2hex( random_bytes( 16 ) );
		set_transient( self::TRANSIENT, $token, self::LIFETIME );

		return $token;
	}

	/**
	 * Called by the gate for every Store API checkout request it evaluates.
	 * When the request carries the running probe's marker, arrange for the
	 * response to carry it back. Requests without the header cost nothing.
	 *
	 * @param WP_REST_Request $request Store API checkout request.
	 * @return bool Whether this request is the running probe.
	 */
	public function note( WP_REST_Request $request ): bool {
		$sent = (string) $request->get_header( self::HEADER );
		if ( '' === $sent ) {
			return false;
		}

		$token = get_transient( self::TRANSIENT );
		if ( ! is_string( $token ) || '' === $token || ! hash_equals( $token, $sent ) ) {
			return false;
		}

		$this->seen = $token;
		add_filter( 'rest_post_dispatch', array( $this, 'stamp' ) );

		return true;
	}

	/**
	 * Put the seen marker on the outgoing REST response. Runs for errors too,
	 * which is every outcome the test can have.
	 *
	 * @param mixed $response Outgoing REST response.
	 * @return mixed
	 */
	public function stamp( $response ) {
		if ( '' !== $this->seen && $response instanceof WP_HTTP_Response ) {
			$response->header( self::HEADER, $this->seen );
		}

		return $response;
	}

	/**
	 * Whether the test request reached the gate, read from what the response
	 * carried back. Ends the probe.
	 *
	 * @param string $token  Marker returned by start().
	 * @param string $echoed The response's HEADER value, '' when absent.
	 * @return bool
	 */
	public function reached( string $token, string $echoed ): bool {
		delete_transient( self::TRANSIENT );

		return '' !== $token && hash_equals( $token, $echoed );
	}
}
