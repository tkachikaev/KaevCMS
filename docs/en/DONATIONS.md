# Donations

Donations 1.17.22 tops up the [CMS wallet](WALLET.md) through nine payment providers. Owners use their own merchant accounts; KaevCMS is not a payment intermediary.

## Configure from the administration panel

1. Deploy CMS at a public HTTPS address with MySQL/MariaDB. Enable Donations under **Modules**; after an update, approve the new module version and apply pending migrations.
2. Set active coin prices under **Donations → Currencies and prices**.
3. Open **Payment systems**, select a provider, save merchant credentials and supported currencies.
4. Copy the displayed notification URL to the merchant dashboard. Configure additional return URLs when shown.
5. Optionally check the connection and make a test payment. Enable payments using the normal provider switch.

New providers are disabled by default. Production requires HTTPS, MySQL/MariaDB, debugging off, valid credentials and active rates. The CMS explains missing prerequisites. No donation-specific .env edits or Artisan commands are required.

If the PrimePayments migration fails on 0.64.2, update CMS to 0.64.3 or later, back up the database and apply the pending Donations update. Do not remove the module or manually edit its migration history.

## Providers and order currencies

| Provider | Order currencies |
|---|---|
| YooMoney | RUB |
| FreeKassa (Alpha) | RUB, USD, EUR, UAH, KZT |
| PayPal Orders v2 (Alpha) | PayPal-supported currencies with compatible precision |
| ENOT.io (Alpha) | RUB, USD, EUR, UAH |
| LAVA Business (Alpha) | RUB |
| PrimePayments (Alpha) | RUB, USD, EUR, UAH |
| Pally (Alpha) | RUB, USD, EUR |
| Antilopay (Alpha) | RUB |
| BetaTransfer (Alpha) | CMS registry currencies available to the merchant |

Actual payment methods and currencies depend on the merchant. Settlement currency, cryptocurrency and payment method are not necessarily the order currency. New Alpha integrations have not completed real merchant acceptance.

## YooMoney

Enter the wallet number and HTTP notification secret. Configure the displayed callback in YooMoney. The **Test** button waits up to five minutes for a signed test notification sent from the merchant dashboard, without transferring money or crediting coins. An invalid signature does not interrupt the wait for a valid notification. Real payments are processed independently.

Credit verification uses the amount debited from the payer (withdraw_amount), not the net amount after fees. Verify that your wallet's terms permit these payments.

## FreeKassa

