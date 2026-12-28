<?php

class Test_Process_Payment extends Lenco_Test_Case {

    const PAGE = 'https://pay.sandbox.lenco.co/hosted/qa-test';

    public function set_up() {
        parent::set_up();
        wc_load_cart();
        wc_clear_notices();
    }

    public function tear_down() {
        WC()->cart->empty_cart();
        wc_clear_notices();
        parent::tear_down();
    }

    private function pay( WC_Order $order ) {
        return ( new WC_Gateway_Lenco() )->process_payment( $order->get_id() );
    }

    private function notices() {
        return implode( "\n", wp_list_pluck( wc_get_notices( 'error' ), 'notice' ) );
    }

    private function status_of( WC_Order $order ) {
        return wc_get_order( $order->get_id() )->get_status();
    }

    public function test_redirects_to_the_lenco_payment_page() {
        $order = $this->create_order();
        $this->fake_lenco( array( $this->started() ) );

        $result = $this->pay( $order );

        $this->assertSame( array( 'result' => 'success', 'redirect' => self::PAGE ), $result );
        $this->assertSame( 'pending', $this->status_of( $order ) );
        $this->assertCount( 1, $this->requests );
        $this->assertSame( $this->reference_of( $order ), $this->requests[0]['body']['reference'] );
    }

    public function test_key_id_is_saved_before_redirecting() {
        $order = $this->create_started_order();
        $this->assertSame( 12, strlen( $order->get_meta( '_lenco_references' )[0]['key_id'] ) );

        $refused = $this->create_order();
        $this->fake_lenco( array( $this->refusal( 'unauthorized', 401 ) ) );
        $this->pay( $refused );
        $this->assertSame( '', wc_get_order( $refused->get_id() )->get_meta( '_lenco_references' )[0]['key_id'] );
    }

    public function test_payload_comes_from_the_order() {
        update_option( 'blogname', 'QA Test &amp; Sons' );
        update_option( 'woocommerce_default_country', 'ZM' );
        $this->save_settings( array( 'channels' => array( 'card' ) ) );
        $order  = $this->create_order( '100.00' );
        $coupon = new WC_Coupon();
        $coupon->set_code( 'qa-test' );
        $coupon->set_discount_type( 'fixed_cart' );
        $coupon->set_amount( 10 );
        $coupon->save();
        $order->apply_coupon( 'qa-test' );
        $shipping = new WC_Order_Item_Shipping();
        $shipping->set_total( '25.50' );
        $order->add_item( $shipping );
        $order->calculate_totals( false );
        $order->set_cart_tax( '16.00' );
        $order->set_total( '131.50' );
        $order->set_address( array(
            'first_name' => 'QA',
            'last_name'  => 'Test',
            'phone'      => '0970000000',
            'email'      => 'qa-test@example.com',
            'address_1'  => '1 Test Road',
            'address_2'  => 'Flat 2',
            'city'       => 'Lusaka',
            'state'      => 'ZM-09',
            'country'    => 'ZM',
            'postcode'   => '10101',
        ) );
        $order->save();
        $this->fake_lenco( array( $this->started() ) );

        $this->pay( $order );

        $sent = $this->requests[0]['body'];
        $this->assertSame( '131.50', $sent['amount'] );
        $this->assertSame( 'ZMW', $sent['currency'] );
        $this->assertSame( WC()->api_request_url( 'lenco_return' ), $sent['callbackUrl'] );
        $this->assertSame( array( 'card' ), $sent['channels'] );
        $this->assertSame( array( 'email' => 'qa-test@example.com', 'firstName' => 'QA', 'lastName' => 'Test', 'phone' => '0970000000' ), $sent['customer'] );
        $this->assertSame( array( 'streetAddress' => '1 Test Road, Flat 2', 'city' => 'Lusaka', 'state' => 'ZM-09', 'country' => 'ZM', 'postalCode' => '10101' ), $sent['billing'] );
        $this->assertSame( array( 'url' => home_url( '/' ), 'name' => 'QA Test & Sons', 'country' => 'ZM' ), $sent['store'] );
        $this->assertSame(
            array( 'platform' => 'woocommerce', 'platformVersion' => WC()->version, 'plugin' => lenco_plugin_version(), 'wordpress' => get_bloginfo( 'version' ), 'php' => PHP_VERSION ),
            $sent['software']
        );
        $this->assertSame(
            array(
                'id'        => (string) $order->get_id(),
                'number'    => (string) $order->get_order_number(),
                'itemCount' => 1,
                'subtotal'  => '100.00',
                'discount'  => '10.00',
                'tax'       => '16.00',
                'shipping'  => '25.50',
                'total'     => '131.50',
            ),
            $sent['order']
        );
        $this->assertSame( array( 'type' => 'classic', 'isGuest' => true, 'isMobile' => false, 'attempt' => 1 ), $sent['checkout'] );
    }

