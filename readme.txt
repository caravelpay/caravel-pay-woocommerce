=== Caravel Pay – Card to Crypto Payment Gateway with USDC Payouts for WooCommerce ===
Contributors: caravelpay
Tags: high risk, card to crypto, fiat to crypto, usdc, payment gateway
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.16
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Card payments for high-risk stores: buyers pay by card, Apple Pay or Google Pay, you get USDC in your own wallet. No application. 2% Caravel fee.

== Description ==

Caravel Pay is a card to crypto payment gateway for WooCommerce. Buyers pay by card, Apple Pay or Google Pay on a hosted page, an independent card provider turns the payment into USDC (fiat to crypto), and each paid order is paid out to your own Polygon wallet: what the provider delivered, minus the 2% Caravel fee.

It is made for stores that card processors often turn away as high-risk, as long as what you sell is allowed by the [acceptable use policy](https://caravelpay.app/acceptable-use/). Card providers have their own rules and can decline a payment.

* **No application, no approval wait.** No account, no business documents, no dashboard. Paste your payout wallet and save: the store is normally ready at once.
* **USDC payouts per order**, as soon as the payment confirms. No payout schedule, nothing to withdraw.
* **No chargebacks.** A payout is a final on-chain transfer to a wallet only you control, so nobody, Caravel Pay included, can pull it back. If a buyer disputes the card payment, that is between the buyer, their bank and the card provider.
* **Buyers need no crypto.** The card provider may ask them to confirm who they are, usually only the first time.
* **Orders update themselves** from signed webhooks: Processing (Completed for virtual, downloadable orders) when paid, Failed when underpaid, On hold under review, Cancelled when expired. A note shows the payout and its transaction.
* **Classic checkout, Checkout block and HPOS.** The plugin is in English and French.
* **Test mode**: try the whole checkout with no real payment.
* **Your own currency**: US dollars, euros, pounds and 24 more, converted to US dollars when the buyer pays.
* **Optional:** PayPal and Venmo for US buyers (paid out in PYUSD on Ethereum), a separate Revolut choice, and who pays the fees (check local rules on card surcharges).
* **Moving from another card-to-crypto gateway?** The settings page can copy the checkout title, description and icon of the PayGate plugin and other supported card-to-crypto plugins, and shows a saved payout wallet. The other plugin is only read, never changed.

= What it costs =

Caravel Pay charges one fee: the 2% Caravel fee on each payment, taken before your payout is sent. It includes the network gas. No setup or monthly fee.

A card payment goes through an independent card provider. Your buyer pays the order total, and most card providers keep their own fee out of it before the USDC arrives. About 3% is typical of recent card orders: on a $100 order, 97.00 USDC arrives and you receive 95.00 USDC. It varies by provider, payment method, country and order size: some orders arrive in full, and a few routes keep up to about 8-10%. An estimate, not a guarantee. Details: https://caravelpay.app/pricing/

= Requirements =

* WooCommerce on a site served over HTTPS, in a supported currency.
* A Polygon address you control, for payouts. With "Allow Ethereum payouts" (the default), some arrive as ETH or USDT on Ethereum at the same address.

Guide: https://caravelpay.app/docs/woocommerce

Visa, Mastercard, Apple Pay and Google Pay are trademarks of their owners.

== External services ==

This plugin connects to the Caravel Pay API (https://api.caravelpay.app), a service run by Caravel Pay, to create payments and confirm them. It is required: the plugin can't take payments without it. The plugin sends data only at these moments:

* **When you save the settings for the first time, change the payout wallet, or click Reconnect**: your site address, your payout wallet address, your WordPress admin email address (used only for operational notices, never for a login), the platform name ("woocommerce") and the plugin version. Caravel Pay answers with a merchant ID and secret, which the plugin stores in your database and never displays.
* **On the plugin's settings page**, and at most every 10 minutes when checkout is shown: a signed request for your connection status (merchant ID only).
* **When checkout is shown in a store that doesn't price in US dollars**, at most every 10 minutes: a signed request for the current exchange rate (merchant ID and your store's currency code only), so the buyer can be shown an estimate in US dollars.
* **When a buyer places an order with Caravel Pay**: the order reference, order total, currency, the buyer's billing email address (to prefill the payment page), and your store's return, cancel and webhook URLs, plus your "Who pays the fees" choice, exchange-rate buffer and Test mode when they aren't the defaults. The buyer is then redirected to https://pay.caravelpay.app, where they enter their payment details with Caravel Pay's card providers. Card details never pass through your site.
* **When you save the settings, and once after updating to 1.2.8**: signed requests that read and set your payout options ("Allow Ethereum payouts", and PayPal and Venmo with its PYUSD address if you entered one), only when they changed. Retried at most once an hour if Caravel Pay can't be reached.
* **When checkout is shown with the Revolut choice turned on**, at most every 10 minutes: an unsigned request for Caravel Pay's public list of the countries Revolut serves (https://api.caravelpay.app/api/v1/provider-country-policies). Nothing about your store, the order or the buyer is sent; the buyer's billing country is compared with the list on your own site.
* **When Caravel Pay sends a webhook to your site, and while the buyer views the order-received page**: a signed request for the checkout's current status (checkout ID only).

Caravel Pay terms of service: https://caravelpay.app/terms/
Caravel Pay privacy policy: https://caravelpay.app/privacy/

No other data is sent, and no code is loaded from outside the plugin.

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Go to WooCommerce › Settings › Payments › Caravel Pay, turn on Enable, paste your Polygon payout wallet and save. The status line shows Connected.
3. Optional: place a test order with Test mode on (no real payment).

== Frequently Asked Questions ==

= Is this a high-risk payment gateway? =

It is a card to crypto gateway for stores that card processors often turn away, as long as what they sell is allowed by the acceptable use policy: https://caravelpay.app/acceptable-use/ . Each card provider has its own rules and can decline a payment, a buyer or a country.

= Is there an application or an approval wait? =

No application and no login. Saving your payout wallet connects the store, and it is normally ready at once. If the status line says Waiting for approval or Paused, it says why.

= How do I test before my first real order? =

Tick Test mode: only logged-in shop managers then see Caravel Pay, the payment page lets you pick the outcome (paid, underpaid, late, expired) and you get signed test webhooks. Test orders go On hold with a "TEST — not paid" note. For a real card test, use an order of $30 or more: under $30, some card providers are hidden from your buyer.

= Are there chargebacks? Can a payout be reversed? =

No. A payout is a final on-chain transfer to a wallet only you control, so check the address twice. If a buyer disputes the card payment, that is between the buyer, their bank and the card provider. Refunds are yours to send, from your wallet.

= Can buyers pay with PayPal or Venmo? =

Yes, US buyers, once you tick "PayPal and Venmo (US buyers)". They send PYUSD on Ethereum; you receive it minus the 2% Caravel fee, at an Ethereum address you control.

= Caravel Pay doesn't show at checkout =

Make sure Enable is on, a payout wallet is saved, the status line says Connected, and the store currency is supported.

= An order stays on Pending payment after paying =

The webhook is probably not reaching your store. Check that no security plugin, firewall, CDN rule, maintenance mode, password or page cache blocks POST requests to /wp-json/caravel-pay/v1/webhook. Every webhook is logged under WooCommerce › Status › Logs (source caravel-pay) and retried for up to 24 hours.

= The status line says "Not connected" =

The line shows the reason. Your site needs a public https:// address and outgoing HTTPS requests, and the wallet must be a Polygon address you control. Fix it, then click Reconnect.

= My store doesn't price in US dollars. Does it work? =

Yes: US dollars, euros, pounds and 24 more (list in the guide). When a buyer chooses Caravel Pay, the order total is converted to US dollars at that moment's rate: buyers are charged in US dollars and you are paid in USDC.

== Screenshots ==

1. Settings: paste your Polygon payout wallet and save.
2. Caravel Pay at checkout, in the Checkout block.
3. The order-received page updates by itself when the payment is confirmed.
4. A paid order: the note shows the payout and its transaction link.

== Changelog ==

= 1.2.16 =
* New: French translation of the plugin, the checkout title included.
* The review request (after 3 paid orders and 7 days, at most twice) can also show on the Orders list or a paid order.
* The settings import reads more plugins.

= 1.2.15 =
* New: help before your first paid order, and one review request on the settings page.
* Site-check webhooks are no longer logged.

= 1.0.0 to 1.2.14 =
* Test mode, fees, currencies, PayPal, Venmo, Revolut, ETH payouts, underpaid orders, legacy order storage.

== Upgrade Notice ==

= 1.2.16 =
French translation of the plugin, and the settings import recognises more card-to-crypto plugins.
