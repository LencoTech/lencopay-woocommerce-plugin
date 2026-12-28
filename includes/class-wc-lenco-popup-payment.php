<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Confirms popup payments with Lenco. This is the only code that changes an order's payment state,
 * and it uses nothing from the browser except which payment to ask Lenco about.
 */
class WC_Lenco_Popup_Payment {

    const PAID    = 'paid';
    const HELD    = 'held';
    const WAITING = 'waiting';
    const UNPAID  = 'unpaid';
    const REFUSED = 'refused';

    const RECHECK_HOOK   = 'lenco_recheck_payment';
    const RECHECK_DELAYS = array( 5 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS, DAY_IN_SECONDS );

    /**
     * Handles the browser's request after the popup reports success.
     */
    public function confirm_request() {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- The order key is the check.
        $order_id   = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
        $order_key  = isset( $_POST['key'] ) ? wc_clean( wp_unslash( $_POST['key'] ) ) : '';
        $payment_id = isset( $_POST['payment_id'] ) ? wc_clean( wp_unslash( $_POST['payment_id'] ) ) : '';
        // phpcs:enable

        $order = wc_get_order( $order_id );
        if ( ! $order instanceof WC_Order || ! is_string( $order_key ) || ! $order->key_is_valid( $order_key ) || ! is_string( $payment_id ) ) {
            return self::REFUSED;
        }

        $result = $this->confirm( $order_id, $payment_id );
        if ( self::WAITING === $result ) {
            $this->schedule_rechecks( $order_id, $payment_id );
        }
        return $result;
    }

    public function recheck( $order_id, $payment_id ) {
        if ( self::WAITING !== $this->confirm( $order_id, $payment_id ) ) {
            as_unschedule_all_actions( self::RECHECK_HOOK, array( $order_id, $payment_id ) );
        }
    }

    /**
     * Asks Lenco about a payment and updates the order to match.
     */
    public function confirm( $order_id, $payment_id ) {
        if ( ! preg_match( '/^[A-Za-z0-9_-]{1,64}\z/', $payment_id ) ) {
            return self::REFUSED;
        }

        $order = wc_get_order( $order_id );
        if ( ! $order instanceof WC_Order || ! $this->get_references( $order ) ) {
            return self::REFUSED;
        }

        // Ask first, so a slow reply doesn't keep the order locked.
        $payment = $this->fetch_payment( $payment_id );

        global $wpdb;
        $lock = $wpdb->prefix . 'lenco_' . $order_id;
        if ( '1' !== $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', $lock ) ) ) {
            return self::WAITING;
        }

        try {
            return $this->apply( $this->reload_order( $order ), $payment );
        } finally {
            $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
        }
    }

    private function apply( WC_Order $order, $payment ) {
        if ( null === $payment ) {
            return $this->wait( $order );
        }
        if ( ! in_array( $payment['reference'], $this->get_references( $order ), true ) ) {
            return self::REFUSED;
        }

        switch ( $payment['status'] ) {
            case 'successful':
                return $this->accept( $order, $payment );
            case 'failed':
            case 'cancelled':
            case 'expired':
                $this->stop_waiting( $order );
                return self::UNPAID;
            case 'pending':
            default:
                return $this->wait( $order );
        }
    }

    private function accept( WC_Order $order, array $payment ) {
        $reference = $payment['reference'];
        if ( $order->get_transaction_id() === $reference ) {
            return self::PAID;
        }
        if ( in_array( $reference, $this->get_list( $order, '_lenco_held_references' ), true ) ) {
            return self::HELD;
        }

        $paid     = $payment['amount'] . ' ' . $payment['currency'];
        $expected = wc_format_decimal( $order->get_total(), 2 ) . ' ' . $order->get_currency();

        if ( $order->has_status( 'cancelled' ) ) {
            /* translators: 1: amount and currency, 2: payment reference */
            $note = __( 'Lenco received %1$s for this order after it was cancelled. Reference: %2$s. Check the stock, then process or refund it.', 'lenco' );
            return $this->hold( $order, $reference, sprintf( $note, $paid, $reference ), true );
        }
        if ( ! $order->has_status( array( 'pending', 'failed', 'on-hold' ) ) ) {
            /* translators: 1: amount and currency, 2: payment reference */
            $note = __( 'Lenco received another payment of %1$s for this order. Reference: %2$s. Check whether to refund it.', 'lenco' );
            return $this->hold( $order, $reference, sprintf( $note, $paid, $reference ), false );
        }
        if ( $paid !== $expected ) {
            /* translators: 1: amount paid, 2: order total, 3: payment reference */
            $note = __( 'Lenco received %1$s, but this order is for %2$s. Reference: %3$s. Do not send the goods before checking the payment in Lenco.', 'lenco' );
            return $this->hold( $order, $reference, sprintf( $note, $paid, $expected, $reference ), true );
        }

        $order->delete_meta_data( '_lenco_waiting' );
        if ( ! $order->payment_complete( $reference ) ) {
            return self::WAITING;
        }
        $order->add_order_note( $this->get_paid_note( $payment ) );
        return self::PAID;
    }

