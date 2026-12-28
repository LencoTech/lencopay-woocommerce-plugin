<?php
/*
Plugin Name: Lenco Payment Gateway
Description: A WooCommerce plugin to integrate Lenco payment gateway.
Version: 1.2.0
Author: Lenco Technologies Inc.
Requires PHP: 7.4
Requires Plugins: woocommerce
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
    include_once(plugin_dir_path(__FILE__) . 'includes/class-wc-lenco-api-client.php');
    include_once(plugin_dir_path(__FILE__) . 'includes/class-wc-lenco-order-payment.php');
    include_once(plugin_dir_path(__FILE__) . 'includes/class-wc-lenco-payment-gateway.php');
    include_once(plugin_dir_path(__FILE__) . 'includes/class-wc-lenco-popup-payment.php');

    lenco_migrate_settings();

    add_action('admin_notices', 'lenco_admin_notices');
    add_action('woocommerce_receipt_lenco', 'lenco_receipt_page');
    add_action('wc_ajax_lenco_confirm_payment', 'lenco_confirm_payment');
    add_action(WC_Lenco_Popup_Payment::RECHECK_HOOK, 'lenco_recheck_payment', 10, 2);

    add_filter('woocommerce_payment_gateways', 'add_lenco_gateway');
    function add_lenco_gateway($methods) {
        $methods[] = 'WC_Gateway_Lenco';
        return $methods;
    }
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

function lenco_receipt_page( $order_id ) {
    ( new WC_Gateway_Lenco() )->receipt_page( $order_id );
}

/**
 * Tells the browser where to go after asking Lenco about the payment.
 */
function lenco_confirm_payment() {
    $result = ( new WC_Lenco_Popup_Payment() )->confirm_request();
    $order  = wc_get_order( isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0 );

    switch ( $result ) {
        case WC_Lenco_Popup_Payment::PAID:
            wp_send_json_success( array( 'redirect' => ( new WC_Gateway_Lenco() )->get_success_redirect_url( $order ) ) );
        case WC_Lenco_Popup_Payment::HELD:
        case WC_Lenco_Popup_Payment::WAITING:
            wp_send_json_success( array( 'redirect' => $order->get_checkout_order_received_url() ) );
        case WC_Lenco_Popup_Payment::UNPAID:
            wp_send_json_error( array( 'canRetry' => true ) );
        case WC_Lenco_Popup_Payment::REFUSED:
        default:
            wp_send_json_error( array( 'canRetry' => false ) );
    }
}

function lenco_recheck_payment( $order_id, $payment_id ) {
    ( new WC_Lenco_Popup_Payment() )->recheck( $order_id, $payment_id );
}

function lenco_plugin_action_links( $links ) {
    $settings_link = array(
    	'settings' => '<a href="' . admin_url( 'admin.php?page=wc-settings&tab=checkout&section=lenco' ) . '" title="View Settings">Settings</a>'
    );
    return array_merge( $settings_link, $links );
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'lenco_plugin_action_links' );
