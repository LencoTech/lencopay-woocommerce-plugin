<?php

/**
 * Creates the products, orders and settings the tests share.
 */
abstract class Lenco_Test_Case extends WP_UnitTestCase {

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

    protected function started( $reference = null, $url = 'https://pay.sandbox.lenco.co/hosted/qa-test' ) {
        return function ( $request ) use ( $reference, $url ) {
            $data = array( 'reference' => $reference ? $reference : $request['body']['reference'], 'paymentUrl' => $url );
            return $this->reply( array( 'status' => true, 'data' => $data ), 201 );
        };
    }

    /** Lenco's answer about a payment. It is for the reference that was asked about unless the changes say otherwise. */
    protected function payment_is( $status, array $changes = array() ) {
        return function ( $request ) use ( $status, $changes ) {
            return $this->reply( array(
                'status' => true,
                'data'   => array_merge( array(
                    'reference'        => rawurldecode( basename( $request['url'] ) ),
                    'lencoReference'   => '263480001',
                    'status'           => $status,
                    'amount'           => '100.00',
                    'currency'         => 'ZMW',
                    'type'             => 'card',
                    'reasonForFailure' => null,
                ), $changes ),
            ) );
        };
    }

    /** An order whose customer was sent to Lenco's payment page. */
    protected function create_started_order( $price = '100.00' ) {
        $order = $this->create_order( $price );
        $this->fake_lenco( array( $this->started() ) );
        ( new WC_Gateway_Lenco() )->process_payment( $order->get_id() );
        return wc_get_order( $order->get_id() );
    }

    protected function reference_of( WC_Order $order ) {
        return ( new WC_Gateway_Lenco() )->get_order_payment()->current_reference( wc_get_order( $order->get_id() ) );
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

    /** Adds a payment the way another request would, leaving what this request has cached as it was. */
    protected function add_reference_from_another_request( WC_Order $order ) {
        global $wpdb;
        $is_hpos   = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
        $table     = $is_hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
        $order_row = array( $is_hpos ? 'order_id' : 'post_id' => $order->get_id(), 'meta_key' => '_lenco_references' );
        $saved     = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM $table WHERE meta_key = '_lenco_references' AND " . key( $order_row ) . ' = %d', $order->get_id() ) );
        $reference = 'wc-' . $order->get_id() . '-' . bin2hex( random_bytes( 8 ) );
        $entries   = array_merge( $saved ? unserialize( $saved ) : array(), array( array( 'reference' => $reference, 'key_id' => '' ) ) );
        if ( $saved ) {
            $wpdb->update( $table, array( 'meta_value' => serialize( $entries ) ), $order_row );
        } else {
            $wpdb->insert( $table, $order_row + array( 'meta_value' => serialize( $entries ) ) );
        }
        return $reference;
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
}
