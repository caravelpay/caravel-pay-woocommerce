# Caravel Pay for WooCommerce

Accept card, Apple Pay, Google Pay and Bitcoin in WooCommerce and receive USDC on Polygon in your own wallet, minus the 2% Caravel fee.

Caravel Pay adds a hosted checkout to WooCommerce. Buyers pay by card, Apple Pay or Google Pay, in Bitcoin (Lightning or on-chain), or directly with USDC, USDC.e or POL on Polygon. Each paid order is sent straight to your own Polygon wallet. There is no account to create, no dashboard and nothing to withdraw.

- Paste your payout wallet and save. The plugin connects your store and keeps its API credentials for you.
- Works with the classic checkout and the Checkout block, and with High-Performance Order Storage (HPOS).
- Orders update themselves from signed webhooks; every paid order gets a note with the payout and the Polygon transaction.
- Prices in your own currency: US dollars, euros, pounds and 24 more.
- You choose who pays the fees: you (the default), or your buyer.

![The Caravel Pay settings in WooCommerce](.wordpress-org/screenshot-1.png)

## Watch the setup (2:12)

[![Video: install Caravel Pay on WooCommerce and take your first payment](https://img.youtube.com/vi/iiNEKq2Y1WM/hqdefault.jpg)](https://www.youtube.com/watch?v=iiNEKq2Y1WM)

[Install Caravel Pay on WooCommerce and take your first payment](https://www.youtube.com/watch?v=iiNEKq2Y1WM), on YouTube.

## How buyers can pay

| Method | When it is offered |
|---|---|
| Card, Apple Pay, Google Pay | Depends on the buyer's country, the order size and the card provider |
| Hosted PayPal, Venmo, Cash App, Revolut, Interac | Regional, on eligible orders |
| Bitcoin over Lightning | Orders up to $300, usually confirmed in seconds |
| Bitcoin on-chain | Orders from $20 to $300, usually confirmed in 10 to 60 minutes |
| USDC, USDC.e or POL on Polygon | From the buyer's own wallet |

Bitcoin needs no setup. Buyers find it under **Crypto wallet** on the payment page. It is exchanged during the payment and reaches you as USDC, so you never hold bitcoin. Details: <https://caravelpay.app/docs/payouts#bitcoin>.

## Requirements

- WordPress 6.6 or newer with WooCommerce 9.0 or newer, PHP 7.4 or newer, served over HTTPS.
- A Polygon address you control, for payouts.

## Install

1. Install **Caravel Pay** directly from [WordPress.org](https://wordpress.org/plugins/caravel-pay/) (**Plugins › Add New Plugin**, search for `Caravel Pay`), or download `caravel-pay-woocommerce.zip` from the [latest release](https://github.com/caravelpay/caravel-pay-woocommerce/releases/latest) and upload it under **Plugins › Add New Plugin › Upload Plugin**.
2. Click **Activate Plugin**.
3. Go to **WooCommerce › Settings › Payments › Caravel Pay**, turn on **Enable**, paste your Polygon payout wallet and click **Save changes**. The status line shows **Connected**.
4. Place a cheap test order in a private browser window and pay it.

### With Composer

WPackagist mirrors the WordPress.org version, so Composer-managed sites can use it today:

```sh
composer config repositories.wpackagist composer https://wpackagist.org
composer require wpackagist-plugin/caravel-pay
```

The full guide, with troubleshooting, is at <https://caravelpay.app/docs/woocommerce>. `readme.txt` in this repository is the WordPress.org readme: it lists what the plugin sends to the Caravel Pay API and when.

## What it costs

Caravel Pay charges one fee: the 2% Caravel fee on each payment, taken from the payment before your payout is sent. There is no setup fee and no monthly fee. A card payment goes through an independent card provider, which keeps its own fee out of what the buyer pays, so less than the order total usually arrives. About 5% is typical of recent card orders, and it varies with the provider, country and order size. On a $100 card order where the provider keeps $5, you receive 93.00 USDC. Bitcoin and USDC payments have no card provider: a $100 order pays out about 98 USDC. Details: <https://caravelpay.app/pricing/>.

## This repository

The repository holds the plugin exactly as it is released: the files in the release zip, this README, `composer.json`, and the WordPress.org artwork in `.wordpress-org/`.

## Download

- [Latest release](https://github.com/caravelpay/caravel-pay-woocommerce/releases/latest): `caravel-pay-woocommerce.zip`, with `SHA256SUMS`.
- The same file is at <https://caravelpay.app/plugins/#woocommerce>, and its checksum is in <https://caravelpay.app/download/SHA256SUMS>.

## Docs and support

- Guide: <https://caravelpay.app/docs/woocommerce>
- API reference: <https://caravelpay.app/docs/>
- Questions and bug reports: [hello@caravelpay.app](mailto:hello@caravelpay.app), or open an issue here.

## Licence

GPL-2.0-or-later. See `license.txt`.
