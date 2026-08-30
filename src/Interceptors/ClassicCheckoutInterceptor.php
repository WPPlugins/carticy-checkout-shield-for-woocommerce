<?php

/**
 * Classic Checkout interceptor for traditional WooCommerce checkout protection.
 *
 * @package Carticy\CheckoutShield\Interceptors
 */
declare (strict_types = 1);
namespace Carticy\CheckoutShield\Interceptors;

use Carticy\CheckoutShield\Services\DetectionService;
use Carticy\CheckoutShield\Services\DisposableEmailService;
use Carticy\CheckoutShield\Services\EventLogService;
use Carticy\CheckoutShield\Services\LoggingService;
use Carticy\CheckoutShield\Services\OrderAttributionService;
use Carticy\CheckoutShield\Services\TokenService;
use Carticy\CheckoutShield\Services\WhitelistService;
use Exception;
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Intercepts Classic Checkout requests for bot detection.
 */
final class ClassicCheckoutInterceptor {
    /**
     * Detection service.
     *
     * @var DetectionService
     */
    private DetectionService $detection_service;

    /**
     * Logging service.
     *
     * @var LoggingService
     */
    private LoggingService $logging_service;

    /**
     * Whitelist service.
     *
     * @var WhitelistService
     */
    private WhitelistService $whitelist_service;

    /**
     * Order attribution service.
     *
     * @var OrderAttributionService
     */
    private OrderAttributionService $attribution_service;

    /**
     * Event log service (attack timeline).
     *
     * @var EventLogService
     */
    private EventLogService $event_log;

    /**
     * Disposable email service.
     *
     * @var DisposableEmailService
     */
    private DisposableEmailService $disposable;

    /**
     * Constructor.
     *
     * @param DetectionService        $detection_service   Detection service instance.
     * @param LoggingService          $logging_service     Logging service instance.
     * @param WhitelistService        $whitelist_service   Whitelist service instance.
     * @param OrderAttributionService $attribution_service Order attribution service instance.
     * @param EventLogService         $event_log           Event log service instance.
     * @param DisposableEmailService  $disposable          Disposable email service instance.
     */
    public function __construct(
        DetectionService $detection_service,
        LoggingService $logging_service,
        WhitelistService $whitelist_service,
        OrderAttributionService $attribution_service,
        EventLogService $event_log,
        DisposableEmailService $disposable
    ) {
        $this->detection_service = $detection_service;
        $this->logging_service = $logging_service;
        $this->whitelist_service = $whitelist_service;
        $this->attribution_service = $attribution_service;
        $this->event_log = $event_log;
        $this->disposable = $disposable;
    }

    /**
     * Register hooks.
     */
    public function register() : void {
        // Priority 5 to run before WooCommerce's default processing.
        add_action( 'woocommerce_before_checkout_process', array($this, 'intercept_classic_checkout'), 5 );
    }

