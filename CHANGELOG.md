# Changelog

## 1.0.3 - 2026-12-29

- Listed email first for plugin setup and testing questions.

## 1.0.2 - 2026-12-23

- Finish an interrupted order after a verified notification when Commerce has already recorded the matching purchase.
- Check the stored order state before acknowledging successful payment. Log conflicting records for review.
- Cover interrupted order completion, replay and exchange rate changes with Commerce fixtures.

## 1.0.1 - 2026-12-23

- Requires Collect EPay 0.1.1 with a signed checkout URL to verify the cart, amount and selected gateway before showing payment details and confirming payment.
- Prevents repeat Collect invoices for a cart with a redirect transaction.
- Supports an optional previous gateway configuration to reconcile outstanding invoices during credential rotation.

## 1.0.0 - 2026-12-20

- Added a Craft Commerce 5 offsite purchase gateway for full USD and EUR orders paid in USDT on BNB Smart Chain.
- Added signed notification checks, server-side order verification, duplicate handling and a separate Stapleport Testnet mode.
