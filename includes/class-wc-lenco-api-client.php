<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Calls Lenco's store checkout API. Every method returns the reply's data, or a WP_Error with one of the codes below.
 */
class WC_Lenco_API_Client {

    const INVALID_REQUEST     = 'lenco_invalid_request';
    const UNAUTHORIZED        = 'lenco_unauthorized';
    const NOT_ENABLED         = 'lenco_not_enabled';
    const NOT_FOUND           = 'lenco_not_found';
    const REFERENCE_IN_USE    = 'lenco_reference_in_use';
    const VERSION_UNSUPPORTED = 'lenco_version_unsupported';
    const UNREACHABLE         = 'lenco_unreachable';
    const BAD_RESPONSE        = 'lenco_bad_response';

    const REFUSALS = array(
        'invalid_request'            => self::INVALID_REQUEST,
        'unauthorized'               => self::UNAUTHORIZED,
        'store_checkout_not_enabled' => self::NOT_ENABLED,
        'not_found'                  => self::NOT_FOUND,
        'reference_in_use'           => self::REFERENCE_IN_USE,
        'plugin_version_unsupported' => self::VERSION_UNSUPPORTED,
    );

    private $secret_key;
    private $base_url;

    public function __construct( string $secret_key, bool $sandbox ) {
        $this->secret_key = $secret_key;
        $this->base_url   = $sandbox ? 'https://pay.sandbox.lenco.co' : 'https://pay.lenco.co';
    }

    /**
     * Changes when the key does, but can't be used to work the key out.
     */
    public function get_key_id(): string {
        return substr( wp_hash( $this->secret_key ), 0, 12 );
    }

    /**
     * Returns the reference and the paymentUrl to send the customer to.
     */
    public function start_payment( array $payload ) {
        $data = $this->request( 'POST', '', $payload['reference'], $payload );
        if ( is_wp_error( $data ) ) {
            return $data;
        }
        if ( ! isset( $data['paymentUrl'] ) || ! is_string( $data['paymentUrl'] ) || 0 !== strpos( $data['paymentUrl'], $this->base_url . '/' ) ) {
            return $this->fail( self::BAD_RESPONSE, $payload['reference'] );
        }
        return $data;
    }

    /**
     * Returns the payment's reference, status, amount, currency and type. The type is null until the customer tries to pay.
     */
    public function get_payment( string $reference ) {
        $data = $this->request( 'GET', '/' . rawurlencode( $reference ), $reference );
        if ( is_wp_error( $data ) ) {
            return $data;
        }
        foreach ( array( 'status', 'amount', 'currency' ) as $field ) {
            if ( ! isset( $data[ $field ] ) || ! is_string( $data[ $field ] ) ) {
                return $this->fail( self::BAD_RESPONSE, $reference );
            }
        }
        $has_valid_type = ! isset( $data['type'] ) || is_string( $data['type'] );
        if ( ! is_numeric( $data['amount'] ) || ! $has_valid_type ) {
            return $this->fail( self::BAD_RESPONSE, $reference );
        }
        return $data;
    }

    private function request( string $method, string $path, string $reference, ?array $payload = null ) {
        $args = array(
            'method'      => $method,
            'timeout'     => 15,
            'redirection' => 0,
            // WordPress would add the store's address.
            'user-agent'  => 'LencoPay-WooCommerce/' . lenco_plugin_version(),
            'headers'     => array(
                'Authorization' => 'Bearer ' . $this->secret_key,
                'Accept'        => 'application/json',
            ),
        );
        if ( null !== $payload ) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body']                    = wp_json_encode( $payload );
        }

        $response = wp_remote_request( $this->base_url . '/api/v1/store-checkout/payments' . $path, $args );
        if ( is_wp_error( $response ) ) {
            return $this->fail( self::UNREACHABLE, $reference );
        }

        $http_code = (int) wp_remote_retrieve_response_code( $response );
        if ( $http_code >= 500 || 429 === $http_code ) {
            return $this->fail( self::UNREACHABLE, $reference );
        }

        $body       = json_decode( wp_remote_retrieve_body( $response ), true );
        $is_success = is_array( $body ) && isset( $body['status'] ) && true === $body['status'];
        if ( $is_success && isset( $body['data']['reference'] ) && $body['data']['reference'] === $reference ) {
            return $body['data'];
        }

        // Only Lenco's own error code counts. Any 404 page would otherwise look like a payment that doesn't exist.
        $refusal = ! $is_success && isset( $body['errorCode'] ) && is_string( $body['errorCode'] ) ? $body['errorCode'] : '';
        if ( isset( self::REFUSALS[ $refusal ] ) ) {
            $message = isset( $body['message'] ) && is_string( $body['message'] ) ? $body['message'] : '';
            return $this->fail( self::REFUSALS[ $refusal ], $reference, $message );
        }
        return $this->fail( self::BAD_RESPONSE, $reference );
    }

    private function fail( string $code, string $reference, string $message = '' ): WP_Error {
        wc_get_logger()->error( sprintf( 'Payment %1$s: %2$s', $reference, $code ), array( 'source' => 'lenco' ) );
        return new WP_Error( $code, sanitize_text_field( str_replace( $this->secret_key, '', $message ) ) );
    }
}
