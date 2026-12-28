<?php
//lenco-pay.php
require_once plugin_dir_path(__FILE__) . 'class-wc-lenco-payment-gateway.php';

// Enqueue Lenco script and custom JS
function enqueue_lenco_scripts() {
    if (is_checkout() || is_cart()) {
        $options = get_option('woocommerce_lenco_settings');
        $environment = $options['environment'] === 'production' ? 'https://pay.lenco.co/js/v1/inline.js' : 'https://pay.sandbox.lenco.co/js/v1/inline.js';

        wp_enqueue_script('lenco-inline', $environment, array(), null, true);

        wp_localize_script('lenco-inline', 'lenco_params', array(
            'public_key' => $options['public_key'],
            'success_url' => $options['success_url'],
            'currency' => $options['currency'],
            'channels' => $options['channels'],
            'total_amount' => WC()->cart->total,
        ));
    }
}
add_action('wp_enqueue_scripts', 'enqueue_lenco_scripts');

// Hook to handle LencoPay initiation
function initiate_lenco_payment_script() {
    if (is_checkout()) {
        ?>
        <script type="text/javascript">
            jQuery(function($) {
                function initiateLencoPayment() {
                    let billing_email = $('input#billing_email').val();

                    if (!billing_email || !lenco_params.total_amount) {
                        alert('Please complete all required fields.');
                        return;
                    }

                    $.ajax({
                        type: 'POST',
                        url: '<?php echo admin_url('admin-ajax.php'); ?>',
                        data: {
                            action: 'create_order_before_payment',
                            // Billing fields
                            billing_first_name: $('input#billing_first_name').val(),
                            billing_last_name: $('input#billing_last_name').val(),
                            billing_company: $('input#billing_company').val(),
                            billing_address_1: $('input#billing_address_1').val(),
                            billing_address_2: $('input#billing_address_2').val(),
                            billing_city: $('input#billing_city').val(),
                            billing_state: $('select#billing_state, input#billing_state').val(),
                            billing_postcode: $('input#billing_postcode').val(),
                            billing_country: $('select#billing_country').val(),
                            billing_phone: $('input#billing_phone').val(),
                            billing_email: billing_email,
                            // Shipping fields
                            shipping_first_name: $('input#shipping_first_name').val(),
                            shipping_last_name: $('input#shipping_last_name').val(),
                            shipping_company: $('input#shipping_company').val(),
                            shipping_address_1: $('input#shipping_address_1').val(),
                            shipping_address_2: $('input#shipping_address_2').val(),
                            shipping_city: $('input#shipping_city').val(),
                            shipping_state: $('select#shipping_state, input#shipping_state').val(),
                            shipping_postcode: $('input#shipping_postcode').val(),
                            shipping_country: $('select#shipping_country').val(),
                            // Order details
                            amount: lenco_params.total_amount,
                            currency: lenco_params.currency,
                        },
                        success: function(response) {
                            if (!response.success) {
                                alert(typeof response.data === "string" ? response.data : 'Failed to create order. Please try again.');
                            }
                            else {
                                openPaymentWidget(response.data, billing_email);
                            }
                        },
                        error: function() {
                            alert('Failed to create order. Please try again.');
                        }
                    });
                }

                function openPaymentWidget(order_id, billing_email) {
                    LencoPay.getPaid({
                        key: lenco_params.public_key,
                        reference: 'ref-' + Date.now(),
                        email: billing_email,
                        amount: lenco_params.total_amount,
                        currency: lenco_params.currency,
                        channels: lenco_params.channels.length === 0 ? undefined : lenco_params.channels,
                        onSuccess: function(response) {
                            onLencoPaySuccess(order_id, response);
                        },
                        onError: function() {
                            alert('Payment failed. Please try again.');
                        },
                        onClose: function() {
                            console.log('Payment modal closed');
                        }
                    });
                }

                function onLencoPaySuccess(order_id, lencoPayResponse) {
                    $.ajax({
                        type: 'POST',
                        url: '<?php echo admin_url('admin-ajax.php'); ?>',
                        data: {
                            action: 'update_order_after_payment',
                            order_id: order_id,
                            reference: lencoPayResponse.reference,
                        },
                        success: function(response) {
                            if (!response.success) {
                                alert(typeof response.data === "string" ? response.data : 'An Error Occurred.');
                            }
                            else {
                                window.location.href = response.data.redirect_url;
                            }
                        }
                    });
                }

                $('body').on('click', '#place_order', function(e) {
                    // Check if the selected payment method is Lenco
                    if ($('input[name="payment_method"]:checked').val() === 'lenco') {
                        e.preventDefault();
                        initiateLencoPayment();
                    }
                });
            });
        </script>
        <?php
    }
}

add_action('woocommerce_checkout_before_customer_details', 'initiate_lenco_payment_script');
add_action('woocommerce_blocks_enqueue_cart_and_checkout_scripts', 'initiate_lenco_payment_script');
?>
