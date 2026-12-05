<?php
/**
 * A short, well-timed request for a WordPress.org review.
 *
 * @package Carticy\CheckoutShield\Admin
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Admin;

use Carticy\CheckoutShield\Core\Upgrader;
use Carticy\CheckoutShield\Services\DeclineClusterService;
use Carticy\CheckoutShield\Services\EventLogService;
use Carticy\CheckoutShield\Services\PlantHealthService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Asks a store owner for a review once the plugin has shown its worth.
 *
 * Timing follows the peak-end idea: ask after the plugin has demonstrably
 * done something, and never while something is wrong. That means no ask in
 * the first 14 days, an ask from day 14 that cites the store's own lifetime
 * block count once it reaches 10, and a plainer ask from day 30 for a quiet
 * store. It stays away while a card-testing alert or a proof fault is showing.
 *
 * The ask has two steps. "Is it doing what you hoped?" is an easy first yes;
 * only then comes the review request, and a "not really" goes to support
 * instead of to a bad review. The owner can always say later (twice more at
 * most) or stop it for good.
 *
 * State is per user, so one admin answering does not silence it for another.
 */
final class ReviewPrompt {

	/**
	 * User meta holding the prompt state.
	 */
	public const STATE_META = 'carticy_ccs_review';

	/**
	 * Days before the first ask, and before a quiet store is asked.
	 */
	private const FIRST_ASK_DAYS = 14;
	private const QUIET_ASK_DAYS = 30;

	/**
	 * Lifetime blocks that make the count worth quoting.
	 */
	private const MIN_BLOCKS_TO_QUOTE = 10;

	/**
	 * How long "Maybe later" and "Get help" hold the prompt back, in days.
	 */
	private const SNOOZE_DAYS = 14;
	private const HELP_DAYS   = 30;

	/**
	 * "Maybe later" answers after which the prompt stops for good.
	 */
	private const MAX_SNOOZES = 3;

	/**
	 * Stages the prompt can be shown in.
	 */
	public const STAGE_HIDDEN   = 'hidden';
	public const STAGE_ASK      = 'ask';
	public const STAGE_POSITIVE = 'positive';
	public const STAGE_NEGATIVE = 'negative';

	/**
	 * Answers the owner can give.
	 */
	private const ANSWERS = array( 'yes', 'no', 'later', 'help', 'rated', 'already', 'never' );

	/**
	 * Nonce action and the admin-post / AJAX action name.
	 */
	private const ACTION = 'ccs_review';

	/**
	 * WordPress.org pages the prompt links to.
	 */
	private const REVIEW_URL  = 'https://wordpress.org/support/plugin/carticy-checkout-shield-for-woocommerce/reviews/#new-post';
	private const SUPPORT_URL = 'https://wordpress.org/support/plugin/carticy-checkout-shield-for-woocommerce/';

	/**
	 * Event log, for the lifetime block count.
	 *
	 * @var EventLogService
	 */
	private EventLogService $events;

	/**
	 * Decline clusters: an active card-testing alert suppresses the ask.
	 *
	 * @var DeclineClusterService
	 */
	private DeclineClusterService $declines;

	/**
	 * Plant health: a proof fault suppresses the ask.
	 *
	 * @var PlantHealthService
	 */
	private PlantHealthService $plant_health;

	/**
	 * Stage resolved for this request, memoized because the enqueue and the
	 * render both ask.
	 *
	 * @var string|null
	 */
	private ?string $stage = null;

