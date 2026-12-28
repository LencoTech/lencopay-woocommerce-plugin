<?php

class Test_Webhook extends Lenco_Test_Case {

    private function event( $reference, $event = 'collection.successful', array $data = array() ) {
        return wp_json_encode( array( 'event' => $event, 'data' => array_merge( array( 'reference' => $reference, 'status' => 'successful' ), $data ) ) );
    }

    private function sign( $raw_body, $secret_key = self::SECRET_KEY ) {
        return hash_hmac( 'sha512', $raw_body, hash( 'sha256', $secret_key ) );
    }

    private function send( $raw_body, $signature = null ) {
        return ( new WC_Lenco_Callbacks() )->process_webhook( $raw_body, null === $signature ? $this->sign( $raw_body ) : $signature );
    }

    private function status_of( WC_Order $order ) {
        return wc_get_order( $order->get_id() )->get_status();
    }

    private function rechecks_of( WC_Order $order ) {
        return as_get_scheduled_actions( array(
            'hook'     => 'lenco_recheck_payment',
            'args'     => array( $order->get_id(), $this->reference_of( $order ) ),
            'status'   => ActionScheduler_Store::STATUS_PENDING,
            'per_page' => -1,
        ) );
    }

    public function test_missing_or_wrong_signature_returns_401() {
        $order = $this->create_started_order();
        $body  = $this->event( $this->reference_of( $order ) );
        $this->fake_lenco( array( $this->payment_is( 'successful' ) ) );

        $wrong = array( '', 'nonsense', $this->sign( $body, 'qa-test-other-key' ), $this->sign( $body . ' ' ), strtoupper( $this->sign( $body ) ) );
        foreach ( $wrong as $signature ) {
            $this->assertSame( 401, $this->send( $body, $signature ) );
        }
        $this->assertCount( 0, $this->requests );
        $this->assertSame( 'pending', $this->status_of( $order ) );
    }

    public function test_a_store_without_a_key_accepts_nothing() {
        $order = $this->create_started_order();
        $body  = $this->event( $this->reference_of( $order ) );
        $this->save_settings( array( 'test_secret_key' => '' ) );
        $this->fake_lenco( array( $this->payment_is( 'successful' ) ) );

        $this->assertSame( 401, $this->send( $body, $this->sign( $body, '' ) ) );
        $this->assertCount( 0, $this->requests );
    }

    public function test_valid_signature_completes_the_order() {
        $order = $this->create_started_order();
        $this->fake_lenco( array( $this->payment_is( 'successful' ) ) );

        $this->assertSame( 200, $this->send( $this->event( $this->reference_of( $order ) ) ) );
        $this->assertSame( 'processing', $this->status_of( $order ) );
    }

    public function test_forged_amount_in_payload_is_ignored() {
        $order = $this->create_started_order( '5000.00' );
        $this->fake_lenco( array( $this->payment_is( 'successful', array( 'amount' => '1.00' ) ) ) );

        $this->assertSame( 200, $this->send( $this->event( $this->reference_of( $order ), 'collection.successful', array( 'amount' => '5000.00' ) ) ) );
        $this->assertSame( 'on-hold', $this->status_of( $order ) );
    }

    public function test_failed_event_releases_a_waiting_order() {
        $order = $this->create_started_order();
        ( new WC_Gateway_Lenco() )->get_order_payment()->wait_for( $order->get_id(), $this->reference_of( $order ) );
        $this->fake_lenco( array( $this->payment_is( 'failed' ) ) );

        $this->assertSame( 200, $this->send( $this->event( $this->reference_of( $order ), 'collection.failed' ) ) );
        $this->assertSame( 'failed', $this->status_of( $order ) );
    }

    public function test_unrelated_event_or_unknown_reference_returns_200() {
        $order  = $this->create_started_order();
        $bodies = array(
            $this->event( $this->reference_of( $order ), 'collection.settled' ),
            $this->event( 'another-system-1' ),
            $this->event( 'wc-' . $order->get_id() . '-0000000000000000' ),
            $this->event( array( 'a' ) ),
            wp_json_encode( array( 'event' => 'collection.successful' ) ),
            wp_json_encode( array( 'event' => 'collection.successful', 'data' => 'text' ) ),
            '"text"',
            'not json',
            '',
        );
        $this->fake_lenco( array() );

        foreach ( $bodies as $body ) {
            $this->assertSame( 200, $this->send( $body ), $body );
        }
        $this->assertCount( 0, $this->requests );
    }

    public function test_unreachable_api_returns_500() {
        $order = $this->create_started_order();
        $this->fake_lenco( array( $this->reply( '', 500 ) ) );

        $this->assertSame( 500, $this->send( $this->event( $this->reference_of( $order ) ) ) );
        $this->assertSame( 'pending', $this->status_of( $order ) );
    }

