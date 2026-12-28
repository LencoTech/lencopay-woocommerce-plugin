<?php

class Test_Legacy_Endpoints extends WP_UnitTestCase {

    public function test_unsafe_ajax_endpoints_are_not_registered() {
        foreach ( array( 'create_order_before_payment', 'update_order_after_payment' ) as $action ) {
            $this->assertFalse( has_action( "wp_ajax_$action" ), $action );
            $this->assertFalse( has_action( "wp_ajax_nopriv_$action" ), $action );
        }
    }

    public function test_lenco_is_unavailable_until_payments_are_verified() {
        update_option( 'woocommerce_lenco_settings', array( 'enabled' => 'yes' ) );

        $gateway = new WC_Gateway_Lenco();

        $this->assertSame( 'yes', $gateway->enabled );
        $this->assertFalse( $gateway->is_available() );
    }
}
