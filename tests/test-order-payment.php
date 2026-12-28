<?php

class Test_Order_Payment extends Lenco_Test_Case {

    private function payment( $secret_key = self::SECRET_KEY ) {
        return new WC_Lenco_Order_Payment( new WC_Lenco_API_Client( $secret_key, true ) );
    }

    /** An order whose customer was given a payment page. */
    private function started_order( $status = 'pending', $price = '100.00' ) {
        $order = $this->create_order( $price );
        $this->reference_for( $order );
        if ( 'pending' !== $status ) {
            $order = wc_get_order( $order->get_id() );
            $order->set_status( $status );
            $order->save();
        }
        return wc_get_order( $order->get_id() );
    }

    private function reference_for( WC_Order $order ) {
        $reference = $this->payment()->new_reference( $order, $this->payment()->current_reference( $order ) );
        $this->payment()->save_key_id( $order, $reference );
        return $reference;
    }

    private function details( $reference, array $changes = array() ) {
        return $this->reply( array(
            'status' => true,
            'data'   => array_merge( array(
                'reference'        => $reference,
                'lencoReference'   => '263480001',
                'status'           => 'successful',
                'amount'           => '100.00',
                'currency'         => 'ZMW',
                'type'             => 'card',
                'reasonForFailure' => null,
            ), $changes ),
        ) );
    }

    private function reconcile( WC_Order $order, array $changes = array(), $reference = null ) {
        $reference = $reference ? $reference : $this->payment()->current_reference( $order );
        $this->fake_lenco( array( $this->details( $reference, $changes ) ) );
        return $this->payment()->reconcile( $order->get_id(), $reference );
    }

    private function status_of( WC_Order $order ) {
        return wc_get_order( $order->get_id() )->get_status();
    }

