<?php
/**
 * Settings screen for Checkout Shield, rendered inside the hub's Settings tab.
 *
 * Fields are declared once as data (see field_sections()) and both rendered and
 * saved from that single definition, using the shared Carticy admin-ui design
 * system (.cv-* controls). Option keys are unchanged, so existing saved settings
 * carry over untouched.
 *
 * @package Carticy\CheckoutShield\Admin
 */

declare(strict_types=1);

namespace Carticy\CheckoutShield\Admin;

use Carticy\CheckoutShield\Core\Settings;
use Carticy\CheckoutShield\Services\DeclineClusterService;
use Carticy\CheckoutShield\Services\PlantHealthService;
use Carticy\CheckoutShield\Services\WhitelistService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders and persists the Checkout Shield settings form.
 */
final class SettingsPage {

	/**
	 * Nonce action for the settings form.
	 */
	private const NONCE = 'ccs_save_settings';

	/**
	 * Nonce action for the API-key AJAX endpoints.
	 */
	private const API_NONCE = 'ccs_api_key_nonce';

	/**
	 * Textarea form field the whitelist is edited through (stored as an array
	 * under carticy_checkout_shield_whitelisted_ips after validation).
	 */
	private const WHITELIST_FIELD = 'carticy_checkout_shield_whitelisted_ips_text';

	/**
	 * Whitelist service.
	 *
	 * @var WhitelistService
	 */
	private WhitelistService $whitelist_service;

	/**
	 * Plant-health service (says whether protection has armed yet).
	 *
	 * @var PlantHealthService
	 */
	private PlantHealthService $plant_health;

	/**
	 * Constructor.
	 *
	 * @param WhitelistService   $whitelist_service Whitelist service instance.
	 * @param PlantHealthService $plant_health      Plant health service instance.
	 */
	public function __construct( WhitelistService $whitelist_service, PlantHealthService $plant_health ) {
		$this->whitelist_service = $whitelist_service;
		$this->plant_health      = $plant_health;
	}

	/**
	 * Register hooks. Only the API-key AJAX endpoints are global; the form
	 * itself is rendered on demand by the hub inside .cv-root.
	 */
	public function register(): void {
		add_action( 'wp_ajax_carticy_checkout_shield_generate_api_key', array( $this, 'ajax_generate_api_key' ) );
		add_action( 'wp_ajax_carticy_checkout_shield_delete_api_key', array( $this, 'ajax_delete_api_key' ) );
	}

	/**
	 * Whether the current install may see Pro-only settings.
	 *
	 * @return bool
	 */
	private function is_pro(): bool {
		return carticy_checkoutshield_fs()->is__premium_only() && carticy_checkoutshield_fs()->can_use_premium_code();
	}

