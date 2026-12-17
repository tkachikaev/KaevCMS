# Administration

The owner has full access, administrators manage operational settings without owner-only security actions, editors work with permitted content areas, and auditors inspect trusted administration data without changing it.

Main areas:

- Dashboard with server availability, mail/runtime diagnostics, a server-disk usage bar, safe KaevCMS database size statistics, and the external-database health snapshot.
- Administrators, roles, two-factor authentication, and sign-in history.
- CMS users: search, details, disabling and re-enabling accounts (users are not deleted), verification, and password-reset mail.
- General settings, languages, themes, registration, and security.
- LoginServer and GameServer connections, active schema profiles, driver capabilities, and table state.
- News, pages, navigation, and media.
- Mail connection, delivery mode, templates, and custom messages.
- Modules, reward journal, failed jobs, audit log, and manual updater.

The administrator path can be changed by the owner. Never expose database credentials in screenshots, support messages, or audit notes.

Administrator sign-in is rate-limited and supports two-factor authentication with recovery codes. Passwords are hashed with Argon2id (bcrypt when Argon2id is unavailable), and older hashes are upgraded at the next sign-in. Changing an administrator's role or access ends that administrator's old sessions. Sign-ins and security changes are recorded in the audit log; sensitive values are redacted from audit records.

**Settings → System information** shows the version, scheduler, queues, encryption health, database safety, proxy configuration, and redacted LoginServer/GameServer diagnostics: availability, last successful connection, a safe error class, `SELECT 1` latency, schema profile, driver capabilities, and the state of required and optional tables.

User details include a compact wallet summary with the configured coin icon, balance and a Details button. A status badge is shown only when the wallet is blocked. Only administrators with wallet viewing permission see it; viewing does not create a wallet or perform financial operations. Management and history remain in the dedicated Wallets section. The mail card contains only actions applicable to the account and a warning when SMTP is not ready.

**Public online:** KTreon and other directories can read `GET /api/online.json` (for example, `{"online":1200}`) without authentication or additional settings. It returns the total public online count, including configured boosts, from stored monitoring data; hidden online returns 404, unavailable or incomplete data returns 503. For KTreon, serve JSON without redirects or compression.

## TLS for external game databases

TLS is optional and independent of the site's HTTPS and JSON driver mappings. On the CMS host, place an existing CA certificate or CA bundle (PEM format, `.pem` or `.crt`) in the private `storage/app/database-ca` directory. Create the directory if needed. The hosting/server operator can set `EXTERNAL_DB_TLS_CA_DIRECTORY` in `.env` to an existing private local directory instead; refresh the configuration cache after changing it. Keep this directory outside the public web root, readable by PHP and writable only by trusted server operators. Do not copy the server private key or expose certificate files through the website.

In the LoginServer or separate GameServer database settings, enter the CA filename (for example `mysql-ca.pem`). Only a filename is accepted, not a URL or arbitrary filesystem path. A blank field leaves TLS disabled. A GameServer using the LoginServer connection inherits its TLS setting. Use the database DNS name or IP address covered by its certificate, not a local Unix socket or `localhost`. PDO MySQL with mysqlnd and OpenSSL is required for TLS.

Run the connection check, save the settings, and re-apply/verify any previously applied JSON profile if verification is required. The client verifies the CA and server identity and checks that a TLS cipher was negotiated before game database operations. There is no application fallback to an unencrypted connection. Also require TLS on the database server (for example `REQUIRE SSL` for the CMS database user) and restrict network access. Back up the CA files and configuration separately. If the certificate is missing, untrusted or has the wrong server identity, correct the settings; do not disable verification.

## Game accounts

Open **Users → Game accounts** and choose a LoginServer. The catalogue lists accounts directly from the game database, including those without a CMS link. Search by the beginning of the game login. Filter by binding (all, linked, unlinked), and use the next-page or first-page buttons. CMS ownership, game status, creation date and last activity are shown when available. Character counts use eligible characters on the associated GameServers; unavailable data is shown as a dash, not zero. Open Details to inspect the account and bounded character lists for each world.

