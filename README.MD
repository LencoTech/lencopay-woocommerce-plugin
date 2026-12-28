# Lenco payment gateway WooCommerce plugin

## Instructions for Using the Lenco Payment Gateway Plugin for WooCommerce/WordPress

## Overview

The Lenco Payment Gateway Plugin for WooCommerce allows you to accept payments via Lenco, a secure payment platform supporting card and mobile money transactions. Follow these steps to install, configure, and use the plugin.

## Security: update to 1.2.0

Versions 1.0 and 1.1 are unsafe. Anyone could mark an order as paid without paying. Version 1.2.0 confirms every payment with Lenco before it changes an order.

1. Install 1.2.0 with the steps below. Choose **Replace current with uploaded** if WordPress asks. Your settings and keys are kept.
2. If you can't update now, **deactivate** the plugin. Turning Lenco off in its settings is not enough.
3. Compare past Lenco orders with the payments in your Lenco dashboard before you rely on them.

What else changed:

- Customers place the order first, then pay for it in the Lenco window.
- Lenco charges the order's own currency. The Currency setting is gone. Lenco is offered only when your store's currency (WooCommerce > Settings > General) is ZMW, USD or KES.
- If an order is **On hold**, read its notes. Lenco had not confirmed the payment yet, or it didn't match the order. Check it in your Lenco dashboard before you send the goods.
- If a customer closes their browser before the Lenco window reports the payment, the order stays unpaid. Find the payment in your Lenco dashboard by its reference, which starts with `wc-` and the order's ID.

The plugin works with the classic checkout (the `[woocommerce_checkout]` shortcode).

## Installation Guide

1. Download the plugin as a ZIP file [here](https://github.com/LencoTech/lencopay-woocommerce-plugin/archive/refs/heads/main.zip).

### Upload the Plugin to WordPress:

1. Log in to your WordPress dashboard.
2. Navigate to Plugins > Add New.
3. Click Upload Plugin.
4. Choose the plugin ZIP file and click Install Now.
5. Once installed, click Activate.

## Configuration

### Access Plugin Settings:

1. Go to WooCommerce > Settings > Payments.
2. Find Lenco Payment Gateway and click Manage.

### Configure Settings:

1. **Enable/Disable:**
   - Check the box to enable the Lenco Payment Gateway.
2. **Description:**
   - Enter a description that will be shown to customers during checkout.
3. **Lenco Public Key:**
   - Enter your Lenco public key (the sandbox pub is set by default). This is required to authenticate your transactions. 
4. **Payment Channels:**
   - Select the payment channels you want to enable (card, or mobile-money) both are set by default.
5. **Success Redirect URL:**
   - Enter the URL where customers will be redirected after a successful payment. Redirects to the store by default.
6. **Environment:**
   - Choose the environment for transactions (Production or Sandbox). By default, the environment is set to sandbox.

## License

This plugin is licensed under the Apache License License.