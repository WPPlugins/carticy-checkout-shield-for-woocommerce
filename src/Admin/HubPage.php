<?php

/**
 * Checkout Shield admin hub.
 *
 * A single top-level screen that consolidates the visibility surfaces (live
 * "protected right now" panel, attack timeline, one-click protection test) and,
 * via sibling submenus, the blocklist. Settings and logs are linked from the
 * tab bar so everything the owner needs sits under one menu.
 *
 * The Overview tab is available to every install (free sees an upsell in place
 * of the Pro-only detail). The Activity and Protection Test tabs are Pro.
 *
 * @package Carticy\CheckoutShield\Admin
 */
declare (strict_types = 1);
namespace Carticy\CheckoutShield\Admin;

use Carticy\CheckoutShield\Services\DeclineClusterService;
use Carticy\CheckoutShield\Services\EventLogService;
use Carticy\CheckoutShield\Services\PlantHealthService;
use Carticy\CheckoutShield\Services\StatsService;
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Renders and wires the consolidated Checkout Shield admin page.
 */
final class HubPage {
    /**
     * Top-level menu slug. Sibling submenus (Blocklist) parent to this.
     */
    public const MENU_SLUG = 'checkout-shield';

    /**
     * Admin page slug of the Pro Blocklist screen. Declared here, in a class
     * every build ships, because free code links to and recognises the screen
     * while the screen's own class is stripped from the free build.
     */
    public const BLOCKLIST_SLUG = 'ccs-blocklist';

    /**
     * AJAX nonce action.
     */
    private const NONCE = 'ccs_hub_nonce';

    /**
     * Admin-screen hook suffix, captured so assets load only here.
     *
     * @var string
     */
    private string $hook_suffix = '';

    /**
     * Stats service (daily aggregates).
     *
     * @var StatsService
     */
    private StatsService $stats;

    /**
     * Event log service (enforcement timeline).
     *
     * @var EventLogService
     */
    private EventLogService $events;

    /**
     * Plant-health service (is any surface armed).
     *
     * @var PlantHealthService
     */
    private PlantHealthService $plant_health;

    /**
     * Decline-cluster service (card-testing summary).
     *
     * @var DeclineClusterService
     */
    private DeclineClusterService $declines;

    /**
     * Settings screen, rendered inside the Settings tab.
     *
     * @var SettingsPage
     */
    private SettingsPage $settings;

    /**
     * Constructor.
     *
     * @param StatsService          $stats        Stats service.
     * @param EventLogService       $events       Event log service.
     * @param PlantHealthService    $plant_health Plant-health service.
     * @param DeclineClusterService $declines     Decline-cluster service.
     * @param SettingsPage          $settings     Settings screen.
     */
    public function __construct(
        StatsService $stats,
        EventLogService $events,
        PlantHealthService $plant_health,
        DeclineClusterService $declines,
        SettingsPage $settings
    ) {
        $this->stats = $stats;
        $this->events = $events;
        $this->plant_health = $plant_health;
        $this->declines = $declines;
        $this->settings = $settings;
    }

    /**
     * Register hooks. The menu is added at priority 9 so the top-level entry
     * exists before sibling submenus (Blocklist) attach to it at priority 10.
     */
    public function register() : void {
        add_action( 'admin_menu', array($this, 'add_menu'), 9 );
        add_action( 'admin_enqueue_scripts', array($this, 'enqueue_assets') );
        add_action( 'in_admin_header', array($this, 'remove_foreign_notices'), 99 );
        add_filter( 'admin_body_class', array($this, 'body_class') );
        add_action( 'wp_ajax_ccs_live_stats', array($this, 'ajax_live_stats') );
    }

    /**
     * Register the top-level menu and rename its default submenu to "Overview".
     */
    public function add_menu() : void {
        $this->hook_suffix = add_menu_page(
            __( 'Checkout Shield', 'carticy-checkout-shield-for-woocommerce' ),
            __( 'Checkout Shield', 'carticy-checkout-shield-for-woocommerce' ),
            'manage_woocommerce',
            self::MENU_SLUG,
            array($this, 'render_page'),
            'dashicons-shield-alt',
            56
        );
        add_submenu_page(
            self::MENU_SLUG,
            __( 'Checkout Shield', 'carticy-checkout-shield-for-woocommerce' ),
            __( 'Overview', 'carticy-checkout-shield-for-woocommerce' ),
            'manage_woocommerce',
            self::MENU_SLUG,
            array($this, 'render_page')
        );
    }