### Permissions and history

The catalogue is available to Owner, Administrator and Auditor. Owner and Administrator may link unassigned accounts or unlink existing assignments; Auditor has read-only access. It never reads the mapped password column for display or modifies the game database. A unique login index is required; character counts require a unique character identity. Account searches and counts use the respective database collation. The account details also show ownership history, stored separately from the prunable audit log. Existing links are recorded as an initial state at migration time; historical transfer dates are not reconstructed. Newly provisioned CMS accounts receive an event when creation is confirmed.

### Link and unlink

To link an unassigned account, choose the action, search for the CMS user by name/email prefix or ID, select an associated GameServer, enter a reason and confirm. The game account list on a user details page is read-only: the chronicle (or server name when unavailable) and character count across the associated LoginServer's worlds are shown below the login, and the Details button opens the account. Counts use the shared catalogue reader in batches of up to 50 active accounts; an unavailable world produces a dash, and unfinished accounts are not counted. Link and unlink actions are available on the game account details page. If the external account is missing or the login server is unavailable, an exact local binding still shows its owner and the unlink action; linking requires external verification. Direct transfer is prohibited; a change of owner requires a separate unlink and link. Historical transfer records remain available. These actions do not change game passwords, characters, payments, balances or web inventory. A previous owner may still know the game password. Ownership changes preserve account IDs and reward history, invalidate previous voting references and exclude accounts with changed ownership from new referral milestones. The CMS account limit is enforced.

### Request limits

Catalogue and detail reads share a 60-request-per-minute limit per administrator; the ownership picker has a separate 60-request budget, and link and unlink submissions share a separate 10-attempt-per-minute budget, including validation failures. Navigation and polling other sections do not consume the write budget. On HTTP 429, wait for the rate-limit window to expire.

### Security conditions

Linking requires the exact ASCII alphanumeric game login (up to 45 characters), a unique login index and identical login comparison collations on the LoginServer and all associated GameServers. Ambiguous logins, unfinished creation, uncertain external writes, outstanding reward deliveries and unavailable queues block ownership changes. If Voting was previously installed, apply its database update first. Never clear unfinished-operation barriers without verifying the result on the game server.

### Recover unfinished operations

For rare uncertain password/rescue writes, run `php artisan kaevcms:game-account-write-resolve` to list up to 100 operations of each type. Enable maintenance mode, stop/drain all CMS web and queue workers, confirm no outstanding writes to the original game database can still finish, and independently verify the actual outcome. Then run `php artisan kaevcms:game-account-write-resolve password <uuid> --result=applied --reason="Verified outcome" --verified` (use `rescue` or `--result=not-applied` as appropriate). This records an operator-verified outcome, not an automatic external verification; it performs no game database write. If the result cannot be established, leave the operation blocked.

### User web inventory

Open Web inventory from a user's details. Select the GameServer and search for an item by name or ID. Grant items or withdraw part or all of an available quantity. A reason is optional; withdrawals require confirmation. Adjustment history is available on the inventory page. Original grants and delivery history are retained. Reserved and transferred items cannot be modified. Owners and administrators manage inventory; auditors have read-only access. Adjustments do not connect to the game database.

### Reward queue and backups

On ownership changes, CMS records settlement only after matching every delivery row and confirming terminal `delivered`/`failed` statuses. Previously verified operations are not queried again. Retain queue rows: missing or changed unverified rows block the operation. Never reopen, replay or alter terminal rows; restore CMS and game queue backups consistently. Settlement does not imply successful delivery or restore web inventory items.

### Protecting game database configuration