    public function test_payload_uses_the_order_currency() {
        $order = $this->create_order();
        $order->set_currency( 'USD' );
        $order->save();
        $this->fake_lenco( array( $this->started() ) );

        $this->pay( $order );

        $this->assertSame( 'USD', $this->requests[0]['body']['currency'] );
    }

    public function test_no_selected_channels_means_all_of_them() {
        $this->save_settings( array( 'channels' => '' ) );
        $this->create_started_order();

        $this->assertArrayNotHasKey( 'channels', $this->requests[0]['body'] );
    }

    public function test_payload_leaves_out_private_details() {
        $order = $this->create_order();
        $order->set_customer_note( 'QA Test private note' );
        $order->save();
        $this->fake_lenco( array( $this->started() ) );

        $this->pay( $order );

        $sent = $this->requests[0]['args']['body'];
        foreach ( array( self::SECRET_KEY, $order->get_order_key(), 'private note', 'QA Test product' ) as $private ) {
            $this->assertStringNotContainsString( $private, $sent );
        }
    }

    public function test_open_payment_is_reused() {
        $earlier = array(
            'open'      => $this->payment_is( 'pending', array( 'type' => null ) ),
            'not found' => $this->refusal( 'not_found', 404 ),
        );
        foreach ( $earlier as $name => $reply ) {
            $order     = $this->create_started_order();
            $reference = $this->reference_of( $order );
            $this->fake_lenco( array( $reply, $this->started() ) );

            $this->assertSame( self::PAGE, $this->pay( $order )['redirect'], $name );
            $this->assertSame( $reference, $this->requests[1]['body']['reference'], $name );
        }
    }

    public function test_new_reference_after_a_failed_or_cancelled_payment() {
        foreach ( array( 'card', null ) as $type ) {
            $order     = $this->create_started_order();
            $reference = $this->reference_of( $order );
            $this->fake_lenco( array( $this->payment_is( 'failed', array( 'type' => $type ) ), $this->started() ) );

            $this->assertSame( 'success', $this->pay( $order )['result'] );
            $this->assertNotSame( $reference, $this->requests[1]['body']['reference'] );
            $this->assertSame( 2, $this->requests[1]['body']['checkout']['attempt'] );
        }
    }

    public function test_page_that_still_takes_payment_after_a_failed_attempt_is_reused() {
        // A new page would leave the customer with two that can both be paid.
        $order     = $this->create_started_order();
        $reference = $this->reference_of( $order );
        $this->fake_lenco( array( $this->payment_is( 'failed', array( 'canRetry' => true ) ), $this->started() ) );

        $this->assertSame( self::PAGE, $this->pay( $order )['redirect'] );
        $this->assertSame( $reference, $this->requests[1]['body']['reference'] );
    }

    public function test_two_tabs_that_retry_a_failed_payment_share_the_new_one() {
        $order = $this->create_started_order();
        $other = null;
        $this->fake_lenco( array( function ( $request ) use ( $order, &$other ) {
            $other = $this->add_reference_from_another_request( $order );
            return $this->payment_is( 'failed' )( $request );
        }, $this->started() ) );

        $this->pay( $order );

        $this->assertSame( $other, $this->requests[1]['body']['reference'] );
    }

