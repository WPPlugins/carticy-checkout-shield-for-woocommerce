<?php

/**
 * Store API interceptor for Block Checkout protection.
 *
 * @package Carticy\CheckoutShield\Interceptors
 */
declare (strict_types = 1);
namespace Carticy\CheckoutShield\Interceptors;

use Carticy\CheckoutShield\Core\Settings;
use Carticy\CheckoutShield\Services\DetectionService;
use Carticy\CheckoutShield\Services\DisposableEmailService;
use Carticy\CheckoutShield\Services\EventLogService;
use Carticy\CheckoutShield\Services\ExpressCheckoutService;
use Carticy\CheckoutShield\Services\LoggingService;
use Carticy\CheckoutShield\Services\OrderAttributionService;
use Carticy\CheckoutShield\Services\ProtectionTestProbe;
use Carticy\CheckoutShield\Services\TokenService;
use Carticy\CheckoutShield\Services\WhitelistService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Intercepts Store API checkout requests for bot detection.
 */
final class StoreApiInterceptor {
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
     * Express checkout service: accepts a gateway's own express checkout nonce
     * for orders placed from a product or cart page.
     *
     * @var ExpressCheckoutService
     */
    private ExpressCheckoutService $express_checkout;

    /**
     * Lets the protection test know its request reached this gate.
     *
     * @var ProtectionTestProbe
     */
    private ProtectionTestProbe $probe;

    /**
     * Constructor.
     *
     * @param DetectionService        $detection_service   Detection service instance.
     * @param LoggingService          $logging_service     Logging service instance.
     * @param WhitelistService        $whitelist_service   Whitelist service instance.
     * @param OrderAttributionService $attribution_service Order attribution service instance.
     * @param EventLogService         $event_log           Event log service instance.
     * @param DisposableEmailService  $disposable          Disposable email service instance.
     * @param ExpressCheckoutService  $express_checkout    Express checkout service instance.
     * @param ProtectionTestProbe     $probe               Protection test probe.
     */
    public function __construct(
        DetectionService $detection_service,
        LoggingService $logging_service,
        WhitelistService $whitelist_service,
        OrderAttributionService $attribution_service,
        EventLogService $event_log,
        DisposableEmailService $disposable,
        ExpressCheckoutService $express_checkout,
        ProtectionTestProbe $probe
    ) {
        $this->detection_service = $detection_service;
        $this->logging_service = $logging_service;
        $this->whitelist_service = $whitelist_service;
        $this->attribution_service = $attribution_service;
        $this->event_log = $event_log;
        $this->disposable = $disposable;
        $this->express_checkout = $express_checkout;
        $this->probe = $probe;
    }

    /**
     * Register hooks.
     */
    public function register() : void {
        add_filter(
            'rest_pre_dispatch',
            array($this, 'intercept_store_api'),
            10,
            3
        );
    }

