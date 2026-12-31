<?php
// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The sandbox key every new store starts with. It is public and moves no real money.
 */
function lenco_default_test_secret_key() {
    return 'c911966878a0bb755f4b6e368fc09165d33f806b7f07cf2c1e08641cc9d4b6eb';
}

/**
 * Settings saved before 2.0.0 had one key for both environments. Both old keys stay saved, so 1.2.0 can be reinstalled.
 */
function lenco_migrate_settings() {
    $settings = get_option( 'woocommerce_lenco_settings' );
    if ( ! is_array( $settings ) || isset( $settings['test_secret_key'] ) || isset( $settings['live_secret_key'] ) ) {
        return;
    }

    $old_key       = isset( $settings['secret_key'] ) ? $settings['secret_key'] : '';
    $is_production = isset( $settings['environment'] ) && 'production' === $settings['environment'];

    $settings['test_secret_key'] = ! $is_production && $old_key ? $old_key : lenco_default_test_secret_key();
    // An old production key is an API key, which can't start these payments. Lenco stays hidden until there is a store key.
    $settings['live_secret_key'] = '';
    update_option( 'woocommerce_lenco_settings', $settings );
}

function lenco_payment_gateway_settings() {
    return array(
        'enabled' => array(
            'title' => 'Enable / Disable',
            'type' => 'checkbox',
            'label' => 'Enable Lenco Payment Gateway',
            'default' => 'yes'
        ),
        'title' => array(
            'title' => 'Title',
            'type' => 'text',
            'description' => __('This controls the title which the user sees during checkout.', 'woocommerce'),
            'default' => __('Pay with Lenco', 'woocommerce'),
            'desc_tip'    => false,
        ),
        'description' => array(
            'title' => 'Description',
            'type' => 'textarea',
            'description' => 'Description that the user sees during checkout.',
            'default' => 'Pay securely using your debit or credit card with Lenco.',
        ),
        'environment' => array(
            'title' => 'Environment',
            'type' => 'select',
            'description' => 'Use Sandbox for test payments, which take no money but still mark orders as paid. Use Production to take real payments.',
            'options' => array(
                'production' => 'Production',
                'sandbox' => 'Sandbox',
            ),
            'default' => 'sandbox',
        ),
        'live_secret_key' => array(
            'title' => 'Production Store Key',
            'type' => 'password',
            'description' => 'Create a store key on the Store checkout page of your Lenco dashboard and paste its secret key here.',
            'default' => '',
        ),
        'test_secret_key' => array(
            'title' => 'Sandbox Store Key',
            'type' => 'password',
            'description' => 'Used only for test payments. You can keep the shared key that is already filled in.',
            // Lenco's public sandbox key, shared by every store. It can't take real payments.
            'default' => lenco_default_test_secret_key(),
        ),
        'channels' => array(
            'title' => 'Payment Channels',
            'type' => 'multiselect',
            'description' => 'Select payment channels to be enabled (card, mobile-money).',
            'options' => array(
                'card' => 'Card (Visa, Mastercard)',
                'mobile-money' => 'Mobile Money',
            ),
            'default' => array('card', 'mobile-money'),
        ),
        'success_url' => array(
            'title' => 'Custom Redirect URL',
            'type' => 'text',
            'description' => 'URL to redirect after a successful payment. <br>Leave this field blank, to use the WooCommerce thank you page.',
            'default' => '',
        ),
        'webhook' => array(
            'title' => 'Webhook URL',
            'type' => 'title',
            'description' => 'Set this as the webhook URL of your store key in Lenco, so orders are updated even when a customer closes the payment page: <br><code>' . esc_html( WC()->api_request_url( 'lenco_webhook' ) ) . '</code>',
        ),
    );
}
?>