    /**
     * Suppress third-party admin notices on the hub screen only.
     *
     * The hub is a focused product surface; unrelated plugins' "rate us" and
     * settings nags bury the actual content and read as clutter. Scoped strictly
     * to this screen, so every other admin page keeps its notices intact. Mirrors
     * the shared Carticy admin-page convention.
     */
    public function remove_foreign_notices() : void {
        $screen = ( function_exists( 'get_current_screen' ) ? get_current_screen() : null );
        if ( !$screen || $screen->id !== $this->hook_suffix ) {
            return;
        }
        remove_all_actions( 'admin_notices' );
        remove_all_actions( 'all_admin_notices' );
    }

    /**
     * Add the design-system takeover body class on the hub screen only.
     *
     * @param string $classes Existing body classes.
     * @return string
     */
    public function body_class( $classes ) : string {
        $screen = ( function_exists( 'get_current_screen' ) ? get_current_screen() : null );
        if ( $screen && $screen->id === $this->hook_suffix ) {
            return AdminShell::takeover_body_class( (string) $classes );
        }
        return (string) $classes;
    }

    /**
     * Enqueue hub assets on the hub screen only.
     *
     * @param string $hook Current admin page hook suffix.
     */
    public function enqueue_assets( string $hook ) : void {
        if ( $hook !== $this->hook_suffix ) {
            return;
        }
        // Shared design system (tokens + components + chrome takeover) and the
        // plugin's app-shell layer, loaded through the one shared helper.
        AdminShell::enqueue_styles();
        wp_enqueue_script(
            'ccs-admin-hub',
            CARTICY_CHECKOUT_SHIELD_URL . 'assets/js/admin-hub.js',
            array(),
            CARTICY_CHECKOUT_SHIELD_VERSION,
            true
        );
        wp_add_inline_script( 'ccs-admin-hub', 'window.ccsHub = ' . wp_json_encode( array(
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( self::NONCE ),
            'i18n'    => array(
                'armed'     => __( 'On and watching', 'carticy-checkout-shield-for-woocommerce' ),
                'disarmed'  => __( 'Warming up', 'carticy-checkout-shield-for-woocommerce' ),
                'testing'   => __( 'Running the test…', 'carticy-checkout-shield-for-woocommerce' ),
                'testError' => __( "Couldn't finish the test. See below.", 'carticy-checkout-shield-for-woocommerce' ),
            ),
        ) ) . ';', 'before' );
    }

    /**
     * Render the page shell and dispatch to the active tab.
     */
    public function render_page() : void {
        if ( !current_user_can( 'manage_woocommerce' ) ) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selector, no state change.
        $tab = ( isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'overview' );
        AdminShell::open( $tab );
        switch ( $tab ) {
            case 'activity':
                $this->render_activity();
                break;
            case 'test':
                $this->render_test();
                break;
            case 'settings':
                $this->render_settings();
                break;
            case 'overview':
            default:
                $this->render_overview();
                break;
        }
        AdminShell::close();
    }

    /**
     * Settings tab, the plugin's configuration, rendered natively in the hub.
     */
    private function render_settings() : void {
        $this->settings->render();
    }

