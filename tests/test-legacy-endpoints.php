<?php

class Test_Legacy_Endpoints extends WP_UnitTestCase {

    public function test_unsafe_ajax_endpoints_are_not_registered() {
        foreach ( array( 'create_order_before_payment', 'update_order_after_payment' ) as $action ) {
            $this->assertFalse( has_action( "wp_ajax_$action" ), $action );
            $this->assertFalse( has_action( "wp_ajax_nopriv_$action" ), $action );
        }
    }

    public function test_lenco_is_offered_only_in_currencies_it_accepts() {
        update_option( 'woocommerce_lenco_settings', array( 'enabled' => 'yes' ) );
        $expected = array( 'ZMW' => true, 'USD' => true, 'KES' => true, 'EUR' => false, 'GBP' => false, 'ZAR' => false );

        foreach ( $expected as $currency => $available ) {
            update_option( 'woocommerce_currency', $currency );
            $this->assertSame( $available, ( new WC_Gateway_Lenco() )->is_available(), $currency );
        }
    }

    public function test_disabled_gateway_is_not_offered() {
        update_option( 'woocommerce_currency', 'ZMW' );
        update_option( 'woocommerce_lenco_settings', array( 'enabled' => 'no' ) );

        $this->assertFalse( ( new WC_Gateway_Lenco() )->is_available() );
    }
}
