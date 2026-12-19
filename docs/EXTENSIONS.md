# Extension layer: conventions

The admin panel (`public/assets/admin/umi.js`) and the user theme
(`public/theme/default/assets/umi.js`) are compiled bundles without source.
New features therefore plug in through files that are auto-discovered, so
several features can be built in parallel without editing the same files.

| What | Where | Discovery |
|---|---|---|
| DB schema | `database/ext/NN-feature.sql` | `ExtSchema::apply()` on `v2board:install`, `v2board:update` and in tests |
| Admin settings | `app/Ext/Settings/Feature.php` (`definitions()`) | `ExtSettings`, rendered by admin module `01-settings.js`, API `/{secure_path}/ext/settings/{fetch,save}` |
| Public (non-secret) config for JS | `app/Ext/PublicConfig/Feature.php` (`get($mode)`) | `window.V2ExtConfig.publicConfig` |
| API routes | `app/Http/Routes/V1/FeatureRoute.php` (class with `map(Registrar $router)`) | `RouteServiceProvider` globs the folder |
| Admin UI | `public/assets/ext/admin/NN-feature.js` | `resources/views/ext/loader.blade.php` |
| User UI | `public/assets/ext/user/NN-feature.js` | same loader, included in the theme's `dashboard.blade.php` |
| Tests | `tests/Feature/<Area>/*Test.php` extending `Tests\DatabaseTestCase` | phpunit |
| Admin permissions | derived from the admin route path (`ext/<area>/...` → `ext.<area>.read/write`); override with route action `'rbac' => 'ext.area.read'` | `PermissionCatalog`, see `docs/RBAC.md` |

## SQL files

- Must be idempotent: `CREATE TABLE IF NOT EXISTS`; for columns on existing
  tables use a plain `ALTER TABLE ... ADD ...` (duplicate-column errors are
  ignored on re-run, tests run every file twice).
- One statement per `;` at end of line. Comments only as whole `--` lines.
- Integer unix timestamps for `created_at`/`updated_at` like the rest of the schema.
- Table prefix `v2_`. Money is stored in cents (int).

## JS modules

`ext-core.js` loads before the bundle and exposes `window.V2Ext`
(see the header comment in that file): `register`, `api`, `h`, `table`,
`form`, `modal`, `prompt`, `toast`, `download`, `onRequest`/`onResponse`
(wrap `window.fetch`, which the bundles use for every API call), and
formatters. Modules are plain ES5 IIFE-free scripts calling `V2Ext.register`.
The gear button (bottom right) opens a console listing all modules that have
a `render` function.

API base: admin modules call `V2Ext.api('GET', '/foo')` → `/api/v1/{secure_path}/foo`;
user modules → `/api/v1/foo` (so pass `/user/...`, `/passport/...`, `/guest/...`).

## Running tests

MariaDB + Redis on 127.0.0.1 (root / 123456). Each checkout should use its
own database name:

    DB_DATABASE=v2board_test_<name> vendor/bin/phpunit

## Running the app locally

    cp .env.example .env   # then set APP_KEY, DB_*, CACHE_DRIVER=redis
    mysql -uroot -p123456 -e 'CREATE DATABASE v2board_dev'
    mysql -uroot -p123456 v2board_dev < database/install.sql
    php artisan tinker  # or apply database/ext via \App\Utils\ExtSchema::apply()
    php -S 127.0.0.1:8000 -t public tests/server-router.php

## Database backup (`v2board:backup`)

    php artisan v2board:backup [--no-upload] [--driver=auto|mysqldump|php]

Writes `storage/backups/v2board-backup-YYYYmmdd-HHMMSS.sql.gz` (directory
configurable, never inside `public/`), optionally uploads it to S3 / R2 /
MinIO (hand-rolled SigV4, `app/Ext/Backup`), then prunes old copies locally
and, if configured, remotely (only objects named like our backups). Settings
are in the "数据库备份" group (`app/Ext/Settings/BackupSettings.php`); the
daily schedule in `app/Console/Kernel.php` only runs when `backup_enable` is
on, so `schedule:run` must be in cron. Restore with
`gunzip -c file.sql.gz | mysql <db>`.

Events: `ext.backup.completed {file, size, driver, uploaded, remote_key, started_at}`
and `ext.backup.failed {error, started_at}`.

## Core regression tests

`tests/Feature/Core` covers the money paths of the core (payment notify,
order types, plan-change surplus/refund, deposit bonus, commission,
auto-renewal, subscription, token2Login). `.github/workflows/ci.yml` runs the
whole suite on PHP 8.1 and 8.3 with MariaDB and Redis.

## Cross-feature events

Features talk to each other only through Laravel string events, fired as
`Event::dispatch('ext.<area>.<what>', [$payloadArray])`. Payloads are plain
arrays with no secrets. Every `ext.*` event can be sent to outgoing webhooks
(admin → 外部 Webhook). Listeners that glue features together live in
`app/Ext/Integration/CrossFeatureListeners.php`.

| Event | Fired by | Payload |
|---|---|---|
| `ext.user.registered` | register, OAuth auto-register | user_id, email |
| `ext.user.login` | `AuthService::generateAuthData` | user_id, ip |
| `ext.order.paid` | `OrderService::paid` | order_id, trade_no, user_id, total_amount, type |
| `ext.order.refunded` | finance refunds | order_id, user_id, amount, method |
| `ext.balance.changed` | anything that changes balance; finance writes the ledger | user_id, delta, balance_after, reason, ref_type, ref_id, operator_id |
| `ext.ticket.created` / `ext.ticket.replied` | ticket controllers, `TicketService::replyByAdmin` | ticket_id, user_id, subject, level, … |
| `ext.node.offline` / `ext.node.recovered` | `NodeAlertService` | server_id, type, name, last_check_at, muted, notified |
| `ext.node.load_alert` / `ext.node.load_recovered` | `NodeLoadService` | as above + reasons |
| `ext.subscribe.leak_detected` | `SubscribeLogService` | user_id, distinct_ips, window, action |
| `ext.account.deleted` | account deletion; 2FA and notify prefs are cleaned up | user_id |
| `ext.auth.two_factor_changed` | `TwoFactorService` | user_id, action |
| `ext.backup.completed` / `ext.backup.failed` | `BackupService` | file, size, … / error |
