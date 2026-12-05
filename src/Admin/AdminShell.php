<?php
/**
 * Shared admin app-shell (topbar + canvas) for every Checkout Shield screen.
 *
 * Keeps the frame identical across the hub and the blocklist sub-page, and
 * concentrates the design-system chrome plumbing (assets, takeover body class)
 * in one place so no screen renders it slightly differently.
 *
 * @package Carticy\CheckoutShield\Admin
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the app frame and loads the design system.
 */
final class AdminShell {

	/**
	 * Enqueue the shared design system + app-shell on a Checkout Shield screen.
	 *
	 * Tokens and components come from the admin-ui package; chrome.css takes over
	 * the wp-admin content area (gated by the cv-takeover body class); and
	 * admin-hub.css is this plugin's thin topbar/canvas layer.
	 */
	public static function enqueue_styles(): void {
		$base    = CARTICY_CHECKOUT_SHIELD_URL;
		$version = CARTICY_CHECKOUT_SHIELD_VERSION;

		wp_enqueue_style( 'ccs-cv-tokens', $base . 'vendor/carticy/admin-ui/css/tokens.css', array(), $version );
		wp_enqueue_style( 'ccs-cv-components', $base . 'vendor/carticy/admin-ui/css/components.css', array( 'ccs-cv-tokens' ), $version );
		wp_enqueue_style( 'ccs-cv-chrome', $base . 'vendor/carticy/admin-ui/css/chrome.css', array( 'ccs-cv-components' ), $version );
		wp_enqueue_style( 'ccs-admin-shell', $base . 'assets/css/admin-hub.css', array( 'ccs-cv-chrome' ), $version );
	}

	/**
	 * Add the cv-takeover body class so chrome.css claims the content area.
	 *
	 * @param string $classes Existing space-separated body classes.
	 * @return string
	 */
	public static function takeover_body_class( string $classes ): string {
		return $classes . ' cv-takeover';
	}

	/**
	 * Open the app frame: cv-root, topbar (brand + tabs + logs), canvas.
	 *
	 * @param string $active_tab Active section key: overview|activity|test|settings|blocklist.
	 */
	public static function open( string $active_tab ): void {
		$hub = admin_url( 'admin.php?page=' . HubPage::MENU_SLUG );
		$pro = carticy_checkoutshield_fs()->is__premium_only() && carticy_checkoutshield_fs()->can_use_premium_code();

		// The primary sections live in the left tab group. The blocklist is a
		// management area, not a section of the hub, so it sits on the right with
		// the logs link (both leave the current view).
		$tabs = array(
			'overview' => array( __( 'Overview', 'carticy-checkout-shield-for-woocommerce' ), $hub ),
			'activity' => array( __( 'Activity', 'carticy-checkout-shield-for-woocommerce' ), add_query_arg( 'tab', 'activity', $hub ) ),
			'test'     => array( __( 'Protection Test', 'carticy-checkout-shield-for-woocommerce' ), add_query_arg( 'tab', 'test', $hub ) ),
			'settings' => array( __( 'Settings', 'carticy-checkout-shield-for-woocommerce' ), add_query_arg( 'tab', 'settings', $hub ) ),
		);

		// Anchor any late wp-admin notice above the app (chrome.css hides it).
		echo '<div class="wrap"><hr class="wp-header-end" style="margin:0;border:0;"></div>';
		echo '<div class="cv-root cv-root--app">';

		echo '<header class="topbar"><div class="topbar__left">';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- shield_icon() is a static, trusted inline SVG constant.
		echo '<div class="topbar__brand"><span class="brandmark">' . self::shield_icon() . '</span><span class="topbar__name">' . esc_html__( 'Checkout Shield', 'carticy-checkout-shield-for-woocommerce' ) . '</span></div>';
		echo '<nav class="topbar-tabs" role="tablist">';
		foreach ( $tabs as $key => $tab ) {
			printf(
				'<a href="%s" class="topbar-tabs__btn%s" role="tab">%s</a>',
				esc_url( $tab[1] ),
				$active_tab === $key ? ' is-active' : '',
				esc_html( $tab[0] )
			);
		}
		echo '</nav></div>';

		// The action links (Blocklist, Logs) group together; the plan badge sits
		// last so it reads as a corner status, not a control between the links.
		echo '<div class="topbar__right">';

		if ( $pro ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- URL is esc_url'd, label esc_html'd, block_icon() is a static trusted inline SVG.
			echo '<a class="help-link' . ( 'blocklist' === $active_tab ? ' is-active' : '' ) . '" href="' . esc_url( admin_url( 'admin.php?page=' . HubPage::BLOCKLIST_SLUG ) ) . '">' . self::block_icon() . esc_html__( 'Blocklist', 'carticy-checkout-shield-for-woocommerce' ) . '</a>';
		}

		// Logs live on the WooCommerce Status screen, outside this app, so open in
		// a new tab and keep the hub in place.
		$logs_url = esc_url( admin_url( 'admin.php?page=wc-status&tab=logs&source=carticy-checkout-shield' ) );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- URL is esc_url'd, label esc_html'd, logs_icon() is a static trusted inline SVG.
		echo '<a class="help-link" href="' . $logs_url . '" target="_blank" rel="noopener noreferrer">' . self::logs_icon() . esc_html__( 'Logs', 'carticy-checkout-shield-for-woocommerce' ) . '</a>';

		printf(
			'<span class="chip-plan%s">%s</span>',
			$pro ? ' chip-plan--pro' : '',
			$pro ? esc_html__( 'Pro', 'carticy-checkout-shield-for-woocommerce' ) : esc_html__( 'Free', 'carticy-checkout-shield-for-woocommerce' )
		);
		echo '</div></header>';

		echo '<div class="canvas"><div class="ccs-app">';

		/**
		 * Fires at the top of every Checkout Shield screen, where the plugin's
		 * own notices render. wp-admin notices are hidden on these screens, so
		 * anything meant to reach the owner here must hook this instead.
		 */
		do_action( 'carticy_checkout_shield_app_notices' );
	}

	/**
	 * Close the app frame opened by open().
	 */
	public static function close(): void {
		echo '</div></div></div>';
	}

	/**
	 * Inline shield glyph for the brandmark.
	 *
	 * @return string
	 */
	private static function shield_icon(): string {
		return '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2l8 3v6c0 5-3.4 8.5-8 11-4.6-2.5-8-6-8-11V5l8-3z"/></svg>';
	}

	/**
	 * Inline logs glyph for the help link.
	 *
	 * @return string
	 */
	private static function logs_icon(): string {
		return '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h16M4 12h16M4 19h10"/></svg>';
	}

	/**
	 * Inline blocklist glyph (a barred circle) for the right-side link.
	 *
	 * @return string
	 */
	private static function block_icon(): string {
		return '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M5.6 5.6l12.8 12.8"/></svg>';
	}
}
