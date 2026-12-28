<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Offers Lenco in the Blocks checkout. Placing the order still calls the gateway's process_payment().
 */
final class WC_Lenco_Blocks_Support extends AbstractPaymentMethodType {

    protected $name = 'lenco';

    /** @var WC_Gateway_Lenco */
    private $gateway;

    public function initialize() {
        $this->gateway = new WC_Gateway_Lenco();
    }

    public function is_active() {
        return $this->gateway->is_available();
    }

    public function get_payment_method_script_handles() {
        wp_register_script(
            'lenco-blocks',
            plugins_url( 'assets/js/blocks.js', LENCO_PLUGIN_FILE ),
            array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
            lenco_plugin_version(),
            true
        );
        return array( 'lenco-blocks' );
    }

    /**
     * Everything here is sent to the browser.
     */
    public function get_payment_method_data() {
        return array(
            'title'       => $this->gateway->get_title(),
            'description' => $this->gateway->get_description(),
            'icon'        => $this->gateway->icon,
            'buttonText'  => $this->gateway->order_button_text,
            'supports'    => array_values( array_filter( $this->gateway->supports, array( $this->gateway, 'supports' ) ) ),
        );
    }
}