    private function get_paid_note( array $payment ) {
        /* translators: %s: payment reference */
        $note = sprintf( __( 'Payment confirmed with Lenco. Reference: %s.', 'lenco' ), $payment['reference'] );
        switch ( $payment['bearer'] ) {
            case 'merchant':
                return $note . ' ' . __( 'Lenco\'s fee was paid by the store.', 'lenco' );
            case 'customer':
                return $note . ' ' . __( 'Lenco\'s fee was paid by the customer.', 'lenco' );
            default:
                return $note;
        }
    }

    /**
     * Leaves a payment for the merchant to check. It is remembered so that asking again can't complete the order.
     */
    private function hold( WC_Order $order, $reference, $note, $change_status ) {
        $held   = $this->get_list( $order, '_lenco_held_references' );
        $held[] = $reference;
        $order->update_meta_data( '_lenco_held_references', $held );
        $order->delete_meta_data( '_lenco_waiting' );

        if ( $change_status && ! $order->has_status( 'on-hold' ) ) {
            $order->set_status( 'on-hold', $note );
            $order->save();
        } else {
            $order->save();
            $order->add_order_note( $note );
        }
        return self::HELD;
    }

    /**
     * Puts an unpaid order on hold so the customer isn't asked to pay twice.
     */
    private function wait( WC_Order $order ) {
        if ( $order->needs_payment() ) {
            $order->update_meta_data( '_lenco_waiting', 'yes' );
            $order->set_status( 'on-hold', __( 'Waiting for Lenco to confirm this payment.', 'lenco' ) );
            $order->save();
        }
        return self::WAITING;
    }

    /**
     * Lets the customer pay again, but only when this class put the order on hold.
     */
    private function stop_waiting( WC_Order $order ) {
        if ( 'yes' !== $order->get_meta( '_lenco_waiting' ) ) {
            return;
        }
        $order->delete_meta_data( '_lenco_waiting' );
        if ( $order->has_status( 'on-hold' ) ) {
            $order->set_status( 'failed', __( 'Lenco reports that this payment was not completed.', 'lenco' ) );
        }
        $order->save();
        // WooCommerce gives back a failed order's stock itself only from version 11.
        if ( $order->has_status( 'failed' ) ) {
            wc_maybe_increase_stock_levels( $order->get_id() );
        }
    }

    /**
     * Returns null when Lenco doesn't give a usable answer. Its errors also come back as HTTP 200.
     */
    private function fetch_payment( $payment_id ) {
        $gateway  = new WC_Gateway_Lenco();
        $response = wp_remote_post( $gateway->get_base_url() . '/api/v1/widget/request/details', array(
            'timeout' => 15,
            'headers' => array(
                'Authorization' => 'Bearer ' . $gateway->get_option( 'public_key' ),
                'Content-Type'  => 'application/json',
            ),
            'body'    => wp_json_encode( array( 'requestId' => $payment_id ) ),
        ) );
        if ( is_wp_error( $response ) ) {
            return null;
        }

        $body    = json_decode( wp_remote_retrieve_body( $response ), true );
        $payment = isset( $body['data']['collectionRequest'] ) ? $body['data']['collectionRequest'] : null;
        if ( ! is_array( $payment ) || ! isset( $body['success'] ) || true !== $body['success'] ) {
            return null;
        }
        foreach ( array( 'id', 'reference', 'requestedAmount', 'currency', 'status' ) as $field ) {
            if ( ! isset( $payment[ $field ] ) || ! is_scalar( $payment[ $field ] ) ) {
                return null;
            }
        }
        if ( $payment['id'] !== $payment_id || ! is_numeric( $payment['requestedAmount'] ) ) {
            return null;
        }

        return array(
            'reference' => (string) $payment['reference'],
            'amount'    => wc_format_decimal( $payment['requestedAmount'], 2 ),
            'currency'  => (string) $payment['currency'],
            'status'    => $payment['status'],
            'bearer'    => isset( $payment['bearer'] ) ? $payment['bearer'] : '',
        );
    }

    private function schedule_rechecks( $order_id, $payment_id ) {
        $args = array( $order_id, $payment_id );
        if ( false !== as_next_scheduled_action( self::RECHECK_HOOK, $args ) ) {
            return;
        }
        foreach ( self::RECHECK_DELAYS as $delay ) {
            as_schedule_single_action( time() + $delay, self::RECHECK_HOOK, $args, 'lenco' );
        }
    }

    /**
     * Another request may have changed the order while this one waited for Lenco or the lock.
     */
    private function reload_order( WC_Order $order ) {
        $order_id = $order->get_id();
        clean_post_cache( $order_id );
        $order->get_data_store()->clear_cached_data( array( $order_id ) );
        $order = wc_get_order( $order_id );
        // WooCommerce caches an order's meta separately, and the calls above leave it as it was.
        $order->read_meta_data( true );
        return $order;
    }

    private function get_references( WC_Order $order ) {
        return wp_list_pluck( $order->get_meta( '_lenco_popup_reference', false ), 'value' );
    }

    private function get_list( WC_Order $order, $meta_key ) {
        return array_filter( (array) $order->get_meta( $meta_key ) );
    }
}
