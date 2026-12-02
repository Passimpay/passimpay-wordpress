=== PassimPay for WooCommerce ===
Tags: woocommerce, payment gateway, cryptocurrency, payments, crypto
Tested up to: 7.1
Stable tag: 2.0.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Plugin URI: https://github.com/Passimpay/passimpay-wordpress

Accept card and cryptocurrency payments in WooCommerce through the PassimPay payment service.

== Description ==

PassimPay for WooCommerce adds PassimPay as a payment gateway in WooCommerce. Depending on the merchant's PassimPay project configuration, customers can pay by bank card, cryptocurrency, or both.

The plugin provides two payment modes:

* **Generate address:** requests a cryptocurrency payment address and displays the address, optional destination tag, amount, network, and QR code on the order confirmation page.
* **Redirect to PassimPay:** creates a PassimPay payment order and redirects the customer to the PassimPay payment page.

The merchant must have a PassimPay account and configure the Platform ID, API Key, payment mode, and notification URL.

**Source code:** https://github.com/Passimpay/passimpay-wordpress

**Required plugin:** WooCommerce.

**Important currency limitation:** In address-generation mode, the current amount calculation is based on the PassimPay USD rate and does not first convert a non-USD WooCommerce order currency into USD.

== Installation ==

1. Install and activate WooCommerce.
2. Upload the PassimPay for WooCommerce ZIP through **Plugins > Add New > Upload Plugin**.
3. Activate the plugin.
4. Go to **WooCommerce > Settings > Payments** and open PassimPay for WooCommerce.
5. Enter the Platform ID and API Key from your PassimPay account.
6. Select the payment mode and payment types available in your PassimPay project.
7. Copy the notification URL shown in the gateway settings into the notification settings of your PassimPay project.
8. Save the settings and place test orders in each enabled payment mode.

For card payments, make sure that **Cards / Bank transfer** is enabled in the PassimPay project settings. In redirect mode, configure the return pages in PassimPay if required by your project.

== Frequently Asked Questions ==

= What do I need to use this plugin? =

You need WordPress, WooCommerce, a PassimPay account, and a configured PassimPay project with its Platform ID and API Key.

= Where do I find the notification URL? =

Open **WooCommerce > Settings > Payments > PassimPay for WooCommerce**. Copy the Notification URL and save it in the notification settings of your PassimPay project. The URL must point to the same WordPress installation where the plugin is active.

= Why are cryptocurrency payments unavailable? =

Check that the Platform ID and API Key are correct, that the selected currency/network is enabled in your PassimPay project, and that your server can make outbound HTTPS requests to the PassimPay API.

= Does address-generation mode support every WooCommerce currency? =

Not in this release. The current calculation assumes the WooCommerce order currency is USD. Do not enable this mode for non-USD order currencies unless you have independently corrected and tested the conversion.

= Does the plugin support the WooCommerce Checkout Block and HPOS? =

Yes. The plugin includes a Checkout Blocks payment-method integration, and order metadata is accessed through WooCommerce order CRUD methods, so it works with HPOS (High-Performance Order Storage) enabled. Both integrations have been tested with the current release.

== External Services ==

This plugin connects to the PassimPay service to retrieve payment currencies, create payment addresses or payment orders, and verify payment status.

PassimPay is a third-party payment processing service. By using this plugin, the merchant and the customer interact with PassimPay's services. PassimPay's Terms of Use are available at https://passimpay.io/terms and its Privacy Policy is available at https://passimpay.io/privacy. Merchants should review these documents before enabling the gateway.

The plugin sends the following information to PassimPay API endpoints on `api.passimpay.io`:

* Platform ID and API authentication signature.
* WooCommerce order ID.
* Order amount and store currency when creating a redirected payment order.
* Selected Passimpay payment/currency ID when requesting a cryptocurrency address.
* Platform ID and order ID when checking payment status.

The plugin uses these Passimpay API endpoints:

* `https://api.passimpay.io/v2/currencies` — retrieves the currencies and networks enabled for the configured platform.
* `https://api.passimpay.io/v2/address` — requests a cryptocurrency payment address.
* `https://api.passimpay.io/v2/createorder` — creates a redirected payment order.
* `https://api.passimpay.io/v2/orderstatus` — verifies the payment status before the WooCommerce order is marked as paid.

In address-generation mode, the customer's browser also requests a QR image from `https://payment.passimpay.io/qr-code/default/{address}`. The cryptocurrency address is included in the request URL and is therefore disclosed to the QR service when the image is loaded.

The plugin does not contain a separate analytics or telemetry integration. PassimPay processes payment information under its own service terms and privacy practices. Merchants should review the current PassimPay terms and privacy information before enabling the gateway.

== Changelog ==

= 2.0.5 =
* Initial public release.
* Moved order payment metadata access to WooCommerce order CRUD methods.
* Removed temporary checkout debug notices and diagnostic logging of payment/API payloads.
* Added a guard for an unavailable WooCommerce checkout session in the currency-selection AJAX handler.
* Added plugin text-domain and dependency headers.
* Added WordPress.org readme and external-service disclosure.

= 2.0.4 =
* Previous upstream version supplied for this audit.
