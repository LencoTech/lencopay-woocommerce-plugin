<?php

class Test_Updater extends Lenco_Test_Case {

    const FILE    = 'lencopay-woocommerce-plugin-main/woocommerce-lenco-payment.php';
    const ADDRESS = 'https://plugins.lenco.co/woocommerce/update.json';
    const PACKAGE = 'https://github.com/LencoTech/lencopay-woocommerce-plugin/releases/download/v9.9.9/lencopay-woocommerce-plugin.zip';

    private $update_requests = array();

    private function update_file( array $changes = array() ) {
        return $this->reply( array_merge( array(
            'version'      => '9.9.9',
            'package'      => self::PACKAGE,
            'url'          => 'https://github.com/LencoTech/lencopay-woocommerce-plugin/releases/tag/v9.9.9',
            'tested'       => '7.2',
            'requires_php' => '7.4',
        ), $changes ) );
    }

    private function fake_update_file( $reply ) {
        remove_all_filters( 'pre_http_request' );
        $this->update_requests = array();
        add_filter( 'pre_http_request', function ( $response, $args, $url ) use ( $reply ) {
            if ( self::ADDRESS === $url ) {
                $this->update_requests[] = $args;
                return $reply;
            }
            // WordPress asks wordpress.org about every plugin first.
            return $this->reply( array( 'plugins' => array(), 'no_update' => array(), 'translations' => array() ) );
        }, 10, 3 );
    }

    private function check( $file = self::FILE ) {
        return ( new WC_Lenco_Updater( $file ) )->check( false, get_plugin_data( LENCO_PLUGIN_FILE, false, false ), $file );
    }

    /** Runs WordPress's own update check with this plugin installed in the folder merchants have. */
    private function run_wordpress_check() {
        remove_all_filters( 'update_plugins_plugins.lenco.co' );
        ( new WC_Lenco_Updater( self::FILE ) )->register();
        wp_cache_set( 'plugins', array( '' => array( self::FILE => get_plugin_data( LENCO_PLUGIN_FILE, false, false ) ) ), 'plugins' );
        delete_site_transient( 'update_plugins' );
        wp_update_plugins();
        wp_cache_delete( 'plugins', 'plugins' );
        return get_site_transient( 'update_plugins' );
    }

    public function test_the_plugin_header_names_the_update_file() {
        $this->assertSame( self::ADDRESS, get_plugin_data( LENCO_PLUGIN_FILE, false, false )['UpdateURI'] );
        $this->assertNotFalse( has_filter( 'update_plugins_plugins.lenco.co' ) );
    }

    public function test_newer_version_is_offered() {
        $this->fake_update_file( $this->update_file() );

        $offered = $this->run_wordpress_check()->response[ self::FILE ];

        $this->assertSame( '9.9.9', $offered->new_version );
        $this->assertSame( self::PACKAGE, $offered->package );
        $this->assertSame( '7.4', $offered->requires_php );
        $this->assertSame( '7.2', $offered->tested );
        $this->assertStringEndsWith( '/releases/tag/v9.9.9', $offered->url );
        $this->assertObjectNotHasProperty( 'autoupdate', $offered );
    }

    public function test_same_version_is_not_offered() {
        $this->fake_update_file( $this->update_file( array( 'version' => lenco_plugin_version() ) ) );

        $updates = $this->run_wordpress_check();

        $this->assertArrayNotHasKey( self::FILE, $updates->response );
        $this->assertArrayHasKey( self::FILE, $updates->no_update );
    }

    public function test_bad_replies_offer_nothing() {
        $replies = array(
            new WP_Error( 'http_request_failed', 'timed out' ),
            $this->reply( '', 500 ),
            $this->reply( '<html></html>', 404 ),
            $this->reply( '', 301 ),
            $this->reply( 'not json' ),
            $this->reply( '"text"' ),
            $this->reply( '[]' ),
            $this->update_file( array( 'version' => null ) ),
            $this->update_file( array( 'version' => 9 ) ),
            $this->update_file( array( 'version' => 'latest' ) ),
            $this->update_file( array( 'package' => null ) ),
            $this->update_file( array( 'package' => array( self::PACKAGE ) ) ),
        );
        foreach ( $replies as $index => $reply ) {
            $this->fake_update_file( $reply );
            $this->assertFalse( $this->check(), "reply $index" );
            $this->assertCount( 1, $this->update_requests, "reply $index" );
        }
    }

    public function test_unusable_details_are_left_out() {
        $this->fake_update_file( $this->update_file( array( 'url' => 'https://example.com/', 'tested' => array(), 'requires_php' => null ) ) );

        $update = $this->check();

        $this->assertSame( self::PACKAGE, $update['package'] );
        $this->assertSame( WC_Lenco_Updater::RELEASES, $update['url'] );
        $this->assertArrayNotHasKey( 'tested', $update );
        $this->assertArrayNotHasKey( 'requires_php', $update );
    }

    public function test_package_outside_our_releases_is_refused() {
        $prefix   = 'https://github.com/LencoTech/lencopay-woocommerce-plugin/releases/download/';
        $packages = array(
            'https://example.com/lencopay-woocommerce-plugin.zip',
            'http://github.com/LencoTech/lencopay-woocommerce-plugin/releases/download/v9.9.9/lencopay-woocommerce-plugin.zip',
            'https://github.com/someone/lencopay-woocommerce-plugin/releases/download/v9.9.9/lencopay-woocommerce-plugin.zip',
            'https://github.com.example.com/LencoTech/lencopay-woocommerce-plugin/releases/download/v9.9.9/a.zip',
            $prefix . '../../../../someone/repo/releases/download/v1/a.zip',
            $prefix . '%2e%2e/%2e%2e/a.zip',
            $prefix . 'v9.9.9/a.zip?x=/b.zip',
            $prefix . "v9.9.9/a.zip\n",
            $prefix . 'v9.9.9/a.exe',
            $prefix,
        );
        foreach ( $packages as $package ) {
            $this->fake_update_file( $this->update_file( array( 'package' => $package ) ) );
            $this->assertFalse( $this->check(), $package );
        }
    }

    public function test_other_plugins_are_ignored() {
        $this->fake_update_file( $this->update_file() );
        $update = array( 'version' => '1.0' );

        $this->assertSame( $update, ( new WC_Lenco_Updater( self::FILE ) )->check( $update, array(), 'other/other.php' ) );
        $this->assertCount( 0, $this->update_requests );
    }

    public function test_renamed_folder_gets_a_notice_without_a_package() {
        $this->fake_update_file( $this->update_file() );

        $update = $this->check( 'lenco/woocommerce-lenco-payment.php' );

        $this->assertSame( '9.9.9', $update['version'] );
        $this->assertSame( '', $update['package'] );
    }

    public function test_request_does_not_identify_the_store() {
        $this->fake_update_file( $this->update_file() );

        $this->check();

        $request = $this->update_requests[0];
        $this->assertSame( 'LencoPay-WooCommerce/' . lenco_plugin_version(), $request['user-agent'] );
        $this->assertSame( 5, $request['timeout'] );
        $this->assertStringNotContainsString( wp_parse_url( home_url(), PHP_URL_HOST ), wp_json_encode( array( $request['user-agent'], $request['headers'], $request['body'] ) ) );
    }

    public function test_updates_work_while_woocommerce_is_off() {
        $source = file_get_contents( LENCO_PLUGIN_FILE );

        $this->assertLessThan( strpos( $source, "class_exists('WC_Payment_Gateway')" ), strpos( $source, 'new WC_Lenco_Updater' ) );
    }
}
