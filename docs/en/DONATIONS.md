# Donations: YooMoney, FreeKassa and PayPal

> **Current status (0.55.11):** Donations includes YooMoney, FreeKassa and PayPal Orders v2. The historical implementation notes below can say “not implemented yet” for older versions; those statements are not current. See [PayPal Orders v2 setup](PAYPAL.md). Real PayPal Live acceptance is still pending.

The bundled Donations module sells CMS wallet coins through YooMoney and can exchange coins for game items. Coins are credited to the player's [wallet](WALLET.md).

## Configure from the administration panel

1. Deploy KaevCMS at a **public HTTPS address** and enable Donations.
2. Under **Donations → Currencies and prices**, configure the RUB price per coin.
3. Under **Donations → Payment systems → YooMoney**, enter the wallet number and HTTP notification secret. The wallet number is visible after saving; the secret remains encrypted and is shown only as a saved-password indicator.
4. Copy the callback URL shown by the CMS into your YooMoney wallet's HTTP notification settings.
5. Turn on **Accept payments through YooMoney** and save. The CMS then checks production mode with debugging off, a public HTTPS address, MySQL/MariaDB, the YooMoney credentials and an active RUB price. If everything is ready, payments open for all players and the top-up page appears in the player account automatically. Otherwise the page lists what to fix and payments stay off.

No donation-specific `.env` editing or Artisan commands are needed.

## BetaTransfer

