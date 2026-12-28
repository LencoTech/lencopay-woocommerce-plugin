<?php

/**
 * Creates the products, orders and settings the tests share.
 */
abstract class Lenco_Test_Case extends WP_UnitTestCase {

    const PUBLIC_KEY = 'pub-qa-test';
    const SECRET_KEY = 'qa-test-secret';

    public function set_up() {
        parent::set_up();
        update_option( 'woocommerce_currency', 'ZMW' );
        $this->save_settings();
    }

    protected function save_settings( array $settings = array() ) {
        update_option( 'woocommerce_lenco_settings', array_merge( array(
            'enabled'         => 'yes',
            'title'           => 'Pay with Lenco',
            'public_key'      => self::PUBLIC_KEY,
            'test_secret_key' => self::SECRET_KEY,
            'live_secret_key' => '',
            'channels'        => array( 'card', 'mobile-money' ),
            'environment'     => 'sandbox',
        ), $settings ) );
    }

    protected function create_order( $price = '100.00', $status = 'pending' ) {
        $product = new WC_Product_Simple();
        $product->set_name( 'QA Test product' );
        $product->set_regular_price( $price );
        $product->set_manage_stock( true );
        $product->set_stock_quantity( 10 );
        $product->save();

        $order = wc_create_order();
        $order->add_product( $product, 1 );
        $order->set_billing_email( 'qa-test@example.com' );
        $order->set_payment_method( 'lenco' );
        $order->calculate_totals();
        $order->set_status( $status );
        $order->save();
        return $order;
    }

    protected function receipt( WC_Order $order, $key = null ) {
        $_GET['key'] = null === $key ? $order->get_order_key() : $key;
        ob_start();
        do_action( 'woocommerce_receipt_lenco', $order->get_id() );
        unset( $_GET['key'] );
        return ob_get_clean();
    }
}