LoginServers and already associated GameServers with manual ownership history cannot be repointed to another database identity or identity mapping; ordinary connection credential rotation is permitted. Disconnecting an associated GameServer through connection settings is also blocked. Create a separate connection for another database. Manually managed accounts are rechecked for exact login and compatible ownership columns when reading characters, requesting rescue or enqueueing rewards. Perform external schema/data changes with CMS operations stopped; CMS cannot prove identity if an external account is deleted and recreated with the identical login. Reverify identity compatibility after external schema/connection changes before use.

## Auditor role

The Auditor role is intended for trusted internal reviews, support diagnostics, security audits, and read-only demonstrations on a separate isolated stand. It can inspect users, administrators, servers, mail, security, journals, queues, diagnostics, and system-update history. All create, update, delete, maintenance, queue, module, mail, server, and Livewire mutations are rejected server-side.

Only the owner can create an auditor or assign this role. Administrators cannot reset an auditor password, disable the account, reset its two-factor authentication, or convert another account into an auditor.

An auditor sees personal and infrastructure data. Never publish auditor credentials for a production installation or a copy of production data. A public demonstration stand must use artificial users, test databases, non-secret connection values, and isolated infrastructure.

Legacy `read_only` and `demo_viewer` accounts are migrated to Auditor and their existing sessions are revoked.

## Diagnostic package

Open **Settings → System information** and select **Download diagnostic package**. The generated ZIP contains a readable report plus separate JSON files for versions, environment, write access, CMS and external database state, scheduler, queue, disk space, modules, module migrations, core migrations, recent update state, and recent error signatures.

The package never copies `.env`, `APP_KEY`, passwords, tokens, cookies, database credentials, user records, raw databases, or complete Laravel logs. Recent log entries are reduced to timestamp, severity, exception class, and a stable fingerprint. Email addresses, IP addresses, credentials, and absolute filesystem paths are redacted before anything is written to the ZIP.

The archive is generated in a temporary directory under `storage/app/kaevcms/diagnostics`, downloaded immediately, and deleted after the response. Abandoned packages older than 24 hours are removed automatically the next time a package is created. The PHP `zip` extension and write access to `storage` are required. Identical recent warning/error signatures are grouped with an occurrence count and first/last timestamps so repeated application errors do not flood the archive.

An administrator can download up to three packages per minute. Further clicks return to System information and show a small inline wait message instead of an HTTP 429 error page.

An owner, administrator, or auditor with system-information access can download the package. Creating the archive is recorded in the audit log. Inspect the files before sending them to support.

## Notification center

The bell in the top administration panel is personal to the signed-in administrator. The red badge is hidden at zero and is capped at `99+`. Open the compact panel to switch between **All** and **Unread**, follow an event to its related ticket, module, server, update or system page, mark everything as read, clear read entries, or clear the whole list after confirmation.

KaevCMS sends only actionable events: new player tickets and replies, module updates or migrations, pending CMS migrations, failed updates, queue/Scheduler failures, configured LoginServer/GameServer unavailability, low disk space, a leftover public installer, and critical diagnostics. Routine successful sign-ins and technical actions remain in audit logs instead.

Read does not mean resolved. Reading or clearing a server failure removes its unread/list state only for the current administrator; server diagnostics continue to show the real condition. Repeated unresolved failures update one internal event and do not immediately return after dismissal. When the problem is resolved and later happens again, a new notification is created.

Open **Settings → Notifications** or use the gear to the right of **All / Unread** in the bell panel. The page uses the standard administration switches and lets an owner or administrator enable or disable grouped sources: Technical Support, module updates, KaevCMS updates, background tasks, LoginServer availability, GameServer availability, low disk space, a leftover installer, and critical system diagnostics. The `?` control beside every source explains exactly what it covers. An auditor can inspect the page in read-only mode.

Disabling a source stops new events without deleting entries that are already in an administrator's list. Disabling an active recurring problem resolves its notification lifecycle; if the source is enabled again while the problem still exists, the next scan creates a new event. The underlying diagnostics and current state are never disabled.