    /**
     * Overview tab, the live "protected right now" panel plus recent activity.
     */
    private function render_overview() : void {
        $armed = $this->plant_health->has_armed_surface();
        $blocked_24h = $this->events->count_since( time() - DAY_IN_SECONDS );
        $totals = $this->stats->get_totals( 30 );
        $blocked_total = (int) ($totals['blocked'] ?? 0);
        $status_class = ( $armed ? 'cv-status--connected' : 'cv-status--stale' );
        $status_text = ( $armed ? __( 'On and watching', 'carticy-checkout-shield-for-woocommerce' ) : __( 'Warming up', 'carticy-checkout-shield-for-woocommerce' ) );
        ?>
		<div class="cv-kpi-strip" style="grid-template-columns:repeat(4,1fr)" data-ccs-live="panel">
			<div class="cv-kpi-tile">
				<span class="cv-status <?php 
        echo esc_attr( $status_class );
        ?>" data-ccs-live="statusPill"><?php 
        echo esc_html( $status_text );
        ?></span>
				<span class="cv-kpi-tile__label"><?php 
        esc_html_e( 'Protection status', 'carticy-checkout-shield-for-woocommerce' );
        ?></span>
			</div>
			<div class="cv-kpi-tile">
				<span class="cv-kpi-tile__num" data-ccs-live="blocked24"><?php 
        echo esc_html( number_format_i18n( $blocked_24h ) );
        ?></span>
				<span class="cv-kpi-tile__label"><?php 
        esc_html_e( 'Blocked (last 24 hours)', 'carticy-checkout-shield-for-woocommerce' );
        ?></span>
			</div>
			<div class="cv-kpi-tile">
				<span class="cv-kpi-tile__num" data-ccs-live="blockedTotal"><?php 
        echo esc_html( number_format_i18n( $blocked_total ) );
        ?></span>
				<span class="cv-kpi-tile__label"><?php 
        esc_html_e( 'Blocked (last 30 days)', 'carticy-checkout-shield-for-woocommerce' );
        ?></span>
			</div>
			<div class="cv-kpi-tile">
				<span class="cv-kpi-tile__num" data-ccs-live="blockedLifetime"><?php 
        echo esc_html( number_format_i18n( $this->events->lifetime_blocked() ) );
        ?></span>
				<span class="cv-kpi-tile__label"><?php 
        esc_html_e( 'Blocked since install', 'carticy-checkout-shield-for-woocommerce' );
        ?></span>
			</div>
		</div>

		<?php 
        if ( !$armed ) {
            ?>
			<div class="cv-banner cv-banner--info" role="status">
				<div class="cv-banner__body">
					<p class="cv-banner__desc"><?php 
            esc_html_e( "Protection turns on by itself once a checkout loads on your store. That's a test order you place, or a real customer. The order doesn't have to go through. Until then it's just watching, not blocking.", 'carticy-checkout-shield-for-woocommerce' );
            ?></p>
				</div>
			</div>
		<?php 
        }
        ?>

		<?php 
        $this->render_declines_summary();
        ?>

		<?php 
        $this->render_upsell( __( 'Your checkout is protected. Is the rest of your store?', 'carticy-checkout-shield-for-woocommerce' ), __( 'Card testers also come in through fake sign-ups and the saved payment method form in My Account. Pro protects those too, bans repeat offenders automatically, and shows every blocked attempt as it happens.', 'carticy-checkout-shield-for-woocommerce' ) );
    }

    /**
     * Card-testing summary line, shown when repeated failures cluster on a visit.
     */
    private function render_declines_summary() : void {
        $clusters = $this->declines->alerting_clusters();
        if ( empty( $clusters ) ) {
            return;
        }
        $worst = (int) ($clusters[0]['failures'] ?? 0);
        echo '<div class="cv-banner cv-banner--warning" role="alert"><div class="cv-banner__body">';
        echo '<p class="cv-banner__title">' . esc_html__( 'Card testing pattern detected', 'carticy-checkout-shield-for-woocommerce' ) . '</p>';
        echo '<p class="cv-banner__desc">';
        printf( 
            /* translators: %d: highest number of failed payments from a single visit. */
            esc_html( _n(
                'One checkout visit failed payment %d times in the last day.',
                'One checkout visit failed payment %d times in the last day.',
                $worst,
                'carticy-checkout-shield-for-woocommerce'
            ) ),
            (int) $worst
         );
        echo '</p></div></div>';
    }

