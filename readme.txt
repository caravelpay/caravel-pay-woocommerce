=== Caravel Pay – Card to Crypto Payment Gateway with USDC Payouts for WooCommerce ===
Contributors: caravelpay
Tags: high risk, card to crypto, fiat to crypto, usdc, payment gateway
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

High-risk WooCommerce payment gateway, normally instant approval, no application. Cards, Apple Pay, PayPal, Cash App. USDC payouts. 2% Caravel fee.

== Description ==

Caravel Pay is a high-risk card to crypto payment gateway for WooCommerce with instant payouts to your own USDC Polygon wallet. Buyers pay by credit or debit card (Visa, Mastercard), Apple Pay, Google Pay, hosted PayPal, hosted Venmo or Cash App on one hosted checkout. Independent fiat to crypto on-ramp providers convert each payment to USDC, and it settles automatically to your Polygon wallet: what the provider delivered, minus the 2% Caravel fee.

https://www.youtube.com/watch?v=iiNEKq2Y1WM

Built for lawful high-risk stores (nicotine vape/e-liquid, peptides, IPTV, digital goods, hosting, research supplies) allowed by our [acceptable use policy](https://caravelpay.app/acceptable-use/). Card providers enforce their own rules and may decline any payment, buyer or country.

* **Normally instant approval: no application or merchant account.** No Caravel account or dashboard. Paste your Polygon wallet and save: normally ready at once.
* **Instant USDC payouts per order**, once confirmed on-chain. No payout schedule, rolling reserve or withdrawal step. Some card routes pay USDC on Ethereum, to the same address.
* **Hosted PayPal, Venmo & Cash App on by default.** Hosted PayPal (US $42+, 24 EU $75+, UK $7+), hosted Venmo (US $42+) and US Cash App (ex-NY $1.00+) settle in USDC on Polygon.
* **Multi-provider card & regional routes.** Card, Apple Pay and Google Pay via MoonPay, Ramp Network, Rampnow, Topper, Mercuryo, Swapped, Stripe, Transak, Banxa and Coinbase — plus EU Revolut, EUR Open Banking and Interac e-Transfer.
* **Bitcoin, on-chain and Lightning.** On every store, nothing to set up. Exchanged during the payment, so you receive USDC on Polygon, minus the 2% Caravel fee.
* **No chargebacks reaching your wallet.** Final on-chain payouts; card disputes stay between buyer, bank and card provider.
* **Buyers need no crypto.** Shoppers use everyday methods; providers may ask to confirm identity, usually only once.
* **Automatic order updates** via signed webhooks: Processing (Completed for virtual/downloadable), Failed (underpaid), On hold (review), Cancelled (expired), with payout tx link in order notes.
* **Classic checkout, Checkout block & HPOS.** English, Dutch, French, German and Spanish bundled.
* **Test mode & 27 store currencies:** simulate signed webhooks; non-USD stores convert at checkout with zero Caravel margin.
* **Optional extras:** EU Revolut button, "Who pays the fees", and checks for a hidden checkout or a blocked webhook.

= Moving from another card-to-crypto gateway? =

The settings page includes a **read-only importer** for supported card-to-crypto plugins: copy the checkout title, description and icon and reuse a saved Polygon wallet in one click. The other plugin is never changed, so both can run side by side while testing.

= What it costs =

One flat **2% Caravel fee** per order, deducted before payout. Polygon gas is included; no setup or monthly fee and no Caravel volume caps.

Independent payment providers keep their own fee and spread first: from under 1% up to about 10% depending on the method, about 5% on average on card orders in mid-December 2026, and more on small orders. Example: $100 -> about 95 USDC arrives -> about 93 USDC to you. An estimate, not a guarantee; rates change. Details: https://caravelpay.app/pricing/

= Requirements =

* WooCommerce on HTTPS in a supported currency and a self-custody Polygon 0x wallet you control. With "Allow Ethereum payouts" (default on), some routes settle in USDC, USDT or ETH on Ethereum at the same address. Guide: https://caravelpay.app/docs/woocommerce

Visa, Mastercard, Apple Pay, Google Pay, PayPal, Venmo, Cash App and third-party names are trademarks of their respective owners.

== External services ==

This plugin connects to the Caravel Pay API (https://api.caravelpay.app), a service run by Caravel Pay, to create and confirm payments. It is required: the plugin can't take payments without it. Data is sent only at these moments:

* **First save, wallet change, or Reconnect**: site address, payout wallet, WordPress admin email (operational notices only, never a login), platform ("woocommerce"), plugin version and a fixed source tag ("wporg"). Caravel Pay returns a merchant ID and secret stored in your database and never displayed.
* **Settings page**, "Check again", a refused site address, and at most every 10 minutes at checkout: signed connection-status request (merchant ID only).
* **Non-USD checkout**, at most every 10 minutes: signed exchange-rate request (merchant ID and store currency code only).
* **Order placement**: order reference, total, currency, buyer billing email (to prefill checkout), return/cancel/webhook URLs, plus non-default fee mode, buffer and Test mode. Buyers redirect to https://pay.caravelpay.app; card details never touch your site.
* **Settings save, and once after updating to 1.2.8 or 1.3.0**: signed requests that read and set your payout options ("Allow Ethereum payouts"), only when changed; retried at most hourly if unreachable.
* **Checkout with Revolut on**, at most every 10 minutes: unsigned request for public Revolut country list (https://api.caravelpay.app/api/v1/provider-country-policies); nothing about store or buyer is sent.
* **Webhooks, order-received page, and "Check latest webhook delivery" on an order**: signed checkout-status request (checkout ID only).

Terms: https://caravelpay.app/terms/ | Privacy: https://caravelpay.app/privacy/
No other data is sent, and no external code is loaded.

== Installation ==

1. Install and activate (WooCommerce required).
2. Open WooCommerce › Settings › Payments › Caravel Pay. Optional: click Import to copy your current card plugin's settings.
3. Tick Enable, paste your Polygon payout wallet and save (status shows Connected). Optional: run a Test mode order.

== Frequently Asked Questions ==

= Is this a high-risk payment gateway? =
Yes — a card to crypto gateway for lawful high-risk stores (vape/e-liquid, peptides, IPTV, digital goods, hosting, research supplies) allowed by https://caravelpay.app/acceptable-use/ . Unlawful goods are prohibited; card providers enforce their own rules.

= Is there an application or approval wait? =
No merchant account, application or login. Saving your Polygon wallet connects your store, normally ready at once.

= What does Caravel Pay cost? =
A flat 2% Caravel fee per order. The payment provider keeps its own fee first, about 5% on average on recent card orders: $100 -> about 93 USDC to you, an estimate. See "What it costs".

= What wallet do I need for USDC payouts? =
A self-custody Polygon 0x wallet you control (MetaMask, Rabby or a hardware wallet), not a contract or exchange deposit address. Some card routes pay USDC on Ethereum to that same address.

= Are payouts instant? =
Yes. Each paid order settles to your wallet once payment confirms on-chain: no payout schedule, rolling reserve or withdrawal minimum.

= Do buyers need crypto? Which payment methods work? =
No. They pay in 27 store currencies by card, Apple Pay, Google Pay, hosted PayPal/Venmo, US Cash App, EU Revolut, EUR Open Banking or Interac e-Transfer. What shows depends on country, currency and amount.

= Can buyers pay with Bitcoin? =
Yes, on-chain or over Lightning, under Crypto wallet on the checkout. You get USDC on Polygon, minus the 2% Caravel fee. The exchange cost is in the BTC amount they see, usually 1-3% above the order total. Lightning usually takes seconds, on-chain 10-60 minutes. Shown on eligible orders.

= Can I switch from another card-to-crypto plugin? =
Yes. The read-only importer copies its checkout text and icon and shows a saved wallet.

= How do I test? =
Tick Test mode (shop managers only) to simulate paid, underpaid, late or expired orders via signed webhooks. For a real card test, use $45+: some card providers and US hosted PayPal/Venmo are hidden below that.

= Are there chargebacks? =
No. On-chain payouts to your wallet are final. Card disputes stay between the buyer, bank and card provider. Refunds are yours to send from your wallet.

= "No payment methods available" or Caravel Pay not showing at checkout =
"Checkout checks" on the settings page names what hides it: Enable unticked, no valid Polygon wallet, status not Connected, a changed site address, an unsupported currency, or Test mode still on.

= Order stays Pending payment / Status says "Not connected" =
For Pending payment, allow POST to /wp-json/caravel-pay/v1/webhook in firewalls/CDNs/caches (logs: WooCommerce › Status › Logs, source caravel-pay; retried 24h). For Not connected, verify public https:// and outgoing HTTPS, then click Reconnect.

== Screenshots ==

1. Settings: paste your Polygon wallet and save (or import your current card plugin's settings).
2. Caravel Pay at checkout, in the Checkout block.
3. Order-received page updates automatically when payment confirms.
4. Paid order note with payout amount and transaction link.

== Changelog ==

= 1.3.0 =
* Fixed: unticking "Allow Ethereum payouts" also turns off USDC on Ethereum.
* Changed: the review request shows after 2 paid orders; a review link ends the settings page.
* Fixed: shop address notice for http shops and test copies.

= 1.2.22 =
* New: a notice with Reconnect when your site address changed.

= 1.0.0 to 1.2.21 =
* First releases.

== Upgrade Notice ==

= 1.3.0 =
With "Allow Ethereum payouts" unticked, all payouts now stay on Polygon.
