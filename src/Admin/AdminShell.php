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
	 * Open the app frame: cv-root, the shared app header (brand, section links,
	 * blocklist and logs links, plan badge), canvas.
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

		// The same header markup the design system's AppHeader renders: the brand
		// is the screen's h1 and the sections are links marked aria-current.
		echo '<header class="cv-app-header"><div class="cv-app-header__brand">';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- shield_icon() is a static, trusted inline SVG constant.
		echo '<span class="cv-app-header__mark" aria-hidden="true">' . self::shield_icon() . '</span>';
		echo '<h1 class="cv-app-header__title">' . esc_html__( 'Checkout Shield', 'carticy-checkout-shield-for-woocommerce' ) . '</h1></div>';
		printf( '<nav class="cv-app-nav" aria-label="%s">', esc_attr__( 'Checkout Shield sections', 'carticy-checkout-shield-for-woocommerce' ) );
		foreach ( $tabs as $key => $tab ) {
			printf(
				'<a class="cv-app-nav__link" href="%s"%s>%s</a>',
				esc_url( $tab[1] ),
				$active_tab === $key ? ' aria-current="page"' : '',
				esc_html( $tab[0] )
			);
		}
		echo '</nav>';

		// The utility links (Blocklist, Logs) group together; the plan badge sits
		// last so it reads as a corner status, not a control between the links.
		echo '<div class="cv-app-header__utilities"><div class="cv-header-utilities">';

		if ( $pro ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- URL is esc_url'd, label esc_html'd, block_icon() is a static trusted inline SVG.
			echo '<a class="cv-utility-link" href="' . esc_url( admin_url( 'admin.php?page=' . HubPage::BLOCKLIST_SLUG ) ) . '"' . ( 'blocklist' === $active_tab ? ' aria-current="page"' : '' ) . '>' . self::block_icon() . esc_html__( 'Blocklist', 'carticy-checkout-shield-for-woocommerce' ) . '</a>';
		}

		// Logs live on the WooCommerce Status screen, outside this app, so open in
		// a new tab and keep the hub in place.
		$logs_url = esc_url( admin_url( 'admin.php?page=wc-status&tab=logs&source=carticy-checkout-shield' ) );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- URL is esc_url'd, label esc_html'd, logs_icon() is a static trusted inline SVG.
		echo '<a class="cv-utility-link" href="' . $logs_url . '" target="_blank" rel="noopener noreferrer">' . self::logs_icon() . esc_html__( 'Logs', 'carticy-checkout-shield-for-woocommerce' ) . '</a>';

		echo '</div>';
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
