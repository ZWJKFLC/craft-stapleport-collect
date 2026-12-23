# Verification

## Version 1.0.2

The isolated USD and EUR fixtures below also interrupted the transaction immediately after Commerce inserted the successful child. They replayed the notification with and without a saved payment date, verified one paid child and one order completion event, and rejected edits to the gateway, line items or child reference. Changing the EUR conversion before issuance blocked the stale request. Changing it after issuance preserved the signed invoice amount. A loopback EPay 0.1.2 gateway with simulated invoice issuance accepted the PHP client's signed creation and order query. No external fulfillment service or real funds were involved.

## Version 1.0.1

On 2026-12-23 the offline protocol checks and two isolated Commerce runs passed with PHP 8.5.13, Craft CMS 5.12.6, Commerce 5.7.11 and MariaDB 10.11.14. Both used the real Commerce payment service, a local database and a simulated HTTP transport. They exercised the checkout action, duplicate purchase prevention, changed carts and currencies, switched gateways, a successful built-in Dummy payment, previous credentials, signed live notification handling and replay. Each verified payment produced one successful transaction. Neither run used public HTTPS, a browser, concurrent workers or a blockchain transfer.

Use an isolated test project with all mail, automation and fulfillment disabled. The fixture expects store ID 1, Dummy gateway ID 1, enabled Collect purchase gateway ID 2, tax and shipping category IDs 1, and USD as payment currency. Run `COLLECT_DISPOSABLE_STORE=1 php vendor/stapleport/stapleport-collect/tests/commerce.php` from the Craft project root with the test project's database and Craft security settings already exported. For a separate EUR store with a USD per EUR rate of 1.125, also export `COLLECT_EURO_STORE=1`. The test rolls back its database transaction. Use a disposable project because file and event side effects can persist.

## Version 1.0.0

Local integration checks on 2026-12-20 used PHP 8.5, Craft CMS 5.12.6, Commerce 5.7.11 and MariaDB 10.11.14. The extension was installed with a Composer path repository, enabled in Craft, registered in Commerce and saved as a Purchase gateway. The test store used a custom line item and the Commerce payment service. A local test transport routed EPay requests to loopback. The HTTP fixture simulated TLS termination.

- Real Stapleport Testnet (78756) payments used temporary wallets and free native test USDSP. The initial 0.94 USDSP transfer was in block 933, transaction `0x26490429487119e83d6676b754b442b6b491238c1f071490ff49015f505a1192`. A numbered cart for 0.96 USDSP was paid in block 935, transaction `0x073383b56a6d8f12da3926497a3cc943163c50b98f5217bfad4fc81bbf8ee05b`. Both runs returned test_paid with zero merchant notifications. Commerce retained the redirect status, no paid date and incomplete orders. These transfers preceded the EUR addition.
- With simulated BSC settlement, Commerce processed a USD 0.96 order and an EUR 0.96 order at 1.125 USD per EUR. The latter persisted USD 1.08 as the payment amount. Each signed HTTP notification succeeded twice with one successful child transaction. Adding a duplicate merchant ID returned HTTP 409. Calling completion without an authenticated notification did not return success.
- The isolated lab allowed dependency resolution for testing despite 11 Composer advisories on Yii 2.0.55. Follow the security policy of your store and verify dependency updates before deployment.
- No live BSC transfer, production store, public TLS setup, browser checkout or external fulfillment was tested.
