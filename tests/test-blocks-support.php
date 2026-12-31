<?php

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

class Test_Blocks_Support extends Lenco_Test_Case {

    private function registered() {
        $registry = new PaymentMethodRegistry();
        do_action( 'woocommerce_blocks_payment_method_type_registration', $registry );
        $method = $registry->get_registered( 'lenco' );
        if ( $method ) {
            $method->initialize();
        }
        return $method;
    }

    public function test_lenco_is_registered_for_blocks() {
        $method = $this->registered();

        $this->assertNotNull( $method );
        $this->assertTrue( $method->is_active() );
        $handles = $method->get_payment_method_script_handles();
        $this->assertSame( array( 'lenco-blocks' ), $handles );
        $script = wp_scripts()->registered['lenco-blocks'];
        $this->assertSame( array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ), $script->deps );
        $this->assertFileExists( str_replace( plugins_url( '', LENCO_PLUGIN_FILE ), dirname( LENCO_PLUGIN_FILE ), $script->src ) );
    }

    public function test_blocks_hide_lenco_when_the_store_cannot_use_it() {
        $this->save_settings( array( 'environment' => 'production' ) );
        $this->assertFalse( $this->registered()->is_active() );
    }

    public function test_block_data_contains_no_keys() {
        $this->save_settings( array( 'live_secret_key' => 'qa-test-live', 'description' => 'QA Test description' ) );

        $data = $this->registered()->get_payment_method_data();

        $this->assertSame( array( 'title', 'description', 'icon', 'buttonText', 'supports' ), array_keys( $data ) );
        $this->assertSame( 'Pay with Lenco', $data['title'] );
        $this->assertSame( 'QA Test description', $data['description'] );
        $this->assertSame( array( 'products' ), $data['supports'] );
        $this->assertStringNotContainsString( self::SECRET_KEY, wp_json_encode( $data ) );
        $this->assertStringNotContainsString( 'qa-test-live', wp_json_encode( $data ) );
    }

    public function test_compatibility_with_blocks_and_order_storage_is_declared() {
        $features = FeaturesUtil::get_compatible_features_for_plugin( plugin_basename( LENCO_PLUGIN_FILE ) );

        $this->assertContains( 'cart_checkout_blocks', $features['compatible'] );
        $this->assertContains( 'custom_order_tables', $features['compatible'] );
    }

    private function store_api_checkout() {
        wc_load_cart();
        WC()->cart->empty_cart();
        WC()->payment_gateways()->init();
        $product = new WC_Product_Simple();
        $product->set_name( 'QA Test product' );
        $product->set_regular_price( '100.00' );
        $product->set_virtual( true );
        $product->save();
        WC()->cart->add_to_cart( $product->get_id() );
        add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
        // WooCommerce adds this once per request, and the test tools remove it after each test.
        if ( ! has_action( 'woocommerce_rest_checkout_process_payment_with_context' ) ) {
            add_action( 'woocommerce_rest_checkout_process_payment_with_context', array( new Automattic\WooCommerce\StoreApi\Legacy(), 'process_legacy_payment' ), 999, 2 );
        }

        $request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
        $request->set_header( 'Content-Type', 'application/json' );
        $request->set_body( wp_json_encode( array(
            'payment_method'  => 'lenco',
            'billing_address' => array(
                'first_name' => 'QA',
                'last_name'  => 'Test',
                'address_1'  => '1 Test Road',
                'city'       => 'Lusaka',
                'state'      => 'ZM-09',
                'postcode'   => '10101',
                'country'    => 'ZM',
                'email'      => 'qa-test@example.com',
                'phone'      => '0970000000',
            ),
        ) ) );
        return rest_do_request( $request );
    }

    public function test_store_api_checkout_returns_the_payment_page() {
        $this->fake_lenco( array( $this->started() ) );

        $response = $this->store_api_checkout();

        $this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
        $result = $response->get_data()['payment_result'];
        $this->assertSame( 'success', $result['payment_status'] );
        $this->assertSame( 'https://pay.sandbox.lenco.co/hosted/qa-test', $result['redirect_url'] );
        $this->assertSame( 'blocks', $this->requests[0]['body']['checkout']['type'] );
        $this->assertSame( '100.00', $this->requests[0]['body']['amount'] );
        $this->assertSame( 'pending', wc_get_order( $response->get_data()['order_id'] )->get_status() );
    }

    public function test_store_api_checkout_explains_a_failure() {
        $this->fake_lenco( array( $this->reply( '', 500 ) ) );

        $response = $this->store_api_checkout();

        $this->assertSame( 400, $response->get_status() );
        $this->assertStringContainsString( 'could not reach Lenco', $response->get_data()['message'] );
    }
}
