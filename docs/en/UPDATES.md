# Updates

A public release contains three ZIP archives:

- the full source release;
- the prepared shared-hosting package;
- the cumulative Update ZIP for the supported installed-version range.

The Windows patch and bridge package are internal preparation artifacts, not mandatory public archives. The version and supported range are defined in `release.json`. Sites on 0.42.4–0.50.16 may require an intermediate step; see [below](#sites-before-0510-the-bridge-package). Do not apply a package outside its declared range.

The cumulative archive is validated against the oldest Web Updater included in its declared source range, not only against the newest updater. Releases older than `0.42.4` are outside the public update line. Clean-install templates and runtime-owned upload files are excluded from the payload. Missing upload protection is recreated idempotently by the updated application after installation.

## Release contracts

Release numbering and package lineage come from `release.json`; `VERSION` is validated as its compatibility mirror. Windows setup, apply, update, shared-hosting packaging, and Web Update packaging reject inconsistent metadata. Runtime directories and protected environment values are data-driven through `deployment/windows/update-contract.json`, and deletion/recovery lineage is read from `deployment/updates/deletions.json`.

## Package source

Download updates only from the official KaevCMS repository and compare SHA-256 with the published checksum file. The CMS validates the archive and every payload file, while the administrator remains responsible for choosing a trusted download source.

## Before updating

1. Back up `.env`, the CMS database, public uploads, and owner-maintained assets.
2. Compare the archive SHA256 with the published checksum.
3. Obtain packages only from a trusted source. Current packages verify manifest and payload integrity, but do not yet carry a separate publisher cryptographic signature.
4. Do not replace runtime secrets or `storage` with files from a complete archive.

## Shared hosting

Use the Web Updater in the administration panel. It validates the version range, manifest, every payload SHA256, forbidden targets, free disk space, required backups, and recovery state.

The Web Updater requires write access to the installed files. Do not assign `0777` to the whole project merely to pass preflight.

From 0.51.3 the package is uploaded in parts below the host's PHP limit (often 2–8 MB), so uploads no longer fail with HTTP `413`; FTP and **Package from the server folder** remain as a fallback. See [Shared hosting](SHARED_HOSTING.md#upload-limit-and-packages-through-ftp).

In split/shared-hosting layouts, the actual public directory is read from the generated runtime configuration. Public entrypoints are layout-neutral and `kaevcms-path.php` is protected from package replacement or deletion, so technical-domain and custom directory names remain valid after cumulative updates.

## Ubuntu VDS

On a VDS, source files belong to the SSH/deployment user while PHP-FPM may write only to runtime directories.

To start verified packages from the administration panel, install the local agent once. Releases older than `0.47.0` do not contain the agent, so do the first upgrade from them with the manual CLI Updater (see below), then install the agent after `0.47.0`:

```bash
cd /var/www/kaevcms
bash deployment/vds/install-update-agent.sh
```

The script requests `sudo` when needed, detects the project owner and PHP-FPM identity, repairs permissions, and configures the service. The same command works for root-owned and regular-user-owned projects; for a root-owned project the script warns that the selected archive will be applied with root rights. In both cases PHP-FPM gets access only to the dedicated request directory, not to all source files. Non-standard installations can use `--project-user`, `--web-user`, and `--web-group`. If the PHP-FPM group is not `www-data`, pass it with `--web-group` or the variable, for example: `KAEVCMS_WEB_GROUP=nginx bash deployment/vds/install-update-agent.sh`.

The Web Updater continues to upload and inspect the ZIP, while installation is delegated to a one-shot systemd agent running as the project owner. When the agent is absent, the page displays the exact command and blocks installation without blocking package upload and verification.

The owner must explicitly confirm trust in the ZIP source. KaevCMS validates the manifest and checksums, but the site owner remains responsible for the selected archive.

Verify or remove the agent with:

```bash
php artisan kaevcms:update-agent:status
sudo bash deployment/vds/remove-update-agent.sh
```

The manual CLI path remains available without the agent:

```bash
cd /var/www/kaevcms
php artisan kaevcms:update /tmp/KaevCMS-update.zip
```

For automation after independently verifying the package:

```bash
php artisan kaevcms:update /tmp/KaevCMS-update.zip --yes
```

Do not run the CLI Updater as `www-data` and do not grant PHP-FPM write access to all source files.

### When an update is stuck

If the server rebooted or the process was killed during an update, the site can stay in maintenance mode and new updates stay blocked. The panel's recovery button runs as PHP-FPM and cannot rewrite program files on a VDS, so use the server-side fallback as the project owner:

```bash
cd /var/www/kaevcms
sudo -u <project-owner> php artisan kaevcms:update-recover
```

The command detects the situation and asks for confirmation:

- an interrupted update — restores the database and files from the verified update backup, records the previous version and lifts maintenance mode;
- a request the agent never started — cancels it and returns the package to the verified state, so it can be started again or discarded from the panel;
- nothing stuck but the site is still in maintenance mode — offers to bring the site back online.

When several updates need attention the command lists them; pass the identifier: `php artisan kaevcms:update-recover <uuid>`. Add `--yes` for scripts. For a root-owned project run it as `root`.

## Laravel caches

On a production site (`APP_ENV=production`) KaevCMS keeps Laravel's configuration, event and route caches built by itself; there is no need to run `php artisan optimize`. Updates, installation and `php artisan optimize:clear` only remove the caches, and the first ordinary request after them builds new ones once the page has been sent. When `.env` is changed after the caches were built, or the site runs another CMS version, the caches are removed and built again. Values from the database (language, time zone, mail and its password) and module routes never go into the caches. If building fails the site keeps working without them, the error goes to the Laravel log, and the next attempt follows an hour later.
## Dependency changes

From KaevCMS 0.51.0 the cumulative update package carries the production dependencies (`vendor`) built exactly from that release's `composer.lock`. When the site's dependencies differ, the Web Updater and the VDS agent replace them themselves — on a VDS, on shared hosting without SSH or Composer, and on servers without internet access:

1. Before anything changes, the PHP version and extensions required by the new dependencies are checked. If something is missing, the update does not start.
2. The new tree is unpacked beside the live one (`vendor.kaevcms-next`), the CMS files are applied, and the directories are swapped with two renames. The previous tree is kept as `vendor.kaevcms-previous` until the update completes.
3. Migrations and finalisation run in a fresh PHP process that loads only the new dependencies: the VDS agent starts it itself, and in the panel the browser is redirected to the finalisation step automatically.
4. On any failure the database, files and dependencies are restored together.

If the browser was closed between the two steps, open the update page and choose "Finish the update", or run `php artisan kaevcms:update-finalize <uuid>` as the project owner. `php artisan kaevcms:update-recover <uuid>` rolls such an update back instead.

### Sites before 0.51.0: the bridge package

Sites on 0.42.4 through 0.50.16 run their old Web Updater, which cannot replace dependencies and refuses packages with another `composer.lock`. If a compatible **bridge** (`KaevCMS-bridge-update-…-for-<version>.zip`) is supplied separately for the target release, use it as follows. If no bridge is available, consult the supported intermediate release instructions or follow the manual update procedure below; do not substitute an incompatible archive.

1. Upload the bridge in the panel. It installs the current CMS code and the new updater without touching `composer.lock` or `vendor`, so the old updater accepts it. The panel then shows a version such as `0.51.0-bridge`.
2. Upload the regular cumulative package of the same release right after it. The new updater replaces the dependencies and finishes the update.

The bridge also works on shared hosting without SSH. Sites on 0.51.0 or newer do not need it.

If on MySQL 8 an older release's **System updates** page returns HTTP 500 (`Out of sort memory`, fixed in 0.50.16), first clear the stored manifests of past updates, e.g. in phpMyAdmin, then upload the bridge:

```sql
UPDATE system_updates SET manifest = '{}' WHERE status IN ('succeeded', 'failed', 'discarded');
```

Without the bridge you can deploy the complete release and run:

```bash
composer install --no-dev --optimize-autoloader --no-interaction
```

Never run `composer update` on production.

## Windows

After extracting a patch, run the versioned apply script and then:

```powershell
.\deployment\windows\quality.ps1
.\deployment\windows\browser-quality.ps1
```

For interrupted updates, pending markers, backup handling, and safe recovery steps, see [Operations runbook](OPERATIONS.md).
