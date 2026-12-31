<?php

class Test_Return_URL extends Lenco_Test_Case {

    public function set_up() {
        parent::set_up();
        wc_load_cart();
        wc_clear_notices();
        add_filter( 'wp_redirect', array( $this, 'stop_at_redirect' ) );
    }

    public function tear_down() {
        unset( $_GET['reference'], $_GET['status'] );
        wc_clear_notices();
        parent::tear_down();
    }

    public function stop_at_redirect( $location ) {
        throw new RuntimeException( $location );
    }

    /** Returns where the customer is sent. */
    private function return_with( $reference, $status = null ) {
        $_GET['reference'] = $reference;
        if ( $status ) {
            $_GET['status'] = $status;
        }
        try {
            do_action( 'woocommerce_api_lenco_return' );
        } catch ( RuntimeException $redirect ) {
            return $redirect->getMessage();
        }
        $this->fail( 'The customer was not sent anywhere' );
    }

    private function status_of( WC_Order $order ) {
        return wc_get_order( $order->get_id() )->get_status();
    }

    public function test_unknown_reference_changes_nothing() {
        $order = $this->create_started_order();
        $this->fake_lenco( array() );

        foreach ( array( '', 'nonsense', 'wc-' . $order->get_id() . '-0000000000000000', array( 'a' ) ) as $reference ) {
            $_GET['reference'] = $reference;
            $code              = null;
            $handler           = function () use ( &$code ) {
                return function ( $message, $title, $args ) use ( &$code ) {
                    $code = $args['response'];
                    throw new RuntimeException( 'stopped' );
                };
            };
            add_filter( 'wp_die_handler', $handler, 99 );
            try {
                do_action( 'woocommerce_api_lenco_return' );
            } catch ( RuntimeException $stopped ) {
                $this->assertSame( 'stopped', $stopped->getMessage() );
            }
            remove_filter( 'wp_die_handler', $handler, 99 );
            $this->assertSame( 404, $code );
        }
        $this->assertCount( 0, $this->requests );
        $this->assertSame( 'pending', $this->status_of( $order ) );
    }

    public function test_paid_order_goes_to_the_thank_you_page() {
        $order = $this->create_started_order();
        $this->fake_lenco( array( $this->payment_is( 'successful' ) ) );

        $this->assertSame( $order->get_checkout_order_received_url(), $this->return_with( $this->reference_of( $order ) ) );
        $this->assertSame( 'processing', $this->status_of( $order ) );
    }

    public function test_paid_order_goes_to_the_merchants_own_page() {
        $this->save_settings( array( 'success_url' => 'https://example.com/thanks' ) );
        $order = $this->create_started_order();
        $this->fake_lenco( array( $this->payment_is( 'successful' ) ) );
        $this->assertSame( 'https://example.com/thanks', $this->return_with( $this->reference_of( $order ) ) );

        // An unfinished payment is not a success.
        $order = $this->create_started_order();
        $this->fake_lenco( array( $this->payment_is( 'pending' ) ) );
        $this->assertSame( $order->get_checkout_order_received_url(), $this->return_with( $this->reference_of( $order ) ) );
    }

    public function test_status_in_the_url_is_ignored() {
        $order = $this->create_started_order();
        $this->fake_lenco( array( $this->payment_is( 'failed' ) ) );

        $this->assertSame( $order->get_checkout_payment_url(), $this->return_with( $this->reference_of( $order ), 'successful' ) );
        $this->assertSame( 'pending', $this->status_of( $order ) );
    }

    public function test_payment_to_check_goes_to_the_thank_you_page() {
        $results = array(
            'held'        => $this->payment_is( 'successful', array( 'amount' => '1.00' ) ),
            'waiting'     => $this->payment_is( 'pay-offline', array( 'type' => 'mobile-money' ) ),
            'unknown'     => $this->reply( '', 500 ),
            'key changed' => $this->refusal( 'not_found', 404 ),
        );
        foreach ( $results as $name => $reply ) {
            $order = $this->create_started_order();
            if ( 'key changed' === $name ) {
                $this->save_settings( array( 'test_secret_key' => 'qa-test-other-key' ) );
            }
            $this->fake_lenco( array( $reply ) );

            $this->assertSame( $order->get_checkout_order_received_url(), $this->return_with( $this->reference_of( $order ) ), $name );
            $this->assertSame( 'on-hold', $this->status_of( $order ), $name );
        }
    }

    public function test_unfinished_payment_goes_back_to_the_order_pay_page() {
        $results = array(
            'open'      => $this->payment_is( 'pending', array( 'type' => null ) ),
            'unpaid'    => $this->payment_is( 'failed', array( 'type' => null ) ),
            'failed'    => $this->payment_is( 'failed' ),
            'retry'     => $this->payment_is( 'failed', array( 'canRetry' => true ) ),
            'not found' => $this->refusal( 'not_found', 404 ),
        );
        foreach ( $results as $name => $reply ) {
            $order = $this->create_started_order();
            wc_clear_notices();
            $this->fake_lenco( array( $reply ) );

            $this->assertSame( $order->get_checkout_payment_url(), $this->return_with( $this->reference_of( $order ) ), $name );
            $this->assertSame( 'pending', $this->status_of( $order ), $name );
            $this->assertSame( 1, wc_notice_count( 'error' ), $name );
        }
    }

    public function test_old_failed_payment_of_a_paid_order_goes_to_the_thank_you_page() {
        $order = $this->create_started_order();
        $order->set_status( 'completed' );
        $order->save();
        $this->fake_lenco( array( $this->payment_is( 'failed' ) ) );

        $this->assertSame( $order->get_checkout_order_received_url(), $this->return_with( $this->reference_of( $order ) ) );
        $this->assertSame( 0, wc_notice_count( 'error' ) );
    }
}