    public function test_new_reference_when_lenco_says_reference_in_use() {
        $order     = $this->create_started_order();
        $reference = $this->reference_of( $order );
        $in_use    = $this->refusal( 'reference_in_use', 409 );
        $open      = $this->payment_is( 'pending', array( 'type' => null ) );
        $this->fake_lenco( array( $open, $in_use, $this->started() ) );
        $this->assertSame( self::PAGE, $this->pay( $order )['redirect'] );
        $this->assertNotSame( $reference, $this->requests[2]['body']['reference'] );

        $this->fake_lenco( array( $open, $in_use, $in_use, $this->started() ) );
        $this->assertSame( 'failure', $this->pay( $order )['result'] );
        $this->assertCount( 3, $this->requests );
    }

    public function test_paid_order_goes_to_the_thank_you_page() {
        $order = $this->create_started_order();
        $this->fake_lenco( array( $this->payment_is( 'successful' ) ) );

        $this->assertSame( array( 'result' => 'success', 'redirect' => $order->get_checkout_order_received_url() ), $this->pay( $order ) );
        $this->assertSame( 'processing', $this->status_of( $order ) );
        $this->assertCount( 1, $this->requests );
    }

    public function test_waiting_payment_does_not_start_another() {
        $results = array(
            'waiting'     => $this->payment_is( 'pending' ),
            'held'        => $this->payment_is( 'successful', array( 'amount' => '1.00' ) ),
            'key changed' => $this->refusal( 'not_found', 404 ),
        );
        foreach ( $results as $name => $reply ) {
            $this->save_settings();
            $order = $this->create_started_order();
            if ( 'key changed' === $name ) {
                $this->save_settings( array( 'test_secret_key' => 'qa-test-other-key' ) );
            }
            $this->fake_lenco( array( $reply ) );

            $this->assertSame( $order->get_checkout_order_received_url(), $this->pay( $order )['redirect'], $name );
            $this->assertCount( 1, $this->requests, $name );
            $this->assertSame( 'on-hold', $this->status_of( $order ), $name );

            $text = apply_filters( 'woocommerce_thankyou_order_received_text', 'Thank you.', wc_get_order( $order->get_id() ) );
            $this->assertStringContainsString( 'do not pay again', $text, $name );
        }
    }

    public function test_thank_you_text_is_only_changed_for_lenco_orders_on_hold() {
        $paid  = $this->create_order( '100.00', 'processing' );
        $other = $this->create_order( '100.00', 'on-hold' );
        $other->set_payment_method( 'bacs' );

        foreach ( array( $paid, $other, false ) as $order ) {
            $this->assertSame( 'Thank you.', apply_filters( 'woocommerce_thankyou_order_received_text', 'Thank you.', $order ) );
        }
    }

    public function test_unknown_earlier_payment_does_not_start_another() {
        $order = $this->create_started_order();
        $this->fake_lenco( array( $this->reply( '', 500 ), $this->started() ) );

        $this->assertSame( 'failure', $this->pay( $order )['result'] );
        $this->assertCount( 1, $this->requests );
        $this->assertSame( 'pending', $this->status_of( $order ) );
        $this->assertStringContainsString( 'checking your earlier payment', $this->notices() );
    }

    public function test_held_order_that_the_merchant_reopens_can_be_paid() {
        $order = $this->create_started_order();
        $this->fake_lenco( array( $this->payment_is( 'successful', array( 'amount' => '1.00' ) ) ) );
        $this->pay( $order );
        $order = wc_get_order( $order->get_id() );
        $order->set_status( 'pending' );
        $order->save();
        $reference = $this->reference_of( $order );
        $this->fake_lenco( array( $this->payment_is( 'successful', array( 'amount' => '1.00' ) ), $this->started() ) );

        $this->assertSame( self::PAGE, $this->pay( $order )['redirect'] );
        $this->assertNotSame( $reference, $this->requests[1]['body']['reference'] );
    }