    /**
     * Recent activity preview (Pro), linking to the full timeline.
     */
    private function render_recent_activity() : void {
        $rows = $this->events->recent( 8 );
        echo '<div class="cv-section__head"><h2 class="cv-section__title">' . esc_html__( 'Recent activity', 'carticy-checkout-shield-for-woocommerce' ) . '</h2></div>';
        $this->render_events_table( $rows );
        if ( !empty( $rows ) ) {
            printf( '<p><a href="%s" class="cv-btn cv-btn--secondary cv-btn--sm">%s</a></p>', esc_url( add_query_arg( 'tab', 'activity', admin_url( 'admin.php?page=' . self::MENU_SLUG ) ) ), esc_html__( 'View full timeline', 'carticy-checkout-shield-for-woocommerce' ) );
        }
    }

    /**
     * Activity tab, the full, filterable attack timeline (Pro).
     */
    private function render_activity() : void {
        if ( !$this->require_pro() ) {
            return;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters, no state change.
        $surface = ( isset( $_GET['surface'] ) ? sanitize_key( $_GET['surface'] ) : '' );
        $reason = ( isset( $_GET['reason'] ) ? sanitize_key( $_GET['reason'] ) : '' );
        $paged = ( isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1 );
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $per_page = 25;
        $filters = array_filter( array(
            'surface' => $surface,
            'reason'  => $reason,
        ) );
        $total = $this->events->count( $filters );
        $rows = $this->events->query( $filters, $paged, $per_page );
        $pages = (int) ceil( $total / $per_page );
        $this->render_activity_filters( $surface );
        $this->render_events_table( $rows );
        $this->render_pagination(
            $paged,
            $pages,
            $surface,
            $reason
        );
    }

    /**
     * Surface filter for the timeline.
     *
     * @param string $surface Currently selected surface.
     */
    private function render_activity_filters( string $surface ) : void {
        $surfaces = array(
            ''                                      => __( 'All surfaces', 'carticy-checkout-shield-for-woocommerce' ),
            EventLogService::SURFACE_STORE_API      => __( 'Store API', 'carticy-checkout-shield-for-woocommerce' ),
            EventLogService::SURFACE_CLASSIC        => __( 'Classic checkout', 'carticy-checkout-shield-for-woocommerce' ),
            EventLogService::SURFACE_REGISTRATION   => __( 'Registration', 'carticy-checkout-shield-for-woocommerce' ),
            EventLogService::SURFACE_PAYMENT_METHOD => __( 'Saved payment methods', 'carticy-checkout-shield-for-woocommerce' ),
        );
        echo '<form method="get" class="cv-filter-bar">';
        echo '<input type="hidden" name="page" value="' . esc_attr( self::MENU_SLUG ) . '">';
        echo '<input type="hidden" name="tab" value="activity">';
        echo '<select name="surface" class="cv-select">';
        foreach ( $surfaces as $key => $label ) {
            printf(
                '<option value="%s" %s>%s</option>',
                esc_attr( $key ),
                selected( $surface, $key, false ),
                esc_html( $label )
            );
        }
        echo '</select>';
        printf( '<button type="submit" class="cv-btn cv-btn--secondary cv-btn--sm">%s</button>', esc_html__( 'Filter', 'carticy-checkout-shield-for-woocommerce' ) );
        echo '</form>';
    }

    /**
     * Render an events table from a set of rows.
     *
     * @param array<int, object> $rows Event rows.
     */
    private function render_events_table( array $rows ) : void {
        if ( empty( $rows ) ) {
            echo '<div class="cv-card"><div class="cv-empty cv-empty--compact">';
            echo '<h3 class="cv-empty__title">' . esc_html__( 'Nothing blocked yet', 'carticy-checkout-shield-for-woocommerce' ) . '</h3>';
            echo '<p class="cv-empty__desc">' . esc_html__( 'When a bot is stopped anywhere on your store, it shows up here with why.', 'carticy-checkout-shield-for-woocommerce' ) . '</p>';
            echo '</div></div>';
            return;
        }
        echo '<div class="cv-card cv-card--flush"><table class="cv-table"><thead><tr>';
        echo '<th>' . esc_html__( 'When', 'carticy-checkout-shield-for-woocommerce' ) . '</th>';
        echo '<th>' . esc_html__( 'Surface', 'carticy-checkout-shield-for-woocommerce' ) . '</th>';
        echo '<th>' . esc_html__( 'Reason', 'carticy-checkout-shield-for-woocommerce' ) . '</th>';
        echo '<th>' . esc_html__( 'Email', 'carticy-checkout-shield-for-woocommerce' ) . '</th>';
        echo '<th>' . esc_html__( 'IP', 'carticy-checkout-shield-for-woocommerce' ) . '</th>';
        echo '<th>' . esc_html__( 'Payment', 'carticy-checkout-shield-for-woocommerce' ) . '</th>';
        echo '</tr></thead><tbody>';
        foreach ( $rows as $row ) {
            $ts = strtotime( $row->created_at . ' UTC' );
            $reason = (string) $row->reason;
            $is_ban = EventLogService::REASON_IP_BAN === $reason;
            $reason_c = ( $is_ban ? 'cv-chip--neg' : 'cv-chip--warn' );
            echo '<tr>';
            printf( '<td title="%s">%s</td>', esc_attr( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) ), esc_html( sprintf( 
                /* translators: %s: human-readable time difference, e.g. "5 minutes". */
                __( '%s ago', 'carticy-checkout-shield-for-woocommerce' ),
                human_time_diff( $ts, time() )
             ) ) );
            printf( '<td><span class="cv-chip cv-chip--flat">%s</span></td>', esc_html( $this->surface_label( (string) $row->surface ) ) );
            printf( '<td><span class="cv-chip %s">%s</span></td>', esc_attr( $reason_c ), esc_html( $this->reason_label( $reason ) ) );
            printf( '<td>%s</td>', esc_html( ( $row->email_masked ? $row->email_masked : '-' ) ) );
            printf( '<td>%s</td>', esc_html( ( $row->ip_masked ? $row->ip_masked : '-' ) ) );
            printf( '<td>%s</td>', esc_html( ( $row->payment_method ? $row->payment_method : '-' ) ) );
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }

    /**
     * Render pagination for the timeline.
     *
     * @param int    $paged   Current page.
     * @param int    $pages   Total pages.
     * @param string $surface Active surface filter.
     * @param string $reason  Active reason filter.
     */
    private function render_pagination(
        int $paged,
        int $pages,
        string $surface,
        string $reason
    ) : void {
        if ( $pages < 2 ) {
            return;
        }
        $base = add_query_arg( array_filter( array(
            'page'    => self::MENU_SLUG,
            'tab'     => 'activity',
            'surface' => $surface,
            'reason'  => $reason,
        ) ), admin_url( 'admin.php' ) );
        echo '<div class="ccs-actions" style="margin-top:14px;">';
        if ( $paged > 1 ) {
            printf( '<a class="cv-btn cv-btn--secondary cv-btn--sm" href="%s">&lsaquo;</a>', esc_url( add_query_arg( 'paged', $paged - 1, $base ) ) );
        }
        printf( '<span class="cv-numeric">%d / %d</span>', (int) $paged, (int) $pages );
        if ( $paged < $pages ) {
            printf( '<a class="cv-btn cv-btn--secondary cv-btn--sm" href="%s">&rsaquo;</a>', esc_url( add_query_arg( 'paged', $paged + 1, $base ) ) );
        }
        echo '</div>';
    }

    /**
     * Protection Test tab, run the real scriptless attack against this store
     * and show it get blocked (Pro).
     */
    private function render_test() : void {
        if ( !$this->require_pro() ) {
            return;
        }
        ?>
		<div class="cv-card">
			<div class="cv-section__head"><h2 class="cv-section__title"><?php 
        esc_html_e( 'Test your protection', 'carticy-checkout-shield-for-woocommerce' );
        ?></h2></div>
			<p class="ccs-lead"><?php 
        esc_html_e( "This fires the same request a card-testing bot sends, a checkout that never loaded your checkout page, right at your own store. Nothing is charged and no order is created. You'll see whether it got through or was stopped.", 'carticy-checkout-shield-for-woocommerce' );
        ?></p>
			<div class="ccs-actions">
				<button type="button" class="cv-btn cv-btn--primary" data-ccs-test="run"><?php 
        esc_html_e( 'Run the test', 'carticy-checkout-shield-for-woocommerce' );
        ?></button>
			</div>
			<div data-ccs-test="result" class="ccs-test-result"></div>
			<p class="cv-help"><?php 
        esc_html_e( "This checks the scriptless attacks, the automated ones that skip your checkout page and the CAPTCHA on it. It won't catch a bot that drives a real browser, since that kind loads the page and earns a real pass, just like a shopper.", 'carticy-checkout-shield-for-woocommerce' );
        ?></p>
		</div>
		<?php 
    }

    /**
     * Render a Pro upsell placeholder.
     *
     * @param string $title Heading.
     * @param string $body  Supporting copy.
     */
    private function render_upsell( string $title, string $body ) : void {
        ?>
		<div class="cv-card ccs-upsell">
			<h2 class="ccs-upsell__title"><?php 
        echo esc_html( $title );
        ?></h2>
			<p class="ccs-upsell__body"><?php 
        echo esc_html( $body );
        ?></p>
			<div class="ccs-upsell__cta">
				<a href="<?php 
        echo esc_url( carticy_checkoutshield_fs()->get_upgrade_url() );
        ?>" class="cv-btn cv-btn--primary">
					<?php 
        esc_html_e( 'Unlock Pro', 'carticy-checkout-shield-for-woocommerce' );
        ?>
				</a>
			</div>
		</div>
		<?php 
    }

    /**
     * Gate a Pro tab, rendering an upsell for non-paying users.
     *
     * @return bool True if the current user may see Pro content.
     */
    private function require_pro() : bool {
        $this->render_upsell( __( 'This is a Pro feature', 'carticy-checkout-shield-for-woocommerce' ), __( 'Upgrade to see every blocked attempt as it happens and to test your protection with one click.', 'carticy-checkout-shield-for-woocommerce' ) );
        return false;
    }

    /**
     * AJAX: live panel figures. Available to any manager (drives the free
     * Overview panel too).
     */
    public function ajax_live_stats() : void {
        check_ajax_referer( self::NONCE, 'nonce' );
        if ( !current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array(
                'message' => 'forbidden',
            ), 403 );
        }
        $totals = $this->stats->get_totals( 30 );
        wp_send_json_success( array(
            'armed'            => $this->plant_health->has_armed_surface(),
            'blocked_24h'      => number_format_i18n( $this->events->count_since( time() - DAY_IN_SECONDS ) ),
            'blocked_total'    => number_format_i18n( (int) ($totals['blocked'] ?? 0) ),
            'blocked_lifetime' => number_format_i18n( $this->events->lifetime_blocked() ),
        ) );
    }

