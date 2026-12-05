<?php
/**
 * Tracks whether the proof mechanism is actually reaching each checkout surface.
 *
 * @package Carticy\CheckoutShield\Services
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The safety net under enforcement, and the facts it rests on.
 *
 * Blocking assumes a real shopper's browser sends a valid token. A theme that
 * drops the checkout hooks, a checkout rebuilt by a page builder, a template
 * override that lost the form's action points -- each breaks that assumption,
 * and the failure mode is silent and total: every customer rejected,
 * indefinitely. The facts recorded here keep that from happening without
 * handing the store to an attacker.
 *
 * VERIFIED_AT -- calibration. A surface is never enforced on until proof has
 * verified there at least once. Switching protection on for a store whose
 * checkout cannot carry the token therefore changes nothing, instead of
 * rejecting every buyer. Once armed, a surface stays armed: the old circuit
 * breaker stood a surface down again on a streak of failures, and a
 * card-testing flood is a streak of failures, so an attacker could disarm the
 * plugin by attacking it. Nothing recorded here moves on a failure.
 *
 * SERVED_AT / RENDERED_AT -- the broken-plant signal, as a divergence between
 * two marks written in the same request on a working store. SERVED_AT moves
 * when a checkout form page is served to a session that WooCommerce will
 * render the form for; RENDERED_AT moves when this plugin actually emits its
 * proof onto that form. A working theme advances both together. A theme that
 * has dropped the form hooks keeps serving pages without rendering the proof,
 * so SERVED_AT pulls ahead -- and that gap is the one signal that neither an
 * attacker nor quiet traffic can fake. A bot that loads the checkout page to
 * harvest the session's nonce renders the proof on that very load, advancing
 * both marks; a store with no traffic advances neither. Only a checkout that
 * is genuinely serving formless pages diverges.
 *
 * Only server-rendered forms write the serve/render marks -- classic checkout
 * and the two sign-up forms -- because only there is the render observable:
 * the field is emitted by PHP. The sign-up surfaces are tracked here but kept
 * out of SURFACES, which describes checkout only. The block checkout's
 * proof is attached by a script in the browser, and a script that fails after
 * a successful enqueue leaves no server-side trace -- so no signal exists for
 * store_api that an attacker could not also produce, and pretending otherwise
 * is how the old breaker got disarmed. store_api keeps the calibration gate
 * and the signing grace window only.
 *
 * Writes are last-writer-wins per surface and deliberately unlocked: every
 * mark is refreshed continuously by live traffic, so a lost write is repaired
 * by the next request inside the same throttle window.
 */
final class PlantHealthService {

	/**
	 * Per-surface health, as
	 * array{ surface => array{verified_at:int, served_at:int, rendered_at:int} }.
	 *
	 * Non-autoloaded: read on checkout submissions and the admin screens.
	 */
	public const OPTION_KEY = 'carticy_checkout_shield_plant_health';

	/**
	 * How far SERVED_AT must pull ahead of RENDERED_AT before the plant is
	 * treated as broken.
	 *
	 * Must stay comfortably above MARK_WRITE_THROTTLE: the two marks are
	 * throttled independently, so on a healthy store they can sit up to one
	 * throttle window apart (a review-fragment refresh advances RENDERED_AT
	 * alone, then a page load re-writes SERVED_AT while RENDERED_AT is still
	 * inside its window). Twice the throttle keeps that skew from ever reading
	 * as breakage, while still excusing a real shopper within minutes of a
	 * theme change that drops the form hooks.
	 */
	private const PLANT_BROKEN_GAP = 10 * MINUTE_IN_SECONDS;

	/**
	 * Write each serve/render mark at most this often. Both run on checkout
	 * page loads; the broken gap is twice this, so a coarse throttle keeps the
	 * option store quiet without ever masking a real divergence.
	 */
	public const MARK_WRITE_THROTTLE = 5 * MINUTE_IN_SECONDS;

	/**
	 * Surfaces this plugin intercepts, for the admin-facing report.
	 *
	 * @var string[]
	 */
	public const SURFACES = array( 'classic_ajax', 'store_api' );

	/**
	 * Record whether a submission carried valid proof on the surface it arrived on.
	 *
	 * Only a verification is recorded. A failure is the one event an attacker
	 * can produce at will, so nothing in this record is allowed to move on one
	 * -- that is the invariant that makes a flood powerless here.
	 *
	 * @param string $surface  Submission surface.
	 * @param bool   $verified Whether the submission carried valid proof.
	 */
	public function note( string $surface, bool $verified ): void {
		if ( ! $verified ) {
			return;
		}

		$health = $this->health( $surface );

		// A latch, written once. Both readers ask only whether the stamp is
		// set -- a surface arms on its first verification and stays armed --
		// and nothing reads how recently. Re-stamping it would be a recurring
		// write on the checkout hot path, which on a busy store is every
		// completed order, in exchange for no decision changing.
		if ( $health['verified_at'] > 0 ) {
			return;
		}

		$health['verified_at'] = time();
		$this->save( $surface, $health );
	}

	/**
	 * Record that a checkout form page was served for a surface.
	 *
	 * Called from the front end only for requests WooCommerce will render the
	 * checkout form on -- not endpoints, not an empty cart, not a visitor the
	 * store requires to log in first. Anything looser lets ordinary traffic
	 * (order-received pages, crawlers hitting an empty checkout) advance this
	 * mark without a matching render and fake a broken plant.
	 *
	 * @param string $surface Submission surface.
	 */
	public function note_served( string $surface ): void {
		$this->mark( $surface, 'served_at' );
	}

