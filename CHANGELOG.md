# Changelog

## 0.64.4 - 2026-12-17

- Security: update Laravel to 13.46.0, Livewire to 4.4.9, Guzzle to 8.8.1, Guzzle PSR-7 to 3.6.2, Carbon to 3.15.2 and Pint to 1.30.7 to address reported Composer security advisories.
- Security: update Symfony ErrorHandler, HttpFoundation, HttpKernel, Mailer, Mime and Routing to 7.4.27; update related transitive dependencies.
- Security: update League CommonMark to 2.11.1 to address a memory exhaustion vulnerability.
- Registration: optional Cloudflare Turnstile for regular and social registration, encrypted secret storage, administrator credential testing and Default/Aurelia theme support.
- Release: align the update contract with the owner-approved Composer lock file.

## 0.64.3 - 2026-12-15

- Donations: fix the PrimePayments migration index name for MySQL/MariaDB while preserving uniqueness and previously applied migration checksum compatibility. If the Donations update is pending, apply it in **Admin → Modules** after updating the CMS.
- Voting: open KTreon in a separate tab and correct response stream reading without relaxing validation.

## 0.64.2 - 2026-12-15

Includes unpublished 0.64.1 (2026-12-10).

- Donations 1.17.22: LAVA Business, PrimePayments, Pally, Antilopay and BetaTransfer (Alpha); nine providers total. Currency-specific pricing, optional isolated test invoices, reconciliation and payment verification. New providers are disabled by default; live merchant acceptance remains unverified.
- Voting: allow KTreon redirects under the page-specific CSP, add sanitized invitation diagnostics and remove duplicate errors.
- Apply the pending Donations module database update in **Admin → Modules**.

## 0.64.0 - 2026-12-09

Includes unpublished 0.63.1 (2026-12-01) and 0.63.2 (2026-12-08).

- Donations 1.17.21: ENOT.io checkout (Alpha), optional connection checks and test invoices; currency-based donation bonuses with immutable order terms. Apply the pending Donations module database update.
- Web Inventory: audited administrator grants and withdrawals with item search and icons.
- External game databases: optional CA-verified TLS, including inherited connections.
- Security: Laravel 13.44.1, Symfony HTTP Kernel 7.4.25, Mailer and Routing 7.4.24.
- Aurelia: shared editable-content styles available before Livewire navigation.

## 0.63.0 - 2026-11-30

Includes unpublished 0.62.0.

- Unified JSON driver runtime, editor and bundled profiles, including aCis, L2J Server and Lucera 2; verify and apply changed profiles explicitly. MySQL/MariaDB only.
- Voting 0.6.0: KTreon integration, scheduled/manual synchronization, per-server rewards and vote history. Player access is off by default.
- Game account catalogue, audited link/unlink operations, ownership revision protection and wallet summaries in user details.
- Forum: inline image sizing, improved moderation, pagination and keyboard navigation. Move custom themes to `storage/app/forum-themes/<slug>` before updating.
- Apply core and pending Voting migrations before changing game account ownership.

Earlier releases and detailed upgrade history: [changelog archive](docs/CHANGELOG-ARCHIVE.md).
