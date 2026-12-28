<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Links orders to their Lenco payments. This is the only code that changes an order's payment state,
 * and it always asks Lenco first.
 */
class WC_Lenco_Order_Payment {

    /** Paid in full. */
    const PAID = 'paid';
    /** Lenco has a payment that the merchant must check. */
    const HELD = 'held';
    /** The customer has tried to pay and the result isn't known yet. */
    const WAITING = 'waiting';
    /** The customer can continue on the same payment page. */
    const OPEN = 'open';
    /** Cancelled before the customer tried to pay. */
    const UNPAID = 'unpaid';
    const FAILED = 'failed';
    /** Failed, but the customer can try again on the same payment page. */
    const RETRY = 'retry';
    const NOT_FOUND = 'not_found';
    /** Lenco doesn't show this payment to the current key, but may have shown it to the one that started it. */
    const KEY_CHANGED = 'key_changed';
    const UNKNOWN = 'unknown';

    /** Every payment started for an order, oldest first, so a late payment on an earlier one still matches. */
    const REFERENCES_META = '_lenco_references';
    /** The payment that this class put the order on hold for. */
    const WAITING_META = '_lenco_waiting';

    private $client;

    public function __construct( WC_Lenco_API_Client $client ) {
        $this->client = $client;
    }

    public function current_reference( WC_Order $order ): string {
        $entries = $this->get_entries( $order );
        return $entries ? end( $entries )['reference'] : '';
    }

    /**
     * Replaces the given reference, or creates the first if it is ''. Returns '' if the order is busy. If another request
     * has already replaced it, returns that one instead, so a customer with two tabs can't pay twice.
     */
    public function new_reference( WC_Order $order, string $seen ): string {
        $reference = $this->change( $order->get_id(), function ( WC_Order $saved ) use ( $seen ) {
            $current = $this->current_reference( $saved );
            if ( $current !== $seen ) {
                return $current;
            }
            $reference = 'wc-' . $saved->get_id() . '-' . bin2hex( random_bytes( 8 ) );
            $entries   = $this->get_entries( $saved );
            $entries[] = array( 'reference' => $reference, 'key_id' => '' );
            $saved->update_meta_data( self::REFERENCES_META, $entries );
            $saved->save();
            return $reference;
        } );
        $order->read_meta_data( true );
        return (string) $reference;
    }

    /**
     * Call this once Lenco gives a payment page. Until then nobody can pay, so a wrong key that is corrected
     * doesn't hold the order. Returns false if the order is busy.
     */
    public function save_key_id( WC_Order $order, string $reference ): bool {
        $is_saved = $this->change( $order->get_id(), function ( WC_Order $saved ) use ( $reference ) {
            $this->update_entry( $saved, $reference, array( 'key_id' => $this->client->get_key_id() ) );
            $saved->save();
            return true;
        } );
        $order->read_meta_data( true );
        return true === $is_saved;
    }

    /**
     * Whether the customer was ever given this payment's page.
     */
    public function can_be_paid( WC_Order $order, string $reference ): bool {
        $entry = $this->get_entry( $order, $reference );
        return null !== $entry && '' !== $entry['key_id'];
    }

    public function count_references( WC_Order $order ): int {
        return count( $this->get_entries( $order ) );
    }

    public function find_order_id( string $reference ): int {
        if ( ! preg_match( '/^wc-(\d+)-[0-9a-f]{16}\z/', $reference, $matches ) ) {
            return 0;
        }
        $order = wc_get_order( (int) $matches[1] );
        return $order instanceof WC_Order && $this->get_entry( $order, $reference ) ? $order->get_id() : 0;
    }

    /**
     * Asks Lenco about a payment, updates its order to match and returns one of the results above.
     */
    public function reconcile( int $order_id, string $reference ): string {
        if ( ! $order_id || $this->find_order_id( $reference ) !== $order_id ) {
            return self::NOT_FOUND;
        }

        // Ask first, so a slow reply doesn't keep the order locked.
        $payment = $this->client->get_payment( $reference );
        $result  = $this->change( $order_id, function ( WC_Order $order ) use ( $reference, $payment ) {
            return $this->apply( $order, $reference, $payment );
        } );
        return null === $result ? self::UNKNOWN : $result;
    }