- Save merchant ID, Secret 1, Secret 2, API key and currencies. Configure POST /payments/freekassa/notify.
- Maintain allowed callback IPs using the [official documentation](https://docs.freekassa.net/). The initial list is not automatically synchronized; only saved addresses are used. An empty list blocks callbacks.
- Behind Cloudflare/nginx, trust only actual immediate proxy IPs or CIDRs. The proxy must append the real client IP to X-Forwarded-For.
- For test purchases (1–100 units of the selected currency), select Test in CMS and enable test mode separately in the FreeKassa dashboard. CMS cannot toggle merchant sandbox remotely. For real payments, disable merchant test mode and select Live.
- For lost callbacks, reconcile from order details: the merchant API verifies the paid transaction against the original UUID, amount and currency. The canonical ID comes from the API, not an assumed equivalence of intid and fk_order_id.
- Up to four previous Secret 2 keys for the same merchant can be retained for 24 hours for previously prepared orders.

## PayPal

See [PayPal Orders v2](PAYPAL.md). Sandbox and Live credentials are separate; Sandbox never credits coins.

## ENOT.io

Shop ID, API key, webhook key; /payments/enot/notify. Connection checks read tariffs. Separate test invoices are in RUB (1–1000). Before retrying a pending credit, CMS checks the current API status. Shop changes are protected while attempts remain outstanding; previous signing keys for the same shop may remain eligible for 24 hours for previously prepared orders. [API](https://docs.enot.io/e/new/authentication).

## LAVA Business

Shop ID, API secret, additional webhook key; /payments/lava/notify. RUB, test 1–1000 RUB (default 10). Connection checks read tariffs, and reconciliation can restore the original open invoice link within the order lifetime. [API](https://developer.lava.ru/).

## PrimePayments

Project ID and two distinct secret words; /payments/primepayments/notify (status_url). Test 1–1000 units of the selected currency, subject to merchant minimum. If the invoice ID is lost, Owner/Administrator can provide the original ID from the merchant dashboard; no replacement invoice is created. Missing currency in getOrderInfo is accepted only with saved evidence of the original successful Create; otherwise explicit currency confirmation is required. [API](https://primepayments.ru/doc/?page=api_v2).

## Pally (PayPalych)

Shop ID, API token and optional separate signature token. Result/Refund/Chargeback URL: /payments/pally/notify; Success/Fail: /payments/pally/return. Browser return does not prove payment. Test 1–1000 units of the selected currency, subject to merchant minimum. USD/EUR depend on the shop. [Website](https://pally.info/).

## Antilopay

Project ID, Secret ID, private RSA Secret Key and Antilopay public Callback Key (PEM or Base64; OpenSSL required). /payments/antilopay/notify. RUB, test 1–1000 RUB. Reconciliation uses the original order reference; refunds are checked through the API. Outstanding invoices permit same-project key replacement only after verified access with unchanged Callback Key. [Website](https://antilopay.com/).

## BetaTransfer

API Key and API Secret; the key must allow account information requests. /payments/betatransfer/notify. Connection checks display order currencies when the merchant returns payment methods. Merchant balance amounts do not prove the order amount. Partial, excess or ambiguous amounts and legacy Info without order reference require manual review. Test up to 1000 units of the selected currency. Same-token secret replacement requires verified API access; unresolved payments protect credential changes. [API](https://docs.betatransfer.io/).

## Testing and reconciliation

Connection checks and test invoices for new providers are optional. A connection check does not prove webhook delivery. Tests for LAVA, ENOT.io, PrimePayments, Pally, Antilopay and BetaTransfer create separate real merchant invoices, not Sandbox: paying uses real funds. Limits depend on the provider. Test invoices never create player orders or credit coins or bonuses. API and webhook states are displayed separately.

If invoice creation is uncertain or a callback is lost, open the original order and use provider API reconciliation where available. Do not recreate the same invoice after a timeout; check the merchant dashboard if evidence is insufficient. Reconcile outstanding invoices before changing credentials. Refunds and disputes never automatically debit previously credited coins; uncertain credits require review.

127.0.0.1 cannot receive external webhooks. Local automated tests do not replace a real merchant payment or webhook delivery.

## Top-up bonuses

In **Donations → Bonuses**, enable bonuses and set currency-specific thresholds (e.g. 500 RUB — 10%, 1000 RUB — 15%). The highest qualifying gross order amount before fees applies, without stacking. Bonus coins are rounded down and fixed at order creation. Settings changes do not affect existing orders. Bonuses are disabled by default.

Apply the Donations database update before opening bonuses. A normal installation needs no triggers or additional database privileges. Do not restore only CMS files to a version without bonus support: the old handler cannot honor promised bonuses. Use the supported updater and consistent file/database recovery.

If the database previously ran the QA build that installed `donation_bonus_settlement_amount`, have the database administrator verify its removal after updating. A MySQL/MariaDB account without the `TRIGGER` privilege can miss the old trigger during cleanup.

## Payment modes

New payments are off by default. Normal switches enable or disable payments; an existing legacy single-player pilot mode may remain for compatibility. Turning payments off stops new checkout, not order history or verification of previously started payments.

## Payment safety

The amount, currency and promised bonus are fixed at order creation. Signatures and order terms are verified server-side; where the provider exposes the necessary API, status is confirmed independently. Replayed confirmations must not duplicate wallet credit. Secrets are encrypted with the application key: preserve APP_KEY when updating. Never disable signature verification for diagnostics.

## Direct CMS coin exchange into game items

In Donations, open **Transfer coins to game**. For each game server specify its in-game item ID, the number of items **per 1 CMS coin**, and enable the exchange. For example `item_id=90000` at `10` gives a player 50 units of item 90000 for 5 CMS coins; use `1` for a 1:1 conversion. The feature defaults to off.

The player selects a game server and a coin quantity. One atomic primary-database transaction debits the wallet and grants the selected item to **Web Inventory**, with audit and retry protection. Players can then send items to a character using the existing Web Inventory → `kaev_reward_queue` workflow. The CMS does not directly modify game-item tables or guarantee downstream game delivery.

The exchange works independently from YooMoney and requires no `.env` edits. Disabling it does not erase grant or wallet history. Failed exchanges roll back coin debits.

Deleting a game server that only has an exchange rate also removes that rate. Exchange history, rewards and deliveries prevent server deletion and remain protected even when Donations is disabled. Other database-protected references produce a readable warning in the deletion dialog. The new migration changes only the rate's server relationship; existing users, wallets, operations and payment-provider credentials are preserved.