The scheduler runs `kaevcms:notifications-scan` every minute and `kaevcms:notifications-clean` daily. Settings can keep records for 30, 60, 90 or 180 days and can disable automatic physical cleanup. A manual `kaevcms:notifications-clean --days=<number>` run remains available. Notification delivery is fail-safe and never blocks ticket creation, update rollback or monitoring.

## Registration CAPTCHA (Cloudflare Turnstile)

Open **Admin → Settings → Registration → Cloudflare Turnstile**.

1. Create a widget in the [Cloudflare dashboard](https://dash.cloudflare.com/?to=/:account/turnstile), allow your site's canonical hostname (matching the configured site URL), and choose Managed mode.
2. Enter **Site Key** and **Secret Key** and save with protection switched off.
3. Click **Test Turnstile** and complete the challenge on the test page. This validates the saved keys without creating an account or changing any setting. Use real widget keys for this check: Cloudflare's dummy test keys do not return the hostname, action and challenge data required by KaevCMS.
4. Enable **Require CAPTCHA during registration** and save. Check normal and social registration on your actual domain.

The switch is off by default. A blank Secret Key field preserves the encrypted saved secret. No DNS migration or new Composer package is needed. The site and browser must reach `challenges.cloudflare.com` over HTTPS. If validation fails or Cloudflare is unavailable, protected registration is rejected; administrators may switch protection off. Existing users' sign-in and linked accounts are unaffected. Social registration also verifies the challenge before sending a confirmation email. Custom public themes must include the current registration partial and script (see [Content and themes](CONTENT_THEMES.md)) before enabling this option.

## Google sign-in (social-auth rollout)

On **Admin → Settings → Registration**, find the Social authorization section and expand Google. Create a *Web application* in [Google Cloud Console](https://console.cloud.google.com/apis/credentials), register the exact callback URL shown by KaevCMS, save **Client ID** and **Client Secret**, and explicitly enable Google. Production `APP_URL` must be HTTPS; localhost is allowed for development. Saving credentials alone does not enable sign-in.

Players can log in with Google and create CMS accounts. Email matching never links existing CMS accounts automatically: players sign in normally and connect Google in Account → Security after confirming their identity. External addresses (outside Gmail/Google Workspace) require an additional verification email from KaevCMS; configure mail delivery first. Disabling the provider preserves existing links but prevents further Google logins.

Google, Yandex ID and VK ID are implemented in this rollout. Full QA and a test login against an isolated HTTPS environment are required before production enablement.


## Yandex ID sign-in (social authentication stage)

Open **Admin → Settings → Registration → Social authentication**, then Yandex ID. Register a **user sign-in application** at [Yandex OAuth](https://oauth.yandex.ru/), add the exact callback URL shown in the admin panel, and request `login:email` and `login:info` permissions. Save Client ID and Client Secret; enable the provider separately. HTTPS `APP_URL` is required. Password and Google sign-in remain independent.

On first sign-in, players verify their email through a CMS message and choose a username. Matching an existing email **never links accounts automatically**; sign in normally and connect Yandex under **Account → Security**. Existing links are found using Yandex's numeric `id`, not email or `psuid`. OAuth does not grant access to game accounts or payments.


## VK ID sign-in (social authentication stage)

Under **Admin → Settings → Registration → Social authentication**, open **VK ID**. Register a web application in [VK ID](https://id.vk.ru/), add the exact callback URL shown in KaevCMS, enter its **Client ID**, and explicitly enable it. Client Secret is not required for the regular browser Authorization Code + PKCE flow. Production requires HTTPS `APP_URL`. Request `email` permission in VK ID.

KaevCMS uses the **new** VK ID (`id.vk.ru`), not legacy `oauth.vk.com`. The callback's `device_id` and PKCE S256 are required; no web SDK or CDN is needed. Email must **always be verified using a CMS message** before registering a new user. A matching email never automatically links accounts. Existing users connect VK ID through **Account → Security**, after step-up verification. Disabling VK ID leaves existing links intact.

**Note:** applications requiring `service_token` need a separately approved server configuration; this implementation supports the standard PKCE web flow without it. Verify a real callback and browser behavior against an isolated HTTPS site before enabling production sign-in.


## Telegram OIDC sign-in

In **Admin → Settings → Registration → Social authentication**, open Telegram. Create a bot using [@BotFather](https://t.me/BotFather) and register both your origin and the exact CMS Callback URL under **Login Widget**. Enter **Client ID** and **Client Secret** in KaevCMS. Production requires an HTTPS `APP_URL`. The integration requests `openid profile` with Authorization Code + PKCE S256; it never requests message access or phone numbers and does not use the legacy iframe/HMAC widget.

Telegram OIDC does **not** provide an email address. First-time players enter an email and verify it through KaevCMS before choosing a username. Existing players can link Telegram under **Account → Security** after re-confirming their identity. Accounts are never automatically merged by email and only one Telegram identity can be linked per CMS user.

JWT verification uses `firebase/php-jwt` 7.2, Telegram’s official JWKS and **RS256 only**. Select RS256 in BotFather. Signatures, issuer, audience, subject, timestamps and nonce are checked; an unknown kid triggers a rate-limited key refresh. Network or verification failures deny sign-in. Saving credentials does not enable the provider automatically: first test sign-in, registration and linking on an HTTPS test site, then enable sign-in separately. Enabling remains blocked if the JWT library is missing.

Official documentation: https://core.telegram.org/bots/telegram-login


## Discord sign-in

On **Admin → Settings → Registration → Social sign-in**, open Discord. Create a web application in [Discord Developer Portal](https://discord.com/developers/applications), register the exact redirect URL shown by KaevCMS under OAuth2 → Redirects, then save Client ID and Client Secret. Enable Discord separately. Use HTTPS in production and `identify` + `email` scopes only. Discord may return `email: null`, and a verified Discord email is **not** automatically trusted for CMS registration: the player must confirm an email using a KaevCMS message before choosing a username. Keep mail delivery configured.

Existing players can link or unlink Discord under **Account → Security** after confirming their identity. One Discord user can belong to only one CMS account; no email-based auto-linking. The authorization flow verifies `state`, PKCE S256 and Discord `iss`, exchanges the code server-side, then requests `/users/@me`. No Bot permissions or guild access are required. Disabling Discord leaves existing links stored. Test the real flow on a dedicated HTTPS test installation before production.

Official reference: https://github.com/discord/discord-api-docs/blob/main/developers/topics/oauth2.mdx


## Facebook sign-in

In **Admin → Settings → Registration → Social sign-in → Facebook**, create an app on [Meta for Developers](https://developers.facebook.com/apps/), configure **Facebook Login** for the web, and register the exact KaevCMS callback under **Valid OAuth Redirect URIs**. Save the **App ID** as Client ID and **App Secret** as Client Secret, then explicitly enable the provider. For public access, the Meta app must be Live and have the necessary permissions, including `email`; Development mode usually restricts login to app roles. Production requires HTTPS `APP_URL`.

KaevCMS requests only email permission and retrieves `id,name,email` through Graph API. Identity is bound to the app-scoped **Facebook user ID**, never email. Meta can omit email even if the permission was requested. **Every new registration** must confirm its email with a KaevCMS message first; players can enter an email if Meta returns none. Configure mail delivery. Email matches never auto-link existing users. Players can connect or disconnect Facebook under **Account → Security** after confirming their identity. Disabling Facebook preserves existing links.

The server-side Authorization Code flow uses a session-bound single-use `state` and a server-held App Secret. **PKCE is not claimed for this Facebook web endpoint**. Provider tokens are not stored. Test a real Meta app on a dedicated HTTPS installation, then run full QA before production.

Meta reference: https://developers.facebook.com/docs/facebook-login/manually-build-a-login-flow/