    /**
     * Puts an unpaid order on hold until Lenco can say what happened, so the customer isn't asked to pay twice.
     */
    public function wait_for( int $order_id, string $reference ): void {
        $this->change( $order_id, function ( WC_Order $order ) use ( $reference ) {
            $this->start_waiting( $order, $reference );
        } );
    }

    /**
     * @param array|WP_Error $payment
     */
    private function apply( WC_Order $order, string $reference, $payment ): string {
        if ( is_wp_error( $payment ) ) {
            return WC_Lenco_API_Client::NOT_FOUND === $payment->get_error_code() ? $this->not_found( $order, $reference ) : self::UNKNOWN;
        }

        $was_attempted = ! empty( $payment['type'] );
        switch ( $payment['status'] ) {
            case 'successful':
                return $this->accept( $order, $payment );

            case 'pending':
            case 'pay-offline':
                if ( ! $was_attempted ) {
                    return $this->open( $order, $reference );
                }
                $this->start_waiting( $order, $reference );
                return self::WAITING;

            case '3ds-auth-required':
            case 'otp-required':
            case 'pin-required':
            case 'billing-info-required':
                return $this->open( $order, $reference );

            case 'failed':
                if ( ! $was_attempted ) {
                    $this->stop_waiting( $order, $reference, 'failed', __( 'The customer cancelled this payment before paying.', 'lenco' ) );
                    return self::UNPAID;
                }
                $this->fail( $order, $payment );
                return ! empty( $payment['canRetry'] ) ? self::RETRY : self::FAILED;

            default:
                wc_get_logger()->error(
                    sprintf( 'Payment %1$s: unknown status %2$s', $reference, sanitize_key( $payment['status'] ) ),
                    array( 'source' => 'lenco' )
                );
                return self::UNKNOWN;
        }
    }

    private function accept( WC_Order $order, array $payment ): string {
        $reference = $payment['reference'];
        if ( $order->get_transaction_id() === $reference ) {
            return self::PAID;
        }
        if ( ! empty( $this->get_entry( $order, $reference )['held'] ) ) {
            return self::HELD;
        }

        $paid     = wc_format_decimal( $payment['amount'], 2 ) . ' ' . $payment['currency'];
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

        $order->delete_meta_data( self::WAITING_META );
        if ( ! $order->payment_complete( $reference ) ) {
            return self::UNKNOWN;
        }
        /* translators: %s: payment reference */
        $order->add_order_note( sprintf( __( 'Payment confirmed with Lenco. Reference: %s.', 'lenco' ), $reference ) );
        return self::PAID;
    }

    /**
     * Leaves a payment for the merchant to check. It is remembered so that asking again can't complete the order.
     */
    private function hold( WC_Order $order, string $reference, string $note, bool $change_status ): string {
        $this->update_entry( $order, $reference, array( 'held' => true ) );
        $order->delete_meta_data( self::WAITING_META );

        if ( $change_status && ! $order->has_status( 'on-hold' ) ) {
            $order->set_status( 'on-hold', $note );
            $order->save();
        } else {
            $order->save();
            $order->add_order_note( $note );
        }
        return self::HELD;
    }

    private function open( WC_Order $order, string $reference ): string {
        $this->stop_waiting( $order, $reference, 'pending', __( 'The customer has not paid yet.', 'lenco' ) );
        return self::OPEN;
    }

    private function fail( WC_Order $order, array $payment ): void {
        $reference = $payment['reference'];
        /* translators: %s: payment reference */
        $note = sprintf( __( 'A Lenco payment failed. Reference: %s.', 'lenco' ), $reference );
        if ( isset( $payment['reasonForFailure'] ) && is_string( $payment['reasonForFailure'] ) ) {
            $note .= ' ' . sanitize_text_field( $payment['reasonForFailure'] );
        }

        if ( $this->stop_waiting( $order, $reference, 'failed', $note ) ) {
            return;
        }
        // The payment page lets the customer try again, so this can be asked many times.
        if ( $order->needs_payment() && empty( $this->get_entry( $order, $reference )['failed'] ) ) {
            $this->update_entry( $order, $reference, array( 'failed' => true ) );
            $order->save();
            $order->add_order_note( $note );
        }
    }