	/**
	 * Record that this plugin rendered its proof onto a checkout form.
	 *
	 * Called when the hidden field is actually emitted -- on the initial page
	 * render or on a review-fragment refresh. A theme that has dropped the
	 * form hooks stops this advancing, which is how a broken plant becomes
	 * visible.
	 *
	 * @param string $surface Submission surface.
	 */
	public function note_rendered( string $surface ): void {
		$this->mark( $surface, 'rendered_at' );
	}

	/**
	 * Whether this plugin has ever rendered its proof onto the surface's form.
	 *
	 * A surface whose form has never been seen carrying the proof must not be
	 * armed by a valid token arriving from somewhere else: until the form itself
	 * is known to carry it, a missing proof says nothing about the submitter.
	 *
	 * @param string $surface Submission surface.
	 * @return bool
	 */
	public function has_rendered( string $surface ): bool {
		return $this->health( $surface )['rendered_at'] > 0;
	}

	/**
	 * Whether a failed submission on this surface may be acted on at all.
	 *
	 * Calibration only: a surface is enforced on once proof has verified
	 * there, and thereafter always. Whether a particular failure is a bot or
	 * a real shopper on a broken plant is decided per submission in
	 * DetectionService, using is_plant_broken() below.
	 *
	 * @param string $surface Submission surface.
	 * @return bool
	 */
	public function is_enforceable( string $surface ): bool {
		return $this->health( $surface )['verified_at'] > 0;
	}

	/**
	 * Whether an armed surface is serving checkout forms without its proof.
	 *
	 * True when SERVED_AT has pulled ahead of RENDERED_AT by more than the
	 * gap: checkout form pages are going out, the proof is not on them. The
	 * comparison is between the two marks, never against the clock -- a store
	 * that is merely quiet freezes both marks and never diverges, which is
	 * what stops a patient attacker from waiting a lull out and being excused
	 * on a cookie it harvested earlier.
	 *
	 * A surface that was broken before these marks existed reads as broken on
	 * its first served page (RENDERED_AT still zero), which is exactly right:
	 * that store's shoppers were already being rejected, and the excuse plus
	 * the admin notice are both overdue.
	 *
	 * @param string $surface Submission surface.
	 * @return bool
	 */
	public function is_plant_broken( string $surface ): bool {
		$health = $this->health( $surface );

		return $health['verified_at'] > 0
			&& ( $health['served_at'] - $health['rendered_at'] ) >= self::PLANT_BROKEN_GAP;
	}

	/**
	 * Whether proof has ever verified on any checkout surface.
	 *
	 * Until it has, nothing is enforced anywhere. The admin surfaces use this
	 * to explain why a test bot submission went through on a fresh install, so
	 * the owner does not conclude the plugin does nothing.
	 *
	 * @return bool
	 */
	public function has_armed_surface(): bool {
		foreach ( self::SURFACES as $surface ) {
			if ( $this->is_enforceable( $surface ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Armed surfaces currently serving checkout forms without their proof.
	 *
	 * Feeds the admin notice. Enforcement is not suppressed on these -- a real
	 * shopper there is excused per submission by is_plant_broken() plus the
	 * cookie their browser holds -- but the store owner must know, because
	 * until the render is restored a bot that loaded the checkout page cannot
	 * be told apart from a shopper.
	 *
	 * @return string[]
	 */
	public function degraded_surfaces(): array {
		$degraded = array();
		foreach ( self::SURFACES as $surface ) {
			if ( $this->is_plant_broken( $surface ) ) {
				$degraded[] = $surface;
			}
		}

		return $degraded;
	}

	/**
	 * Refresh one timestamp mark, throttled.
	 *
	 * @param string $surface Submission surface.
	 * @param string $field   'served_at' or 'rendered_at'.
	 */
	private function mark( string $surface, string $field ): void {
		$health = $this->health( $surface );

		if ( ( time() - $health[ $field ] ) < self::MARK_WRITE_THROTTLE ) {
			return;
		}

		$health[ $field ] = time();
		$this->save( $surface, $health );
	}

	/**
	 * One surface's health record, in its guaranteed shape.
	 *
	 * @param string $surface Submission surface.
	 * @return array{verified_at:int,served_at:int,rendered_at:int}
	 */
	private function health( string $surface ): array {
		$stored = get_option( self::OPTION_KEY, array() );
		$entry  = is_array( $stored ) && isset( $stored[ $surface ] ) && is_array( $stored[ $surface ] )
			? $stored[ $surface ]
			: array();

		return array(
			'verified_at' => isset( $entry['verified_at'] ) ? (int) $entry['verified_at'] : 0,
			'served_at'   => isset( $entry['served_at'] ) ? (int) $entry['served_at'] : 0,
			'rendered_at' => isset( $entry['rendered_at'] ) ? (int) $entry['rendered_at'] : 0,
		);
	}

	/**
	 * Persist one surface's health record.
	 *
	 * @param string                                               $surface Submission surface.
	 * @param array{verified_at:int,served_at:int,rendered_at:int} $entry   Replacement record.
	 */
	private function save( string $surface, array $entry ): void {
		$stored = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$stored[ $surface ] = $entry;
		update_option( self::OPTION_KEY, $stored, false );
	}
}
