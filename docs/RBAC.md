# Admin roles & permissions (RBAC) and bulk user operations

Area `rbac`, files numbered 60. Schema: `database/ext/60-rbac.sql`.

## Model

| User | Meaning |
|---|---|
| `is_admin=1`, no row in `v2_admin_role_user` | **super admin** — every admin route, exactly as before |
| `is_admin=1`, row in `v2_admin_role_user` | **role admin** ("staff") — only the routes its role allows |
| `is_admin=0` | not an admin (the role row is ignored) |

`is_staff` is not used by RBAC. A role that was deleted while still assigned
grants nothing (the admin never falls back to super admin; deletion of an
assigned role is refused anyway).

Tables: `v2_admin_role` (name, description, `permissions` JSON list,
`is_preset`, unique `slug` for presets), `v2_admin_role_user` (user_id PK,
role_id, assigned_by). Presets are seeded with `INSERT IGNORE`, can be
edited, never deleted:

- `support` 客服: `ticket.*`, `user.read`
- `finance` 财务: `order.read`, `stat.read`, `ext.finance.read`

## Permission catalog

`App\Services\Rbac\PermissionCatalog` builds the catalog from the route table
at runtime. Every route with the `admin` middleware maps to `<resource>.<level>`:

- resource = first segment after the secure path (`user`, `order`, `server`, …);
  for `ext/<area>/...` routes it is `ext.<area>`; Horizon's dashboard (`monitor/*`) is `system`.
- level = `read` for GET routes and actions starting with `fetch`, else `write`.

Overrides: the route action key `'rbac'`

```php
$router->post('/ext/foo/preview', ['uses' => 'V1\\Admin\\FooController@preview', 'rbac' => 'ext.foo.read']);
$router->get('/ext/foo/whoami', ['uses' => '...', 'rbac' => 'any']); // every admin (harmless self info only)
```

or `PermissionCatalog::OVERRIDES` for core routes (`POST order/detail` → `order.read`, …).
Routes that cannot be mapped are *uncatalogued* and denied to role admins.
New admin endpoints of any feature are therefore covered automatically and
denied until a role grants them.

Grants in a role: `res.read`, `res.write`, `res.*`, `*`. **`*` does not cover
sensitive resources** (`config`, `payment`, `theme`, `system`, `ext.settings`,
`ext.rbac`): those must be ticked by name.

## Enforcement (`App\Http\Middleware\Admin` → `RbacGuard`)

- super admins: untouched.
- role admins: denied with **HTTP 401** `{message, permission}` + header
  `X-Rbac-Denied` (the compiled admin bundle logs the user out on any 403).
- role admins can never act on admin accounts through user endpoints
  (`user/update|delUser|resetSecret|getUserInfoById`, any write route with
  `user_id`/`user_ids`), can't set `is_admin`/change `is_staff` via `user/update`,
  and filter-based user routes (`user/fetch|dumpCSV|sendMail|ban|allDel`,
  routes with action `'rbac_user_filter' => true`) get `is_admin = 0` appended.
- `password`, `password_algo`, `password_salt` are removed from JSON responses to role admins.
- role management (`ext.rbac.*`) needs an explicit grant; even then a role admin can only
  create/edit/drop/assign roles whose permissions are a subset of its own, never its own
  role or itself, never super admins, and can never make anyone super admin.
- role and permission changes apply on the next request (no cache). Assigning a role to a
  non-admin sets `is_admin=1`; "撤销管理员" sets `is_admin=0` and ends the user's sessions.

API (admin): `GET ext/rbac/me` (any admin), `GET ext/rbac/catalog`,
`GET ext/rbac/role/fetch`, `POST ext/rbac/role/save {id?, name, description, permissions[]}`,
`POST ext/rbac/role/drop {id}`, `GET ext/rbac/admin/fetch`,
`POST ext/rbac/admin/assign {user_id|email, role_id}`,
`POST ext/rbac/admin/revoke {user_id, mode: demote|super}`.

## Bulk user operations

`POST ext/bulk/preview {filter, action?, params?}` → `{count, sample[10]}`;
`POST ext/bulk/execute {filter, action, params, expected_count}` (refused unless
`expected_count` equals the current match), `GET ext/bulk/job/fetch`, `GET ext/bulk/job/detail`.
Filter: the admin user filter format (`filter[i][key|condition|value]`, keys/conditions
of `UserFetch`). Actions:

| action | params |
|---|---|
| `extend_expiry` | `days` (±1..3650), `from_now_if_expired` (default 1); users with no expiry are skipped |
| `add_traffic` | `gb` (±, result ≥ 0) |
| `change_plan` | `plan_id` (sets `group_id`), `apply_plan_traffic`, `apply_plan_limits` |
| `balance` | `mode` set/adjust, `amount` in cents; negative results skipped |
| `send_mail` | `subject`, `content` → `SendEmailJob` on `send_email_mass` |
| `send_telegram` | `message` → `SendTelegramJob` for users with `telegram_id` (bot must be enabled) |

Runs synchronously in chunks of 200 (by id) and stores counts, skip reasons and
errors in `v2_ext_bulk_job`. Every balance change goes through
`BulkUserService::changeBalance()` and fires
`ext.balance.changed {user_id, delta, balance_after, reason: 'bulk_adjust', ref_type: 'bulk_job', ref_id, operator_id}`.
