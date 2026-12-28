<?php
// Exit if accessed directly.
if (!defined('ABSPATH')) {
    exit;
}

class WC_Gateway_Lenco extends WC_Payment_Gateway {
    const REFUSAL_TRANSIENT = 'lenco_refusal';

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

        $refusal = $this->get_refusal();
        /* translators: %s: Lenco's explanation */
        return '' === $refusal ? '' : sprintf(__('Lenco is hidden at checkout because it refused this store: %s', 'lenco'), $refusal);
    }

    /**
     * Saving the settings lets the merchant try again at once.
     */
    public function process_admin_options() {
        delete_transient(self::REFUSAL_TRANSIENT);
        return parent::process_admin_options();
    }

    /**
     * Lenco's reason for refusing this store, kept for a few minutes so customers aren't offered a payment that can't work.
     */
    private function get_refusal(): string {
        $refusal = get_transient(self::REFUSAL_TRANSIENT);
        $is_current = is_array($refusal)
            && $refusal['key_id'] === $this->get_api_client()->get_key_id()
            && $refusal['version'] === lenco_plugin_version();
        return $is_current ? $refusal['message'] : '';
    }

    private function save_refusal(WP_Error $error, int $duration): void {
        set_transient(self::REFUSAL_TRANSIENT, array(
            'message' => $error->get_error_message() ? $error->get_error_message() : $error->get_error_code(),
            'key_id' => $this->get_api_client()->get_key_id(),
            'version' => lenco_plugin_version(),
        ), $duration);
    }

    private function get_api_client(): WC_Lenco_API_Client {
        return new WC_Lenco_API_Client($this->get_secret_key(), $this->is_sandbox());
    }

    public function get_order_payment(): WC_Lenco_Order_Payment {
        return new WC_Lenco_Order_Payment($this->get_api_client());
    }

    public function payment_fields() {
        if ($this->description) {
            echo wpautop(wptexturize($this->description));
        }
    }

    /**
     * Sends the customer to Lenco's payment page. WooCommerce calls this from both checkouts and the order-pay page.
     */
    public function process_payment($order_id) {
        $order = wc_get_order($order_id);
        if (!$order->get_billing_email()) {
            return $this->refuse(__('Lenco needs an email address to take a payment. Please add one, or contact the store.', 'lenco'));
        }

        $payment = $this->get_order_payment();
        $current = $payment->current_reference($order);
        $reference = $current;
        if ('' !== $reference && $payment->can_be_paid($order, $reference)) {
            $result = $payment->reconcile($order->get_id(), $reference);
            $order = wc_get_order($order_id);

            switch ($result) {
                case WC_Lenco_Order_Payment::PAID:
                    return $this->redirect_to($this->get_success_redirect_url($order));

                case WC_Lenco_Order_Payment::OPEN:
                case WC_Lenco_Order_Payment::RETRY:
                case WC_Lenco_Order_Payment::NOT_FOUND:
                    break;

                case WC_Lenco_Order_Payment::UNPAID:
                case WC_Lenco_Order_Payment::FAILED:
                    $reference = '';
                    break;

                case WC_Lenco_Order_Payment::HELD:
                    if (!$order->needs_payment()) {
                        return $this->redirect_to($this->get_return_url($order));
                    }
                    // The merchant has checked that payment and wants another one.
                    $reference = '';
                    break;

                case WC_Lenco_Order_Payment::WAITING:
                case WC_Lenco_Order_Payment::KEY_CHANGED:
                    return $this->redirect_to($this->get_return_url($order));

                case WC_Lenco_Order_Payment::UNKNOWN:
                default:
                    return $this->refuse(__('We are still checking your earlier payment for this order. Please wait a few minutes before you try again.', 'lenco'));
            }
        }

        if ('' === $reference) {
            $reference = $payment->new_reference($order, $current);
        }
        return $this->start_payment($order, $payment, $reference);
    }

    private function start_payment(WC_Order $order, WC_Lenco_Order_Payment $payment, string $reference) {
        $unavailable = __('We could not reach Lenco. Your order is saved. Please try again in a few minutes, or choose another payment method.', 'lenco');

        $started = '' === $reference ? null : $this->get_api_client()->start_payment($this->get_payment_payload($order, $reference));

        // The earlier page has expired, or the order's total has changed since.
        if (is_wp_error($started) && WC_Lenco_API_Client::REFERENCE_IN_USE === $started->get_error_code()) {
            $reference = $payment->new_reference($order, $reference);
            $started = '' === $reference ? null : $this->get_api_client()->start_payment($this->get_payment_payload($order, $reference));
        }

        if (is_wp_error($started)) {
            switch ($started->get_error_code()) {
                case WC_Lenco_API_Client::NOT_ENABLED:
                case WC_Lenco_API_Client::UNAUTHORIZED:
                    $this->save_refusal($started, 5 * MINUTE_IN_SECONDS);
                    return $this->refuse(__('Lenco is not available right now. Please choose another payment method, or contact the store.', 'lenco'));

                case WC_Lenco_API_Client::VERSION_UNSUPPORTED:
                    $this->save_refusal($started, HOUR_IN_SECONDS);
                    return $this->refuse(__('Lenco is not available right now. Please choose another payment method, or contact the store.', 'lenco'));

                case WC_Lenco_API_Client::INVALID_REQUEST:
                    /* translators: %s: Lenco's explanation */
                    $order->add_order_note(sprintf(__('Lenco could not start a payment for this order: %s', 'lenco'), $started->get_error_message()));
                    return $this->refuse(__('Lenco could not accept the details of this order. Please check your email address, or contact the store.', 'lenco'));

                default:
                    return $this->refuse($unavailable);
            }
        }
        if (null === $started || !$payment->save_key_id($order, $reference)) {
            return $this->refuse($unavailable);
        }
        (new WC_Lenco_Callbacks())->schedule_rechecks($order->get_id(), $reference);
        return $this->redirect_to($started['paymentUrl']);
    }

    private function redirect_to(string $url): array {
        return array('result' => 'success', 'redirect' => $url);
    }

    private function refuse(string $notice): array {
        wc_add_notice($notice, 'error');
        return array('result' => 'failure');
    }

    /**
     * What Lenco is told about an order. It leaves out the products, the customer's note and the order key.
     */
    public function get_payment_payload(WC_Order $order, string $reference): array {
        $payload = array(
            'reference' => $reference,
            'amount' => wc_format_decimal($order->get_total(), 2),
            'currency' => $order->get_currency(),
            'callbackUrl' => WC()->api_request_url('lenco_return'),
            'customer' => array(
                'email' => $order->get_billing_email(),
                'firstName' => $order->get_billing_first_name(),
                'lastName' => $order->get_billing_last_name(),
                'phone' => $order->get_billing_phone(),
            ),
            'billing' => array(
                'streetAddress' => implode(', ', array_filter(array($order->get_billing_address_1(), $order->get_billing_address_2()))),
                'city' => $order->get_billing_city(),
                'state' => $order->get_billing_state(),
                'country' => $order->get_billing_country(),
                'postalCode' => $order->get_billing_postcode(),
            ),
            'store' => array(
                'url' => home_url('/'),
                'name' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
                'country' => WC()->countries->get_base_country(),
            ),
            'software' => array(
                'platform' => 'woocommerce',
                'platformVersion' => WC()->version,
                'plugin' => lenco_plugin_version(),
                'wordpress' => get_bloginfo('version'),
                'php' => PHP_VERSION,
            ),
            'order' => array(
                'id' => (string) $order->get_id(),
                'number' => (string) $order->get_order_number(),
                'itemCount' => $order->get_item_count(),
                'subtotal' => wc_format_decimal($order->get_subtotal(), 2),
                'discount' => wc_format_decimal($order->get_total_discount(), 2),
                'tax' => wc_format_decimal($order->get_total_tax(), 2),
                'shipping' => wc_format_decimal($order->get_shipping_total(), 2),
                'total' => wc_format_decimal($order->get_total(), 2),
            ),
            'checkout' => array(
                'type' => 'store-api' === $order->get_created_via() ? 'blocks' : 'classic',
                'isGuest' => 0 === $order->get_customer_id(),
                'isMobile' => wp_is_mobile(),
                'attempt' => $this->get_order_payment()->count_references($order),
            ),
        );

        // Without channels, Lenco shows every payment method the store key has.
        $channels = array_values(array_filter((array) $this->channels));
        if ($channels) {
            $payload['channels'] = $channels;
        }
        return $payload;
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

