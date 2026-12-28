<?php

class Test_Popup_Confirmation extends Lenco_Test_Case {

    const PAYMENT_ID = 'qa-test-payment-1';

    private $requests = array();

    public function set_up() {
        parent::set_up();
        $this->requests = array();
    }

    /**
     * Fakes Lenco's reply. $reply is the collection request, a WP_Error, or a full body.
     */
    private function lenco_replies( $reply ) {
        remove_all_filters( 'pre_http_request' );
        add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( $reply ) {
            $this->requests[] = array( 'url' => $url, 'args' => $args );
            if ( is_callable( $reply ) ) {
                $reply = $reply();
            }
            if ( is_wp_error( $reply ) ) {
                return $reply;
            }
            $body = is_string( $reply ) ? $reply : wp_json_encode( array(
                'success' => true,
                'data'    => array( 'collectionRequest' => $reply ),
            ) );
            return array(
                'headers'  => array(),
                'body'     => $body,
                'response' => array( 'code' => 200, 'message' => 'OK' ),
                'cookies'  => array(),
            );
        }, 10, 3 );
    }

    private function payment( $reference, array $changes = array() ) {
        return array_merge( array(
            'id'              => self::PAYMENT_ID,
            'reference'       => $reference,
            'requestedAmount' => '100.00',
            'currency'        => 'ZMW',
            'status'          => 'successful',
            'bearer'          => 'merchant',
        ), $changes );
    }

    private function reference( WC_Order $order ) {
        return ( new WC_Gateway_Lenco() )->get_popup_data( $order )['reference'];
    }

    private function confirm( WC_Order $order, $payment_id = self::PAYMENT_ID ) {
        return ( new WC_Lenco_Popup_Payment() )->confirm( $order->get_id(), $payment_id );
    }

    private function status( WC_Order $order ) {
        return wc_get_order( $order->get_id() )->get_status();
    }

    private function notes( WC_Order $order ) {
        return implode( "\n", wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ) );
    }

    private function scheduled( WC_Order $order ) {
        return count( as_get_scheduled_actions( array(
            'hook'     => 'lenco_recheck_payment',
            'args'     => array( $order->get_id(), self::PAYMENT_ID ),
            'status'   => ActionScheduler_Store::STATUS_PENDING,
            'per_page' => 10,
        ), 'ids' ) );
    }

    public function test_matching_successful_payment_completes_the_order() {
        $order     = $this->create_order();
        $reference = $this->reference( $order );
        $this->lenco_replies( $this->payment( $reference ) );

        $this->assertSame( WC_Lenco_Popup_Payment::PAID, $this->confirm( $order ) );

        $this->assertSame( 'processing', $this->status( $order ) );
        $this->assertSame( $reference, wc_get_order( $order->get_id() )->get_transaction_id() );
        $this->assertSame( 'https://pay.sandbox.lenco.co/api/v1/widget/request/details', $this->requests[0]['url'] );
        $this->assertSame( 'Bearer ' . self::PUBLIC_KEY, $this->requests[0]['args']['headers']['Authorization'] );
        $this->assertSame( array( 'requestId' => self::PAYMENT_ID ), json_decode( $this->requests[0]['args']['body'], true ) );
    }

    public function test_amounts_match_across_formats() {
        $order = $this->create_order( '100' );
        $this->lenco_replies( $this->payment( $this->reference( $order ), array( 'requestedAmount' => 100 ) ) );

        $this->assertSame( WC_Lenco_Popup_Payment::PAID, $this->confirm( $order ) );
    }

    public function test_underpaid_order_is_not_completed() {
        $order = $this->create_order( '5000.00' );
        $this->lenco_replies( $this->payment( $this->reference( $order ), array( 'requestedAmount' => '1.00' ) ) );

        $this->assertSame( WC_Lenco_Popup_Payment::HELD, $this->confirm( $order ) );

        $this->assertSame( 'on-hold', $this->status( $order ) );
        $this->assertStringContainsString( '1.00 ZMW', $this->notes( $order ) );
        $this->assertStringContainsString( '5000.00 ZMW', $this->notes( $order ) );
    }

    public function test_another_currency_is_not_completed() {
        $order = $this->create_order();
        $order->set_currency( 'USD' );
        $order->save();
        $this->lenco_replies( $this->payment( $this->reference( $order ) ) );

        $this->assertSame( WC_Lenco_Popup_Payment::HELD, $this->confirm( $order ) );
        $this->assertSame( 'on-hold', $this->status( $order ) );
    }

    public function test_cancelled_order_is_held_and_stays_held() {
        $order     = $this->create_order();
        $reference = $this->reference( $order );
        $order     = wc_get_order( $order->get_id() );
        $order->update_status( 'cancelled' );
        $this->lenco_replies( $this->payment( $reference ) );

        $this->assertSame( WC_Lenco_Popup_Payment::HELD, $this->confirm( $order ) );
        $this->assertSame( WC_Lenco_Popup_Payment::HELD, $this->confirm( $order ) );

        $this->assertSame( 'on-hold', $this->status( $order ) );
        $this->assertSame( 1, substr_count( $this->notes( $order ), $reference ) );
    }

    public function test_second_payment_on_a_paid_order_only_adds_a_note() {
        $order  = $this->create_order();
        $first  = $this->reference( $order );
        $second = $this->reference( $order );
        $this->lenco_replies( $this->payment( $first ) );
        $this->confirm( $order );
        $this->lenco_replies( $this->payment( $second, array( 'id' => 'qa-test-payment-2' ) ) );

        $this->assertSame( WC_Lenco_Popup_Payment::HELD, $this->confirm( $order, 'qa-test-payment-2' ) );

        $this->assertSame( 'processing', $this->status( $order ) );
        $this->assertSame( $first, wc_get_order( $order->get_id() )->get_transaction_id() );
        $this->assertStringContainsString( $second, $this->notes( $order ) );
    }

    public function test_refunded_order_keeps_its_status() {
        $order     = $this->create_order();
        $reference = $this->reference( $order );
        $order     = wc_get_order( $order->get_id() );
        $order->update_status( 'refunded' );
        $this->lenco_replies( $this->payment( $reference ) );

        $this->assertSame( WC_Lenco_Popup_Payment::HELD, $this->confirm( $order ) );
        $this->assertSame( 'refunded', $this->status( $order ) );
    }

    public function test_payment_id_from_another_order_is_refused() {
        $order = $this->create_order();
        $other = $this->create_order();
        $this->reference( $order );
        $this->lenco_replies( $this->payment( $this->reference( $other ) ) );

        $this->assertSame( WC_Lenco_Popup_Payment::REFUSED, $this->confirm( $order ) );
        $this->assertSame( 'pending', $this->status( $order ) );
    }

    public function test_same_payment_cannot_pay_two_orders() {
        $order = $this->create_order();
        $other = $this->create_order();
        $this->reference( $other );
        $this->lenco_replies( $this->payment( $this->reference( $order ) ) );

        $this->assertSame( WC_Lenco_Popup_Payment::PAID, $this->confirm( $order ) );
        $this->assertSame( WC_Lenco_Popup_Payment::REFUSED, $this->confirm( $other ) );
        $this->assertSame( 'pending', $this->status( $other ) );
    }

    public function test_reply_about_another_payment_id_is_not_used() {
        $order = $this->create_order();
        $this->lenco_replies( $this->payment( $this->reference( $order ), array( 'id' => 'qa-test-other' ) ) );

        $this->assertSame( WC_Lenco_Popup_Payment::WAITING, $this->confirm( $order ) );
        $this->assertSame( 'on-hold', $this->status( $order ) );
    }

    public function test_unsuccessful_payment_leaves_the_order_payable() {
        foreach ( array( 'failed', 'cancelled', 'expired' ) as $status ) {
            $order = $this->create_order();
            $this->lenco_replies( $this->payment( $this->reference( $order ), array( 'status' => $status ) ) );

            $this->assertSame( WC_Lenco_Popup_Payment::UNPAID, $this->confirm( $order ), $status );
            $this->assertSame( 'pending', $this->status( $order ), $status );
        }
    }

    public function test_pending_payment_holds_the_order_and_is_checked_again() {
        $order = $this->create_order();
        $this->lenco_replies( $this->payment( $this->reference( $order ), array( 'status' => 'pending' ) ) );

        $this->assertSame( WC_Lenco_Popup_Payment::WAITING, $this->confirm_from_browser( $order ) );

        $this->assertSame( 'on-hold', $this->status( $order ) );
        $this->assertSame( 3, $this->scheduled( $order ) );
    }

    public function test_unusable_answers_hold_the_order() {
        $replies = array(
            'no answer'   => new WP_Error( 'http_request_failed', 'Timed out' ),
            'not json'    => '<html></html>',
            'no payment'  => '{"success":true,"data":{}}',
            'odd status'  => null,
        );
        foreach ( $replies as $name => $reply ) {
            $order     = $this->create_order();
            $reference = $this->reference( $order );
            $this->lenco_replies( null === $reply ? $this->payment( $reference, array( 'status' => 'unheard-of' ) ) : $reply );

            $this->assertSame( WC_Lenco_Popup_Payment::WAITING, $this->confirm( $order ), $name );
            $this->assertSame( 'on-hold', $this->status( $order ), $name );
        }
    }

    public function test_error_with_http_200_is_not_a_payment() {
        $order = $this->create_order();
        $body  = array(
            'success' => false,
            'message' => 'QA Test error',
            'data'    => array( 'collectionRequest' => $this->payment( $this->reference( $order ) ) ),
        );
        $this->lenco_replies( wp_json_encode( $body ) );

        $this->assertSame( WC_Lenco_Popup_Payment::WAITING, $this->confirm( $order ) );
        $this->assertFalse( wc_get_order( $order->get_id() )->is_paid() );
    }

    public function test_malformed_payment_id_makes_no_request() {
        $order = $this->create_order();
        $this->reference( $order );
        $this->lenco_replies( new WP_Error( 'unexpected', 'No request expected' ) );

        foreach ( array( '', '../details', 'a b', str_repeat( 'a', 65 ), "abc\n" ) as $payment_id ) {
            $this->assertSame( WC_Lenco_Popup_Payment::REFUSED, $this->confirm( $order, $payment_id ) );
        }
        $this->assertSame( array(), $this->requests );
        $this->assertSame( 'pending', $this->status( $order ) );
    }

    public function test_order_never_opened_in_the_popup_makes_no_request() {
        $this->lenco_replies( new WP_Error( 'unexpected', 'No request expected' ) );

        $this->assertSame( WC_Lenco_Popup_Payment::REFUSED, $this->confirm( $this->create_order() ) );
        $this->assertSame( array(), $this->requests );
    }

    public function test_order_note_says_who_paid_the_fee() {
        foreach ( array( 'merchant' => 'by the store', 'customer' => 'by the customer' ) as $bearer => $text ) {
            $order = $this->create_order();
            $this->lenco_replies( $this->payment( $this->reference( $order ), array( 'bearer' => $bearer ) ) );
            $_POST['bearer'] = 'merchant' === $bearer ? 'customer' : 'merchant';

            $this->assertSame( WC_Lenco_Popup_Payment::PAID, $this->confirm_from_browser( $order ) );
            $this->assertStringContainsString( $text, $this->notes( $order ) );
        }
        unset( $_POST['bearer'] );
    }

    public function test_missing_fee_payer_does_not_stop_a_paid_order() {
        $order   = $this->create_order();
        $payment = $this->payment( $this->reference( $order ) );
        unset( $payment['bearer'] );
        $this->lenco_replies( $payment );

        $this->assertSame( WC_Lenco_Popup_Payment::PAID, $this->confirm( $order ) );
    }

    public function test_confirming_twice_completes_once() {
        $order = $this->create_order();
        $this->lenco_replies( $this->payment( $this->reference( $order ) ) );
        $before = did_action( 'woocommerce_payment_complete' );

        $this->confirm( $order );
        $this->assertSame( WC_Lenco_Popup_Payment::PAID, $this->confirm( $order ) );

        $this->assertSame( 1, did_action( 'woocommerce_payment_complete' ) - $before );
        $this->assertSame( 9, wc_get_product( current( $order->get_items() )->get_product_id() )->get_stock_quantity() );
    }

    public function test_order_changed_by_another_request_is_reloaded() {
        $order     = $this->create_order();
        $reference = $this->reference( $order );
        $this->lenco_replies( function () use ( $order, $reference ) {
            wc_get_order( $order->get_id() )->payment_complete( $reference );
            return $this->payment( $reference );
        } );
        $before = did_action( 'woocommerce_payment_complete' );

        $this->assertSame( WC_Lenco_Popup_Payment::PAID, $this->confirm( $order ) );
        $this->assertSame( 1, did_action( 'woocommerce_payment_complete' ) - $before );
    }

    public function test_payment_held_by_another_request_is_held_once() {
        $order     = $this->create_order();
        $reference = $this->reference( $order );
        $order->set_status( 'completed' );
        $order->save();
        $this->lenco_replies( function () use ( $order, $reference ) {
            $this->add_meta_from_another_request( $order, '_lenco_held_references', array( $reference ) );
            return $this->payment( $reference );
        } );

        $this->assertSame( WC_Lenco_Popup_Payment::HELD, $this->confirm( $order ) );
        $this->assertStringNotContainsString( 'another payment', $this->notes( $order ) );
    }

    public function test_failed_payment_gives_the_stock_back_on_older_woocommerce() {
        // WooCommerce does this itself only from version 11.
        remove_action( 'woocommerce_order_status_failed', 'wc_maybe_increase_stock_levels' );
        $order     = $this->create_order();
        $reference = $this->reference( $order );
        $product   = current( $order->get_items() )->get_product_id();
        $this->lenco_replies( $this->payment( $reference, array( 'status' => 'pending' ) ) );
        $this->confirm( $order );
        $this->assertSame( 9, wc_get_product( $product )->get_stock_quantity() );

        $this->lenco_replies( $this->payment( $reference, array( 'status' => 'failed' ) ) );
        $this->confirm( $order );

        $this->assertSame( 'failed', $this->status( $order ) );
        $this->assertSame( 10, wc_get_product( $product )->get_stock_quantity() );
    }

    public function test_recheck_completes_a_late_payment() {
        $order     = $this->create_order();
        $reference = $this->reference( $order );
        $this->lenco_replies( $this->payment( $reference, array( 'status' => 'pending' ) ) );
        $this->confirm_from_browser( $order );
        $this->lenco_replies( $this->payment( $reference ) );

        do_action( 'lenco_recheck_payment', $order->get_id(), self::PAYMENT_ID );

        $this->assertSame( 'processing', $this->status( $order ) );
    }

    public function test_recheck_stops_once_paid() {
        $order     = $this->create_order();
        $reference = $this->reference( $order );
        $this->lenco_replies( $this->payment( $reference, array( 'status' => 'pending' ) ) );
        $this->confirm_from_browser( $order );
        $this->lenco_replies( $this->payment( $reference ) );

        do_action( 'lenco_recheck_payment', $order->get_id(), self::PAYMENT_ID );

        $this->assertSame( 0, $this->scheduled( $order ) );
    }

    public function test_recheck_that_is_still_waiting_schedules_no_more() {
        $order = $this->create_order();
        $this->lenco_replies( $this->payment( $this->reference( $order ), array( 'status' => 'pending' ) ) );
        $this->confirm_from_browser( $order );

        do_action( 'lenco_recheck_payment', $order->get_id(), self::PAYMENT_ID );

        $this->assertSame( 3, $this->scheduled( $order ) );
    }

    public function test_waiting_payment_that_fails_can_be_paid_again() {
        $order     = $this->create_order();
        $reference = $this->reference( $order );
        $this->lenco_replies( $this->payment( $reference, array( 'status' => 'pending' ) ) );
        $this->confirm_from_browser( $order );
        $this->lenco_replies( $this->payment( $reference, array( 'status' => 'failed' ) ) );

        do_action( 'lenco_recheck_payment', $order->get_id(), self::PAYMENT_ID );

        $this->assertTrue( wc_get_order( $order->get_id() )->needs_payment() );
    }

    public function test_order_the_merchant_put_on_hold_stays_on_hold() {
        $order     = $this->create_order();
        $reference = $this->reference( $order );
        wc_get_order( $order->get_id() )->update_status( 'on-hold' );
        $this->lenco_replies( $this->payment( $reference, array( 'status' => 'failed' ) ) );

        $this->confirm( $order );

        $this->assertSame( 'on-hold', $this->status( $order ) );
    }

    public function test_confirm_needs_the_order_key() {
        $order = $this->create_order();
        $this->lenco_replies( $this->payment( $this->reference( $order ) ) );

        foreach ( array( '', 'wc_order_wrong' ) as $key ) {
            $this->assertSame( WC_Lenco_Popup_Payment::REFUSED, $this->confirm_from_browser( $order, $key ) );
        }
        $this->assertSame( array(), $this->requests );
        $this->assertSame( 'pending', $this->status( $order ) );
    }

    public function test_browser_status_and_amount_are_ignored() {
        $order = $this->create_order( '5000.00' );
        $this->lenco_replies( $this->payment( $this->reference( $order ), array( 'requestedAmount' => '1.00', 'status' => 'failed' ) ) );
        $_POST['status'] = 'successful';
        $_POST['amount'] = '5000.00';

        $this->assertSame( WC_Lenco_Popup_Payment::UNPAID, $this->confirm_from_browser( $order ) );
        $this->assertSame( 'pending', $this->status( $order ) );
        unset( $_POST['status'], $_POST['amount'] );
    }

    public function test_the_browser_can_reach_confirmation() {
        $this->assertNotFalse( has_action( 'wc_ajax_lenco_confirm_payment', 'lenco_confirm_payment' ) );
    }

    private function confirm_from_browser( WC_Order $order, $key = null ) {
        $_POST['order_id']   = (string) $order->get_id();
        $_POST['key']        = null === $key ? $order->get_order_key() : $key;
        $_POST['payment_id'] = self::PAYMENT_ID;
        $result              = ( new WC_Lenco_Popup_Payment() )->confirm_request();
        unset( $_POST['order_id'], $_POST['key'], $_POST['payment_id'] );
        return $result;
    }
}