	/**
	 * Constructor.
	 *
	 * @param EventLogService       $events       Event log service.
	 * @param DeclineClusterService $declines     Decline cluster service.
	 * @param PlantHealthService    $plant_health Plant health service.
	 */
	public function __construct( EventLogService $events, DeclineClusterService $declines, PlantHealthService $plant_health ) {
		$this->events       = $events;
		$this->declines     = $declines;
		$this->plant_health = $plant_health;
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'render_admin_notice' ) );
		add_action( 'carticy_checkout_shield_app_notices', array( $this, 'render_in_app' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_post' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle_ajax' ) );
	}

	/**
	 * Which stage to show, from the owner's answers so far and the store's
	 * history. Pure, so the timing rules can be tested directly.
	 *
	 * @param array<string, mixed> $state        Stored state for this user.
	 * @param int                  $now          Current unix time.
	 * @param int                  $installed_at Install time (0 when unknown).
	 * @param int                  $lifetime     Attempts blocked since install.
	 * @param bool                 $suppressed   Whether something needs the owner's attention.
	 * @return string One of the STAGE_* constants.
	 */
	public static function stage( array $state, int $now, int $installed_at, int $lifetime, bool $suppressed ): string {
		if ( $suppressed || ! empty( $state['done'] ) || $installed_at <= 0 ) {
			return self::STAGE_HIDDEN;
		}

		if ( $now < (int) ( $state['snoozed_until'] ?? 0 ) ) {
			return self::STAGE_HIDDEN;
		}

		$age = $now - $installed_at;
		if ( $age < self::FIRST_ASK_DAYS * DAY_IN_SECONDS ) {
			return self::STAGE_HIDDEN;
		}

		if ( $lifetime < self::MIN_BLOCKS_TO_QUOTE && $age < self::QUIET_ASK_DAYS * DAY_IN_SECONDS ) {
			return self::STAGE_HIDDEN;
		}

		$stage = (string) ( $state['stage'] ?? '' );

		return in_array( $stage, array( self::STAGE_POSITIVE, self::STAGE_NEGATIVE ), true ) ? $stage : self::STAGE_ASK;
	}

	/**
	 * The state after the owner gives an answer. Pure, like stage().
	 *
	 * @param array<string, mixed> $state  Stored state for this user.
	 * @param string               $answer One of ANSWERS.
	 * @param int                  $now    Current unix time.
	 * @return array<string, mixed>
	 */
	public static function answer( array $state, string $answer, int $now ): array {
		switch ( $answer ) {
			case 'yes':
				$state['stage'] = self::STAGE_POSITIVE;
				break;
			case 'no':
				$state['stage'] = self::STAGE_NEGATIVE;
				break;
			case 'later':
				$state['snoozes']       = (int) ( $state['snoozes'] ?? 0 ) + 1;
				$state['snoozed_until'] = $now + self::SNOOZE_DAYS * DAY_IN_SECONDS;
				if ( $state['snoozes'] >= self::MAX_SNOOZES ) {
					$state['done'] = true;
				}
				break;
			case 'help':
				// Ask again later, from the start: once the problem is sorted out
				// the answer may well be different.
				$state['stage']         = '';
				$state['snoozed_until'] = $now + self::HELP_DAYS * DAY_IN_SECONDS;
				break;
			case 'rated':
			case 'already':
			case 'never':
				$state['done'] = true;
				break;
		}

		return $state;
	}

	/**
	 * Enqueue the prompt's styles and script on a screen it will show on.
	 */
	public function enqueue_assets(): void {
		if ( ! $this->is_prompt_screen() || self::STAGE_HIDDEN === $this->current_stage() ) {
			return;
		}

		wp_enqueue_style( 'ccs-review-prompt', CARTICY_CHECKOUT_SHIELD_URL . 'assets/css/review-prompt.css', array(), CARTICY_CHECKOUT_SHIELD_VERSION );
		wp_enqueue_script( 'ccs-review-prompt', CARTICY_CHECKOUT_SHIELD_URL . 'assets/js/review-prompt.js', array(), CARTICY_CHECKOUT_SHIELD_VERSION, true );
		wp_add_inline_script(
			'ccs-review-prompt',
			'window.ccsReview = ' . wp_json_encode(
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'action'  => self::ACTION,
					'nonce'   => wp_create_nonce( self::ACTION ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Render on the Dashboard, the Plugins screen and WooCommerce screens.
	 */
	public function render_admin_notice(): void {
		if ( $this->is_app_screen() || ! $this->is_prompt_screen() ) {
			return;
		}

		$this->render( false );
	}

	/**
	 * Render inside the Checkout Shield app, where wp-admin notices are hidden.
	 */
	public function render_in_app(): void {
		$this->render( true );
	}

	/**
	 * Record an answer given without JavaScript, then return the owner to
	 * where they were (or on to WordPress.org).
	 */
	public function handle_post(): void {
		check_admin_referer( self::ACTION );

		$answer = $this->record_answer();

		if ( 'rated' === $answer ) {
			// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Fixed WordPress.org URL, not user input.
			wp_redirect( self::REVIEW_URL );
			exit;
		}

		if ( 'help' === $answer ) {
			// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Fixed WordPress.org URL, not user input.
			wp_redirect( self::SUPPORT_URL );
			exit;
		}

		$referer = wp_get_referer();
		wp_safe_redirect( $referer ? $referer : admin_url() );
		exit;
	}

	/**
	 * Record an answer given through the script.
	 */
	public function handle_ajax(): void {
		check_ajax_referer( self::ACTION, 'nonce' );

		$answer = $this->record_answer();

		wp_send_json_success( array( 'answer' => $answer ) );
	}

	/**
	 * Validate and store the answer on the current request.
	 *
	 * @return string The answer recorded.
	 */
	private function record_answer(): string {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'carticy-checkout-shield-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified by the caller (check_admin_referer / check_ajax_referer).
		$answer = isset( $_REQUEST['answer'] ) ? sanitize_key( wp_unslash( $_REQUEST['answer'] ) ) : '';
		if ( ! in_array( $answer, self::ANSWERS, true ) ) {
			wp_die( esc_html__( 'Unknown answer.', 'carticy-checkout-shield-for-woocommerce' ), '', array( 'response' => 400 ) );
		}

		$user_id = get_current_user_id();
		update_user_meta( $user_id, self::STATE_META, self::answer( $this->state( $user_id ), $answer, time() ) );

		return $answer;
	}

	/**
	 * Print the prompt for the current stage.
	 *
	 * All three panels are printed, with only the current one visible, so the
	 * script can move between them without a reload. Every button is also a
	 * real link that records the answer, so it works without the script.
	 *
	 * @param bool $in_app Whether this renders inside the Checkout Shield app.
	 */
	private function render( bool $in_app ): void {
		$stage = $this->current_stage();
		if ( self::STAGE_HIDDEN === $stage ) {
			return;
		}

		// "inline" keeps WordPress from moving the notice out of the app shell.
		$classes = 'notice ccs-review' . ( $in_app ? ' inline' : '' );

		echo '<div class="' . esc_attr( $classes ) . '" data-ccs-review>';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static, trusted inline SVG.
		echo '<span class="ccs-review__mark" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 2l8 3v6c0 5-3.4 8.5-8 11-4.6-2.5-8-6-8-11V5l8-3z"/></svg></span>';
		echo '<div class="ccs-review__body">';

		$this->render_panel(
			self::STAGE_ASK,
			$stage,
			$this->ask_headline(),
			__( 'Is it doing what you hoped?', 'carticy-checkout-shield-for-woocommerce' ),
			array(
				$this->button( 'yes', __( "Yes, it's working", 'carticy-checkout-shield-for-woocommerce' ), 'primary' ),
				$this->button( 'no', __( 'Not really', 'carticy-checkout-shield-for-woocommerce' ), 'secondary' ),
			)
		);

		$this->render_panel(
			self::STAGE_POSITIVE,
			$stage,
			__( "That's great to hear.", 'carticy-checkout-shield-for-woocommerce' ),
			__( "Would you share it in a quick review on WordPress.org? It takes about a minute, and it's how other store owners find protection that works.", 'carticy-checkout-shield-for-woocommerce' ),
			array(
				$this->button( 'rated', __( 'Leave a review', 'carticy-checkout-shield-for-woocommerce' ), 'primary', true ),
				$this->button( 'later', __( 'Maybe later', 'carticy-checkout-shield-for-woocommerce' ), 'link' ),
				$this->button( 'already', __( 'I already did', 'carticy-checkout-shield-for-woocommerce' ), 'link' ),
			)
		);

		$this->render_panel(
			self::STAGE_NEGATIVE,
			$stage,
			__( 'Sorry to hear that.', 'carticy-checkout-shield-for-woocommerce' ),
			__( "Tell us what's going on and we'll help sort it out.", 'carticy-checkout-shield-for-woocommerce' ),
			array(
				$this->button( 'help', __( 'Get help', 'carticy-checkout-shield-for-woocommerce' ), 'primary', true ),
				$this->button( 'later', __( 'Maybe later', 'carticy-checkout-shield-for-woocommerce' ), 'link' ),
			)
		);

		echo '</div>';
		printf(
			'<a class="ccs-review__close" href="%1$s" data-ccs-review-answer="later" aria-label="%2$s" title="%2$s"><span aria-hidden="true">&times;</span></a>',
			esc_url( $this->answer_url( 'later' ) ),
			esc_attr__( 'Remind me later', 'carticy-checkout-shield-for-woocommerce' )
		);
		echo '</div>';
	}

	/**
	 * Print one panel of the prompt.
	 *
	 * @param string   $panel   Stage this panel belongs to.
	 * @param string   $current Stage being shown.
	 * @param string   $title   Bold first line.
	 * @param string   $text    Supporting line.
	 * @param string[] $buttons Escaped button markup.
	 */
	private function render_panel( string $panel, string $current, string $title, string $text, array $buttons ): void {
		printf(
			'<div class="ccs-review__panel" data-ccs-review-panel="%s"%s><p class="ccs-review__title">%s</p><p class="ccs-review__text">%s</p><p class="ccs-review__actions">%s</p></div>',
			esc_attr( $panel ),
			$panel === $current ? '' : ' hidden',
			esc_html( $title ),
			esc_html( $text ),
			implode( '', $buttons ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts in button().
		);
	}

	/**
	 * One answer button, as a link that records the answer.
	 *
	 * @param string $answer  Answer it records.
	 * @param string $label   Button text.
	 * @param string $style   primary | secondary | link.
	 * @param bool   $new_tab Whether it leads on to WordPress.org in a new tab.
	 * @return string
	 */
	private function button( string $answer, string $label, string $style, bool $new_tab = false ): string {
		$class = array(
			'primary'   => 'button button-primary ccs-review__primary',
			'secondary' => 'button',
			'link'      => 'ccs-review__link',
		)[ $style ];

		return sprintf(
			'<a class="%s" href="%s" data-ccs-review-answer="%s"%s>%s</a>',
			esc_attr( $class ),
			esc_url( $this->answer_url( $answer ) ),
			esc_attr( $answer ),
			$new_tab ? ' target="_blank" rel="noopener noreferrer"' : '',
			esc_html( $label )
		);
	}

	/**
	 * Nonce'd admin-post URL that records an answer.
	 *
	 * @param string $answer One of ANSWERS.
	 * @return string
	 */
	private function answer_url( string $answer ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'answer' => $answer,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION
		);
	}

	/**
	 * First line of the ask: the store's own block count once it is worth
	 * quoting, otherwise how long the plugin has been on guard.
	 *
	 * @return string
	 */
	private function ask_headline(): string {
		$blocked = $this->events->lifetime_blocked();

		if ( $blocked >= self::MIN_BLOCKS_TO_QUOTE ) {
			return sprintf(
				/* translators: %s: number of blocked attempts since install. */
				_n( 'Checkout Shield has blocked %s bot attempt on your store.', 'Checkout Shield has blocked %s bot attempts on your store.', $blocked, 'carticy-checkout-shield-for-woocommerce' ),
				number_format_i18n( $blocked )
			);
		}

		$days = (int) floor( ( time() - Upgrader::installed_at() ) / DAY_IN_SECONDS );

		return sprintf(
			/* translators: %s: number of days since install. */
			_n( 'Checkout Shield has been guarding your store for %s day.', 'Checkout Shield has been guarding your store for %s days.', $days, 'carticy-checkout-shield-for-woocommerce' ),
			number_format_i18n( $days )
		);
	}

	/**
	 * Stage for the current user, resolved once per request.
	 *
	 * @return string
	 */
	private function current_stage(): string {
		if ( null !== $this->stage ) {
			return $this->stage;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			$this->stage = self::STAGE_HIDDEN;
			return $this->stage;
		}

		$suppressed = ! empty( $this->declines->alerting_clusters() ) || ! empty( $this->plant_health->degraded_surfaces() );

		$this->stage = self::stage(
			$this->state( get_current_user_id() ),
			time(),
			Upgrader::installed_at(),
			$this->events->lifetime_blocked(),
			$suppressed
		);

		return $this->stage;
	}

	/**
	 * Stored state for a user.
	 *
	 * @param int $user_id User.
	 * @return array<string, mixed>
	 */
	private function state( int $user_id ): array {
		$state = get_user_meta( $user_id, self::STATE_META, true );

		return is_array( $state ) ? $state : array();
	}

	/**
	 * Whether this screen is one the prompt appears on: the Dashboard, the
	 * Plugins screen, WooCommerce's own classic screens, and the Checkout
	 * Shield app. WooCommerce's React screens hide third-party notices, so
	 * they are not listed.
	 *
	 * @return bool
	 */
	private function is_prompt_screen(): bool {
		if ( $this->is_app_screen() ) {
			return true;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}

		$screens = array( 'dashboard', 'plugins' );
		if ( function_exists( 'wc_get_screen_ids' ) ) {
			$screens = array_merge( $screens, wc_get_screen_ids() );
		}

		return in_array( $screen->id, $screens, true );
	}

	/**
	 * Whether this is one of the Checkout Shield app screens.
	 *
	 * Read from the page query var: the Blocklist screen's hook suffix is built
	 * from its translated menu title, so it cannot be compared reliably.
	 *
	 * @return bool
	 */
	private function is_app_screen(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		return in_array( $page, array( HubPage::MENU_SLUG, HubPage::BLOCKLIST_SLUG ), true );
	}
}
