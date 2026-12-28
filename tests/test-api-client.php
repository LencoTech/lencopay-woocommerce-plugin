<?php

class Test_API_Client extends Lenco_Test_Case {

    const REFERENCE = 'wc-12-0123456789abcdef';

    private function client( $sandbox = false ) {
        return new WC_Lenco_API_Client( self::SECRET_KEY, $sandbox );
    }

    private function started_reply( $url = 'https://pay.lenco.co/hosted/qa-test', $reference = self::REFERENCE ) {
        return $this->reply( array( 'status' => true, 'data' => array( 'reference' => $reference, 'paymentUrl' => $url ) ), 201 );
    }

    private function payment( array $changes = array() ) {
        return $this->reply( array(
            'status' => true,
            'data'   => array_merge( array(
                'reference'        => self::REFERENCE,
                'lencoReference'   => null,
                'status'           => 'pending',
                'amount'           => '100.00',
                'currency'         => 'ZMW',
                'type'             => null,
                'reasonForFailure' => null,
            ), $changes ),
        ) );
    }

    private function start() {
        return $this->client()->start_payment( array( 'reference' => self::REFERENCE, 'amount' => '100.00' ) );
    }

    public function test_start_payment_sends_the_payload() {
        $this->fake_lenco( array( $this->started_reply() ) );

        $result = $this->start();

        $this->assertSame( 'https://pay.lenco.co/hosted/qa-test', $result['paymentUrl'] );
        $request = $this->requests[0];
        $this->assertSame( 'https://pay.lenco.co/api/v1/store-checkout/payments', $request['url'] );
        $this->assertSame( 'POST', $request['method'] );
        $this->assertSame( 'Bearer ' . self::SECRET_KEY, $request['headers']['Authorization'] );
        $this->assertSame( 'application/json', $request['headers']['Content-Type'] );
        $this->assertSame( array( 'reference' => self::REFERENCE, 'amount' => '100.00' ), $request['body'] );
        $this->assertSame( 'LencoPay-WooCommerce/' . lenco_plugin_version(), $request['args']['user-agent'] );
        $this->assertSame( 15, $request['args']['timeout'] );
        $this->assertSame( 0, $request['args']['redirection'] );
    }

    public function test_get_payment_sends_the_reference() {
        $this->fake_lenco( array( $this->payment( array( 'reference' => 'a b/../c' ) ) ) );

        $result = $this->client()->get_payment( 'a b/../c' );

        $this->assertSame( 'pending', $result['status'] );
        $this->assertNull( $result['type'] );
        $this->assertSame( 'https://pay.lenco.co/api/v1/store-checkout/payments/a%20b%2F..%2Fc', $this->requests[0]['url'] );
        $this->assertSame( 'GET', $this->requests[0]['method'] );
        $this->assertSame( 'Bearer ' . self::SECRET_KEY, $this->requests[0]['headers']['Authorization'] );
        $this->assertSame( 'LencoPay-WooCommerce/' . lenco_plugin_version(), $this->requests[0]['args']['user-agent'] );
    }

    public function test_uses_the_sandbox_address_in_sandbox_mode() {
        $this->fake_lenco( array( $this->payment(), $this->started_reply( 'https://pay.sandbox.lenco.co/hosted/qa-test' ) ) );

        $this->client( true )->get_payment( self::REFERENCE );
        $result = $this->client( true )->start_payment( array( 'reference' => self::REFERENCE ) );

        $this->assertStringStartsWith( 'https://pay.sandbox.lenco.co/api/', $this->requests[0]['url'] );
        $this->assertSame( 'https://pay.sandbox.lenco.co/hosted/qa-test', $result['paymentUrl'] );
    }

    /**
     * @dataProvider refusals
     */
    public function test_refusals_have_their_own_error_code( $error_code, $http_code, $expected ) {
        $this->fake_lenco( array( $this->refusal( $error_code, $http_code ), $this->refusal( $error_code, $http_code ) ) );

        $started = $this->start();
        $this->assertWPError( $started );
        $this->assertSame( $expected, $started->get_error_code() );
        $this->assertSame( $expected, $this->client()->get_payment( self::REFERENCE )->get_error_code() );
    }

    public function refusals() {
        return array(
            array( 'invalid_request', 400, 'lenco_invalid_request' ),
            array( 'unauthorized', 401, 'lenco_unauthorized' ),
            array( 'store_checkout_not_enabled', 403, 'lenco_not_enabled' ),
            array( 'not_found', 404, 'lenco_not_found' ),
            array( 'reference_in_use', 409, 'lenco_reference_in_use' ),
            array( 'plugin_version_unsupported', 426, 'lenco_version_unsupported' ),
            array( 'service_unavailable', 503, 'lenco_unreachable' ),
        );
    }

