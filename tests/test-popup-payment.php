<?php

class Test_Popup_Payment extends Lenco_Test_Case {

    public function tear_down() {
        wp_dequeue_script( 'lenco-popup' );
        wp_deregister_script( 'lenco-popup' );
        wp_dequeue_script( 'lenco-inline' );
        wp_deregister_script( 'lenco-inline' );
        parent::tear_down();
    }

    public function test_process_payment_goes_to_the_order_pay_page() {
        $order = $this->create_order();
        wc_load_cart();
        WC()->cart->add_to_cart( current( $order->get_items() )->get_product_id() );

        $result = ( new WC_Gateway_Lenco() )->process_payment( $order->get_id() );

        $this->assertSame( 'success', $result['result'] );
        $this->assertSame( $order->get_checkout_payment_url( true ), $result['redirect'] );
        $this->assertSame( 'pending', wc_get_order( $order->get_id() )->get_status() );
        $this->assertSame( 1, WC()->cart->get_cart_contents_count() );
        WC()->cart->empty_cart();
    }

    public function test_popup_data_comes_from_the_order() {
        $order = $this->create_order( '100.00' );

        $coupon = new WC_Coupon();
        $coupon->set_code( 'qa-test' );
        $coupon->set_discount_type( 'fixed_cart' );
        $coupon->set_amount( 10 );
        $coupon->save();
        $order->apply_coupon( 'qa-test' );

        $shipping = new WC_Order_Item_Shipping();
        $shipping->set_total( '25.50' );
        $order->add_item( $shipping );
        $fee = new WC_Order_Item_Fee();
        $fee->set_total( '4.25' );
        $order->add_item( $fee );
        $order->calculate_totals( false );
        $order->save();

        $data = ( new WC_Gateway_Lenco() )->get_popup_data( $order );

        $this->assertSame( '119.75', $data['amount'] );
        $this->assertSame( 'ZMW', $data['currency'] );
        $this->assertSame( 'qa-test@example.com', $data['email'] );
        $this->assertSame( array( 'card', 'mobile-money' ), $data['channels'] );
        $this->assertSame( self::PUBLIC_KEY, $data['key'] );
    }

    public function test_tax_is_part_of_the_amount() {
        $order = $this->create_order( '100.00' );
        $tax   = new WC_Order_Item_Tax();
        $tax->set_tax_total( '16.00' );
        $order->add_item( $tax );
        $order->set_cart_tax( '16.00' );
        $order->set_total( '116.00' );
        $order->save();

        $this->assertSame( '116.00', ( new WC_Gateway_Lenco() )->get_popup_data( $order )['amount'] );
    }

    public function test_popup_uses_the_order_currency_and_not_an_old_setting() {
        $this->save_settings( array( 'currency' => 'ZMW' ) );
        $order = $this->create_order();
        $order->set_currency( 'USD' );
        $order->save();

        $this->assertSame( 'USD', ( new WC_Gateway_Lenco() )->get_popup_data( $order )['currency'] );
    }

    public function test_reference_is_created_by_the_server_and_saved_on_the_order() {
        $order   = $this->create_order();
        $gateway = new WC_Gateway_Lenco();

        $first  = $gateway->get_popup_data( $order )['reference'];
        $second = $gateway->get_popup_data( $order )['reference'];

        $this->assertMatchesRegularExpression( '/^wc-' . $order->get_id() . '-[0-9a-f]{16}$/', $first );
        $this->assertNotSame( $first, $second );
        $this->assertEqualsCanonicalizing( array( $first, $second ), $this->saved_references( $order ) );
    }

    public function test_two_pages_opened_at_once_both_keep_their_reference() {
        $order     = $this->create_order();
        $first_tab = wc_get_order( $order->get_id() );
        $other_tab = wc_get_order( $order->get_id() );
        $first_tab->get_meta_data();
        $other_tab->get_meta_data();

        $first  = ( new WC_Gateway_Lenco() )->get_popup_data( $first_tab )['reference'];
        $second = ( new WC_Gateway_Lenco() )->get_popup_data( $other_tab )['reference'];

        $this->assertEqualsCanonicalizing( array( $first, $second ), $this->saved_references( $order ) );
    }

    public function test_customer_who_approved_on_their_phone_is_told_not_to_pay_again() {
        $messages = ( new WC_Gateway_Lenco() )->get_popup_data( $this->create_order() )['messages'];

        $this->assertStringContainsString( 'do not pay again', $messages['closed'] );
        $this->assertStringNotContainsString( 'do not pay again', $messages['unpaid'] );
    }

    private function saved_references( WC_Order $order ) {
        return array_values( wp_list_pluck( wc_get_order( $order->get_id() )->get_meta( '_lenco_popup_reference', false ), 'value' ) );
    }

    public function test_popup_data_never_contains_the_secret_key() {
        $order = $this->create_order();
        $page  = $this->receipt( $order );
        ob_start();
        wp_scripts()->print_extra_script( 'lenco-popup' );
        $page .= ob_get_clean();

        $this->assertStringContainsString( self::PUBLIC_KEY, $page );
        $this->assertStringNotContainsString( self::SECRET_KEY, $page );
        $this->assertStringNotContainsString( 'lenco_params', $page );
    }

    public function test_popup_script_matches_the_environment() {
        $this->receipt( $this->create_order() );

        $this->assertTrue( wp_script_is( 'lenco-popup', 'enqueued' ) );
        $this->assertSame( 'https://pay.sandbox.lenco.co/js/v1/inline.js', wp_scripts()->registered['lenco-inline']->src );
    }

    public function test_order_pay_page_needs_the_order_key() {
        $order = $this->create_order();

        $this->receipt( $order, 'wc_order_wrong' );

        $this->assertFalse( wp_script_is( 'lenco-popup', 'enqueued' ) );
        $this->assertSame( array(), $this->saved_references( $order ) );
    }

    public function test_paid_or_on_hold_order_does_not_open_the_popup() {
        foreach ( array( 'processing', 'completed', 'on-hold', 'cancelled' ) as $status ) {
            $this->receipt( $this->create_order( '100.00', $status ) );
            $this->assertFalse( wp_script_is( 'lenco-popup', 'enqueued' ), $status );
        }
    }

    public function test_order_without_an_email_asks_for_one() {
        $order = $this->create_order();
        $order->set_billing_email( '' );
        $order->save();

        $this->assertStringContainsString( 'email', $this->receipt( $order ) );
        $this->assertFalse( wp_script_is( 'lenco-popup', 'enqueued' ) );
    }
}