Enable payment acceptance through the standard provider toggle. Save API Key and API Secret under Donations → Payment systems → BetaTransfer. The API key must allow account information requests. Check connection reads account status using saved credentials; it does not display balances, create payments or enable checkout. A2 prepares server-side invoice creation and lookup by payment ID or original order reference, with a durable attempt and no repeated Create after an uncertain result. A3 adds signed form callbacks at `/payments/betatransfer/notify`, independent Info verification, admin order reconciliation and atomic wallet settlement for exact matching order currency and amounts. Partial or ambiguous payments require review; merchant balance amounts are not order amounts. A4 adds optional real-invoice diagnostics: select a saved currency and an amount up to 1000 of its units, create the invoice and pay only if desired. Payment uses real money and never credits coins. API and signed webhook statuses are separate; an uncertain Create is reconciled without a duplicate invoice. Disputes after credit remain visible for manual review without automatic debit. After saving credentials and currencies, enable payments with the normal provider switch. Connection diagnostics and test invoices are optional. Current API compatibility has not been verified with real payments; ambiguous amounts require manual reconciliation. API-reported amounts remain separate from order amounts. Legacy Info without an order reference is review-only and requires a previously bound ID. A replacement secret for the same token is allowed after an authenticated access check; old signatures require manual reconciliation. Record the review outcome on the order without changing wallet state. Automatic delivery of all disputed statuses is not confirmed; reconcile manually. The CMS fiat currency registry provides candidate currencies; select configured rates supported by your merchant. The connection check also queries /api/payment-system and displays order currencies, not settlement currencies. An unavailable methods endpoint does not confirm all currencies. Merchant settlement crypto is not a CMS order currency. [Official API documentation](https://docs.betatransfer.io/).

## Antilopay

Alpha, disabled by default. Under Donations → Payment systems → Antilopay, save Project ID, Secret ID, the private RSA Secret Key and the Antilopay public Callback Key; keys may be pasted as PEM or Base64 without headers. OpenSSL is required. The connection check signs a read-only request for the selected project; it does not create payments, disclose balances or verify webhook delivery. The invoice API creates RUB payments with a signed numeric amount, preserves payment IDs before status verification and checks the original order amount separately from the reported amount and fee. Uncertain creation is reconciled by the original order ID without repeating Create. Configure the displayed HTTPS callback URL /payments/antilopay/notify in the Antilopay project. Success and failure URLs are generated automatically and only return the player to the order. The normal switch enables new player payments after the standard readiness checks, without a required diagnostic payment. Signed JSON notifications and independent API confirmation must match the original order, payment ID, RUB amount and project. Wallet settlement uses the saved bonus snapshot and is idempotent. Disabling the provider closes new checkout, not verification of existing payments. In the administrator order details, Check payment performs a project-scoped API lookup by the original order ID, including uncertain creation, without creating a replacement. Apply the Donations database update for the optional administrator test invoices (1–1000 RUB, merchant minimum may differ). These are real invoices, not sandbox payments; they never create player orders or credit coins. Use the same Testing card to open an invoice and refresh its API status separately from the received webhook. Unknown creation is reconciled by the original test reference, not repeated. Signed refund notifications are matched by the stored payment ID and independently checked against the original payment and refund API. Confirmed reversals require review; pending refunds hold only the affected payment, and an independently confirmed failed refund can release its own hold. Already credited coins are never debited automatically. Signed refund evidence survives a lost Create response and is checked before credit; a refund webhook does not count as a successful payment webhook. If an invoice is unresolved, replacement API credentials for the same project and unchanged callback key can be saved after a successful read-only project probe. Project or callback key changes remain protected until reconciliation. Holds without an identifiable refund require manual review in Antilopay; do not treat an omitted refund list or a failed API request as proof that no refund exists. [Antilopay website](https://antilopay.com/).

## Pally (PayPalych)

Alpha, off by default. Under Donations → Payment systems → Pally, save the encrypted shop ID and API token; a separate notification signature token is optional. Select RUB, USD or EUR, apply pending module migrations and configure the selected currency rates. USD/EUR availability depends on the shop and has not been verified with real CMS payments. Set the displayed HTTPS Result URL `/payments/pally/notify` and Success/Fail URL `/payments/pally/return` in Pally. The browser return supports GET and POST and only opens the order; it never confirms payment. Check connection is read-only. Enable the normal provider switch to accept player payments. The server creates a single-use bill with the merchant paying commission, preserves its ID before status lookup, and checks the signed form, bill status and actual payment ID, original invoice amount and currency and refund/dispute evidence before crediting the original bonus snapshot. Disable stops new payments but does not stop reconciliation of existing bills. Managers can verify a known bill or recover a missing original ID by shop-scoped search and exact order verification; never create a second bill. Refund/dispute evidence found on API reconciliation blocks pending credit; there is no automatic debit. Reconcile outstanding bills before changing credentials. Explicit documented creation rejections do not block changes. Use the signature reset checkbox to return to API-token signing. Temporary refund/dispute holds can clear only after independent verification; confirmed reversals remain for review. Use the same notification URL for Refund URL and Chargeback URL. Signed reversal notifications are checked against the original bill, actual payment and matching reversal ID via the merchant API. Failed reversals do not block normal payments. Under Testing, create a separate real invoice (1–1000 units of the selected currency; shop minimum applies), then open payment and refresh API status independently from webhook status. No player order or coins are created. An uncertain Create must be reconciled using its original ID; the test does not gate normal payments. [Pally website](https://pally.info/).

## PrimePayments

Alpha integration: RUB, USD, EUR and UAH player payments, administration settings and testing. In Donations → Payment systems → PrimePayments, save the project ID and two distinct secret words. Secrets are encrypted. The signed API v2 getProjectInfo POST reports project status and the number of payment methods by currency. It does not create invoices or verify the notification secret or webhook delivery. After applying migrations and configuring selected currency rates and credentials, switch on Accept payments through PrimePayments. Standard Donations live-payment prerequisites apply. Public test credentials are not accepted as merchant credentials. Server-side invoice creation in the selected currency records a durable attempt before initPayment and stores the provider ID before getOrderInfo. A second Create is forbidden. A missing provider ID requires reconciliation in the merchant dashboard; the API does not document lookup by innerID. Configure the HTTPS notification URL `/payments/primepayments/notify` (status_url). The form signature is verified before querying the merchant API. Wallet credit checks the original provider invoice ID, merchant-scoped reference, amount and paid status. The original currency is fixed in the signed initPayment request; evidence of its successful response is persisted with the provider ID. A missing currency in the documented getOrderInfo response is accepted for that bound invoice, while a conflicting returned currency is rejected. Manually recovered IDs without saved Create response evidence still require explicit API confirmation of the original currency. An order-level recovery action queries the same invoice without another Create. Owner/Administrator may supply a missing original provider ID from the merchant dashboard; it is bound only after authenticated amount and reference verification. If the checkout URL was lost, use the merchant dashboard. Refunds block pending credit; there is no automatic debit. Reconcile outstanding invoices before changing credentials. The documented minimum-amount rejection is treated as a rejected Create and does not block credential rotation. Other Create errors and timeouts require reconciliation; contact PrimePayments support if the original ID is unavailable. Diagnostics never expose raw provider responses. The provider is off by default and can be enabled by the administrator. A control payment is optional. Under Testing, create a separate real merchant invoice (1–1000 units of the selected currency, subject to project minimum), open checkout and check API and webhook status independently. The link is offered for a local 30-minute window; this is not a provider-side expiry guarantee. The administrator email is sent to the API. No player order or wallet credit is created. If the Create response was lost, reconcile the original ID from the merchant dashboard; a second Create with the same key is forbidden. Test invoices follow the same original-invoice currency evidence rules as player payments. [API reference](https://primepayments.ru/doc/?page=api_v2).

## LAVA Business

Alpha integration, disabled by default. Apply pending Donations database updates. In Donations → Payment systems → LAVA, enter the shop ID, API secret and additional webhook key. Select RUB, configure its coin price and save while payments are off. Copy the public HTTPS notification address (`/payments/lava/notify`) to the project settings. Check connection reads shop tariffs without creating an invoice or proving webhook delivery. Connection checks and a controlled test payment are recommended but not required to enable player payments.

New invoices use the immutable order amount and are independently checked through the merchant API. A lost Create response must be reconciled with the original order; no automatic second Create is sent. If the API confirms the original invoice is still open, its payment link is restored within the original checkout lifetime. Open the order and use **Verify payment with LAVA** to reconcile its status, including after disabling the provider. Only a verified successful payment can credit the promised coins and bonus. Refunds confirmed by the API require review; coins are not automatically debited. Resolve outstanding invoices and pending credits before changing shops. [API reference](https://developer.lava.ru/).

### Administrator test payment

Keep LAVA disabled for players. Save the project credentials and open **Testing → Test payment**. Enter 1–1000 RUB (default 10), create the invoice and open the payment link. This is a real merchant invoice, not Sandbox; no player order, wallet credit or bonus is created. Check **API** and **Webhook** separately. Refresh queries the existing invoice only and restores its payment link if the API confirms it is open. A timeout does not authorize creating the same invoice again. Resolve outstanding test invoices before changing projects. Only your own recent tests are displayed. If needed, perform a controlled player payment before public activation.

## ENOT.io

Check connection retrieves available shop tariffs using saved credentials without creating a payment or proving webhook delivery. The administrator-only test payment panel can create a separate real RUB invoice for 1–1000 rubles; paying it is voluntary, funds reach the merchant, and no game coins are credited. API and signed webhook statuses are shown separately. Refresh uses read-only lookup, never another Create POST. Save credentials first. A public HTTPS callback is required; no separate sandbox is documented. Apply the Donations 1.17.21 database update for test records.

ENOT connection settings include the shop ID, API secret, additional webhook key and RUB, USD, EUR or UAH currencies with configured rates. Internal invoice preparation verifies the amount, currency, shop and order. An uncertain creation result blocks further POST requests for the same order. Apply the Donations 1.17.20 database update for the new attempt table. ENOT.io appears in the calculator after enabling the provider and global payments. It is disabled by default; a controlled live payment is recommended but optional. The `/payments/enot/notify` endpoint verifies HMAC and confirms the amount, currency, shop and invoice through the merchant API before crediting. Admin order details allow read-only payment recovery without creating an invoice. Refund notices never debit wallets automatically; pending credits require review. The CMS rechecks the current invoice status through the API before retrying a pending credit. Up to four previous signing keys are encrypted and retained for 24 hours for preparations of the same shop. Shop changes are blocked while attempts remain unresolved or verified credits are pending. Reconcile from order details; an unknown creation with no matching remote invoice requires provider support, never another POST. Late notices for old shops require the original valid credentials. For non-RUB orders, the CMS verifies the exact amount in the checkout currency using authenticated invoice details before opening checkout. [API documentation](https://docs.enot.io/e/new/authentication).

## Top-up bonuses

In **Donations → Bonuses**, enable bonuses and set currency-specific thresholds (e.g. 500 RUB — 10%, 1000 RUB — 15%). The highest qualifying gross order amount before fees applies, without stacking. Bonus coins are rounded down and fixed at order creation. Settings changes do not affect existing orders. Bonuses are disabled by default.

Apply the Donations database update before opening bonuses. A normal installation needs no triggers or additional database privileges. Do not restore only CMS files to a version without bonus support: the old handler cannot honor promised bonuses. Use the supported updater and consistent file/database recovery.

If the database previously ran the QA build that installed `donation_bonus_settlement_amount`, have the database administrator verify its removal after updating. A MySQL/MariaDB account without the `TRIGGER` privilege can miss the old trigger during cleanup.

## Payment modes

Payment acceptance has three states. The current state is shown on the Donations overview:

- **Off** (*Payments are off*) — players cannot start new payments. This is the default for new installations.
- **Selected player only** (*Pilot payment mode*) — real payments are available to one chosen player, for a control payment before opening payments to everyone.
- **All players** (*Payments are enabled*) — real payments are available to every player.

The YooMoney page has one switch: on means **All players**, off means **Off**. There is no separate test/live selector. The **Selected player only** mode cannot be chosen on the current page; it can remain only from version 0.50.11, and saving the YooMoney page replaces it with on or off.

Turning payments off stops new checkouts only. Signed confirmations for payments that were already started continue to be processed, and orders, history and saved confirmations are kept.

The **Test** button next to the notification address (shown when the site is opened at a public HTTPS address) checks the HTTP notification address and secret without a payment. The window then waits up to 5 minutes for a test notification: press "Test" in the HTTP notification settings on the YooMoney site. When the signature matches, the window reports success and saves the settings. When a notification with a wrong signature arrives, the window shows "The secret does not match" at once but keeps waiting: the notification address is open to anyone, and a forged request must not spoil the test. A correctly signed YooMoney notification that follows still counts. Real payments are handled as usual meanwhile, and test notifications never credit coins.

## Localhost cannot receive real callbacks

`127.0.0.1` is not publicly reachable by YooMoney. Genuine transfers with automatic crediting require a public HTTPS website and working MySQL/MariaDB. Local automated tests can validate the form, prices and signatures but cannot substitute for receipt of a real remote notification. The CMS displays this limitation when the operator attempts to enable payments; do not bypass signature verification.

## Payment safety

The server calculates the order amount, and it cannot be changed afterwards. Signed HMAC-SHA256 notifications must match the order and the amount debited from the payer (`withdraw_amount`); `amount` records what the receiver got after fees. Only a signed notification for a matching order credits coins, exactly once, through the wallet. Secrets are protected by the application encryption key: keep this key when upgrading. Before taking payments for game currency, check that your YooMoney wallet's terms of use allow it.

## Direct CMS coin exchange into game items

In Donations, open **Transfer coins to game**. For each game server specify its in-game item ID, the number of items **per 1 CMS coin**, and enable the exchange. For example `item_id=90000` at `10` gives a player 50 units of item 90000 for 5 CMS coins; use `1` for a 1:1 conversion. The feature defaults to off.

The player selects a game server and a coin quantity. One atomic primary-database transaction debits the wallet and grants the selected item to **Web Inventory**, with audit and retry protection. Players can then send items to a character using the existing Web Inventory → `kaev_reward_queue` workflow. The CMS does not directly modify game-item tables or guarantee downstream game delivery.

The exchange works independently from YooMoney and requires no `.env` edits. Disabling it does not erase grant or wallet history. Failed exchanges roll back coin debits.

Deleting a game server that only has an exchange rate also removes that rate. Exchange history, rewards and deliveries prevent server deletion and remain protected even when Donations is disabled. Other database-protected references produce a readable warning in the deletion dialog. The new migration changes only the rate's server relationship; existing users, wallets, operations and payment-provider credentials are preserved.

## Provider architecture (0.54.5 / Donations 1.16.3)

The shared payment services now support a reviewed provider extension contract, but **FreeKassa is not installed yet**. YooMoney is still the only bundled payment driver; its configured wallet, notification URL, and legacy checkout behavior are unchanged.

A trusted, explicitly installed driver must implement `RoutablePaymentProvider` to opt into checkout and callbacks. A callback reference is an untrusted routing hint, not payment proof: the driver's cryptographic verification must succeed before any durable receipt or Wallet credit. HTTP input never chooses the PHP driver class.

Previously sealed YooMoney evidence in `kaevcms-signed-yoomoney-v1` remains readable, including deferred credits after key rotation. Other reviewed drivers use the provider-bound `kaevcms-signed-provider-v2` evidence format authenticated with Laravel Crypt. No Wallet or database schema change was made.

**This release covers architecture only.** FreeKassa credentials, its callback endpoint, administrative sandbox payments and live activation are deferred. The planned IP allowlist editor will not have a reset-to-defaults button.

## FreeKassa — staged integration (KaevCMS 0.55.0 / Donations 1.17.0)

The bundled `freekassa` driver implements the documented SCI signed payment form. The permanent core-owned `POST /payments/freekassa/notify` endpoint uses signature verification over the original amount string, exact integer minor-unit comparisons, and unique FreeKassa `intid` IDs.

**IMPORTANT: FreeKassa live money collection is deliberately disabled at the driver level in this build.** Admin sandbox checkout has not been built yet. The provider rejects `live` mode, and test callbacks never credit any wallet. Do NOT use this build to accept FreeKassa payments.

FreeKassa's callback `CUR_ID` identifies a payment method, not a cryptographically proven order currency or status. Server-to-server verification, notification IP/trusted proxy controls, and an admin-only external test checkout are required before unlocking live. The provider test mode must also be enabled in FreeKassa's merchant dashboard.

The planned admin IP editor will not include a restore-default-IP button. Official SCI documentation: https://docs.freekassa.net/.

## FreeKassa callback IP security (KaevCMS 0.55.1 / Donations 1.17.1)

Go to **Donations → Payment providers → FreeKassa** in the admin panel. Configure merchant ID, payment secrets, currencies and permitted callback source IPs. The selectable notification URL is `POST /payments/freekassa/notify` on the public HTTPS site. Set that URL and POST method in FreeKassa's merchant panel, and enable the merchant's test mode separately. Merchant approval may be required.

- The initial editor list matches vendor SCI docs as of 2026-10-27: `168.119.157.136`, `168.119.60.227`, `178.154.197.79`, `51.250.54.238`. This is **not automatically synced**; verify the latest addresses at https://docs.freekassa.net/.
- IPs can be added or removed, one per line. Once saved, only the merchant's stored list is used, including deletions. There is **no restore-default-IP button or IP security disable switch**.
- If traffic passes through Cloudflare or nginx, open **Trusted proxies** and specify only the actual proxy peers (IP or CIDR). A proxy must append the true client address to `X-Forwarded-For`. Untrusted TCP peers cannot spoof this header.
- Empty source-IP lists reject all callbacks. The provider must be disabled before saving an empty list, and IPs must be restored manually before re-enabling.
- Local diagnostics do not establish that FreeKassa has sent a callback or that any order has actually been paid. Signature checks remain mandatory.

**FreeKassa stays TEST-ONLY in this build:** external admin sandbox checkout and live wallet settlement are deliberately unavailable until later releases. YooMoney is unaffected by this IP policy.

## FreeKassa administrator-only sandbox checkout (0.55.2 / Donations 1.17.2)

After configuring secrets, allowed sender IPs, currencies and enabling FreeKassa in **Test** mode, open **Donations → Payment providers → FreeKassa**. Owners and Administrators can start a dedicated test purchase (amount 1.00–100.00, selected enabled currency). The real external FreeKassa checkout opens; refresh the admin page to view signed callback status.

**Enable FreeKassa's test mode in the merchant dashboard FIRST.** KaevCMS cannot toggle the vendor's sandbox remotely or guarantee that a real payment will not be charged if the vendor is left in live mode. The vendor controls minimum amounts and test payment methods. Official docs: https://docs.freekassa.net/.

- These admin test references are durable, separate from player orders and never linked to a wallet or CMS player. No coins are credited on any test, even after provider mode changes or duplicate callbacks.
- Validation covers trusted callback sender IP, Secret 2 signature, amount, merchant, order UUID and provider `intid`. Acknowledgment `YES` follows durable verification; failed storage does not acknowledge.
- Both bounded URL-encoded and multipart form-data POST transports are supported with duplicate-field rejection. Set the public HTTPS callback URL shown in the admin panel.
- “Signed callback received” proves only notification verification, not vendor sandbox state, actual fund movement, or future live readiness.
- Finish in-flight tests before rotating the notification secret, or start another test.
- **Live FreeKassa player purchases remain blocked** until API currency/status verification and production acceptance. YooMoney is unaffected.


## FreeKassa live top-ups (KaevCMS 0.55.3 / Donations 1.17.3)

**QA candidate only — production verification pending.** Under **Donations → Payment providers → FreeKassa**, configure merchant ID, checkout secret 1, callback secret 2, and the **FreeKassa API key** (required for live). Choose supported currencies and set coin prices. Configure allowed callback sender IPs and trusted proxies, and set the displayed public HTTPS POST notification URL in the merchant dashboard. Turn off the vendor's sandbox before charging real funds.

Select **Live** for FreeKassa and enable the provider; the same admin page now exposes the separate shared Donations master switch. Turn it on only when ready; it affects both FreeKassa and YooMoney new checkouts, but never disables outstanding callbacks. Players can select FreeKassa or YooMoney by supported currency. Checkout is server-priced; return from FreeKassa is NOT proof. Valid callbacks additionally require a merchant-authenticated `POST https://api.fk.life/v1/orders` lookup with paid status `1`, exact `merchant_order_id`, exact provider operation (`intid` compared against `fk_order_id`), exact currency and exact gross amount, handled as integer minor units. `CUR_ID` is a payment method, not the currency.

- API outage/mismatch fails closed with HTTP 503 (never `YES` or Wallet credit). Ensure merchant callback retries are enabled. Lost-callback recovery was added in 0.55.4.
- API HMAC uses a DB-serialized increasing nonce stored in encrypted provider settings. No `.env` toggle or new migration. Disabling new payments does not discard existing order preparations or verification credentials.
- Isolated admin tests are only allowed in **Test** mode and never credit Wallet. There is no IP reset button.
- The published documentation does not explicitly guarantee that SCI `intid` equals API `fk_order_id` for every merchant. A real merchant control payment must establish this mapping before production acceptance. The 0.55.4 handler uses the authenticated API canonical ID instead of assuming these values are equal. Full Laravel/browser/DB regression testing is still required before production.

Official API: https://docs.freekassa.net/.


## FreeKassa API recovery and callback key rotation (0.55.4 / Donations 1.17.4)

**QA candidate only; not certified for live production collections.** When a completed live payment receives no callback, an owner or administrator can open **Donations → Orders → Order details** and use **Verify with FreeKassa**. This action is limited to an existing unpaid live FreeKassa preparation and uses merchant-authenticated `POST /v1/orders` with the immutable CMS order UUID, not user-submitted amounts or wallet IDs. Exactly one order with paid status `1`, exact currency and amount must be returned. Verified evidence is saved in the encrypted payment ledger and settled through the ordinary transactional Wallet service. Duplicate checks and late notifications do not double-credit. Unavailable/ambiguous API results never authorize a credit.

FreeKassa SCI `intid` and API `fk_order_id` are separately named and their equality is not documented. The canonical financial identifier comes from the authenticated API row (`fk_order_id`) after verifying its `merchant_order_id`, exact total, currency and paid status. The SCI callback `intid` remains untrusted metadata for matching purposes.

Up to four previous callback Secret 2 keys can remain encrypted for at most 24 hours after rotation and are accepted only for live payment preparations preceding that rotation. New orders always use current credentials. After the grace window, use merchant API reconciliation for confirmed old payments when the API remains available.

Before going live, validate real vendor API responses, the merchant's notification settings and retries (`YES`), trusted callback IP/proxy chain, amount/currency, duplicate processing, and Laravel/MySQL/browser tests. No default-IP restore button is provided. Official provider documentation: https://docs.freekassa.net/.
# FreeKassa 0.55.5 compatibility fixes

Donations 1.17.5 requires CMS 0.55.5 or newer: multipart notification handling and checkout CSP permissions depend on core changes. Deploy the matching CMS release rather than replacing only the module directory on an older core.

POST notifications support URL-encoded and multipart forms. When PHP already parsed multipart, one canonical field map is used without merging query parameters. Repeated fields on this path use PHP's selected value consistently for both signature and payment verification. Request sizes are bounded; arrays and observable files are rejected. This multipart path requires a valid Content-Length. No additional PHP or environment settings are required.

Merchant API dispatch uses the existing database cache-lock table to preserve increasing nonce order across workers. Timeouts/API errors do not confirm payment; delivery retries and administrative reconciliation remain safe. These checks do not replace verification with an actual merchant account and its sandbox mode.