    /**
     * AJAX: run the scriptless attack against this store's own Store API
     * checkout and report whether protection stopped it (Pro).
     *
     * The Store API interceptor runs at rest_pre_dispatch, before WooCommerce
     * processes the cart, so a proof-less request is rejected at the gate and no
     * order is ever created regardless of cart state.
     */
    public function ajax_protection_test() : void {
        check_ajax_referer( self::NONCE, 'nonce' );
        if ( !current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array(
                'message' => 'forbidden',
            ), 403 );
        }
        $endpoint = rest_url( 'wc/store/v1/checkout' );
        $response = wp_remote_post( $endpoint, array(
            'timeout'     => 15,
            'headers'     => array(
                'Content-Type' => 'application/json',
            ),
            'body'        => wp_json_encode( array(
                'billing_address' => array(
                    'first_name' => 'Shield',
                    'last_name'  => 'Selftest',
                    'email'      => 'selftest@example.com',
                    'country'    => 'GB',
                ),
                'payment_method'  => 'ccs-selftest',
            ) ),
            'sslverify'   => false,
            'redirection' => 0,
        ) );
        if ( is_wp_error( $response ) ) {
            wp_send_json_error( array(
                'blocked' => false,
                'message' => sprintf( 
                    /* translators: %s: transport error message. */
                    esc_html__( "The test couldn't reach your store from the server (%s). That's usually the host blocking loopback requests, not a protection problem. You can run the manual test from the docs instead.", 'carticy-checkout-shield-for-woocommerce' ),
                    esc_html( $response->get_error_message() )
                 ),
            ) );
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = (string) wp_remote_retrieve_body( $response );
        $data = json_decode( $body, true );
        $slug = ( is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '' );
        $blocked = 403 === $code && 'ccs_blocked' === $slug;
        if ( $blocked ) {
            wp_send_json_success( array(
                'blocked' => true,
                'message' => esc_html__( 'Blocked. The fake attack was stopped before it could create an order, so your checkout is protected.', 'carticy-checkout-shield-for-woocommerce' ),
            ) );
        }
        // Not blocked. Explain the most likely cause in plain terms.
        $armed = $this->plant_health->has_armed_surface();
        $message = ( !$armed ? esc_html__( 'Nothing was stopped yet because protection is still warming up. It turns on once a checkout loads on your store, from a test order or a real customer. Do that once, then run this again.', 'carticy-checkout-shield-for-woocommerce' ) : esc_html__( 'That request got through. Check that protection is on and not set to Learning mode, then run this again.', 'carticy-checkout-shield-for-woocommerce' ) );
        wp_send_json_error( array(
            'blocked' => false,
            'message' => $message,
        ) );
    }

