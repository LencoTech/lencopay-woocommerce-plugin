<?php
/*
Plugin Name: Lenco Payment Gateway
Description: A WooCommerce plugin to integrate Lenco payment gateway.
Version: 2.0.0
Author: Lenco Technologies Inc.
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
Update URI: https://plugins.lenco.co/woocommerce/update.json
*/

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'LENCO_PLUGIN_FILE', __FILE__ );

// Initialize the gateway class when WooCommerce is fully loaded
add_action('plugins_loaded', 'init_lenco_payment_gateway');

function init_lenco_payment_gateway() {

    // Updates are offered even while WooCommerce is off.
    include_once(plugin_dir_path(__FILE__) . 'includes/class-wc-lenco-updater.php');
    ( new WC_Lenco_Updater( plugin_basename( LENCO_PLUGIN_FILE ) ) )->register();

    if (!class_exists('WC_Payment_Gateway')) return;

    include_once(plugin_dir_path(__FILE__) . 'includes/lenco-settings.php');
    include_once(plugin_dir_path(__FILE__) . 'includes/class-wc-lenco-api-client.php');
    include_once(plugin_dir_path(__FILE__) . 'includes/class-wc-lenco-order-payment.php');
    include_once(plugin_dir_path(__FILE__) . 'includes/class-wc-lenco-payment-gateway.php');
    include_once(plugin_dir_path(__FILE__) . 'includes/class-wc-lenco-callbacks.php');

    lenco_migrate_settings();

    add_action('admin_notices', 'lenco_admin_notices');
    add_filter('woocommerce_thankyou_order_received_text', 'lenco_order_received_text', 10, 2);
    add_action('woocommerce_blocks_payment_method_type_registration', 'lenco_register_blocks_support');
    ( new WC_Lenco_Callbacks() )->register();

    add_filter('woocommerce_payment_gateways', 'add_lenco_gateway');
    function add_lenco_gateway($methods) {
        $methods[] = 'WC_Gateway_Lenco';
        return $methods;
    }
}

add_action( 'before_woocommerce_init', 'lenco_declare_compatibility' );

function lenco_declare_compatibility() {
    if ( ! class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        return;
    }
    foreach ( array( 'cart_checkout_blocks', 'custom_order_tables' ) as $feature ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( $feature, LENCO_PLUGIN_FILE, true );
    }
}

function lenco_register_blocks_support( $registry ) {
    // Loaded only here, as the class it extends exists only when Blocks does.
    include_once( plugin_dir_path( __FILE__ ) . 'includes/class-wc-lenco-blocks-support.php' );
    $registry->register( new WC_Lenco_Blocks_Support() );
}

function lenco_plugin_version() {
    return get_file_data( LENCO_PLUGIN_FILE, array( 'version' => 'Version' ) )['version'];
}

function lenco_admin_notices() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        return;
    }
    $gateway = new WC_Gateway_Lenco();
    if ( 'yes' !== $gateway->enabled ) {
        return;
    }

    $error = $gateway->get_configuration_error();
    if ( '' !== $error ) {
        echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
    }
    if ( $gateway->is_sandbox() ) {
        echo '<div class="notice notice-warning"><p>' . esc_html__( 'Lenco is in sandbox mode. Test payments will mark orders as paid.', 'lenco' ) . '</p></div>';
    }
}

/**
 * WooCommerce shows this text in both the classic and the Blocks order confirmation.
 */
function lenco_order_received_text( $text, $order ) {
    if ( ! $order instanceof WC_Order || 'lenco' !== $order->get_payment_method() || ! $order->has_status( 'on-hold' ) ) {
        return $text;
    }
    return __( 'Thank you. We have your order and are checking your payment with Lenco. Please do not pay again. Contact the store if you do not hear from them.', 'lenco' );
}

function lenco_plugin_action_links( $links ) {
    $settings_link = array(
    	'settings' => '<a href="' . admin_url( 'admin.php?page=wc-settings&tab=checkout&section=lenco' ) . '" title="View Settings">Settings</a>'
    );
    return array_merge( $settings_link, $links );
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'lenco_plugin_action_links' );
