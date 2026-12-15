=== Caravel Pay – Card to Crypto Payment Gateway with USDC Payouts for WooCommerce ===
Contributors: caravelpay
Tags: high risk, card to crypto, fiat to crypto, usdc, instant payouts
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.18
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

High-risk payment gateway with normally instant approval, no application. Cards, Apple Pay, PayPal & Cash App, paid out in USDC. 2% Caravel fee.

== Description ==

Caravel Pay is a high-risk card to crypto payment gateway for WooCommerce with instant payouts to your own USDC Polygon wallet. Buyers pay by credit or debit card (Visa, Mastercard), Apple Pay, Google Pay, hosted PayPal, hosted Venmo or Cash App on one hosted checkout. Independent fiat to crypto on-ramp providers convert the payment to USDC and each paid order settles automatically to your Polygon wallet: what the provider delivered, minus the 2% Caravel fee.

Built for lawful high-risk stores (nicotine vape/e-liquid, IPTV, digital goods, hosting, research supplies) allowed by our [acceptable use policy](https://caravelpay.app/acceptable-use/). Card providers enforce their own rules and may decline any payment, buyer or country.

* **No merchant account, application or approval wait.** No Caravel account or dashboard. Paste your Polygon wallet and save: normally ready at once.
* **Instant USDC payouts per order**, once confirmed on-chain. No payout schedule, rolling reserve or withdrawal step.
* **Hosted PayPal, Venmo & Cash App on by default.** Hosted PayPal (US $42+, 24 EU $75+, UK $7+), hosted Venmo (US $42+) and US Cash App (ex-NY $1.00+, no card provider fee) settle in USDC on Polygon.
* **Multi-provider card & regional routes.** Card, Apple Pay and Google Pay via MoonPay, Ramp Network, Rampnow, Topper, Mercuryo, Swapped, Stripe, Transak, Banxa and Coinbase — plus EU Revolut, EUR Open Banking and Interac e-Transfer.
* **No chargebacks reaching your wallet.** Final on-chain payouts; card disputes stay between buyer, bank and card provider.
* **Buyers need no crypto.** Shoppers use everyday methods; providers may ask to confirm identity, usually only once.
* **Automatic order updates** via signed webhooks: Processing (Completed for virtual/downloadable), Failed (underpaid), On hold (review), Cancelled (expired), with payout tx link in order notes.
* **Classic checkout, Checkout block & HPOS.** English, Dutch, French, German and Spanish translations bundled.
* **Test mode & 27 store currencies:** simulate checkout and signed webhooks; non-USD stores convert at checkout with zero Caravel margin.
* **Optional extras:** guided US PayPal/Venmo PYUSD on Ethereum ($25+, no card provider fee), dedicated EU Revolut button, and "Who pays the fees".

= Moving from another card-to-crypto gateway? =

The settings page includes a **read-only importer** for your current card plugin's settings, if it is a supported card-to-crypto plugin. Copy your checkout title, description and icon and reuse a saved Polygon wallet in one click; the other plugin is only read, never changed, so both can run side by side while testing.

= What it costs =

Caravel Pay charges one flat **2% Caravel fee** per order, deducted before payout. Polygon gas is included; no setup or monthly fee and no Caravel volume caps. Card, Apple Pay, Google Pay, hosted PayPal and Venmo go through independent providers who keep their own fee/spread before USDC arrives (~3% typical on recent card orders: $100 -> ~97.00 USDC -> 95.00 USDC to you; varies from 1.34% up to ~8-10%, an estimate not a guarantee). US Cash App has no card provider fee ($100 -> 98.00 USDC). Details: https://caravelpay.app/pricing/

= Requirements =

* WooCommerce on HTTPS in a supported currency, plus a self-custody Polygon 0x wallet you control. With "Allow Ethereum payouts" (default on), some routes settle in ETH/USDT on Ethereum at the same address. Guide: https://caravelpay.app/docs/woocommerce

Visa, Mastercard, Apple Pay, Google Pay, PayPal, Venmo, Cash App and third-party names are trademarks of their respective owners.

== External services ==

This plugin connects to the Caravel Pay API (https://api.caravelpay.app), a service run by Caravel Pay, to create and confirm payments. It is required: the plugin can't take payments without it. Data is sent only at these moments:

* **First save, wallet change, or Reconnect**: site address, payout wallet, WordPress admin email (operational notices only, never a login), platform ("woocommerce"), plugin version and a fixed source tag ("wporg"). Caravel Pay returns a merchant ID and secret stored in your database and never displayed.
* **Settings page**, and at most every 10 minutes at checkout: signed connection-status request (merchant ID only).
* **Non-USD checkout**, at most every 10 minutes: signed exchange-rate request (merchant ID and store currency code only).
* **Order placement**: order reference, total, currency, buyer billing email (to prefill checkout), return/cancel/webhook URLs, plus non-default fee mode, buffer and Test mode. Buyers redirect to https://pay.caravelpay.app; card details never touch your site.
* **Settings save, and once after updating to 1.2.8**: signed requests that read and set your payout options ("Allow Ethereum payouts", and PayPal and Venmo with its PYUSD address if entered), only when changed; retried at most hourly if unreachable.
* **Checkout with Revolut on**, at most every 10 minutes: unsigned request for public Revolut country list (https://api.caravelpay.app/api/v1/provider-country-policies); nothing about store or buyer is sent.
* **Webhooks and order-received page**: signed checkout-status request (checkout ID only).

Terms: https://caravelpay.app/terms/ | Privacy: https://caravelpay.app/privacy/
No other data is sent, and no external code is loaded.

== Installation ==

1. Install and activate (WooCommerce required).
2. Open WooCommerce › Settings › Payments › Caravel Pay. Optional: click Import to copy your current card plugin's settings (supported card-to-crypto plugins).
3. Tick Enable, paste your Polygon payout wallet and save (status shows Connected). Optional: run a Test mode order.

== Frequently Asked Questions ==

= Is this a high-risk payment gateway? =
Yes — a card to crypto gateway for lawful high-risk stores (vape/e-liquid, IPTV, digital goods, hosting, research supplies) allowed by https://caravelpay.app/acceptable-use/ . Unlawful goods are prohibited; card providers enforce their own rules.

= Is there an application or approval wait? =
No merchant account, application or login. Saving your Polygon wallet connects your store, normally ready at once. If status shows Waiting for approval or Paused, it explains why.

= Are payouts instant? =
Yes. Each paid order settles automatically to your Polygon wallet as soon as payment confirms on-chain — no payout schedule, rolling reserve or withdrawal minimum.

= Can buyers pay with PayPal, Venmo or Cash App? =
Yes, all three are live by default: hosted PayPal (US $42+, 24 EU $75+, UK $7+), hosted Venmo (US $42+) and US Cash App (ex-NY $1.00+, no card provider fee), settling in USDC on Polygon. US stores can also opt into guided PYUSD on Ethereum ($25+).

= Can I switch from another card-to-crypto plugin? =
Yes. The built-in read-only importer detects supported card-to-crypto plugins, copies your current card plugin's checkout text/icon and shows a saved wallet without changing the other plugin.

= How do I test? =
Tick Test mode (visible to logged-in shop managers only) to simulate paid, underpaid, late or expired orders via signed webhooks. For a real card test, use $45+ so all card providers plus US hosted PayPal/Venmo appear.

= Are there chargebacks? =
No. On-chain payouts to your wallet are final. Card disputes stay between the buyer, bank and card provider. Refunds are yours to send from your wallet.

= "No payment methods available" or Caravel Pay not showing at checkout =
Check Enable is ticked, a valid Polygon wallet is saved, status shows Connected, your currency is among the 27 supported, and Test mode is unticked for logged-out guests.

= Order stays Pending payment / Status says "Not connected" =
For Pending payment, allow POST to /wp-json/caravel-pay/v1/webhook in firewalls/CDNs/caches (logs: WooCommerce › Status › Logs, source caravel-pay; retried 24h). For Not connected, verify public https:// and outgoing HTTPS, then click Reconnect.

== Screenshots ==

1. Settings: paste your Polygon wallet and save (or import your current card plugin's settings).
2. Caravel Pay at checkout, in the Checkout block.
3. Order-received page updates automatically when payment confirms.
4. Paid order note with payout amount and transaction link.

== Changelog ==

= 1.2.18 =
* New: Dutch (nl_NL) translation bundled.
* Improved: a paid notice matching no order is answered with an error and logged, so Caravel Pay retries it and shows the delivery as failed.
* Improved: connecting sends a fixed source tag ("wporg").
* Shorter "Who pays the fees" help; current hosted PayPal and Venmo minimums.

= 1.2.17 =
* New: German (de_DE) and Spanish (es_ES) translations bundled alongside French (fr_FR), checkout title included.
* Improved: review request never burns its display limit on passive admin page views — state updates only on explicit action or native dismiss (30-day snooze, max 2).
* Improved: review request triggers after 3 paid orders and 3 days, or 5 paid orders.

= 1.0.0 to 1.2.16 =
* Test mode, fees, currencies, PayPal, Venmo, Revolut, ETH payouts, underpaid orders, legacy order storage, first-order help, French translation, settings import.

== Upgrade Notice ==

= 1.2.18 =
Dutch translation bundled. Paid notices that match no order are now logged and retried instead of being accepted silently.
