<?php

class Test_Gateway_Settings extends Lenco_Test_Case {

    private function shared_key() {
        return lenco_payment_gateway_settings()['test_secret_key']['default'];
    }

    private function saved() {
        return get_option( 'woocommerce_lenco_settings' );
    }

    private function notices() {
        set_current_screen( 'dashboard' );
        ob_start();
        do_action( 'admin_notices' );
        return ob_get_clean();
    }

    private function act_as_someone_who( $can_manage_the_shop ) {
        $user = self::factory()->user->create_and_get( array( 'role' => 'editor' ) );
        $user->add_cap( 'manage_woocommerce', $can_manage_the_shop );
        wp_set_current_user( $user->ID );
    }

    public function test_migration_leaves_the_production_key_empty() {
        // The old key is an API key, which Lenco refuses here, so the merchant must see that a store key is needed.
        update_option( 'woocommerce_lenco_settings', array( 'enabled' => 'yes', 'environment' => 'production', 'secret_key' => 'qa-test-old-live' ) );

        lenco_migrate_settings();

        $this->assertSame( '', $this->saved()['live_secret_key'] );
        $this->assertSame( 'qa-test-old-live', $this->saved()['secret_key'] );
        $this->assertFalse( ( new WC_Gateway_Lenco() )->is_available() );
        $this->assertSame( $this->shared_key(), $this->saved()['test_secret_key'] );
        $this->assertSame( 'yes', $this->saved()['enabled'] );
    }

    public function test_migration_moves_an_old_sandbox_key() {
        update_option( 'woocommerce_lenco_settings', array( 'environment' => 'sandbox', 'secret_key' => 'qa-test-old-sandbox' ) );

        lenco_migrate_settings();

        $this->assertSame( 'qa-test-old-sandbox', $this->saved()['test_secret_key'] );
        $this->assertSame( '', $this->saved()['live_secret_key'] );
    }

    public function test_migration_does_not_overwrite_new_keys() {
        update_option( 'woocommerce_lenco_settings', array( 'environment' => 'production', 'secret_key' => 'qa-test-old-live' ) );
        lenco_migrate_settings();
        $settings = array_merge( $this->saved(), array( 'live_secret_key' => 'qa-test-new-live' ) );
        update_option( 'woocommerce_lenco_settings', $settings );

        lenco_migrate_settings();

        $this->assertSame( $settings, $this->saved() );
    }

    public function test_migration_leaves_a_new_store_alone() {
        delete_option( 'woocommerce_lenco_settings' );

        lenco_migrate_settings();

        $this->assertFalse( $this->saved() );
    }

    public function test_the_key_of_the_chosen_environment_is_used() {
        $this->save_settings( array( 'test_secret_key' => 'qa-test-sandbox', 'live_secret_key' => 'qa-test-live' ) );
        $this->assertSame( 'qa-test-sandbox', ( new WC_Gateway_Lenco() )->get_secret_key() );
        $this->assertTrue( ( new WC_Gateway_Lenco() )->is_sandbox() );

        $this->save_settings( array( 'test_secret_key' => 'qa-test-sandbox', 'live_secret_key' => 'qa-test-live', 'environment' => 'production' ) );
        $this->assertSame( 'qa-test-live', ( new WC_Gateway_Lenco() )->get_secret_key() );
        $this->assertFalse( ( new WC_Gateway_Lenco() )->is_sandbox() );
        $this->assertTrue( ( new WC_Gateway_Lenco() )->is_available() );
    }

    public function test_production_with_shared_sandbox_key_is_unavailable() {
        $this->save_settings( array( 'environment' => 'production', 'live_secret_key' => $this->shared_key() ) );
        $gateway = new WC_Gateway_Lenco();

        $this->assertFalse( $gateway->is_available() );
        $this->assertNotSame( '', $gateway->get_configuration_error() );
        $this->assertStringNotContainsString( $this->shared_key(), $gateway->get_configuration_error() );
    }

    public function test_missing_key_is_unavailable() {
        $this->save_settings( array( 'environment' => 'production', 'live_secret_key' => ' ' ) );

        $this->assertFalse( ( new WC_Gateway_Lenco() )->is_available() );
        $this->assertNotSame( '', ( new WC_Gateway_Lenco() )->get_configuration_error() );
    }

