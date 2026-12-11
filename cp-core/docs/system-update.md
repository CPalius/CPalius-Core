# System update

One pipeline updates the core. Screen: AACP > System > Updates (`/aacp/system-update`). CLI: `bin/console cp:system-update [run|finish|resume|database|status]`.

## Flow

| Request | Code that runs | Steps |
|---|---|---|
| 1 | old | check feed, download, SHA-256, unpack to staging, PHP syntax check of every changed file, maintenance on, atomic write, remove files the release dropped, purge caches |
| 2 | **new** | migrations, update hooks, module upgrades, config import, cache rebuild, health check (re-hash written files), record version, maintenance off |

Request 2 is started by the browser the moment request 1 ends, or by the `core.system_update_finish` cron job after 90 seconds, or by `cp:system-update finish`.

## Where the update comes from (no configuration)

The public GitHub release feed read by `ReleaseChecker`, verified with the Ed25519 key built into `ReleaseVerifier`. Nothing is written to `.env`. A private channel carries modules and themes only.

## Recovery

No backup is taken: every release is on GitHub and the verified staging tree stays on disk until the update has finished. A failure before the first live file is written closes the run and reopens the site. A failure after that parks the run as `interrupted`: the site stays under maintenance, `/aacp` and `/cron/execute` stay open, and "Continue the update" repeats the steps (all are idempotent). `UpdateGate` (called from `public/index.php`) detects an update whose process died.

## State

`cp-core/var/system-update/`: `state.json`, `history.json`, `installed.json` (path => sha256 of what the last update wrote, used to delete dropped files), `update.lock`, `maintenance.flag`, `work/`. Log: `cp-core/var/log/system-update.log`.

## Libraries

`cp-includes/vendor` ships inside the release. The screen lists the installed libraries, flags a mismatch between `composer.lock` and `vendor/composer/installed.json`, and shows which libraries the last update changed. Composer is never run on the server.

## Modules and themes

Not on the core screen. A notification ("X has an update") links to AACP > Store > Updates (`/aacp/store/updates`), which runs `ExtensionUpdater` on the same lock, progress and history. Add-ons that ask for new permissions are approved one by one in the store.

## Notifications

The core, module and theme updates are announced to the administrators as soon as a check finds them (the update screen and the store refresh trigger it, the 6-hourly cron does too). The bell offers "mark read", "mark all read" and links to `/aacp/notifications`, which lists every notification.

## Retired

The previous update screen (`/aacp/updates`, with "pending work" and file patches) is removed.

## Incremental patch (2.7.3)

`latest.json` may carry a `patch` block: `base`, `zip`, `sha256`, `removed[]` and its own `signature`
(Ed25519, `ReleaseSigner::canonicalPatch`, bound to the release it produces). The main signature does not cover it,
so installations that predate patches keep verifying the manifest unchanged.

`SystemUpdater::patchPlan()` uses it only when `installed.json` says the site is exactly on `base` and every file the
patch replaces or removes still matches the hash the last update wrote. Anything else (no `installed.json`, a hand-edited
file, a bad checksum) falls back to the full package, so a patch can never leave a site in a state the full package would not.
`yayinla.sh <version> github` builds the patch from the previous published package with `yama-uret.php`.
