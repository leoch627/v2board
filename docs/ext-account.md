# Area "account": data export, account deletion, online devices, ticket images

Code: `app/Ext/Account`, `app/Ext/TicketAttachment`, routes `app/Http/Routes/V1/AccountRoute.php`,
schema `database/ext/80-account.sql`, settings `app/Ext/Settings/{Account,TicketAttachment}Settings.php`,
UI `public/assets/ext/{user,admin}/80-account.js` and `81-ticket-attachment.js` (the two
`81-ticket-attachment.js` copies are identical), tests `tests/Feature/Account`.

## Data export (#17)
`GET /api/v1/user/ext/account/export` → JSON file (once per minute). Contains profile, orders,
tickets with messages and attachment metadata, invite codes, commission logs, traffic summary
(by month), third-party login bindings, subscription access log (if the audit table exists) and
current online IPs. Never included: password hash/algo/salt, subscription token, uuid, admin
remarks, internal flags, gateway callback numbers. Setting `account_export_enable` (default on).

## Self-service deletion (#17)
`POST /api/v1/user/ext/account/delete {password, confirm: "DELETE", code?}`. Off by default
(`account_self_delete_enable`); admins and staff cannot self-delete. 5 wrong passwords lock it for
an hour. Two-factor: if `App\Ext\TwoFactor\TwoFactorService` exists and `isEnabled($user)` is true,
`code` is required and checked with `verify($user, $code)` (static or instance methods; any error
fails closed).

Grace period `account_delete_grace_days` (default 7, 0 = immediate): the request logs the user out
of every session; logging in again before `execute_at` cancels it (`AuthService::generateAuthData`
fires `ext.user.login`, listener `CancelDeletionOnLogin`; the command also cancels when it finds a
session opened after the request). `php artisan account:process-deletions` (scheduled hourly)
executes due requests. Admin panel "账户注销申请" lists requests and can cancel / execute now.

Deletion is anonymisation, the `v2_user` row stays:
- email `deleted-<id>@deleted.invalid`, random password, new uuid and token, telegram unbound,
  remarks / last login ip cleared, plan / group / quota / expiry / device & speed limit cleared,
  reminders off, `banned = 1`, all sessions removed;
- kept for accounting: orders, commission logs, balance and commission balance, invite relations,
  traffic statistics (numbers only);
- tickets: **content removed, rows kept** — subject and every message of the user's tickets (also
  staff replies, which often quote personal data) are replaced by `[用户已注销，内容已删除]`, the
  tickets are closed and their image files deleted. Ticket counts/timestamps stay for statistics;
- invite codes disabled, third-party login bindings and subscription access log rows deleted;
- finally `ext.account.deleted {user_id}` is fired for other features' data.

## Online devices (#18)
`GET /api/v1/user/ext/account/devices` lists the IPs nodes reported in the last ~2 minutes (node
name, last report) from cache `ALIVE_IP_USER_<id>`, written by `POST /server/UniProxy/alive`.

What the node protocol supports: nodes push alive IPs, read `GET /server/UniProxy/alivelist`
(only per-user counts, used for device limits) and pull the user list (`id, uuid, speed_limit,
device_limit`). There is no per-IP or per-connection kick, and an IP deny list would not be
enforced by nodes. The least destructive effective option is therefore
**"下线所有设备" = new uuid, subscription token kept** (`POST .../devices/logout {confirm: 1}`,
once per 5 minutes): on the next user sync (`server_pull_interval`, 60 s by default) nodes drop the
old uuid and its connections end; the user's own devices reconnect after updating the
subscription (same URL). Unlike `/user/resetSecurity` the subscription URL does not change; if it
leaked, the user should reset it (existing button). Settings `account_devices_enable`,
`account_devices_logout_enable` (default on).

## Ticket images (#19)
Off by default (`ticket_attachment_enable`), limits `ticket_attachment_max_kb` (2048) and
`ticket_attachment_max_count` per message (3). Endpoints (user `/api/v1/user/ext/ticket-attachment/*`,
admin `/api/v1/{secure_path}/ext/ticket-attachment/*`): `upload {ticket_id, file}`,
`fetch?ticket_id=`, `file?id=`, `delete {id}`.

Files are stored as `storage/app/ext-tickets/<random 32 hex>.<ext>` (not public). The type comes
from the content (`getimagesize` and `finfo` must agree: jpeg/png/webp/gif, ≤ 50 MP); served only
to the ticket owner and admins with `nosniff`, `CSP: sandbox` and the stored mime type. The UI
loads images with the Authorization header into `blob:` URLs, so no token appears in image URLs.

An upload is attached to the uploader's latest message if that is the ticket's latest message
(e.g. a new ticket waiting for its first reply), otherwise it is staged and bound to the
uploader's next message on that ticket (listener on `eloquent.created: App\Models\TicketMessage`).
Staged files are private to the uploader; `ticket-attachment:cleanup` (daily) deletes staged files
older than a day and files of deleted tickets.
