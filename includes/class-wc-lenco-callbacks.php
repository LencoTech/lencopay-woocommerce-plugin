<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Hears that a payment may have changed. What it is told only says which payment to ask Lenco about.
 */
class WC_Lenco_Callbacks {

    public function register(): void {
        add_action( 'woocommerce_api_lenco_return', array( $this, 'handle_return' ) );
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
