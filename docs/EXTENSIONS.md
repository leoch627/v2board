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
