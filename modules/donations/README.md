# Donations

Donations tops up the CMS wallet using the owner's merchant accounts. Supported providers: YooMoney, FreeKassa, PayPal Orders v2, ENOT.io, LAVA Business, PrimePayments, Pally, Antilopay and BetaTransfer. See `module.json` for the module version.

- [Administrator guide (EN)](../../docs/en/DONATIONS.md)
- [Руководство администратора (RU)](../../docs/ru/DONATIONS.md)
- [PayPal Orders v2 (EN)](../../docs/en/PAYPAL.md) / [RU](../../docs/ru/PAYPAL.md)

New providers are disabled by default. Alpha integrations require merchant acceptance before production use; connection checks and isolated test payments are optional. Tests never credit player wallets. Configure payment providers in the administration panel, not by editing `.env`.

Payment credit requires verified settlement through WalletGateway. Browser returns are not proof of payment. Preserve original order amounts, currencies, bonus snapshots and duplicate-payment protection. Optional game coin exchange uses Web Inventory rather than direct game database writes.

After updating CMS files, apply pending module migrations in **Admin → Modules** on a backed-up database. For the PrimePayments migration fix, use KaevCMS 0.64.3 or later.
