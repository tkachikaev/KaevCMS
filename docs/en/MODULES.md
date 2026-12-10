# Modules

Modules are trusted PHP code, not sandboxed plugins. Only the owner can install, enable, approve a changed version, apply migrations, disable, or remove a module. Administrators may inspect module state; editors have no module-management access.

Each module has a strictly validated manifest, immutable migration history, scoped routes, translations, views, and optional navigation entries. A modified or removed applied migration blocks runtime loading until the owner resolves the package. Failed migration batches roll back only their current changes.

The bundled `promo-codes` module grants one or more server-bound rewards to the core web inventory. Disabling or deleting a code preserves activation and reward history.

The bundled `daily-rewards` module adds separate monthly calendars for game servers. The current day reward is granted once per eligible game account through the core Web Inventory. See [Daily Rewards](DAILY_REWARDS.md).

The bundled `referrals` module tracks invitations and grants character-level rewards into Web Inventory. See [Referrals](REFERRALS.md).

The bundled `shop` module (1.0.6, DEV) provides a section → product catalogue per game server, an editor with item search and translations for every site language, confirmed CMS coin checkout with Web Inventory delivery, player receipts and a read-only administration purchase journal. **New installations default to sales off.** See [Shop](SHOP.md).

The bundled `donations` module supports wallet top-ups through payment providers with currency-specific rates and bonuses. Coins are credited after payment verification. New providers are disabled by default; configure and enable them in administration without `.env` changes. After updating files, the owner approves the new module version and applies pending migrations. An optional exchange turns coins into a game item in the Web Inventory for each game server. See [Donations](DONATIONS.md).

The bundled `voting` module connects KTreon, lets players vote for a project and grants configured per-server rewards to Web Inventory from verified vote events. Includes scheduled/manual synchronization and vote history. Player access is off by default. See [Voting](VOTING.md).

A module may provide optional catalogue artwork at `assets/module.webp`. KaevCMS auto-discovers it when it is a valid 320×320 / 512×512 WebP file no larger than 2 MB; otherwise the administration catalogue keeps the letter placeholder.

Promo Codes and Daily Rewards use the shared account operation dialog for success and failure results, including granted item icons and amounts.

Browser ZIP installation, automatic remote updates, and sandbox isolation are intentionally not provided yet.

The `news-comments` module provides news discussion settings (publishing mode, user editing, limits, and per-article policies). It supports player comments and staff moderation for new submissions and revisions. See `modules/news-comments/docs/README.en.md`.

The bundled `support-tickets` module adds private player tickets. Owners and administrators can reply, auditors are read-only, and Editor access is enabled separately in the module settings. New tickets and player replies also create personal administrator notification-center events without copying private message text. Documentation is stored at `modules/support-tickets/docs/README.en.md`.

## Administration Livewire authorization

Registering an administration route in `ModuleAdminAccessRegistry` protects the normal HTTP route, but does not automatically transfer that access decision to the shared `/livewire/update` endpoint. A module administration Livewire component must use `AuthorizesModuleAdminAccess` and authorize the registered route name before every public action.

Basic pattern:

```php
use App\Support\Modules\AuthorizesModuleAdminAccess;

final class ExampleComponent extends Component
{
    use AuthorizesModuleAdminAccess;

    public function save(): void
    {
        $this->authorizeModuleAdminRoute(
            'admin.module-pages.example.update',
            'PUT',
        );

        // Mutate data only after authorization.
    }
}
```

`ModuleAdminAuthorizer` is the single decision source used by middleware and Livewire. Do not duplicate role lists inside the component. Add regressions for Owner, Administrator, Editor, Auditor, and unauthenticated callers for every public Livewire action. Unknown route names fail closed.

## Localized catalogue labels

`module.json` may include an optional `locales` object, for example `"locales": {"ru": {"name": "Промокоды", "description": "Награды по промокодам"}, "en": {"name": "Promo Codes"}}`. Only `name` (up to 120 characters) and `description` (up to 1000) are accepted per locale. Labels are plain text and escaped by Blade. Display uses the current locale, then the CMS fallback locale, then the original manifest text. Translation does not execute module PHP or require activation; internal identifiers and stored audit records stay unchanged.

Audit event display labels for bundled modules live in `lang/ru/audit.php` and `lang/en/audit.php`. Add a label for each new audit action; retain its stable action code in storage. Unknown external-module actions keep the readable code fallback.

## What a module asks of the game or login database driver

The `driver_extensions` field in `module.json` lets a module declare where in the administrator's database the data it needs lives (for example a premium-account table). The administrator fills it in on the driver, and enabling the module is blocked until the required values are set. Details, an example and the security rules: [UNIVERSAL_DRIVERS.md](UNIVERSAL_DRIVERS.md#extension-point-for-modules-driver_extensions).

**PayPal:** [PayPal Orders v2 setup guide](PAYPAL.md).