    public function test_lencos_message_is_kept_for_the_merchant() {
        $this->fake_lenco( array( $this->refusal( 'store_checkout_not_enabled', 403, 'This store key is <b>paused</b>' ) ) );

        $this->assertSame( 'This store key is paused', $this->start()->get_error_message() );
    }

    public function test_no_usable_answer_is_unreachable() {
        $replies = array(
            new WP_Error( 'http_request_failed', 'cURL error 28: timed out' ),
            $this->reply( 'Internal Server Error', 500 ),
            $this->reply( '<html></html>', 502 ),
            $this->reply( 'error code: 1015', 429 ),
        );
        $this->fake_lenco( $replies );

        foreach ( $replies as $index => $reply ) {
            $this->assertSame( 'lenco_unreachable', $this->client()->get_payment( self::REFERENCE )->get_error_code(), "reply $index" );
        }
    }

    public function test_malformed_answers_are_refused() {
        $replies = array(
            $this->reply( 'not json' ),
            $this->reply( '"text"' ),
            $this->reply( array( 'status' => true ) ),
            $this->reply( array( 'status' => 'true', 'data' => array() ) ),
            $this->reply( array( 'status' => true, 'data' => 'text' ) ),
            $this->payment( array( 'status' => null ) ),
            $this->payment( array( 'amount' => 100 ) ),
            $this->payment( array( 'amount' => 'lots' ) ),
            $this->payment( array( 'currency' => array( 'ZMW' ) ) ),
            $this->payment( array( 'type' => 7 ) ),
            $this->payment( array( 'reference' => 'wc-13-0123456789abcdef' ) ),
            // A missing page is not Lenco saying that the payment doesn't exist.
            $this->reply( '<html></html>', 404 ),
            $this->refusal( 'something_new', 400 ),
            $this->refusal( array( 'not_found' ), 404 ),
            $this->reply( '', 302 ),
        );
        $this->fake_lenco( $replies );

        foreach ( $replies as $index => $reply ) {
            $result = $this->client()->get_payment( self::REFERENCE );
            $this->assertWPError( $result, "reply $index" );
            $this->assertSame( 'lenco_bad_response', $result->get_error_code(), "reply $index" );
        }
    }

    public function test_payment_url_on_another_host_is_refused() {
        $urls = array(
            'https://pay.sandbox.lenco.co/hosted/qa-test',
            'https://pay.lenco.co.example.com/hosted/qa-test',
            'https://example.com/hosted/qa-test',
            'https://pay.lenco.co@example.com/hosted/qa-test',
            'https://pay.lenco.co:8443/hosted/qa-test',
            'http://pay.lenco.co/hosted/qa-test',
            '//pay.lenco.co/hosted/qa-test',
            'javascript:alert(1)',
            '',
            null,
        );
        $this->fake_lenco( array_map( array( $this, 'started_reply' ), $urls ) );

        foreach ( $urls as $url ) {
            $result = $this->start();
            $this->assertWPError( $result, (string) $url );
            $this->assertSame( 'lenco_bad_response', $result->get_error_code(), (string) $url );
        }
    }

    public function test_errors_never_contain_the_secret_key() {
        $logs = $this->capture_logs();
        $this->fake_lenco( array(
            $this->refusal( 'unauthorized', 401, 'Bad key ' . self::SECRET_KEY ),
            new WP_Error( 'http_request_failed', 'Failed with ' . self::SECRET_KEY ),
            $this->reply( self::SECRET_KEY ),
        ) );

        $errors = array( $this->start(), $this->start(), $this->start() );

        $this->assertStringNotContainsString( self::SECRET_KEY, print_r( $errors, true ) );
        $this->assertStringNotContainsString( self::SECRET_KEY, implode( "\n", $logs->lines ) );
    }

    public function test_only_the_reference_and_error_code_are_logged() {
        $logs = $this->capture_logs();
        $this->fake_lenco( array( $this->refusal( 'invalid_request', 400, 'customer.email is not valid' ) ) );

        $this->client()->start_payment( array( 'reference' => self::REFERENCE, 'customer' => array( 'email' => 'qa-test@example.com' ) ) );

        $this->assertCount( 1, $logs->lines );
        $this->assertStringContainsString( self::REFERENCE, $logs->lines[0] );
        $this->assertStringContainsString( 'lenco_invalid_request', $logs->lines[0] );
        $this->assertStringContainsString( '"source":"lenco"', $logs->lines[0] );
        $this->assertStringNotContainsString( 'email', $logs->lines[0] );
    }
}