    public function test_unsupported_store_currency_is_unavailable() {
        foreach ( array( 'ZMW', 'USD', 'KES' ) as $currency ) {
            update_option( 'woocommerce_currency', $currency );
            $this->assertTrue( ( new WC_Gateway_Lenco() )->is_available(), $currency );
            $this->assertSame( '', ( new WC_Gateway_Lenco() )->get_configuration_error(), $currency );
        }
        foreach ( array( 'EUR', 'GBP', 'ZAR' ) as $currency ) {
            update_option( 'woocommerce_currency', $currency );
            $this->assertFalse( ( new WC_Gateway_Lenco() )->is_available(), $currency );
            $this->assertStringContainsString( $currency, ( new WC_Gateway_Lenco() )->get_configuration_error() );
        }
    }

    public function test_secret_keys_are_password_fields_and_the_old_keys_are_gone() {
        $fields = lenco_payment_gateway_settings();

        $this->assertSame( 'password', $fields['test_secret_key']['type'] );
        $this->assertSame( 'password', $fields['live_secret_key']['type'] );
        $this->assertSame( '', $fields['live_secret_key']['default'] );
        $this->assertArrayNotHasKey( 'public_key', $fields );
        $this->assertArrayNotHasKey( 'secret_key', $fields );
        $this->assertArrayNotHasKey( 'currency', $fields );
    }

    public function test_shop_managers_see_why_lenco_is_hidden() {
        $this->save_settings( array( 'environment' => 'production', 'live_secret_key' => '' ) );

        $this->act_as_someone_who( true );
        $this->assertStringContainsString( ( new WC_Gateway_Lenco() )->get_configuration_error(), html_entity_decode( $this->notices(), ENT_QUOTES ) );

        $this->act_as_someone_who( false );
        $this->assertStringNotContainsString( 'Lenco', $this->notices() );
    }

    public function test_sandbox_mode_shows_a_notice_while_lenco_is_enabled() {
        $this->act_as_someone_who( true );
        $this->assertStringContainsString( 'Lenco is in sandbox mode. Test payments will mark orders as paid.', $this->notices() );

        $this->save_settings( array( 'enabled' => 'no' ) );
        $this->assertStringNotContainsString( 'Lenco', $this->notices() );
    }

    public function test_plugin_loads_without_woocommerce() {
        $script = 'define( "ABSPATH", "/" ); $GLOBALS["hooks"] = array();'
            . 'function add_action( $hook, $callback ) { $GLOBALS["hooks"][ $hook ][] = $callback; }'
            . 'function add_filter( $hook, $callback ) { add_action( $hook, $callback ); }'
            . 'function plugin_basename( $file ) { return basename( $file ); }'
            . 'function plugin_dir_path( $file ) { return dirname( $file ) . "/"; }'
            . 'error_reporting( E_ALL ); ini_set( "display_errors", "1" );'
            . 'require ' . var_export( LENCO_PLUGIN_FILE, true ) . ';'
            . 'foreach ( array( "plugins_loaded", "before_woocommerce_init" ) as $hook ) {'
            . 'foreach ( isset( $GLOBALS["hooks"][ $hook ] ) ? $GLOBALS["hooks"][ $hook ] : array() as $callback ) { $callback(); } }'
            . 'echo "loaded";';

        exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $script ) . ' 2>&1', $output, $exit_code );

        $this->assertSame( 'loaded', implode( "\n", $output ) );
        $this->assertSame( 0, $exit_code );
        $this->assertStringContainsString( 'Requires Plugins: woocommerce', file_get_contents( LENCO_PLUGIN_FILE ) );
    }

    public function test_migration_loads_no_translations() {
        // It runs before WordPress allows them, and would log a notice on every store that updates.
        update_option( 'woocommerce_lenco_settings', array( 'environment' => 'sandbox' ) );
        $translated = 0;
        add_filter( 'gettext', function ( $text ) use ( &$translated ) {
            $translated++;
            return $text;
        } );

        lenco_migrate_settings();

        $this->assertSame( 0, $translated );
        $this->assertNotEmpty( get_option( 'woocommerce_lenco_settings' )['test_secret_key'] );
    }
}
