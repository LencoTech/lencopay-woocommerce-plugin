<?php

/**
 * Creates the products, orders and settings the tests share.
 */
abstract class Lenco_Test_Case extends WP_UnitTestCase {

    const PUBLIC_KEY = 'pub-qa-test';
    const SECRET_KEY = 'qa-test-secret';

    /** Every request made to Lenco since fake_lenco(), as url, method, headers and body. */
    protected $requests = array();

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

    /**
     * Answers requests to Lenco with these replies, in order. Each is made by reply() or a WP_Error,
     * or a function that returns one.
     */
    protected function fake_lenco( array $replies ) {
        remove_all_filters( 'pre_http_request' );
        $this->requests = array();
        add_filter( 'pre_http_request', function ( $response, $args, $url ) use ( &$replies ) {
            if ( ! preg_match( '#^https://pay\.(sandbox\.)?lenco\.co/#', $url ) ) {
                return new WP_Error( 'http_request_failed', 'Not faked' );
            }
            $this->requests[] = array(
                'url'     => $url,
                'args'    => $args,
                'method'  => $args['method'],
                'headers' => $args['headers'],
                'body'    => json_decode( (string) $args['body'], true ),
            );
            $reply = array_shift( $replies );
            if ( null === $reply ) {
                return new WP_Error( 'http_request_failed', 'No reply left' );
            }
            return $reply instanceof Closure ? $reply( end( $this->requests ) ) : $reply;
        }, 10, 3 );
    }

    protected function reply( $body, $code = 200 ) {
        return array(
            'headers'  => array(),
            'body'     => is_string( $body ) ? $body : wp_json_encode( $body ),
            'response' => array( 'code' => $code, 'message' => '' ),
            'cookies'  => array(),
            'filename' => null,
        );
    }

    protected function refusal( $error_code, $http_code, $message = 'QA Test message' ) {
        return $this->reply( array( 'status' => false, 'message' => $message, 'errorCode' => $error_code ), $http_code );
    }

    /**
     * Keeps what is logged. Returns an object whose lines hold each entry.
     */
    protected function capture_logs() {
        $logs   = (object) array( 'lines' => array() );
        $logger = $this->createMock( WC_Logger_Interface::class );
        foreach ( array( 'error', 'warning', 'info', 'debug' ) as $level ) {
            $logger->method( $level )->willReturnCallback( function ( $message, $context = array() ) use ( $logs ) {
                $logs->lines[] = $message . ' ' . wp_json_encode( $context );
            } );
        }
        add_filter( 'woocommerce_logging_class', function () use ( $logger ) {
            return $logger;
        } );
        return $logs;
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