    private function not_found( WC_Order $order, string $reference ): string {
        $entry = $this->get_entry( $order, $reference );
        if ( '' === $entry['key_id'] || $entry['key_id'] === $this->client->get_key_id() ) {
            return self::NOT_FOUND;
        }
        if ( ! $order->needs_payment() ) {
            return self::KEY_CHANGED;
        }
        if ( ! empty( $entry['key_changed'] ) ) {
            // The merchant has seen the note and made the order payable again.
            return self::NOT_FOUND;
        }

        $this->update_entry( $order, $reference, array( 'key_changed' => true ) );
        /* translators: %s: payment reference */
        $note = __( 'The Lenco store key has changed since this payment was started, so the payment cannot be checked here. Look for reference %s in your Lenco dashboard. If it was not paid, change this order to pending payment so the customer can pay.', 'lenco' );
        $order->set_status( 'on-hold', sprintf( $note, $reference ) );
        $order->save();
        return self::KEY_CHANGED;
    }

    private function start_waiting( WC_Order $order, string $reference ): void {
        if ( ! $order->needs_payment() ) {
            return;
        }
        $order->update_meta_data( self::WAITING_META, $reference );
        /* translators: %s: payment reference */
        $order->set_status( 'on-hold', sprintf( __( 'Waiting for Lenco to confirm payment %s.', 'lenco' ), $reference ) );
        $order->save();
    }

    /**
     * Lets the customer pay again, but only if the order was put on hold for this payment.
     */
    private function stop_waiting( WC_Order $order, string $reference, string $status, string $note ): bool {
        if ( $order->get_meta( self::WAITING_META ) !== $reference ) {
            return false;
        }
        $order->delete_meta_data( self::WAITING_META );
        $was_on_hold = $order->has_status( 'on-hold' );
        if ( $was_on_hold ) {
            $order->set_status( $status, $note );
        }
        $order->save();
        // WooCommerce gives back a failed order's stock itself only from version 11.
        if ( $was_on_hold && 'failed' === $status ) {
            wc_maybe_increase_stock_levels( $order->get_id() );
        }
        return $was_on_hold;
    }

    private function get_entries( WC_Order $order ): array {
        $entries = $order->get_meta( self::REFERENCES_META );
        return is_array( $entries ) ? $entries : array();
    }

    private function get_entry( WC_Order $order, string $reference ): ?array {
        foreach ( $this->get_entries( $order ) as $entry ) {
            if ( $entry['reference'] === $reference ) {
                return $entry;
            }
        }
        return null;
    }

    private function update_entry( WC_Order $order, string $reference, array $changes ): void {
        $entries = array_map( function ( array $entry ) use ( $reference, $changes ) {
            return $entry['reference'] === $reference ? array_merge( $entry, $changes ) : $entry;
        }, $this->get_entries( $order ) );
        $order->update_meta_data( self::REFERENCES_META, $entries );
    }

    /**
     * Runs one change at a time on a fresh copy of the order, as the return page, webhook and re-checks can arrive
     * together. Returns null if the order is busy or gone.
     */
    private function change( int $order_id, callable $callback ) {
        global $wpdb;
        $lock = $wpdb->prefix . 'lenco_' . $order_id;
        if ( '1' !== $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', $lock ) ) ) {
            return null;
        }

        try {
            clean_post_cache( $order_id );
            WC_Data_Store::load( 'order' )->clear_cached_data( array( $order_id ) );
            $order = wc_get_order( $order_id );
            if ( ! $order instanceof WC_Order ) {
                return null;
            }
            // WooCommerce caches an order's meta separately, and the calls above leave it as it was.
            $order->read_meta_data( true );
            return $callback( $order );
        } finally {
            $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
        }
    }
}