	/**
	 * The whole settings form as a list of sections, each with fields.
	 *
	 * Field types: toggle | select | number | textarea | apikeys.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function field_sections(): array {
		$pro      = $this->is_pro();
		$sections = array();

		// Core protection.
		$protection = array(
			array(
				'type'    => 'toggle',
				'id'      => Settings::ENABLED,
				'label'   => __( 'Enable protection', 'carticy-checkout-shield-for-woocommerce' ),
				'help'    => $pro
					? __( 'Turns all bot protection on or off: checkout, sign-ups and saved payment methods. Your customer blocklist has its own switch below.', 'carticy-checkout-shield-for-woocommerce' )
					: __( 'Turn checkout protection on or off.', 'carticy-checkout-shield-for-woocommerce' ),
				'default' => Settings::default_for( Settings::ENABLED ),
			),
			array(
				'type'    => 'select',
				'id'      => Settings::MODE,
				'label'   => __( 'Protection mode', 'carticy-checkout-shield-for-woocommerce' ),
				'help'    => __( 'Learning monitors without blocking. Permissive blocks only requests with neither proof nor a cart. Balanced blocks anything missing valid proof (recommended). Strict also blocks a submission whose cart is known to be empty.', 'carticy-checkout-shield-for-woocommerce' ),
				'default' => Settings::default_for( Settings::MODE ),
				'options' => array(
					'learning'   => __( 'Learning, monitor only (for testing)', 'carticy-checkout-shield-for-woocommerce' ),
					'permissive' => __( 'Permissive, block only obvious bots', 'carticy-checkout-shield-for-woocommerce' ),
					'balanced'   => __( 'Balanced, block suspicious requests (recommended)', 'carticy-checkout-shield-for-woocommerce' ),
					'strict'     => __( 'Strict, maximum protection', 'carticy-checkout-shield-for-woocommerce' ),
				),
			),
			array(
				'type'    => 'number',
				'id'      => DeclineClusterService::BLOCK_THRESHOLD_OPTION,
				'label'   => __( 'Block after repeated payment failures', 'carticy-checkout-shield-for-woocommerce' ),
				'help'    => __( 'Failed payments from one checkout visit in a day before it is turned away. Several failures from a single visit is what card testing looks like. Leave at 0 to only report them; only you know whether a trade counter or a strict gateway on your store could produce the same pattern.', 'carticy-checkout-shield-for-woocommerce' ),
				'default' => 0,
				'min'     => 0,
				'step'    => 1,
			),
		);

		if ( $pro ) {
			$protection[] = array(
				'type'    => 'select',
				'id'      => 'carticy_checkout_shield_proxy_support',
				'label'   => __( 'Proxy / CDN support', 'carticy-checkout-shield-for-woocommerce' ),
				'help'    => $this->proxy_help(),
				'default' => 'auto',
				'options' => array(
					'auto' => __( 'Auto-detect (recommended)', 'carticy-checkout-shield-for-woocommerce' ),
					'yes'  => __( 'Always on, trust all proxy headers', 'carticy-checkout-shield-for-woocommerce' ),
					'no'   => __( 'Off, direct connection only', 'carticy-checkout-shield-for-woocommerce' ),
				),
			);
			$protection[] = array(
				'type'    => 'select',
				'id'      => 'carticy_checkout_shield_log_level',
				'label'   => __( 'Log level', 'carticy-checkout-shield-for-woocommerce' ),
				'help'    => __( 'How much detail is written to the WooCommerce logs.', 'carticy-checkout-shield-for-woocommerce' ),
				'default' => 'basic',
				'options' => array(
					'off'      => __( 'Off, write nothing', 'carticy-checkout-shield-for-woocommerce' ),
					'basic'    => __( 'Blocks only (recommended)', 'carticy-checkout-shield-for-woocommerce' ),
					'detailed' => __( 'Everything, with full detail', 'carticy-checkout-shield-for-woocommerce' ),
				),
			);
		} else {
			$protection[] = array(
				'type'    => 'toggle',
				'id'      => 'carticy_checkout_shield_proxy_support',
				'label'   => __( 'Proxy support', 'carticy-checkout-shield-for-woocommerce' ),
				'help'    => __( 'Enable only if your site is behind Cloudflare, a load balancer, or a reverse proxy, so the real visitor IP is read from proxy headers. Leave off for direct connections to prevent IP spoofing.', 'carticy-checkout-shield-for-woocommerce' ),
				'default' => 'no',
			);
		}

		$sections[] = array(
			'title'  => __( 'Protection', 'carticy-checkout-shield-for-woocommerce' ),
			'desc'   => $this->intro_description(),
			'fields' => $protection,
		);

		if ( $pro ) {
			$sections[] = array(
				'title'  => __( 'Repeat-offender protection', 'carticy-checkout-shield-for-woocommerce' ),
				'desc'   => __( 'Optionally block a source\'s IP for a while when it keeps failing payments at checkout or keeps trying to add payment methods, so it cannot simply start over.', 'carticy-checkout-shield-for-woocommerce' ),
				'fields' => array(
					array(
						'type'    => 'toggle',
						'id'      => Settings::VELOCITY_BAN,
						'label'   => __( 'Auto-ban repeat offenders', 'carticy-checkout-shield-for-woocommerce' ),
						'help'    => __( 'Bans a source when a checkout visit crosses the failure limit above, or when one address keeps trying to add payment methods across accounts. The IP is added to your blocklist for the duration below, then released automatically. Whitelisted IPs are never banned, and because every ban expires on its own it cannot permanently lock out a genuine shopper.', 'carticy-checkout-shield-for-woocommerce' ),
						'default' => Settings::default_for( Settings::VELOCITY_BAN ),
					),
					array(
						'type'    => 'number',
						'id'      => 'carticy_checkout_shield_velocity_ban_minutes',
						'label'   => __( 'Auto-ban duration (minutes)', 'carticy-checkout-shield-for-woocommerce' ),
						'help'    => __( 'How long an auto-ban lasts before it is released.', 'carticy-checkout-shield-for-woocommerce' ),
						'default' => 60,
						'min'     => 5,
						'max'     => 10080,
						'step'    => 5,
					),
				),
			);

			$sections[] = array(
				'title'  => __( 'Accounts, saved cards & email', 'carticy-checkout-shield-for-woocommerce' ),
				'desc'   => __( 'Card testers often skip checkout entirely: they open throwaway accounts and try stolen cards through My Account. These protect sign-ups and saved payment methods, and reject throwaway email addresses. The disposable-domain list is maintained by the plugin, so there is nothing to configure.', 'carticy-checkout-shield-for-woocommerce' ),
				'fields' => array(
					array(
						'type'    => 'toggle',
						'id'      => Settings::REGISTRATION_PROTECTION,
						'label'   => __( 'Protect sign-ups', 'carticy-checkout-shield-for-woocommerce' ),
						'help'    => __( 'Blocks scripted sign-ups on your My Account and WordPress registration forms the same way checkout is protected, with no CAPTCHA for real customers. It also rejects disposable-email sign-ups. It only starts blocking after it has seen a real sign-up come through your own form, so a custom sign-up form is never blocked.', 'carticy-checkout-shield-for-woocommerce' ),
						'default' => Settings::default_for( Settings::REGISTRATION_PROTECTION ),
					),
					array(
						'type'    => 'toggle',
						'id'      => Settings::PAYMENT_METHOD_PROTECTION,
						'label'   => __( 'Protect saved payment methods', 'carticy-checkout-shield-for-woocommerce' ),
						'help'    => __( 'Only customers with a paid order or a subscription can add a payment method from My Account, and each account and address gets a handful of tries a day. Checkout is unaffected: a new customer can still save their card when they place their first order. Works with Stripe, WooPayments, PayPal, and gateways that save cards through the standard WooCommerce form.', 'carticy-checkout-shield-for-woocommerce' ),
						'default' => Settings::default_for( Settings::PAYMENT_METHOD_PROTECTION ),
					),
					array(
						'type'    => 'toggle',
						'id'      => Settings::BLOCK_DISPOSABLE,
						'label'   => __( 'Block disposable emails at checkout', 'carticy-checkout-shield-for-woocommerce' ),
						'help'    => __( 'Card testing runs lean on throwaway inboxes. This rejects them at checkout even when a valid proof is present. The domain list is maintained by the plugin.', 'carticy-checkout-shield-for-woocommerce' ),
						'default' => Settings::default_for( Settings::BLOCK_DISPOSABLE ),
					),
					array(
						'type'    => 'toggle',
						'id'      => Settings::BLOCK_SUSPICIOUS_UA,
						'label'   => __( 'Block automation user-agents', 'carticy-checkout-shield-for-woocommerce' ),
						'help'    => __( 'A supporting signal only: it tightens Permissive mode for requests whose user-agent is obvious automation (curl, python, headless browsers). It never blocks on the user-agent alone, because a user-agent is trivial to fake.', 'carticy-checkout-shield-for-woocommerce' ),
						'default' => Settings::default_for( Settings::BLOCK_SUSPICIOUS_UA ),
					),
				),
			);

			$sections[] = array(
				'title'  => __( 'Customer blocklist', 'carticy-checkout-shield-for-woocommerce' ),
				'desc'   => __( 'Block specific customers from placing orders by email, name, address, phone, or IP.', 'carticy-checkout-shield-for-woocommerce' ),
				'fields' => array(
					array(
						'type'    => 'toggle',
						'id'      => Settings::BLOCKLIST,
						'label'   => __( 'Enable blocklist', 'carticy-checkout-shield-for-woocommerce' ),
						'help'    => __( 'Check every checkout against your blocklist. Manage entries on the Blocklist tab, or block a customer straight from any order screen.', 'carticy-checkout-shield-for-woocommerce' ),
						'default' => Settings::default_for( Settings::BLOCKLIST ),
					),
					array( 'type' => 'blocklist_link' ),
				),
			);
		}

		// IP whitelist (all tiers).
		$sections[] = array(
			'title'  => __( 'IP whitelist', 'carticy-checkout-shield-for-woocommerce' ),
			'desc'   => __( 'IP addresses that bypass all protection, for internal testing, staging servers, or trusted payment-processor IPs. Supports CIDR notation such as 192.168.1.0/24.', 'carticy-checkout-shield-for-woocommerce' ),
			'fields' => array(
				array(
					'type'        => 'textarea',
					'id'          => self::WHITELIST_FIELD,
					'label'       => __( 'Whitelisted IPs', 'carticy-checkout-shield-for-woocommerce' ),
					'help'        => __( 'One IP address or CIDR range per line.', 'carticy-checkout-shield-for-woocommerce' ),
					'placeholder' => "192.168.1.100\n10.0.0.0/8",
					'value'       => implode( "\n", $this->whitelist_service->get_whitelisted_ips() ),
				),
			),
		);

		// API keys (all tiers).
		$sections[] = array(
			'title'  => __( 'API keys', 'carticy-checkout-shield-for-woocommerce' ),
			'desc'   => __( 'Only needed for headless or custom checkout setups. Standard WooCommerce checkout does not require API keys. Requests with a valid X-CCS-Key header bypass protection.', 'carticy-checkout-shield-for-woocommerce' ),
			'fields' => array( array( 'type' => 'apikeys' ) ),
		);

		return $sections;
	}

	/**
	 * Render the settings form.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$this->handle_save();

		echo '<form method="post" action="">';
		wp_nonce_field( self::NONCE, 'ccs_settings_nonce' );

		foreach ( $this->field_sections() as $section ) {
			echo '<div class="cv-card">';
			echo '<div class="cv-section__head"><h2 class="cv-section__title">' . esc_html( $section['title'] ) . '</h2></div>';
			if ( ! empty( $section['desc'] ) ) {
				echo '<p class="cv-help">' . wp_kses_post( $section['desc'] ) . '</p>';
			}
			foreach ( $section['fields'] as $field ) {
				$this->render_field( $field );
			}
			echo '</div>';
		}

		if ( ! carticy_checkoutshield_fs()->is_paying() ) {
			$this->render_upsell();
		}

		echo '<div class="ccs-actions" style="margin-top:8px;">';
		printf(
			'<button type="submit" name="ccs_save_settings_submit" class="cv-btn cv-btn--primary">%s</button>',
			esc_html__( 'Save changes', 'carticy-checkout-shield-for-woocommerce' )
		);
		echo '</div>';
		echo '</form>';

		$this->print_api_key_script();
	}

	/**
	 * Render a single field by type.
	 *
	 * @param array<string, mixed> $field Field definition.
	 */
	private function render_field( array $field ): void {
		switch ( $field['type'] ) {
			case 'toggle':
				$this->render_toggle( $field );
				break;
			case 'select':
				$this->render_select( $field );
				break;
			case 'number':
				$this->render_number( $field );
				break;
			case 'textarea':
				$this->render_textarea( $field );
				break;
			case 'apikeys':
				$this->render_api_keys();
				break;
			case 'blocklist_link':
				$this->render_blocklist_link();
				break;
		}
	}