    /**
     * Intercept Store API checkout requests.
     *
     * @param mixed           $result  Response to replace the requested version with.
     * @param WP_REST_Server  $server  Server instance.
     * @param WP_REST_Request $request Request used to generate the response.
     * @return mixed|WP_Error
     */
    public function intercept_store_api( $result, WP_REST_Server $server, WP_REST_Request $request ) {
        // Something earlier on this filter already answered the request, so it
        // will never reach checkout. Evaluating it anyway would replace another
        // plugin's error with ours, and, since this now feeds the plant-health
        // counters, would let an unrelated plugin's rejections accumulate as
        // evidence that our own proof has stopped arriving.
        if ( null !== $result ) {
            return $result;
        }
        // Only intercept Store API checkout POST requests.
        $route = $request->get_route();
        if ( !$this->is_checkout_route( $route ) ) {
            return $result;
        }
        if ( $request->get_method() !== 'POST' ) {
            return $result;
        }
        // Tell the protection test this request reached the gate. Records
        // only that it was seen; nothing below is affected.
        $this->probe->note( $request );
        // Check if protection is enabled.
        if ( !Settings::is_on( Settings::ENABLED ) ) {
            return $result;
        }
        // Check whitelist first (API key or IP).
        if ( $this->whitelist_service->is_whitelisted( $request ) ) {
            $this->logging_service->info( 'Store API request whitelisted', array(
                'route' => $route,
                'ip'    => $this->whitelist_service->get_client_ip(),
            ) );
            $this->attribution_service->set_attribution( 'store_api', 'bypassed', array(
                'reason' => 'whitelisted',
            ) );
            return $result;
        }
        // Verify the proof this submission carried, and tell the plant-health
        // tracker what happened. Recording before any mode branch is what lets a
        // store calibrate while still in learning mode.
        $proof_valid = $this->detection_service->validate_proof();
        $detection_context = $this->detection_service->get_detection_context();
        $this->detection_service->note_outcome( 'store_api', $proof_valid );
        // An express checkout order from a product or cart page carries its
        // gateway's own nonce in place of the proof (see ExpressCheckoutService).
        // It is accepted, and counted under a visit label of its own so the
        // decline limit and the auto-ban still apply to it. Only the proof
        // itself arms the surface above: arming means this plugin's proof
        // reaches block checkout, which an express order says nothing about.
        $express = ( $proof_valid ? null : $this->express_checkout->vouch( $request, $this->whitelist_service->get_client_ip() ) );
        $validation_passed = $proof_valid || null !== $express;
        if ( null !== $express ) {
            $detection_context['express_checkout'] = $express['gateway'];
            $detection_context['proof_id'] = $express['proof_id'];
        }
        // Extract checkout data for enhanced logging (Pro feature).
        $checkout_data = array();
        // Get current mode.
        $mode = Settings::mode();
        // Learning mode: log but don't block.
        if ( 'learning' === $mode ) {
            $this->logging_service->log_detection(
                'store_api',
                $validation_passed,
                $detection_context,
                $checkout_data
            );
            $this->attribution_service->set_attribution( 'store_api', 'learning', $detection_context );
            return $result;
        }
        // Handle based on mode.
        if ( !$validation_passed ) {
            // A failure that says more about the site than about the shopper is
            // excused, and the reason lands in the log verbatim -- an uncalibrated
            // surface or a signing secret too young to trust; the broken-plant
            // excuse never fires here because no server-side render signal exists
            // for this surface. See failure_excuse().
            $excuse = $this->detection_service->failure_excuse( 'store_api', $this->is_order_pay_route( $route ) );
            if ( '' !== $excuse ) {
                $this->logging_service->log_detection(
                    'store_api',
                    true,
                    array_merge( $detection_context, array(
                        'mode_override' => $excuse,
                    ) ),
                    $checkout_data
                );
                $this->attribution_service->set_attribution( 'store_api', 'excused', array_merge( $detection_context, array(
                    'mode_override' => $excuse,
                ) ) );
                return $result;
            }
            // Permissive mode: excuse a failed check for a shopper who is
            // demonstrably mid-purchase. Only an established cart counts; a
            // session this surface cannot see is not evidence of one.
            $permissive_bypass = 'permissive' === $mode && DetectionService::SESSION_WITH_CART === $detection_context['session'];
            if ( $permissive_bypass ) {
                $this->logging_service->log_detection(
                    'store_api',
                    true,
                    array_merge( $detection_context, array(
                        'mode_override' => 'permissive_session_bypass',
                    ) ),
                    $checkout_data
                );
                $this->attribution_service->set_attribution( 'store_api', 'passed', array_merge( $detection_context, array(
                    'mode_override' => 'permissive_session_bypass',
                ) ) );
                return $result;
            }
            // Block the request.
            $this->logging_service->log_detection(
                'store_api',
                false,
                $detection_context,
                $checkout_data
            );
            $this->attribution_service->set_attribution( 'store_api', 'blocked', $detection_context );
            $this->record_block( $this->proof_reason( $detection_context ), $detection_context, $checkout_data );
            return new WP_Error('ccs_blocked', __( 'Unable to process your request. Please refresh the page and try again.', 'carticy-checkout-shield-for-woocommerce' ), array(
                'status' => 403,
            ));
        }
        // A visit whose payments keep failing, past a limit the merchant set
        // themselves. Checked after the proof, because this is not a question
        // about whether the submission is genuine -- its proof is valid -- but
        // about what the visit holding that proof has been doing. Off unless a
        // limit is configured.
        if ( $this->detection_service->is_over_decline_limit( $detection_context['proof_id'] ) ) {
            $this->logging_service->log_detection(
                'store_api',
                false,
                array_merge( $detection_context, array(
                    'decline_limit_reached' => true,
                ) ),
                $checkout_data
            );
            $this->attribution_service->set_attribution( 'store_api', 'blocked', array_merge( $detection_context, array(
                'decline_limit_reached' => true,
            ) ) );
            $this->record_block( 'decline_limit', $detection_context, $checkout_data );
            // Escalate: a Pro handler may auto-ban this IP for a bounded window so
            // future visits (with fresh proofs) from the same source are stopped
            // too. Whitelisted IPs never reach here, so they are never banned.
            do_action(
                'carticy_checkout_shield_velocity_breach',
                $this->whitelist_service->get_client_ip(),
                $detection_context['proof_id'],
                EventLogService::SURFACE_STORE_API
            );
            return new WP_Error('ccs_blocked', __( 'Unable to process your request. Please refresh the page and try again.', 'carticy-checkout-shield-for-woocommerce' ), array(
                'status' => 403,
            ));
        }
        // Strict mode: also require a cart -- but only where the absence of one
        // has actually been established.
        //
        // This route is intercepted at rest_pre_dispatch, before WooCommerce
        // loads the session, so the state here is normally UNKNOWN and reading
        // that as "no cart" would reject every Block Checkout order, shoppers
        // included. Nothing is lost by declining to guess: WooCommerce refuses
        // to build an order from an empty cart on its own, and answers a genuinely
        // empty one with woocommerce_rest_cart_empty before any order exists.
        //
        // Not on the order-pay route either. /checkout/{id} is a shopper paying
        // for an order that already exists, usually from an emailed link, and
        // their cart is empty by design -- the order was built from it and the
        // cart emptied. Proof is still required there; only this extra condition
        // is lifted, and only that route can reach this branch with a known-empty
        // cart at all (another plugin having loaded the session first).
        if ( 'strict' === $mode && DetectionService::SESSION_EMPTY === $detection_context['session'] && !$this->is_order_pay_route( $route ) ) {
            $this->logging_service->log_detection(
                'store_api',
                false,
                array_merge( $detection_context, array(
                    'strict_session_required' => true,
                ) ),
                $checkout_data
            );
            $this->attribution_service->set_attribution( 'store_api', 'blocked', array_merge( $detection_context, array(
                'strict_session_required' => true,
            ) ) );
            $this->record_block( 'no_session(strict)', $detection_context, $checkout_data );
            return new WP_Error('ccs_blocked', __( 'Unable to process your request. Please refresh the page and try again.', 'carticy-checkout-shield-for-woocommerce' ), array(
                'status' => 403,
            ));
        }
        // Validation passed.
        $this->logging_service->log_detection(
            'store_api',
            true,
            $detection_context,
            $checkout_data
        );
        $this->attribution_service->set_attribution( 'store_api', 'passed', $detection_context );
        return $result;
    }

