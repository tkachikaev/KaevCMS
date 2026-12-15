# Changelog

## 0.64.3 - 2026-12-15

- Donations: fix the PrimePayments test-payment migration index name for MySQL and MariaDB, retaining uniqueness and compatibility with previously applied migration checksums. If the Donations update is still pending, apply it under **Admin → Modules** after updating the CMS.
- Voting: open KTreon in a separate browser tab without access to the originating window.

## 0.64.2 - 2026-12-15

Includes the unpublished 0.64.1 changes.

- Voting: allow browser redirects to KTreon from the voting page while retaining the existing Content Security Policy on other pages.
- Voting: improve bounded response reading and add safe invitation failure diagnostics without logging credentials or invitation tokens.
- Voting: display invitation errors once in the player account.

## 0.64.1 - 2026-12-10

- Donations 1.17.22: added LAVA Business, PrimePayments, Pally, Antilopay and BetaTransfer (Alpha). Nine bundled payment providers in total.
- Provider-specific currencies and rates; administrator connection checks and isolated test invoices, with separate API and webhook status.
- Verified payment settlement, original bonus terms, duplicate-payment protection, recovery of existing invoices and informational refund/dispute handling. Test payments never credit player wallets.
- Improved ENOT.io pending-credit reconciliation and updated payment-provider logos, settings guidance and bilingual documentation.
- Fixed Pint, PHPStan and automated test fixture issues.
- After updating the CMS, apply the Donations module update in **Admin → Modules**. New providers are disabled by default; diagnostics and test payments are optional. Real merchant acceptance for the new providers remains unverified.

## 0.64.0 - 2026-12-09

Includes the unpublished 0.63.1 and 0.63.2 changes. Apply the Donations 1.17.21 module database update before using the new payment features.

- Donations 1.17.21: ENOT.io connection check and isolated administrator test invoices (no wallet credits).
- Donations 1.17.20: ENOT.io checkout (alpha), encrypted provider settings, exact-decimal invoices, durable single-create claims, authenticated payment confirmation and administrative recovery. Disabled by default; live acceptance is pending. Apply the module database update.
- ENOT.io: verify the exact invoice total in its own currency before opening checkout, including for non-RUB invoices.

- User web inventory administration: item catalogue and icons, audited grants and withdrawals, with immutable original rewards and delivery protection.

- Donations 1.17.19: optional currency-based top-up bonuses with immutable order terms, transactional credit verification and retry-safe quotes. Apply the module database update.

## 0.63.2 - 2026-12-08

- External game databases: optional CA-verified TLS for LoginServer and GameServer, including inherited connections, diagnostics and driver verification. Connections with TLS enabled reject unencrypted sessions.

## 0.63.1 - 2026-12-01

- Security: update Laravel to 13.44.1, Symfony HTTP Kernel to 7.4.25, Mailer and Routing to 7.4.24, and their locked dependencies to address reported security advisories.

- Aurelia: load shared editable content styles before Livewire navigation so download cards can render with the correct responsive layout.
- Browser checks: wait for the responsive card layout without relaxing the desktop or mobile requirements.
- Development: GitHub Actions Quality is manual-only; update developer documentation and security regression minimums.

## 0.63.0 - 2026-11-30

Release candidate for acceptance, including the unpublished 0.62.0 changes. Apply core database migrations and Voting 0.6.0 module migrations under **Admin → Modules** before using the new account ownership functionality. Player access to Voting is off by default.

- Drivers: replace separate Mobius/RUSaCis PHP implementations with one validated JSON runtime. Existing bundled identifiers remain supported; custom drivers require verification and application to each connection.
- Driver editor: one account table, basic character fields, configurable related tables and key/value sources, hero/castle mappings, import/export and automatic schema requirements. MySQL/MariaDB only; SQL Server/PTS is not supported.
- aCis: bundled LoginServer and GameServer profiles based on the public aCis project.
- L2J Server: bundled LoginServer and GameServer profiles based on High Five, SHA-1/Base64 credentials, character statistics, current heroes, castle owners and guarded character rescue. Live server acceptance is pending.
- Lucera 2: bundled C6/Classic LoginServer and GameServer profiles, Whirlpool/Base64, active subclass mapping, level/PvP/PK/play-time rankings, hero and castle-owner mappings. Character rescue remains unavailable on stock MyISAM tables. Verify and apply changed profiles explicitly; real game-client acceptance remains to be verified.
- Universal drivers: hero lists can use levels from key/value mappings; castle owners can use a separate keyed clan record for the name and leader. Optional world tables do not block character lookup and rankings. Numeric ranking columns (including tie-breakers) must be integers; ambiguous required relations are excluded consistently from character lookup, rankings and totals.
- Voting: sanitized rollback diagnostics identify the project, page cursor, failing event cursor and processing stage without logging raw events or credentials.
- Driver security: verify active snapshots and connection identity; validate ownership column types, unique login indexes and password storage; check actual schema before writes and reject ambiguous mappings. Character rescue supports verified direct-column mappings, including RUSaCis and compatible custom profiles, with ownership, offline and transaction guards.

- Added **Voting 0.6.0**: KTreon integration, per-server reward bundles, scheduled and manual synchronization, one-time Web Inventory rewards, and private player and administration history. Enable the module in **Admin → Modules**, configure the provider and rewards, and verify delivery before opening player access. See [Voting](docs/en/VOTING.md).

- Administration: a game account catalogue with search, binding filters, character counts and account details across configured worlds. Authorized administrators can link and unlink accounts with explicit confirmation and permanent ownership history; direct transfers are not allowed.
- Account ownership: preserve account identity, wallet and reward history; reject stale ownership revisions and unfinished external operations. Previously verified terminal reward deliveries are checked in batches and do not need repeated verification. Uncertain password or rescue writes retain their protective reservation until resolved.
- Voting: scope invitations to the current ownership revision and reject stale recipient references. Daily Rewards and Referrals preserve account history and protect claim limits across ownership changes.
- User details: compact mail actions, wallet summary and linked game accounts with character counts and direct detail links.
- Updates: remove obsolete legacy driver classes, redundant format checker, old tests and historical driver documentation through the existing deletion history.

- Account: a signed email verification link for another signed-in account shows how to switch accounts and retry without verifying the wrong user.
- Forum: inline images can be placed and resized within text, with the same allowed HTTPS hosts and sanitized attributes.
- Forum: bounded pagination, reader-scoped author counts, refreshed search results after edits and removals, stricter topic move permissions, batched section statistics and mobile keyboard navigation. Custom themes now belong in `storage/app/forum-themes/<slug>`. Move existing custom themes there before updating. Frost and Classic remain bundled.

---

Earlier releases: [changelog archive](docs/CHANGELOG-ARCHIVE.md).