	/**
	 * Render a labelled toggle row with help text.
	 *
	 * @param array<string, mixed> $field Field definition.
	 */
	private function render_toggle( array $field ): void {
		$checked = 'yes' === get_option( $field['id'], $field['default'] );
		echo '<div class="cv-field">';
		echo '<label class="cv-toggle-row">';
		echo '<span class="cv-toggle"><input type="checkbox" class="cv-toggle__input" name="' . esc_attr( $field['id'] ) . '" value="yes" ' . checked( $checked, true, false ) . '>';
		echo '<span class="cv-toggle__track" aria-hidden="true"><span class="cv-toggle__thumb"></span></span></span>';
		echo '<span class="cv-toggle-row__label">' . esc_html( $field['label'] ) . '</span>';
		echo '</label>';
		$this->render_help( $field );
		echo '</div>';
	}

	/**
	 * Render a select field.
	 *
	 * @param array<string, mixed> $field Field definition.
	 */
	private function render_select( array $field ): void {
		$current = (string) get_option( $field['id'], $field['default'] );
		echo '<div class="cv-field">';
		echo '<label class="cv-label" for="' . esc_attr( $field['id'] ) . '">' . esc_html( $field['label'] ) . '</label>';
		echo '<select class="cv-select" id="' . esc_attr( $field['id'] ) . '" name="' . esc_attr( $field['id'] ) . '">';
		foreach ( $field['options'] as $value => $label ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $value ),
				selected( $current, (string) $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		$this->render_help( $field );
		echo '</div>';
	}

	/**
	 * Render a number field.
	 *
	 * @param array<string, mixed> $field Field definition.
	 */
	private function render_number( array $field ): void {
		$attrs = '';
		foreach ( array( 'min', 'max', 'step' ) as $attr ) {
			if ( isset( $field[ $attr ] ) ) {
				$attrs .= ' ' . $attr . '="' . esc_attr( (string) $field[ $attr ] ) . '"';
			}
		}
		echo '<div class="cv-field">';
		echo '<label class="cv-label" for="' . esc_attr( $field['id'] ) . '">' . esc_html( $field['label'] ) . '</label>';
		echo '<input type="number" class="cv-input" id="' . esc_attr( $field['id'] ) . '" name="' . esc_attr( $field['id'] ) . '" value="' . esc_attr( (string) get_option( $field['id'], $field['default'] ) ) . '"' . $attrs . ' style="max-width:160px;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attrs assembled from esc_attr() values above.
		$this->render_help( $field );
		echo '</div>';
	}

	/**
	 * Render a textarea field.
	 *
	 * @param array<string, mixed> $field Field definition.
	 */
	private function render_textarea( array $field ): void {
		echo '<div class="cv-field">';
		echo '<label class="cv-label" for="' . esc_attr( $field['id'] ) . '">' . esc_html( $field['label'] ) . '</label>';
		echo '<textarea class="cv-textarea" id="' . esc_attr( $field['id'] ) . '" name="' . esc_attr( $field['id'] ) . '" rows="6" placeholder="' . esc_attr( $field['placeholder'] ?? '' ) . '" style="font-family:monospace;">' . esc_textarea( (string) ( $field['value'] ?? '' ) ) . '</textarea>';
		$this->render_help( $field );
		echo '</div>';
	}

	/**
	 * Render a field's help paragraph, when present.
	 *
	 * @param array<string, mixed> $field Field definition.
	 */
	private function render_help( array $field ): void {
		if ( ! empty( $field['help'] ) ) {
			echo '<p class="cv-help">' . wp_kses_post( $field['help'] ) . '</p>';
		}
	}

	/**
	 * Link to the blocklist management tab.
	 */
	private function render_blocklist_link(): void {
		printf(
			'<p><a href="%s" class="cv-btn cv-btn--secondary cv-btn--sm">%s</a></p>',
			esc_url( admin_url( 'admin.php?page=' . HubPage::BLOCKLIST_SLUG ) ),
			esc_html__( 'Manage blocklist', 'carticy-checkout-shield-for-woocommerce' )
		);
	}

	/**
	 * Render the Pro upsell block for free users.
	 */
	private function render_upsell(): void {
		echo '<div class="cv-card ccs-upsell">';
		echo '<h2 class="ccs-upsell__title">' . esc_html__( 'Protect more than checkout', 'carticy-checkout-shield-for-woocommerce' ) . '</h2>';
		echo '<p class="ccs-upsell__body">' . esc_html__( 'The free version protects your checkout. Card testers also come in through fake sign-ups and the saved payment method form in My Account. Pro closes those doors too, bans repeat offenders automatically, blocks throwaway emails, and shows every blocked attempt as it happens.', 'carticy-checkout-shield-for-woocommerce' ) . '</p>';
		echo '<div class="ccs-upsell__cta"><a class="cv-btn cv-btn--primary" href="' . esc_url( carticy_checkoutshield_fs()->get_upgrade_url() ) . '">' . esc_html__( 'Upgrade to Pro', 'carticy-checkout-shield-for-woocommerce' ) . '</a></div>';
		echo '</div>';
	}

	/**
	 * Render the API-key manager (design-system table + add row).
	 */
	private function render_api_keys(): void {
		$api_keys = $this->whitelist_service->get_api_keys();
		echo '<div class="cv-field" id="ccs-api-keys">';
		echo '<div class="cv-card cv-card--flush"><div class="cv-table-wrap"><table class="cv-table"><thead><tr>';
		echo '<th>' . esc_html__( 'Name', 'carticy-checkout-shield-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Created', 'carticy-checkout-shield-for-woocommerce' ) . '</th>';
		echo '<th></th></tr></thead><tbody data-ccs-keys>';
		if ( empty( $api_keys ) ) {
			echo '<tr data-ccs-empty><td colspan="3">' . esc_html__( 'No API keys yet.', 'carticy-checkout-shield-for-woocommerce' ) . '</td></tr>';
		} else {
			foreach ( $api_keys as $key ) {
				$this->api_key_row( $key['hash'], ! empty( $key['name'] ) ? $key['name'] : __( 'Unnamed', 'carticy-checkout-shield-for-woocommerce' ), date_i18n( get_option( 'date_format' ), $key['created'] ) );
			}
		}
		echo '</tbody></table></div></div>';

		echo '<div class="cv-form-inline-row" style="margin-top:10px;gap:8px;display:flex;align-items:center;">';
		echo '<input type="text" class="cv-input" data-ccs-key-name placeholder="' . esc_attr__( 'Key name (optional)', 'carticy-checkout-shield-for-woocommerce' ) . '" style="max-width:220px;">';
		echo '<button type="button" class="cv-btn cv-btn--secondary cv-btn--sm" data-ccs-key-generate>' . esc_html__( 'Generate key', 'carticy-checkout-shield-for-woocommerce' ) . '</button>';
		echo '</div>';
		echo '<div class="cv-banner cv-banner--success" data-ccs-key-new style="display:none;margin-top:10px;"><div class="cv-banner__body"><p class="cv-banner__title">' . esc_html__( 'Copy this key now, it is shown once.', 'carticy-checkout-shield-for-woocommerce' ) . '</p><p class="cv-mono-block" data-ccs-key-value></p></div></div>';

		wp_nonce_field( self::API_NONCE, 'ccs_api_key_nonce' );
		echo '</div>';
	}

	/**
	 * Render one API-key table row.
	 *
	 * @param string $hash    Key hash (row identity).
	 * @param string $name    Display name.
	 * @param string $created Formatted creation date.
	 */
	private function api_key_row( string $hash, string $name, string $created ): void {
		printf(
			'<tr data-hash="%1$s"><td>%2$s</td><td>%3$s</td><td><button type="button" class="cv-btn cv-btn--link cv-btn--sm" data-ccs-key-delete="%1$s">%4$s</button></td></tr>',
			esc_attr( $hash ),
			esc_html( $name ),
			esc_html( $created ),
			esc_html__( 'Delete', 'carticy-checkout-shield-for-woocommerce' )
		);
	}

	/**
	 * Inline behaviour for the API-key manager (no styling; design-system markup
	 * is built server-side and mirrored here for new rows).
	 */
	private function print_api_key_script(): void {
		$strings = array(
			'unnamed' => __( 'Unnamed', 'carticy-checkout-shield-for-woocommerce' ),
			'delete'  => __( 'Delete', 'carticy-checkout-shield-for-woocommerce' ),
			'confirm' => __( 'Delete this API key?', 'carticy-checkout-shield-for-woocommerce' ),
			'empty'   => __( 'No API keys yet.', 'carticy-checkout-shield-for-woocommerce' ),
			'error'   => __( 'Something went wrong. Please try again.', 'carticy-checkout-shield-for-woocommerce' ),
		);
		?>
		<script>
		( function () {
			var root = document.getElementById( 'ccs-api-keys' );
			if ( ! root ) { return; }
			var S = <?php echo wp_json_encode( $strings ); ?>;
			var nonce = root.querySelector( '#ccs_api_key_nonce' ).value;
			var body = root.querySelector( '[data-ccs-keys]' );

			function post( action, extra ) {
				var p = new URLSearchParams();
				p.set( 'action', action );
				p.set( 'nonce', nonce );
				Object.keys( extra || {} ).forEach( function ( k ) { p.set( k, extra[ k ] ); } );
				return fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: p.toString() } ).then( function ( r ) { return r.json(); } );
			}

			root.querySelector( '[data-ccs-key-generate]' ).addEventListener( 'click', function () {
				var name = root.querySelector( '[data-ccs-key-name]' ).value;
				post( 'carticy_checkout_shield_generate_api_key', { name: name } ).then( function ( res ) {
					if ( ! res || ! res.success ) { window.alert( S.error ); return; }
					var d = res.data, empty = body.querySelector( '[data-ccs-empty]' );
					if ( empty ) { empty.remove(); }
					var tr = document.createElement( 'tr' );
					tr.setAttribute( 'data-hash', d.hash );
					tr.innerHTML = '<td></td><td></td><td><button type="button" class="cv-btn cv-btn--link cv-btn--sm"></button></td>';
					tr.children[ 0 ].textContent = d.name || S.unnamed;
					tr.children[ 1 ].textContent = d.created;
					var del = tr.children[ 2 ].firstChild;
					del.textContent = S.delete;
					del.setAttribute( 'data-ccs-key-delete', d.hash );
					body.appendChild( tr );
					var box = root.querySelector( '[data-ccs-key-new]' );
					root.querySelector( '[data-ccs-key-value]' ).textContent = d.key;
					box.style.display = '';
					root.querySelector( '[data-ccs-key-name]' ).value = '';
				} );
			} );

			body.addEventListener( 'click', function ( e ) {
				var btn = e.target.closest( '[data-ccs-key-delete]' );
				if ( ! btn || ! window.confirm( S.confirm ) ) { return; }
				var hash = btn.getAttribute( 'data-ccs-key-delete' );
				post( 'carticy_checkout_shield_delete_api_key', { hash: hash } ).then( function ( res ) {
					if ( ! res || ! res.success ) { window.alert( S.error ); return; }
					var row = body.querySelector( 'tr[data-hash="' + hash + '"]' );
					if ( row ) { row.remove(); }
					if ( ! body.querySelector( 'tr' ) ) {
						var tr = document.createElement( 'tr' );
						tr.setAttribute( 'data-ccs-empty', '' );
						tr.innerHTML = '<td colspan="3"></td>';
						tr.children[ 0 ].textContent = S.empty;
						body.appendChild( tr );
					}
				} );
			} );
		} )();
		</script>
		<?php
	}

	/**
	 * Persist the form on submit, from the same field definition it renders.
	 */
	public function handle_save(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Presence check; nonce verified immediately below.
		if ( ! isset( $_POST['ccs_save_settings_submit'] ) ) {
			return;
		}
		if ( ! check_admin_referer( self::NONCE, 'ccs_settings_nonce' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		foreach ( $this->field_sections() as $section ) {
			foreach ( $section['fields'] as $field ) {
				$this->save_field( $field );
			}
		}

		echo '<div class="cv-banner cv-banner--success" style="margin-bottom:16px;"><div class="cv-banner__body"><p class="cv-banner__desc">' . esc_html__( 'Settings saved.', 'carticy-checkout-shield-for-woocommerce' ) . '</p></div></div>';
	}

	/**
	 * Persist one field from the submitted form.
	 *
	 * Nonce + capability are verified by handle_save() before this runs.
	 *
	 * @param array<string, mixed> $field Field definition.
	 */
	private function save_field( array $field ): void {
		switch ( $field['type'] ) {
			case 'toggle':
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_save().
				update_option( $field['id'], isset( $_POST[ $field['id'] ] ) ? 'yes' : 'no' );
				break;

			case 'select':
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_save().
				$value = isset( $_POST[ $field['id'] ] ) ? sanitize_key( wp_unslash( $_POST[ $field['id'] ] ) ) : '';
				if ( ! array_key_exists( $value, $field['options'] ) ) {
					$value = (string) $field['default'];
				}
				update_option( $field['id'], $value );
				break;

			case 'number':
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_save().
				$num = isset( $_POST[ $field['id'] ] ) ? (int) $_POST[ $field['id'] ] : (int) $field['default'];
				if ( isset( $field['min'] ) ) {
					$num = max( (int) $field['min'], $num );
				}
				if ( isset( $field['max'] ) ) {
					$num = min( (int) $field['max'], $num );
				}
				update_option( $field['id'], $num );
				break;

			case 'textarea':
				if ( self::WHITELIST_FIELD === $field['id'] ) {
					$this->save_whitelist();
				}
				break;
		}
	}

	/**
	 * Validate and store the IP whitelist textarea as an array.
	 */
	private function save_whitelist(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_save().
		if ( ! isset( $_POST[ self::WHITELIST_FIELD ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_save().
		$raw   = sanitize_textarea_field( wp_unslash( $_POST[ self::WHITELIST_FIELD ] ) );
		$valid = array();
		foreach ( array_filter( array_map( 'trim', explode( "\n", $raw ) ) ) as $ip ) {
			if ( $this->is_valid_ip_or_cidr( $ip ) ) {
				$valid[] = $ip;
			}
		}
		update_option( 'carticy_checkout_shield_whitelisted_ips', array_values( array_unique( $valid ) ) );
	}

	/**
	 * Section intro that states whether anything is actually being blocked yet.
	 *
	 * @return string
	 */
	private function intro_description(): string {
		$intro = __( 'Blocks checkout submissions that never loaded your checkout page, which is how card testing and scripted bots place orders. A bot that drives a real browser loads the page and is not stopped here; use a bot mitigation service in front of your site for that.', 'carticy-checkout-shield-for-woocommerce' );

		if ( $this->plant_health->has_armed_surface() ) {
			return $intro;
		}

		return $intro . ' <strong>' . esc_html__( 'Not blocking yet.', 'carticy-checkout-shield-for-woocommerce' ) . '</strong> '
			. esc_html__( 'Protection arms itself once one checkout on this store has carried its proof, whether you place a test order or a real customer does, so turning it on can never reject every customer.', 'carticy-checkout-shield-for-woocommerce' );
	}

	/**
	 * Help text for the proxy field, noting any proxy detected on this request.
	 *
	 * @return string
	 */
	private function proxy_help(): string {
		$base     = __( 'Auto-detect covers Cloudflare, Sucuri, and Akamai. Turn it fully on only if you are behind another proxy, and off for direct connections to prevent IP spoofing.', 'carticy-checkout-shield-for-woocommerce' );
		$detected = self::detect_proxy();
		if ( $detected ) {
			/* translators: %s: detected proxy/CDN name. */
			return $base . ' ' . sprintf( esc_html__( 'Detected on this request: %s.', 'carticy-checkout-shield-for-woocommerce' ), esc_html( $detected ) );
		}
		return $base;
	}

	/**
	 * Detect a known proxy/CDN from request headers.
	 *
	 * @return string Detected proxy name, or an empty string.
	 */
	public static function detect_proxy(): string {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotValidated
		if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
			return 'Cloudflare';
		}
		if ( ! empty( $_SERVER['HTTP_X_SUCURI_CLIENTIP'] ) ) {
			return 'Sucuri';
		}
		if ( ! empty( $_SERVER['HTTP_TRUE_CLIENT_IP'] ) ) {
			return 'Akamai';
		}
		if ( ! empty( $_SERVER['HTTP_X_REAL_IP'] ) ) {
			return 'Reverse proxy (X-Real-IP)';
		}
		if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			return 'Proxy (X-Forwarded-For)';
		}
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotValidated
		return '';
	}

	/**
	 * Validate an IP address or CIDR range.
	 *
	 * @param string $ip The IP or CIDR to validate.
	 * @return bool
	 */
	private function is_valid_ip_or_cidr( string $ip ): bool {
		if ( strpos( $ip, '/' ) !== false ) {
			list( $subnet, $mask ) = explode( '/', $ip, 2 );
			return (bool) filter_var( $subnet, FILTER_VALIDATE_IP ) && is_numeric( $mask ) && $mask >= 0 && $mask <= 128;
		}
		return (bool) filter_var( $ip, FILTER_VALIDATE_IP );
	}

	/**
	 * AJAX: generate a new API key.
	 */
	public function ajax_generate_api_key(): void {
		check_ajax_referer( self::API_NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'carticy-checkout-shield-for-woocommerce' ) ) );
		}

		$name     = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$key_data = $this->whitelist_service->generate_api_key( $name );

		wp_send_json_success(
			array(
				'key'     => $key_data['key'],
				'hash'    => $key_data['hash'],
				'name'    => $key_data['name'],
				'created' => date_i18n( get_option( 'date_format' ), $key_data['created'] ),
			)
		);
	}

	/**
	 * AJAX: delete an API key.
	 */
	public function ajax_delete_api_key(): void {
		check_ajax_referer( self::API_NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'carticy-checkout-shield-for-woocommerce' ) ) );
		}

		$hash = isset( $_POST['hash'] ) ? sanitize_text_field( wp_unslash( $_POST['hash'] ) ) : '';
		if ( empty( $hash ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid key.', 'carticy-checkout-shield-for-woocommerce' ) ) );
		}

		$this->whitelist_service->remove_api_key( $hash );
		wp_send_json_success();
	}
}
