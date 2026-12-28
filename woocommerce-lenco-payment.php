<?php
/*
Plugin Name: Lenco Payment Gateway
Description: A WooCommerce plugin to integrate Lenco payment gateway.
Version: 1.1
Author: Lenco Technologies Inc.
*/

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'LENCO_PLUGIN_FILE', __FILE__ );

// Initialize the gateway class when WooCommerce is fully loaded
add_action('plugins_loaded', 'init_lenco_payment_gateway');

function init_lenco_payment_gateway() {

    if (!class_exists('WC_Payment_Gateway')) return;

    include_once(plugin_dir_path(__FILE__) . 'includes/lenco-settings.php');
    include_once(plugin_dir_path(__FILE__) . 'includes/class-wc-lenco-payment-gateway.php');

    add_action('woocommerce_receipt_lenco', 'lenco_receipt_page');

    add_filter('woocommerce_payment_gateways', 'add_lenco_gateway');
    function add_lenco_gateway($methods) {
        $methods[] = 'WC_Gateway_Lenco';
        return $methods;
    }
}

function lenco_receipt_page( $order_id ) {
    ( new WC_Gateway_Lenco() )->receipt_page( $order_id );
}

function lenco_plugin_action_links( $links ) {
    $settings_link = array(
    	'settings' => '<a href="' . admin_url( 'admin.php?page=wc-settings&tab=checkout&section=lenco' ) . '" title="View Settings">Settings</a>'
    );
    return array_merge( $settings_link, $links );
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'lenco_plugin_action_links' );
