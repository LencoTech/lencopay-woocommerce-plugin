<?php
/**
 * Loads WordPress, WooCommerce and this plugin for the tests.
 */

$lenco_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $lenco_tests_dir ) {
    $lenco_tests_dir = '/wordpress-phpunit';
}

require_once dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
require_once $lenco_tests_dir . '/includes/functions.php';

tests_add_filter( 'muplugins_loaded', function () {
    // wp-env names the folder after the ZIP in .wp-env.json.
    require_once WP_PLUGIN_DIR . '/woocommerce.latest-stable/woocommerce.php';
    require_once dirname( __DIR__ ) . '/woocommerce-lenco-payment.php';
} );

// WooCommerce needs its tables before any test runs.
tests_add_filter( 'setup_theme', function () {
    WC_Install::install();
} );

require $lenco_tests_dir . '/includes/bootstrap.php';
require_once __DIR__ . '/class-lenco-test-case.php';