    /**
     * Human label for a surface code.
     *
     * @param string $surface Surface code.
     * @return string
     */
    private function surface_label( string $surface ) : string {
        switch ( $surface ) {
            case EventLogService::SURFACE_STORE_API:
                return __( 'Store API', 'carticy-checkout-shield-for-woocommerce' );
            case EventLogService::SURFACE_CLASSIC:
                return __( 'Classic', 'carticy-checkout-shield-for-woocommerce' );
            case EventLogService::SURFACE_REGISTRATION:
                return __( 'Registration', 'carticy-checkout-shield-for-woocommerce' );
            case EventLogService::SURFACE_PAYMENT_METHOD:
                return __( 'Saved payment method', 'carticy-checkout-shield-for-woocommerce' );
            default:
                return ucfirst( $surface );
        }
    }

    /**
     * Human label for a reason code.
     *
     * @param string $reason Reason code.
     * @return string
     */
    private function reason_label( string $reason ) : string {
        $map = array(
            'no_token'                                    => __( 'No proof', 'carticy-checkout-shield-for-woocommerce' ),
            'expired_token'                               => __( 'Expired proof', 'carticy-checkout-shield-for-woocommerce' ),
            'forged_token'                                => __( 'Forged proof', 'carticy-checkout-shield-for-woocommerce' ),
            'no_session(strict)'                          => __( 'No session (strict)', 'carticy-checkout-shield-for-woocommerce' ),
            'decline_limit'                               => __( 'Repeated declines', 'carticy-checkout-shield-for-woocommerce' ),
            EventLogService::REASON_IP_BAN                => __( 'Auto-banned IP', 'carticy-checkout-shield-for-woocommerce' ),
            'blocklist'                                   => __( 'Blocklisted', 'carticy-checkout-shield-for-woocommerce' ),
            'disposable_email'                            => __( 'Disposable email', 'carticy-checkout-shield-for-woocommerce' ),
            'suspicious_client'                           => __( 'Suspicious client', 'carticy-checkout-shield-for-woocommerce' ),
            'registration_no_proof'                       => __( 'No proof (registration)', 'carticy-checkout-shield-for-woocommerce' ),
            'registration_rate'                           => __( 'Rate limited (registration)', 'carticy-checkout-shield-for-woocommerce' ),
            EventLogService::REASON_NO_PAID_ORDER         => __( 'No paid order yet', 'carticy-checkout-shield-for-woocommerce' ),
            EventLogService::REASON_PAYMENT_ACCOUNT_LIMIT => __( 'Too many tries (account)', 'carticy-checkout-shield-for-woocommerce' ),
            EventLogService::REASON_PAYMENT_IP_LIMIT      => __( 'Too many tries (IP)', 'carticy-checkout-shield-for-woocommerce' ),
            EventLogService::REASON_BLOCKLISTED_IP        => __( 'Blocklisted IP', 'carticy-checkout-shield-for-woocommerce' ),
        );
        return $map[$reason] ?? $reason;
    }

}
