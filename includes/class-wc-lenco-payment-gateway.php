<?php
// Exit if accessed directly.
if (!defined('ABSPATH')) {
    exit;
}

class WC_Gateway_Lenco extends WC_Payment_Gateway {
    private $public_key;
    private $channels;
    private $environment;
    private $success_url;

    public function __construct() {
        $this->id = 'lenco';
        $this->icon = plugins_url('assets/icon.png', dirname(__FILE__));
        $this->method_title = 'Lenco Payment';
        $this->method_description = "Accept payments using Lenco's secure payment gateway.";
        $this->has_fields = true;
        $this->order_button_text = __('Pay with Lenco', 'lenco');

        $this->init_form_fields();
        $this->init_settings();

        $this->title = $this->get_option('title');
        $this->description = $this->get_option('description');
        $this->enabled = $this->get_option('enabled');
        $this->public_key = $this->get_option('public_key');
        $this->channels = $this->get_option('channels');
        $this->environment = $this->get_option('environment', 'sandbox');
        $this->success_url = $this->get_option('success_url');

        // Add action for saving settings
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
    }

    public function init_form_fields() {
        $this->form_fields = lenco_payment_gateway_settings();
    }

    public function is_available() {
        return parent::is_available() && '' === $this->get_configuration_error();
    }

    public function is_sandbox() {
        return 'production' !== $this->environment;
    }

    public function get_secret_key() {
        return trim($this->get_option($this->is_sandbox() ? 'test_secret_key' : 'live_secret_key'));
    }

    /**
     * Says why Lenco can't be offered to customers, or '' when it can.
     */
    public function get_configuration_error() {
        $secret_key = $this->get_secret_key();
        if ('' === $secret_key) {
            return $this->is_sandbox()
                ? __('Lenco is hidden at checkout because the sandbox store key is missing.', 'lenco')
                : __('Lenco is hidden at checkout because the production store key is missing. Create a store key on the Store checkout page of your Lenco dashboard.', 'lenco');
        }
        if (!$this->is_sandbox() && $secret_key === $this->form_fields['test_secret_key']['default']) {
            return __('Lenco is hidden at checkout because the production store key is the shared sandbox key, which cannot take real payments. Create a store key on the Store checkout page of your Lenco dashboard.', 'lenco');
        }

        $currency = get_woocommerce_currency();
        if (!in_array($currency, array('ZMW', 'USD', 'KES'), true)) {
            /* translators: %s: currency code */
            return sprintf(__('Lenco is hidden at checkout because it does not take payments in %s. It takes ZMW, USD and KES.', 'lenco'), $currency);
        }
        return '';
    }

    public function payment_fields() {
        if ($this->description) {
            echo wpautop(wptexturize($this->description));
        }
    }

    public function process_payment($order_id) {
        return array(
            'result' => 'success',
            'redirect' => wc_get_order($order_id)->get_checkout_payment_url(true),
        );
    }

    /**
     * Opens the Lenco popup on WooCommerce's payment page for an order.
     */
    public function receipt_page($order_id) {
        $order = wc_get_order($order_id);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The order key is the check.
        $order_key = isset($_GET['key']) ? wc_clean(wp_unslash($_GET['key'])) : '';

        if (!$order instanceof WC_Order || !$order->key_is_valid($order_key) || !$order->needs_payment()) {
            return;
        }

        if (!$order->get_billing_email()) {
            echo '<p>' . esc_html__('This order has no email address, which Lenco needs to take a payment. Please contact the store.', 'lenco') . '</p>';
            return;
        }

        $version = get_file_data(LENCO_PLUGIN_FILE, array('version' => 'Version'))['version'];
        wp_enqueue_script('lenco-inline', $this->get_base_url() . '/js/v1/inline.js', array(), null, true);
        wp_enqueue_script('lenco-popup', plugins_url('assets/js/popup.js', LENCO_PLUGIN_FILE), array('lenco-inline'), $version, true);
        wp_localize_script('lenco-popup', 'lenco_popup', $this->get_popup_data($order));

        echo '<div id="lenco-popup">'
            . '<p class="lenco-popup-message" role="status">' . esc_html__('Complete your payment in the Lenco window.', 'lenco') . '</p>'
            . '<button type="button" class="button alt" hidden>' . esc_html__('Pay with Lenco', 'lenco') . '</button>'
            . '</div>';
    }

    public function get_popup_data(WC_Order $order) {
        return array(
            'key' => $this->public_key,
            'reference' => $this->create_reference($order),
            'email' => $order->get_billing_email(),
            'amount' => wc_format_decimal($order->get_total(), 2),
            'currency' => $order->get_currency(),
            'channels' => array_values(array_filter((array) $this->channels)),
            'confirmUrl' => WC_AJAX::get_endpoint('lenco_confirm_payment'),
            'orderId' => $order->get_id(),
            'orderKey' => $order->get_order_key(),
            'messages' => array(
                'confirming' => __('Confirming your payment. Please keep this page open.', 'lenco'),
                'unconfirmed' => __('Your payment could not be confirmed. Please do not pay again. Contact the store.', 'lenco'),
                'closed' => __('You have not completed your payment.', 'lenco'),
                'pending' => __('Your payment is still being confirmed. Please do not pay again. Contact the store if you do not hear from them.', 'lenco'),
                'unavailable' => __('Lenco could not be loaded. Check your connection and try again.', 'lenco'),
            ),
        );
    }

    public function get_base_url() {
        return $this->environment === 'production' ? 'https://pay.lenco.co' : 'https://pay.sandbox.lenco.co';
    }

    /**
     * Every reference is kept, so a late payment on an earlier attempt still matches the order.
     */
    private function create_reference(WC_Order $order) {
        $reference = 'wc-' . $order->get_id() . '-' . bin2hex(random_bytes(8));
        $references = array_filter((array) $order->get_meta('_lenco_popup_references'));
        $references[] = $reference;
        $order->update_meta_data('_lenco_popup_references', $references);
        $order->save();
        return $reference;
    }

    public function get_success_redirect_url($order) {
        if (empty($this->success_url)) {
            return $this->get_return_url($order);
        }
        else {
            return $this->success_url;
        }
    }
}