    /**
     * Intercept classic checkout requests.
     *
     * @throws Exception When validation fails (halts checkout immediately).
     */
    public function intercept_classic_checkout() : void {
        // Check if protection is enabled.
        if ( !$this->is_enabled() ) {
            return;
        }
        // Check IP whitelist.
        $client_ip = $this->whitelist_service->get_client_ip();
        if ( $this->whitelist_service->is_whitelisted_ip( $client_ip ) ) {
            $this->logging_service->info( 'Classic checkout request whitelisted', array(
                'ip' => $client_ip,
            ) );
            $this->attribution_service->set_attribution( 'classic_ajax', 'bypassed', array(
                'reason' => 'whitelisted',
            ) );
            return;
        }
        // Verify the proof this submission carried, and tell the plant-health
        // tracker what happened. Recording before any mode branch is what lets a
        // store calibrate while still in learning mode.
        $validation_passed = $this->detection_service->validate_proof();
        $detection_context = $this->detection_service->get_detection_context();
        $this->detection_service->note_outcome( 'classic_ajax', $validation_passed );
        // Extract checkout data for enhanced logging (Pro feature).
        $checkout_data = array();
        // Get current mode.
        $mode = $this->get_mode();
        // Learning mode: log but don't block.
        if ( 'learning' === $mode ) {
            $this->logging_service->log_detection(
                'classic_ajax',
                $validation_passed,
                $detection_context,
                $checkout_data
            );
            $this->attribution_service->set_attribution( 'classic_ajax', 'learning', $detection_context );
            return;
        }
        // Handle based on mode.
        if ( !$validation_passed ) {
            // A failure that says more about the site than about the shopper is
            // excused, and the reason lands in the log verbatim -- an uncalibrated
            // surface, a signing secret too young to trust, or a checkout that
            // has verifiably stopped rendering its proof. See failure_excuse().
            $excuse = $this->detection_service->failure_excuse( 'classic_ajax' );
            if ( '' !== $excuse ) {
                $this->logging_service->log_detection(
                    'classic_ajax',
                    true,
                    array_merge( $detection_context, array(
                        'mode_override' => $excuse,
                    ) ),
                    $checkout_data
                );
                $this->attribution_service->set_attribution( 'classic_ajax', 'excused', array_merge( $detection_context, array(
                    'mode_override' => $excuse,
                ) ) );
                return;
            }
            // Permissive mode: excuse a failed check for a shopper who is
            // demonstrably mid-purchase. Only an established cart counts; a
            // session this surface cannot see is not evidence of one.
            $permissive_bypass = 'permissive' === $mode && DetectionService::SESSION_WITH_CART === $detection_context['session'];
            if ( $permissive_bypass ) {
                $this->logging_service->log_detection(
                    'classic_ajax',
                    true,
                    array_merge( $detection_context, array(
                        'mode_override' => 'permissive_session_bypass',
                    ) ),
                    $checkout_data
                );
                $this->attribution_service->set_attribution( 'classic_ajax', 'passed', array_merge( $detection_context, array(
                    'mode_override' => 'permissive_session_bypass',
                ) ) );
                return;
            }
            // Block the request.
            $this->logging_service->log_detection(
                'classic_ajax',
                false,
                $detection_context,
                $checkout_data
            );
            $this->attribution_service->set_attribution( 'classic_ajax', 'blocked', $detection_context );
            $this->block_checkout( $this->proof_reason( $detection_context ), $detection_context, $checkout_data );
        }
        // A visit whose payments keep failing, past a limit the merchant set
        // themselves. Checked after the proof, because this is not a question
        // about whether the submission is genuine -- its proof is valid -- but
        // about what the visit holding that proof has been doing. Off unless a
        // limit is configured.
        if ( $this->detection_service->is_over_decline_limit() ) {
            $this->logging_service->log_detection(
                'classic_ajax',
                false,
                array_merge( $detection_context, array(
                    'decline_limit_reached' => true,
                ) ),
                $checkout_data
            );
            $this->attribution_service->set_attribution( 'classic_ajax', 'blocked', array_merge( $detection_context, array(
                'decline_limit_reached' => true,
            ) ) );
            // Escalate: a Pro handler may auto-ban this IP for a bounded window.
            // Fired before block_checkout(), which throws to halt the request.
            // Whitelisted IPs never reach here, so they are never banned.
            do_action(
                'carticy_checkout_shield_velocity_breach',
                $client_ip,
                $detection_context['proof_id'] ?? '',
                EventLogService::SURFACE_CLASSIC
            );
            $this->block_checkout( 'decline_limit', $detection_context, $checkout_data );
        }
        // Strict mode: also require a cart, and only on a definite answer. The
        // session is loaded by the time this hook runs, so a classic submission
        // normally yields one; anything else is a state this surface could not
        // establish, and guessing at it is what turns protection into an outage.
        if ( 'strict' === $mode && DetectionService::SESSION_EMPTY === $detection_context['session'] ) {
            $this->logging_service->log_detection(
                'classic_ajax',
                false,
                array_merge( $detection_context, array(
                    'strict_session_required' => true,
                ) ),
                $checkout_data
            );
            $this->attribution_service->set_attribution( 'classic_ajax', 'blocked', array_merge( $detection_context, array(
                'strict_session_required' => true,
            ) ) );
            $this->block_checkout( 'no_session(strict)', $detection_context, $checkout_data );
        }
        // Validation passed.
        $this->logging_service->log_detection(
            'classic_ajax',
            true,
            $detection_context,
            $checkout_data
        );
        $this->attribution_service->set_attribution( 'classic_ajax', 'passed', $detection_context );
    }

    /**
     * Block the checkout with an error message.
     *
     * @param string $reason        Reason code for the attack timeline.
     * @param array  $context       Detection context.
     * @param array  $checkout_data Optional { email, payment_method }.
     * @throws Exception Always throws to halt checkout immediately.
     */
    private function block_checkout( string $reason, array $context = array(), array $checkout_data = array() ) : void {
        // Record to the attack timeline before halting.
        $this->event_log->record( EventLogService::SURFACE_CLASSIC, $reason, array(
            'email'          => $checkout_data['email'] ?? '',
            'payment_method' => $checkout_data['payment_method'] ?? '',
            'proof_group'    => $context['proof_id'] ?? '',
        ) );
        // Add user-facing error notice.
        wc_add_notice( __( 'Unable to process your request. Please refresh the page and try again.', 'carticy-checkout-shield-for-woocommerce' ), 'error' );
        // Throw exception to halt checkout immediately.
        // WooCommerce catches this gracefully and displays the error.
        throw new Exception(esc_html__( 'Security validation failed.', 'carticy-checkout-shield-for-woocommerce' ));
    }

    /**
     * Map a proof verdict to a timeline reason code.
     *
     * @param array $context Detection context.
     * @return string
     */
    private function proof_reason( array $context ) : string {
        switch ( $context['verdict'] ?? '' ) {
            case TokenService::VERDICT_EXPIRED:
                return 'expired_token';
            case TokenService::VERDICT_FORGED:
                return 'forged_token';
            default:
                return 'no_token';
        }
    }

    /**
     * Check if protection is enabled.
     *
     * @return bool
     */
    private function is_enabled() : bool {
        return get_option( 'carticy_checkout_shield_enabled', 'yes' ) === 'yes';
    }

    /**
     * Get the current operating mode.
     *
     * @return string
     */
    private function get_mode() : string {
        $mode = get_option( 'carticy_checkout_shield_mode', 'balanced' );
        return ( in_array( $mode, array(
            'learning',
            'permissive',
            'balanced',
            'strict'
        ), true ) ? $mode : 'balanced' );
    }

}