    private function notes_of( WC_Order $order ) {
        return array_map( function ( $note ) {
            return $note->content;
        }, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
    }

    private function stock_of( WC_Order $order ) {
        return wc_get_product( current( $order->get_items() )->get_product_id() )->get_stock_quantity();
    }

    // References.

    public function test_reference_is_stored_on_the_order() {
        $order = $this->create_order();
        $this->assertSame( '', $this->payment()->current_reference( $order ) );

        $first = $this->payment()->new_reference( $order, '' );
        $this->assertMatchesRegularExpression( '/^wc-' . $order->get_id() . '-[0-9a-f]{16}$/', $first );
        $this->assertSame( $first, $this->payment()->current_reference( $order ) );

        $second = $this->payment()->new_reference( $order, $first );
        $this->assertNotSame( $first, $second );
        $saved = wc_get_order( $order->get_id() );
        $this->assertSame( $second, $this->payment()->current_reference( $saved ) );
        $this->assertSame(
            array( array( 'reference' => $first, 'key_id' => '' ), array( 'reference' => $second, 'key_id' => '' ) ),
            $saved->get_meta( '_lenco_references' )
        );
    }

    public function test_two_requests_at_once_share_a_reference() {
        $order     = $this->create_order();
        $first_tab = wc_get_order( $order->get_id() );
        $other_tab = wc_get_order( $order->get_id() );

        $this->assertSame( $this->payment()->new_reference( $first_tab, '' ), $this->payment()->new_reference( $other_tab, '' ) );
    }

    public function test_first_reference_of_another_request_is_shared() {
        $order = $this->create_order();
        wc_get_order( $order->get_id() )->get_meta_data();
        $other = $this->add_reference_from_another_request( $order );

        $this->assertSame( $other, $this->payment()->new_reference( $order, '' ) );
    }

    public function test_reference_added_while_waiting_for_lenco_is_kept() {
        $order     = $this->started_order();
        $reference = $this->payment()->current_reference( $order );
        $other     = null;
        $this->fake_lenco( array( function () use ( $order, $reference, &$other ) {
            $other = $this->add_reference_from_another_request( $order );
            return $this->details( $reference, array( 'status' => 'failed' ) );
        } ) );

        $this->payment()->reconcile( $order->get_id(), $reference );

        $this->assertSame( $order->get_id(), $this->payment()->find_order_id( $other ) );
        $this->assertSame( $order->get_id(), $this->payment()->find_order_id( $reference ) );
    }

    public function test_find_order_id_needs_a_stored_reference() {
        $order     = $this->started_order();
        $reference = $this->payment()->current_reference( $order );

        $this->assertSame( $order->get_id(), $this->payment()->find_order_id( $reference ) );
        foreach ( array( '', 'nonsense', 'wc-' . $order->get_id() . '-0000000000000000', 'wc-99999999-0123456789abcdef', "$reference\n", "x$reference" ) as $unknown ) {
            $this->assertSame( 0, $this->payment()->find_order_id( $unknown ), $unknown );
        }
    }

    public function test_stored_key_id_does_not_contain_the_secret_key() {
        $saved = $this->started_order()->get_meta( '_lenco_references' );

        $this->assertSame( 12, strlen( $saved[0]['key_id'] ) );
        $this->assertStringNotContainsString( $saved[0]['key_id'], self::SECRET_KEY . hash( 'sha256', self::SECRET_KEY ) . md5( self::SECRET_KEY ) );
    }

    // Successful payments.

    public function test_successful_payment_completes_the_order() {
        $order = $this->started_order();

        $this->assertSame( WC_Lenco_Order_Payment::PAID, $this->reconcile( $order ) );

        $paid = wc_get_order( $order->get_id() );
        $this->assertSame( 'processing', $paid->get_status() );
        $this->assertSame( $this->payment()->current_reference( $paid ), $paid->get_transaction_id() );
        $this->assertSame( 9, $this->stock_of( $order ) );
    }

    public function test_underpaid_order_is_not_completed() {
        $order = $this->started_order( 'pending', '5000.00' );

        $this->assertSame( WC_Lenco_Order_Payment::HELD, $this->reconcile( $order, array( 'amount' => '1.00' ) ) );

        $this->assertSame( 'on-hold', $this->status_of( $order ) );
        $notes = implode( "\n", $this->notes_of( $order ) );
        $this->assertStringContainsString( '1.00 ZMW', $notes );
        $this->assertStringContainsString( '5000.00 ZMW', $notes );
    }

    public function test_payment_in_another_currency_holds_the_order() {
        $order = $this->started_order();

        $this->assertSame( WC_Lenco_Order_Payment::HELD, $this->reconcile( $order, array( 'currency' => 'USD' ) ) );
        $this->assertSame( 'on-hold', $this->status_of( $order ) );
    }

    public function test_held_payment_stays_held() {
        $order = $this->started_order();
        $this->reconcile( $order, array( 'amount' => '1.00' ) );
        $notes = count( $this->notes_of( $order ) );
        $order = wc_get_order( $order->get_id() );
        $order->set_total( '1.00' );
        $order->save();

        $this->assertSame( WC_Lenco_Order_Payment::HELD, $this->reconcile( $order, array( 'amount' => '1.00' ) ) );
        $this->assertSame( 'on-hold', $this->status_of( $order ) );
        $this->assertCount( $notes, $this->notes_of( $order ) );
    }

    public function test_payment_for_a_cancelled_order_holds_it() {
        $order = $this->started_order( 'cancelled' );

        $this->assertSame( WC_Lenco_Order_Payment::HELD, $this->reconcile( $order ) );
        $this->assertSame( 'on-hold', $this->status_of( $order ) );
        $this->assertStringContainsString( 'cancelled', implode( "\n", $this->notes_of( $order ) ) );
    }

    public function test_second_payment_for_a_paid_or_refunded_order_only_adds_a_note() {
        foreach ( array( 'processing', 'completed', 'refunded' ) as $status ) {
            $order = $this->started_order( $status );

            $this->assertSame( WC_Lenco_Order_Payment::HELD, $this->reconcile( $order ), $status );
            $this->assertSame( WC_Lenco_Order_Payment::HELD, $this->reconcile( $order ), $status );

            $this->assertSame( $status, $this->status_of( $order ) );
            $this->assertCount( 1, preg_grep( '/another payment/', $this->notes_of( $order ) ), $status );
        }
    }

    public function test_customer_paid_fee_does_not_hold_the_order() {
        // Lenco's amount is what the store asked for. The fee the customer paid on top is not in it.
        $order = $this->started_order();

        $this->assertSame( WC_Lenco_Order_Payment::PAID, $this->reconcile( $order, array( 'fee' => '3.50', 'bearer' => 'customer' ) ) );
    }

    public function test_amounts_match_across_formats() {
        $order = $this->started_order( 'pending', '10' );

        $this->assertSame( WC_Lenco_Order_Payment::PAID, $this->reconcile( $order, array( 'amount' => '10.00' ) ) );
    }

    public function test_late_payment_on_an_earlier_reference_completes_the_order() {
        $order = $this->started_order();
        $first = $this->payment()->current_reference( $order );
        $this->reference_for( $order );

        $this->assertSame( WC_Lenco_Order_Payment::PAID, $this->reconcile( $order, array(), $first ) );
        $this->assertSame( $first, wc_get_order( $order->get_id() )->get_transaction_id() );
    }

    public function test_reconciling_twice_completes_once() {
        $order     = $this->started_order();
        $completed = 0;
        add_action( 'woocommerce_payment_complete', function () use ( &$completed ) {
            $completed++;
        } );

        $this->assertSame( WC_Lenco_Order_Payment::PAID, $this->reconcile( $order ) );
        $this->assertSame( WC_Lenco_Order_Payment::PAID, $this->reconcile( $order ) );

        $this->assertSame( 1, $completed );
        $this->assertSame( 9, $this->stock_of( $order ) );
    }

    public function test_order_changed_by_another_request_is_reloaded() {
        $order     = $this->started_order();
        $reference = $this->payment()->current_reference( $order );
        $completed = 0;
        add_action( 'woocommerce_payment_complete', function () use ( &$completed ) {
            $completed++;
        } );
        $this->fake_lenco( array( function () use ( $order, $reference ) {
            wc_get_order( $order->get_id() )->payment_complete( $reference );
            return $this->details( $reference );
        } ) );

        $this->assertSame( WC_Lenco_Order_Payment::PAID, $this->payment()->reconcile( $order->get_id(), $reference ) );
        $this->assertSame( 1, $completed );
    }

    // Payments that aren't finished.

    public function test_payment_nobody_attempted_leaves_the_order_open() {
        $order = $this->started_order();
        $cases = array(
            array( 'status' => 'pending', 'type' => null ),
            array( 'status' => '3ds-auth-required' ),
            array( 'status' => 'otp-required' ),
            array( 'status' => 'pin-required' ),
            array( 'status' => 'billing-info-required' ),
        );

        foreach ( $cases as $changes ) {
            $this->assertSame( WC_Lenco_Order_Payment::OPEN, $this->reconcile( $order, $changes ), $changes['status'] );
            $this->assertSame( 'pending', $this->status_of( $order ) );
        }
    }

    public function test_cancelled_payment_leaves_the_order_unpaid() {
        $order = $this->started_order();

        $this->assertSame( WC_Lenco_Order_Payment::UNPAID, $this->reconcile( $order, array( 'status' => 'failed', 'type' => null ) ) );
        $this->assertSame( 'pending', $this->status_of( $order ) );
    }

    public function test_payment_being_processed_holds_the_order() {
        foreach ( array( 'pending', 'pay-offline' ) as $status ) {
            $order   = $this->started_order();
            $changes = array( 'status' => $status, 'type' => 'mobile-money' );

            $this->assertSame( WC_Lenco_Order_Payment::WAITING, $this->reconcile( $order, $changes ) );
            $notes = count( $this->notes_of( $order ) );
            $this->assertSame( WC_Lenco_Order_Payment::WAITING, $this->reconcile( $order, $changes ) );

            $this->assertSame( 'on-hold', $this->status_of( $order ) );
            $this->assertCount( $notes, $this->notes_of( $order ) );
            $this->assertSame( WC_Lenco_Order_Payment::PAID, $this->reconcile( $order ) );
            $this->assertSame( 'processing', $this->status_of( $order ) );
        }
    }

    public function test_failed_payment_adds_one_note_to_a_pending_order() {
        $order = $this->started_order();

        $this->assertSame( WC_Lenco_Order_Payment::FAILED, $this->reconcile( $order, array( 'status' => 'failed', 'reasonForFailure' => 'Insufficient <b>funds</b>' ) ) );
        $this->assertSame( WC_Lenco_Order_Payment::FAILED, $this->reconcile( $order, array( 'status' => 'failed' ) ) );

        $this->assertSame( 'pending', $this->status_of( $order ) );
        $this->assertCount( 1, preg_grep( '/Insufficient funds/', $this->notes_of( $order ) ) );
        $this->assertCount( 1, preg_grep( '/failed/i', $this->notes_of( $order ) ) );
    }

    public function test_failed_payment_releases_a_waiting_order() {
        $order = $this->started_order();
        $this->reconcile( $order, array( 'status' => 'pending' ) );

        $this->assertSame( WC_Lenco_Order_Payment::FAILED, $this->reconcile( $order, array( 'status' => 'failed' ) ) );

        $this->assertSame( 'failed', $this->status_of( $order ) );
        $this->assertTrue( wc_get_order( $order->get_id() )->needs_payment() );
    }

    public function test_failed_payment_gives_the_stock_back_on_older_woocommerce() {
        // WooCommerce does this itself only from version 11.
        remove_action( 'woocommerce_order_status_failed', 'wc_maybe_increase_stock_levels' );
        $order = $this->started_order();
        $this->reconcile( $order, array( 'status' => 'pending' ) );
        $this->assertSame( 9, $this->stock_of( $order ) );

        $this->reconcile( $order, array( 'status' => 'failed' ) );

        $this->assertSame( 'failed', $this->status_of( $order ) );
        $this->assertSame( 10, $this->stock_of( $order ) );
    }

    public function test_failed_attempt_that_can_be_retried_on_the_same_page() {
        $order   = $this->started_order();
        $changes = array( 'status' => 'failed', 'canRetry' => true );

        $this->assertSame( WC_Lenco_Order_Payment::RETRY, $this->reconcile( $order, $changes ) );
        $this->assertSame( WC_Lenco_Order_Payment::RETRY, $this->reconcile( $order, $changes ) );
        $this->assertCount( 1, preg_grep( '/failed/i', $this->notes_of( $order ) ) );
    }

    public function test_failed_payment_leaves_an_order_the_merchant_put_on_hold() {
        $order = $this->started_order( 'on-hold' );

        $this->assertSame( WC_Lenco_Order_Payment::FAILED, $this->reconcile( $order, array( 'status' => 'failed' ) ) );
        $this->assertSame( 'on-hold', $this->status_of( $order ) );
    }

    public function test_an_earlier_failure_does_not_release_a_waiting_order() {
        $order = $this->started_order();
        $first = $this->payment()->current_reference( $order );
        $this->reference_for( $order );
        $this->reconcile( $order, array( 'status' => 'pending' ) );

        $this->assertSame( WC_Lenco_Order_Payment::FAILED, $this->reconcile( $order, array( 'status' => 'failed' ), $first ) );
        $this->assertSame( 'on-hold', $this->status_of( $order ) );
    }

    public function test_failed_then_successful_on_the_same_reference_completes() {
        $order = $this->started_order();
        $this->reconcile( $order, array( 'status' => 'failed' ) );

        $this->assertSame( WC_Lenco_Order_Payment::PAID, $this->reconcile( $order ) );
        $this->assertSame( 'processing', $this->status_of( $order ) );
    }

    public function test_a_paid_order_is_never_changed_by_another_result() {
        $order  = $this->started_order();
        $second = $this->reference_for( $order );
        $this->reconcile( $order, array(), $second );
        $first = $order->get_meta( '_lenco_references' )[0]['reference'];
        $notes = count( $this->notes_of( $order ) );

        foreach ( array( 'pending', 'failed', 'otp-required', 'something-new' ) as $status ) {
            $this->reconcile( $order, array( 'status' => $status ), $first );
            $this->assertSame( 'processing', $this->status_of( $order ), $status );
        }
        $this->assertCount( $notes, $this->notes_of( $order ) );
    }

    // Lenco doesn't know, or doesn't answer.

    public function test_reference_from_another_order_is_rejected() {
        $order = $this->started_order();
        $other = $this->payment()->current_reference( $this->started_order() );

        $this->assertSame( WC_Lenco_Order_Payment::NOT_FOUND, $this->reconcile( $order, array(), $other ) );
        $this->assertCount( 0, $this->requests );
        $this->assertSame( WC_Lenco_Order_Payment::NOT_FOUND, $this->payment()->reconcile( 99999999, $other ) );
    }

    public function test_not_found_with_the_same_key_changes_nothing() {
        $order = $this->started_order();
        $this->fake_lenco( array( $this->refusal( 'not_found', 404 ) ) );

        $this->assertSame( WC_Lenco_Order_Payment::NOT_FOUND, $this->payment()->reconcile( $order->get_id(), $this->payment()->current_reference( $order ) ) );
        $this->assertSame( 'pending', $this->status_of( $order ) );
    }

    public function test_not_found_after_a_key_change_holds_the_order() {
        $order     = $this->started_order();
        $reference = $this->payment()->current_reference( $order );
        $this->fake_lenco( array_fill( 0, 3, $this->refusal( 'not_found', 404 ) ) );
        $payment = $this->payment( 'qa-test-other-key' );

        $this->assertSame( WC_Lenco_Order_Payment::KEY_CHANGED, $payment->reconcile( $order->get_id(), $reference ) );
        $this->assertSame( WC_Lenco_Order_Payment::KEY_CHANGED, $payment->reconcile( $order->get_id(), $reference ) );
        $this->assertSame( 'on-hold', $this->status_of( $order ) );
        $this->assertCount( 1, preg_grep( "/$reference/", $this->notes_of( $order ) ) );

        // The merchant checked the payment and lets the customer pay again.
        $order = wc_get_order( $order->get_id() );
        $order->set_status( 'pending' );
        $order->save();
        $this->assertSame( WC_Lenco_Order_Payment::NOT_FOUND, $payment->reconcile( $order->get_id(), $reference ) );
        $this->assertSame( 'pending', $this->status_of( $order ) );
    }

    public function test_correcting_a_wrong_key_does_not_hold_the_order() {
        $order     = $this->create_order();
        $reference = $this->payment( 'qa-test-wrong-key' )->new_reference( $order, '' );
        $this->fake_lenco( array( $this->refusal( 'not_found', 404 ) ) );

        $this->assertSame( WC_Lenco_Order_Payment::NOT_FOUND, $this->payment()->reconcile( $order->get_id(), $reference ) );
        $this->assertSame( 'pending', $this->status_of( $order ) );
    }

    public function test_payment_found_after_a_key_change_completes() {
        $order     = $this->started_order();
        $reference = $this->payment()->current_reference( $order );
        $this->fake_lenco( array( $this->refusal( 'not_found', 404 ), $this->details( $reference ) ) );
        $payment = $this->payment( 'qa-test-other-key' );

        $payment->reconcile( $order->get_id(), $reference );
        $this->assertSame( WC_Lenco_Order_Payment::PAID, $payment->reconcile( $order->get_id(), $reference ) );
        $this->assertSame( 'processing', $this->status_of( $order ) );
    }

    public function test_no_usable_answer_changes_nothing() {
        $order     = $this->started_order();
        $reference = $this->payment()->current_reference( $order );
        $replies   = array(
            new WP_Error( 'http_request_failed', 'timed out' ),
            $this->refusal( 'unauthorized', 401 ),
            $this->reply( 'not json' ),
            $this->details( $reference, array( 'status' => 'something-new' ) ),
        );
        $notes     = count( $this->notes_of( $order ) );
        $this->fake_lenco( $replies );

        foreach ( $replies as $index => $reply ) {
            $this->assertSame( WC_Lenco_Order_Payment::UNKNOWN, $this->payment()->reconcile( $order->get_id(), $reference ), "reply $index" );
        }
        $this->assertSame( 'pending', $this->status_of( $order ) );
        $this->assertCount( $notes, $this->notes_of( $order ) );
    }

    // While the store waits.

    public function test_waiting_for_an_unknown_payment_holds_only_an_unpaid_order() {
        $order     = $this->started_order();
        $reference = $this->payment()->current_reference( $order );
        $this->payment()->wait_for( $order->get_id(), $reference );
        $this->assertSame( 'on-hold', $this->status_of( $order ) );

        $paid = $this->started_order( 'completed' );
        $this->payment()->wait_for( $paid->get_id(), $this->payment()->current_reference( $paid ) );
        $this->assertSame( 'completed', $this->status_of( $paid ) );
    }

    public function test_waiting_order_is_released_when_nobody_tried_to_pay() {
        $cases = array(
            'pending' => array( 'status' => 'pending', 'type' => null ),
            'failed'  => array( 'status' => 'failed', 'type' => null ),
        );
        foreach ( $cases as $expected => $changes ) {
            $order = $this->started_order();
            $this->payment()->wait_for( $order->get_id(), $this->payment()->current_reference( $order ) );

            $this->reconcile( $order, $changes );

            $this->assertSame( $expected, $this->status_of( $order ) );
            $this->assertSame( 10, $this->stock_of( $order ) );
        }
    }
}
