# Lenco payment gateway WooCommerce plugin

Take card and mobile money payments in your WooCommerce store with Lenco. Customers place their order, pay on Lenco's own page, and come back to your store. The plugin confirms every payment with Lenco before it marks an order as paid.

It works with the classic checkout and the Blocks checkout. It needs WordPress with WooCommerce 8.3 or later, and PHP 7.4 or later. Your store's currency (WooCommerce > Settings > General) must be ZMW, USD or KES.

## Updating to 2.0.0

**Versions 1.0 and 1.1 are unsafe.** Anyone could mark an order as paid without paying. If you can't update now, **deactivate** the plugin. Turning Lenco off in its settings is not enough. Then compare past Lenco orders with the payments in your Lenco dashboard.

What changes in 2.0.0:

- **You need a store key.** Your current API key won't work. Create a store key before you update (see [Create a store key](#create-a-store-key)).
- **Lenco is hidden at checkout until you enter your key.** This applies to stores set to Production.
- Customers pay on Lenco's page instead of in a window on your store.
- Lenco can tell your store about a payment even when the customer closes their browser. Set up the [webhook](#set-up-the-webhook) for this.
- New versions appear in your WordPress dashboard, like other plugins.

To update:

1. Create a store key.
2. Pick a quiet time, when nobody is paying. If you have version 1.2.0, first check orders that are **On hold** in your Lenco dashboard, as 2.0.0 can't check payments that 1.2.0 started.
3. Install 2.0.0 with the steps below. Choose **Replace current with uploaded** when WordPress asks. Your settings are kept.
4. Enter the store key straight away, then make a small payment to check it.

If you can't use a store key yet, install [version 1.2.0](https://github.com/LencoTech/lencopay-woocommerce-plugin/releases/download/v1.2.0/lencopay-woocommerce-plugin.zip), which is safe and works with your current key.

## Install the plugin

1. [Download the plugin](https://github.com/LencoTech/lencopay-woocommerce-plugin/releases/latest/download/lencopay-woocommerce-plugin.zip) as a ZIP file.
2. In your WordPress dashboard, go to **Plugins > Add New** and click **Upload Plugin**.
3. Choose the ZIP file and click **Install Now**.
4. Click **Activate**.

To get new versions automatically, go to **Plugins** and click **Enable auto-updates** next to Lenco Payment Gateway. If you renamed the plugin's folder, WordPress tells you about new versions, but you must install them with the steps above.

## Create a store key

1. In your Lenco dashboard, open **Store checkout** and click **Add Store**. If store checkout is not enabled for your business, contact Lenco support.
2. Enter your store's name. Choose the account that receives the money, the payment methods, and who pays the fee.
3. Paste your store's webhook URL (see [Set up the webhook](#set-up-the-webhook)).
4. Copy the secret key. Lenco shows it only once.
5. Paste it into **Production Store Key** in the plugin's settings.

Keep the key private. Anyone who has it can start payments in your store's name.

### Change a key

Use **Replace Key** on the same store in Lenco, then paste the new key into the plugin straight away. The old key stops working at once, and customers can't pay with Lenco until the new one is saved.

Don't add a second store just to change the key. If the new key can't see payments made with the old one, orders with unfinished payments go **On hold** for you to check.

## Set up the webhook

The webhook tells your store when a payment succeeds or fails, even if the customer never comes back.

1. In WordPress, go to **WooCommerce > Settings > Payments > Lenco** and copy the **Webhook URL**.
2. In Lenco, open **Store checkout**, open your store's settings, and paste it as the webhook URL.

Without a webhook, the plugin still asks Lenco about each payment when the customer returns, and again after 5 minutes, 30 minutes and 24 hours.

## Settings

Go to **WooCommerce > Settings > Payments** and open Lenco.

- **Enable / Disable:** offers Lenco at checkout.
- **Title** and **Description:** what customers see at checkout.
- **Environment:** **Sandbox** is for test payments. They take no money but still mark orders as paid, so never leave a live store in Sandbox. **Production** takes real payments.
- **Production Store Key:** the secret key of your store in Lenco.
- **Sandbox Store Key:** used only in Sandbox. You can keep the shared key that is already filled in.
- **Payment Channels:** card, mobile money or both. Your store key must allow them too.
- **Custom Redirect URL:** where customers go after a successful payment. Leave it empty to show the WooCommerce order confirmation page.
- **Webhook URL:** the address to paste into Lenco.

## Orders on hold

An order goes **On hold** when Lenco hasn't confirmed the payment yet, or when the payment doesn't match the order. Read the order's notes and check the payment in your Lenco dashboard before you send the goods. Lenco's reference for the payment starts with `wc-` and the order's ID.

## What is sent to Lenco

You may need this for your privacy notice. When a customer chooses Lenco, your store sends:

- **Customer:** first and last name, email, phone number and billing address.
- **Order:** its ID and number, the number of items, the currency, and the subtotal, discount, tax, shipping and total. The names of the products are not sent.
- **Checkout:** whether it is the classic or Blocks checkout, whether the customer is a guest or on a mobile device, and how many times payment for the order was started.
- **Store:** its name, address on the web and country, and the versions of WordPress, WooCommerce, PHP and this plugin.

Customers enter their card or mobile money details on Lenco's page. Your store never sees them.

To look for new versions, WordPress reads a file from `plugins.lenco.co`. That request names only the plugin's version, not your store.

## License

This plugin is licensed under the Apache License.
