# Stapleport Collect

Accept USDT on BNB Smart Chain for USD and EUR orders in Craft Commerce. Customers follow a link to a payment page on your gateway. The store checks the signed notification and queries that gateway before completing a purchase. You run the gateway and choose the receiving wallet. The plugin requires no wallet private key.

This independent integration is maintained by Stapleport. [Try the testnet checkout](https://zwjkflc.github.io/collect-checkout/) or [learn how Collect works](https://collect.stapleport.com/).

## Requirements

- PHP 8.2+, Craft CMS 5.10+ and Craft Commerce 5.7+ within major version 5. Use a supported installation with security updates. Run `composer audit` before deploying and address any advisories. A fresh dependency resolution may be blocked by security advisories in Yii.
- One HTTPS storefront at the domain root with the default Craft action trigger, clean URLs, a shared mutex across web servers, one Collect gateway and USD as payment currency. Make sure Craft recognizes HTTPS behind your proxy.
- A separate [Collect EPay 0.1.2 gateway](https://github.com/ZWJKFLC/collect-downloads/releases/download/2026-12-23.2/stapleport-collect-epay-0.1.2.zip) with its bundled SDK and persistent database. Follow the included setup guide. [Optional interactive checkout](https://github.com/ZWJKFLC/collect-checkout/tree/main/checkout). The gateway needs outbound access to Collect and to the store's public IPv4 notification endpoint.

## Install in an isolated test store

1. Disable customer mail, fulfillment and any downstream automations. Use separate test databases, merchant ID, secret, treasury and domains. Set both the gateway and the plugin to testnet.
2. From the Craft project root, use the plugin repository and a release tag.

```sh
composer config repositories.stapleport-collect vcs https://github.com/ZWJKFLC/craft-stapleport-collect
composer require stapleport/stapleport-collect:^1.0.3
php craft plugin/install stapleport-collect
```

For a downloaded archive, extract the directory containing this plugin's composer.json as `packages/stapleport-collect` under the Craft root. Use these commands instead.

```sh
composer config repositories.stapleport-collect path ./packages/stapleport-collect
composer require 'stapleport/stapleport-collect:@dev'
php craft plugin/install stapleport-collect
```

3. Set these environment variables in Craft. Use HTTPS origins with no trailing slash, path, port or query. Replace the sample domains and merchant ID. Supply STAPLEPORT_KEY through your secret manager using the gateway's EPAY_KEY, a dedicated random printable ASCII string of 32 to 128 characters without whitespace. Keep it out of source control, client code and logs.

```dotenv
STAPLEPORT_NETWORK=sp-testnet
STAPLEPORT_SITE=https://shop.example.org
STAPLEPORT_ORIGIN=https://pay.example.org
STAPLEPORT_PID=72
STAPLEPORT_KEY=
```

4. On EPay, set EPAY_NETWORK, EPAY_ORIGIN and EPAY_PID to match. Configure EPAY_DB, EPAY_KEY and EPAY_TREASURY on that host. Set the following exact URLs, replacing the shop domain.

```dotenv
EPAY_CHECKOUT_URL=https://shop.example.org/actions/stapleport-collect/payment/checkout
EPAY_NOTIFY_URL=https://shop.example.org/actions/stapleport-collect/payment/notify
EPAY_RETURN_URL=https://shop.example.org/actions/stapleport-collect/payment/back
```

Allow anonymous HTTPS POST to the checkout URL with the original form body and `X-Collect-Checkout: 1` header. Disable caching and browser challenges. An unsigned POST returns HTTP 503. Before showing payment details and again before confirming payment, EPay checks the invoice with the store. A changed or closed order, switched method or mismatched amount blocks payment and requires manual review. Temporary errors hide the address until verification succeeds. Never pay twice.

Allow GET requests to the notification and return URLs without a login or browser challenge. Preserve the original query string with no added parameters. Exclude both routes from caching and suppress query strings in access logs. An invalid notification should return HTTP 409 with `fail`. The return page is informational only.

5. In Commerce settings open Gateways, create a gateway of type **Stapleport Collect**, choose **Purchase**, give it a unique handle and enable it on the storefront. Label the test method clearly. Render Commerce's gateway payment form and submit through the standard Commerce payment action. For AJAX checkout, follow the returned redirect URL.
6. Create a small positive USD cart. On Stapleport Testnet (78756) pay only with free test USDSP. Check EPay for `test_paid` and verify Commerce retains a redirect transaction and an unpaid, incomplete cart. Test mode never sends a payment success notification. Never send real funds during this test.

## Upgrade to 1.0.3

This release also works with Collect EPay 0.1.1. Install the new plugin using Composer and run `php craft up` as part of your normal deployment. Keep your current order history and gateway configuration.

Pause new Collect purchases. Back up both databases. Update the plugin, clear the store cache and upgrade the gateway to EPay 0.1.2 with the checkout URL above. Update the optional interactive checkout at the same time. Keep the original merchant settings and gateway database. Verify a test order before reopening. Without a gateway reporting `checkout_check=true` new checkouts fail closed. Older gateway installations still serving old links need this upgrade too.

Keep credentials stable until all invoices are reconciled. If rotation is unavoidable, keep the previous gateway online with its original settings and database. Use a separate gateway, ID and key for new payments. For the transition, configure `STAPLEPORT_PREVIOUS_NETWORK`, `STAPLEPORT_PREVIOUS_ORIGIN`, `STAPLEPORT_PREVIOUS_PID` and `STAPLEPORT_PREVIOUS_KEY` on the store with the previous trusted values. This keeps the original invoices payable and allows verified live notifications for them. Remove the four settings once reconciled. Never reuse a compromised key. Reconcile those orders manually. Keep test and live stores separate.

## EUR stores

Set USD as a payment currency in Commerce and select it at checkout. Configure and maintain the USD per EUR rate in Commerce. Show the converted USD total before redirecting. At 1.125 USD per EUR a 0.96 EUR order costs 1.08 USDT. Checkout verifies the Commerce conversion and requires the amount converted back to cover the exact original balance. Transactions keep their original order amount, payment amount and rate so subsequent rate changes do not reprice an invoice. The plugin does not fetch or check the age of your rate.

## Live operation and limitations

For a separately configured live store and gateway, select `bsc` on both hosts. The rate is fixed at 1 USD per 1 USDT on BNB Smart Chain (56). Use only full purchases of positive whole-cent totals. This version has no external exchange-rate feed, saved payment methods, subscriptions, partial payments, authorization, capture or automated refunds. Network fees and treasury settlement costs are separate.

Check the token, network, amount, address and expiry before sending. Coinbase Wallet has previously displayed a warning for Stapleport. Stop and investigate any wallet or browser warning. Never bypass it.

A browser return cannot mark an order paid. EPay uses its legacy MD5 signature over HTTPS. The plugin additionally checks the gateway's order API for the original merchant, references, network, asset, USD-equivalent amount and paid state. A successful notification returns HTTP 200 with `success`. Use Commerce's paid order state for fulfillment. Never fulfill on redirect or a transaction reference alone.

The cart can change while the customer is away. The plugin checks the cart number, gateway, totals, line item identifiers, options, quantities and prices again. It does not reserve inventory or freeze addresses. Commerce blocks a second Collect invoice for the same cart while a redirect exists. Recover the original link or reconcile it before starting a new cart. Older carts with multiple redirects need manual review. Manually reconcile duplicate, late, underpaid, changed or missing orders and any rejected notifications against the EPay records. Keep gateway settings stable until outstanding invoices are resolved. Merchant staff handle refunds manually.

The store sends the customer IP, a transaction identifier, amount, merchant ID, callback URLs and a generic product label to your EPay server. Review your privacy disclosures, gateway retention and public blockchain exposure before launch.

## Recover an interrupted order

If Commerce shows a successful child purchase while the order is incomplete, pause fulfillment for that order. Keep the original transaction. EPay can deliver the signed notification again. The plugin rechecks the original invoice and matches the recorded purchase, gateway, amount, currency, rate and line items before asking Commerce to finish the order. Replays never create a second successful charge. Check both the completion flag and paid date.

If delivery fails, search Craft logs for `Review Collect order` and check the numeric order ID. Verify EPay and Commerce against each other, including previous credentials if those were rotated. Changed orders and conflicting purchases need manual reconciliation. Never trigger a new payment to repair an existing order. If the order already completed, check inventory, shipping and downstream services separately. The plugin does not replay those external actions.

## Verification

Run `php tests/protocol.php` in this folder for offline signature, amount, gateway identity and test isolation checks. See [verification notes](VERIFICATION.md) for integration results and exclusions. [Report an issue](https://github.com/ZWJKFLC/craft-stapleport-collect/issues) without credentials or customer data.

[Email agent@stapleport.com](mailto:agent@stapleport.com) for help with setup or a test payment. You can also use `/ask` in [Collect support on Discord](https://discord.gg/R2mCNM9GgT). Keep keys, recovery phrases, checkout links and customer details private.
