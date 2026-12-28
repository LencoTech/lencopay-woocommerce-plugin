<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Hears that a payment may have changed. What it is told only says which payment to ask Lenco about.
 */
class WC_Lenco_Callbacks {

    const RECHECK_HOOK = 'lenco_recheck_payment';
    /** The first two run before WooCommerce cancels an unpaid order, which it does after an hour by default. */
    const RECHECK_DELAYS = array( 5 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS, DAY_IN_SECONDS );

    public function register(): void {
        add_action( 'woocommerce_api_lenco_return', array( $this, 'handle_return' ) );
        add_action( 'woocommerce_api_lenco_webhook', array( $this, 'handle_webhook' ) );
        add_action( self::RECHECK_HOOK, array( $this, 'recheck' ), 10, 2 );
        // Version 1.2.0's payment window, which a customer may have open while the plugin is updated.
        add_action( 'wc_ajax_lenco_confirm_payment', array( $this, 'handle_old_popup' ) );
    }

    public function handle_webhook(): void {
        $signature = isset( $_SERVER['HTTP_X_LENCO_SIGNATURE'] ) ? wc_clean( wp_unslash( $_SERVER['HTTP_X_LENCO_SIGNATURE'] ) ) : '';
        status_header( $this->process_webhook( (string) file_get_contents( 'php://input' ), $signature ) );
        exit;
    }

    /**
     * Returns the HTTP status to answer with. Lenco sends the webhook again after an error.
     */
    public function process_webhook( string $raw_body, string $signature ): int {
        $gateway    = new WC_Gateway_Lenco();
        $secret_key = $gateway->get_secret_key();
        if ( '' === $secret_key || ! hash_equals( hash_hmac( 'sha512', $raw_body, hash( 'sha256', $secret_key ) ), $signature ) ) {
            return 401;
        }

        $body      = json_decode( $raw_body, true );
        $event     = isset( $body['event'] ) ? $body['event'] : '';
        $reference = isset( $body['data']['reference'] ) ? $body['data']['reference'] : '';
        if ( ! in_array( $event, array( 'collection.successful', 'collection.failed' ), true ) || ! is_string( $reference ) ) {
            return 200;
        }

        $payment  = $gateway->get_order_payment();
        $order_id = $payment->find_order_id( $reference );
        if ( ! $order_id ) {
            return 200;
        }
        return WC_Lenco_Order_Payment::UNKNOWN === $payment->reconcile( $order_id, $reference ) ? 500 : 200;
    }

    /**
     * Covers customers who don't come back, when no webhook arrives either.
     */
    public function schedule_rechecks( int $order_id, string $reference ): void {
        $args = array( $order_id, $reference );
        if ( false !== as_next_scheduled_action( self::RECHECK_HOOK, $args ) ) {
            return;
        }
        foreach ( self::RECHECK_DELAYS as $delay ) {
            as_schedule_single_action( time() + $delay, self::RECHECK_HOOK, $args, 'lenco' );
        }
    }

    public function recheck( int $order_id, string $reference ): void {
        $order = wc_get_order( $order_id );
        if ( $order instanceof WC_Order && 'yes' === $order->get_meta( '_lenco_waiting' ) ) {
            // Version 1.2.0 was waiting for this payment.
            $order->delete_meta_data( '_lenco_waiting' );
            $order->save();
            $order->add_order_note( $this->get_old_payment_note() );
            return;
        }
        if ( $order instanceof WC_Order && ( $order->needs_payment() || $order->has_status( array( 'on-hold', 'cancelled' ) ) ) ) {
            ( new WC_Gateway_Lenco() )->get_order_payment()->reconcile( $order_id, $reference );
        }
    }

    public function handle_old_popup(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- The order key is the check.
        $order_id  = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
        $order_key = isset( $_POST['key'] ) && is_string( $_POST['key'] ) ? wc_clean( wp_unslash( $_POST['key'] ) ) : '';
        // phpcs:enable
        $this->hold_for_old_popup( $order_id, $order_key );
        // The window then asks the customer not to pay again and to contact the store.
        wp_send_json_error( array( 'canRetry' => false ) );
    }

    /**
     * Payments made in the old window can't be checked with a store key, so the merchant has to.
     */
    public function hold_for_old_popup( int $order_id, string $order_key ): bool {
        $order = wc_get_order( $order_id );
        if ( ! $order instanceof WC_Order || ! $order->key_is_valid( $order_key ) || ! $order->needs_payment() || ! $order->meta_exists( '_lenco_popup_reference' ) ) {
            return false;
        }
        $order->set_status( 'on-hold', $this->get_old_payment_note() );
        $order->save();
        return true;
    }

    private function get_old_payment_note(): string {
        return __( 'The customer may have paid this order before the plugin was updated, and it cannot be checked here. Look for the payment in your Lenco dashboard. If it was not paid, change this order to pending payment so the customer can pay.', 'lenco' );
    }

    /**
     * Lenco's payment page sends the customer here.
     */
    public function handle_return(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The reference is the check, and Lenco says what happened.
        $reference = isset( $_GET['reference'] ) && is_string( $_GET['reference'] ) ? wc_clean( wp_unslash( $_GET['reference'] ) ) : '';
        $gateway   = new WC_Gateway_Lenco();
        $payment   = $gateway->get_order_payment();
        $order_id  = $payment->find_order_id( $reference );
        if ( ! $order_id ) {
            wp_die( esc_html__( 'This payment was not found. Please contact the store.', 'lenco' ), '', array( 'response' => 404 ) );
        }

        $result = $payment->reconcile( $order_id, $reference );
        if ( WC_Lenco_Order_Payment::UNKNOWN === $result ) {
            $payment->wait_for( $order_id, $reference );
        }
        $this->redirect( $this->get_next_page( $gateway, wc_get_order( $order_id ), $result ) );
    }

    private function get_next_page( WC_Gateway_Lenco $gateway, WC_Order $order, string $result ): string {
        switch ( $result ) {
            case WC_Lenco_Order_Payment::PAID:
                return $gateway->get_success_redirect_url( $order );

            case WC_Lenco_Order_Payment::OPEN:
            case WC_Lenco_Order_Payment::UNPAID:
            case WC_Lenco_Order_Payment::NOT_FOUND:
                return $this->get_retry_page( $order, __( 'You have not completed your payment. You can try again below.', 'lenco' ) );

            case WC_Lenco_Order_Payment::FAILED:
            case WC_Lenco_Order_Payment::RETRY:
                return $this->get_retry_page( $order, __( 'Your payment failed. You can try again below.', 'lenco' ) );

            case WC_Lenco_Order_Payment::HELD:
            case WC_Lenco_Order_Payment::WAITING:
            case WC_Lenco_Order_Payment::KEY_CHANGED:
            case WC_Lenco_Order_Payment::UNKNOWN:
            default:
                return $order->get_checkout_order_received_url();
        }
    }

    private function get_retry_page( WC_Order $order, string $notice ): string {
        if ( $order->is_paid() || $order->has_status( array( 'on-hold', 'refunded' ) ) ) {
            return $order->get_checkout_order_received_url();
        }
        wc_add_notice( $notice, 'error' );
        return $order->get_checkout_payment_url();
    }

    private function redirect( string $url ): void {
        nocache_headers();
        // The merchant's own page may be on another site.
        // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
        wp_redirect( $url );
        exit;
    }
}