    /**
     * Record a blocked request to the attack timeline.
     *
     * @param string                                         $reason        Reason code.
     * @param array<string, mixed>                           $context       Detection context.
     * @param array{email?: string, payment_method?: string} $checkout_data Optional checkout data.
     */
    private function record_block( string $reason, array $context, array $checkout_data ) : void {
        $this->event_log->record( EventLogService::SURFACE_STORE_API, $reason, array(
            'email'          => $checkout_data['email'] ?? '',
            'payment_method' => $checkout_data['payment_method'] ?? '',
            'proof_group'    => $context['proof_id'] ?? '',
        ) );
    }

    /**
     * Map a proof verdict to a timeline reason code.
     *
     * @param array<string, mixed> $context Detection context.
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
     * Check if route is a checkout route.
     *
     * @param string $route The REST route.
     * @return bool
     */
    private function is_checkout_route( string $route ) : bool {
        // Match /wc/store/checkout and /wc/store/v1/checkout. Deliberately a
        // prefix match: it also covers /checkout/{id}, the route a shopper pays
        // an existing order through, which needs proof just as much.
        return (bool) preg_match( '#^/wc/store(/v\\d+)?/checkout#', $route );
    }

    /**
     * Whether this is the route for paying an order that already exists.
     *
     * @param string $route The REST route.
     * @return bool
     */
    private function is_order_pay_route( string $route ) : bool {
        return (bool) preg_match( '#^/wc/store(/v\\d+)?/checkout/\\d+#', $route );
    }

}