    public function test_unreachable_lenco_keeps_the_order_and_cart() {
        $order = $this->create_order();
        WC()->cart->add_to_cart( current( $order->get_items() )->get_product_id() );
        $this->fake_lenco( array( new WP_Error( 'http_request_failed', 'timed out' ), $this->started() ) );

        $this->assertSame( 'failure', $this->pay( $order )['result'] );
        $this->assertNotSame( '', $this->notices() );
        $this->assertSame( 'pending', $this->status_of( $order ) );
        $this->assertSame( 1, WC()->cart->get_cart_contents_count() );
        $this->assertTrue( ( new WC_Gateway_Lenco() )->is_available() );

        // Nobody was given that payment's page, so it is simply started again.
        $this->assertSame( self::PAGE, $this->pay( $order )['redirect'] );
        $this->assertSame( $this->requests[0]['body']['reference'], $this->requests[1]['body']['reference'] );
    }

    public function test_order_without_an_email_asks_for_one() {
        $order = $this->create_order();
        $order->set_billing_email( '' );
        $order->save();
        $this->fake_lenco( array( $this->started() ) );

        $this->assertSame( 'failure', $this->pay( $order )['result'] );
        $this->assertStringContainsString( 'email', $this->notices() );
        $this->assertCount( 0, $this->requests );
    }

    public function test_refused_details_are_explained_to_the_merchant() {
        $order = $this->create_order();
        $this->fake_lenco( array( $this->refusal( 'invalid_request', 400, 'customer.email is not valid' ) ) );

        $this->assertSame( 'failure', $this->pay( $order )['result'] );

        $notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
        $this->assertCount( 1, preg_grep( '/customer\.email is not valid/', $notes ) );
        $this->assertStringNotContainsString( 'customer.email', $this->notices() );
    }

    private function assert_hidden_because( $message ) {
        $this->assertFalse( ( new WC_Gateway_Lenco() )->is_available() );
        $this->assertStringContainsString( $message, ( new WC_Gateway_Lenco() )->get_configuration_error() );
    }

    private function refuse_with( $error_code, $http_code, $message ) {
        $this->fake_lenco( array( $this->refusal( $error_code, $http_code, $message ) ) );
        $this->assertSame( 'failure', $this->pay( $this->create_order() )['result'] );
        $this->assertStringNotContainsString( $message, $this->notices() );
        $this->assert_hidden_because( $message );
    }

    private function seconds_until_tried_again() {
        return (int) get_option( '_transient_timeout_lenco_refusal' ) - time();
    }

    public function test_not_enabled_hides_lenco() {
        $this->refuse_with( 'store_checkout_not_enabled', 403, 'This is an API key.' );
        $this->assertEqualsWithDelta( 5 * MINUTE_IN_SECONDS, $this->seconds_until_tried_again(), 5 );

        $gateway = new WC_Gateway_Lenco();
        $gateway->set_post_data( array( 'woocommerce_lenco_environment' => 'sandbox', 'woocommerce_lenco_test_secret_key' => self::SECRET_KEY ) );
        $gateway->process_admin_options();
        $this->assertSame( '', ( new WC_Gateway_Lenco() )->get_configuration_error() );
    }

    public function test_an_invalid_key_hides_lenco_until_it_is_changed() {
        $this->refuse_with( 'unauthorized', 401, 'The store key is not valid' );
        $this->assertEqualsWithDelta( 5 * MINUTE_IN_SECONDS, $this->seconds_until_tried_again(), 5 );

        $this->save_settings( array( 'test_secret_key' => 'qa-test-other-key' ) );
        $this->assertTrue( ( new WC_Gateway_Lenco() )->is_available() );
    }

    public function test_blocked_version_hides_lenco() {
        $this->refuse_with( 'plugin_version_unsupported', 426, 'Update the plugin.' );
        $this->assertEqualsWithDelta( HOUR_IN_SECONDS, $this->seconds_until_tried_again(), 5 );

        // What an update leaves behind: the refusal was for another version.
        set_transient( 'lenco_refusal', array_merge( get_transient( 'lenco_refusal' ), array( 'version' => '0.0.1' ) ) );
        $this->assertTrue( ( new WC_Gateway_Lenco() )->is_available() );
    }
}