    public function test_webhook_address_is_served_and_shown_in_the_settings() {
        $this->assertNotFalse( has_action( 'woocommerce_api_lenco_webhook' ) );

        $this->assertStringContainsString( WC()->api_request_url( 'lenco_webhook' ), ( new WC_Gateway_Lenco() )->generate_settings_html( array(), false ) );
    }

    public function test_rechecks_are_scheduled_once_the_customer_can_pay() {
        $refused = $this->create_order();
        $this->fake_lenco( array( $this->reply( '', 500 ) ) );
        wc_load_cart();
        ( new WC_Gateway_Lenco() )->process_payment( $refused->get_id() );
        $this->assertCount( 0, $this->rechecks_of( $refused ) );

        $order = $this->create_started_order();
        $times = array_map( function ( $action ) {
            return $action->get_schedule()->get_date()->getTimestamp() - time();
        }, array_values( $this->rechecks_of( $order ) ) );
        sort( $times );
        $this->assertCount( 3, $times );
        $this->assertEqualsWithDelta( 5 * MINUTE_IN_SECONDS, $times[0], 10 );
        $this->assertEqualsWithDelta( 30 * MINUTE_IN_SECONDS, $times[1], 10 );
        $this->assertEqualsWithDelta( DAY_IN_SECONDS, $times[2], 10 );

        // Opening the same page again adds no more.
        $this->fake_lenco( array( $this->payment_is( 'pending', array( 'type' => null ) ), $this->started() ) );
        ( new WC_Gateway_Lenco() )->process_payment( $order->get_id() );
        $this->assertCount( 3, $this->rechecks_of( $order ) );
    }

    public function test_recheck_completes_an_order_whose_browser_was_closed() {
        foreach ( array( 'pending' => 'processing', 'cancelled' => 'on-hold' ) as $status => $expected ) {
            $order = $this->create_started_order();
            $order->set_status( $status );
            $order->save();
            $this->fake_lenco( array( $this->payment_is( 'successful' ) ) );

            do_action( 'lenco_recheck_payment', $order->get_id(), $this->reference_of( $order ) );

            $this->assertSame( $expected, $this->status_of( $order ) );
        }
    }

    private function notes_of( WC_Order $order ) {
        return wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
    }

    public function test_merchant_is_told_about_a_payment_that_1_2_0_was_waiting_for() {
        $order = $this->create_order( '100.00', 'on-hold' );
        $order->update_meta_data( '_lenco_waiting', 'yes' );
        $order->save();
        $this->fake_lenco( array() );

        do_action( 'lenco_recheck_payment', $order->get_id(), 'b0a1c2d3-qa-test' );
        do_action( 'lenco_recheck_payment', $order->get_id(), 'b0a1c2d3-qa-test' );

        $this->assertSame( 'on-hold', $this->status_of( $order ) );
        $this->assertCount( 1, preg_grep( '/before the plugin was updated/', $this->notes_of( $order ) ) );
    }

    public function test_order_paid_in_a_window_open_during_the_update_is_held() {
        $order = $this->create_order();
        $this->assertFalse( ( new WC_Lenco_Callbacks() )->hold_for_old_popup( $order->get_id(), $order->get_order_key() ) );
        $order->add_meta_data( '_lenco_popup_reference', 'wc-1-qa-test' );
        $order->save();

        $this->assertFalse( ( new WC_Lenco_Callbacks() )->hold_for_old_popup( $order->get_id(), 'wrong-key' ) );
        $this->assertSame( 'pending', $this->status_of( $order ) );

        $this->assertTrue( ( new WC_Lenco_Callbacks() )->hold_for_old_popup( $order->get_id(), $order->get_order_key() ) );
        $this->assertSame( 'on-hold', $this->status_of( $order ) );
        $this->assertCount( 1, preg_grep( '/before the plugin was updated/', $this->notes_of( $order ) ) );
        $this->assertNotFalse( has_action( 'wc_ajax_lenco_confirm_payment' ) );

        $paid = $this->create_order( '100.00', 'completed' );
        $paid->add_meta_data( '_lenco_popup_reference', 'wc-1-qa-test' );
        $paid->save();
        ( new WC_Lenco_Callbacks() )->hold_for_old_popup( $paid->get_id(), $paid->get_order_key() );
        $this->assertSame( 'completed', $this->status_of( $paid ) );
    }

    public function test_recheck_does_nothing_once_order_is_paid() {
        $order = $this->create_started_order();
        $order->payment_complete( 'other-payment' );
        $this->fake_lenco( array() );

        do_action( 'lenco_recheck_payment', $order->get_id(), $this->reference_of( $order ) );
        // Left behind by version 1.2.0, which stored Lenco's payment ID.
        do_action( 'lenco_recheck_payment', $order->get_id(), 'b0a1c2d3-qa-test' );
        do_action( 'lenco_recheck_payment', 99999999, 'b0a1c2d3-qa-test' );

        $this->assertCount( 0, $this->requests );
        $this->assertSame( 'processing', $this->status_of( $order ) );
    }
}
