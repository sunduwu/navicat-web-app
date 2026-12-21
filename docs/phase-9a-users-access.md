# Phase 9A: users, permissions, connection sharing and the audit log

Phase 9A lets a team share one DB Studio installation. Administrators manage accounts in the app, the Super Administrator chooses which permissions each role has, owners share saved connections with chosen colleagues (read-only or read-write) without giving out the password, and sensitive operations are recorded in an audit log the app can show. Backup and restore (9B) and monitoring (9C) follow.

## Roles and permissions

Every user has one of five roles: Super Administrator, Administrator, Database Administrator, Developer and Read-Only User. New users are Read-Only unless an administrator chooses another role.

The permissions of each role are stored in the `role_permissions` table. The migration seeds them with the defaults of earlier phases, so nothing changes on upgrade. The new permission `audit.view` ("View audit log") goes to Administrators.

- **Super Administrator** always has every permission. Its permissions are not stored and cannot be edited, so no edit can lock everyone out.
- **Administration → Roles & Permissions** shows the grid to anyone with `users.manage`. Only the Super Administrator can change it. Saving lists what is added and removed before anything changes. Each change is audited as `role_permissions.changed`.
- Changes take effect on each user's next request. The matrix is cached (`access.role_permissions`), and the cache is cleared on every save.
- Inactive users have no permissions.

## User management

**Administration → Users** (needs `users.manage`) lists users with their role, status and last sign-in, and has a search box. From there an administrator can:

- **Create** a user with a name, email, role and initial password. The user must change that password at first sign-in.
- **Edit** a user's name, email and role.
- **Deactivate** a user. Their sessions end at once (database sessions deleted, remember token rotated, open database sessions dropped). Queued exports and imports they started are refused when they run.
- **Reactivate** a user.
- **Reset a password** to a temporary one the administrator types. The user's sessions end, and at next sign-in they are told "An administrator reset your password." and must choose a new one.

Users are never deleted, which keeps the audit trail intact. `php artisan app:create-user` remains for creating the first Super Administrator.

These rules are enforced on the server. The UI only hides what the server would refuse.

- Nobody changes their own role or deactivates themselves.
- **No escalation through roles.** A user who is not Super Administrator may only give a role, create, edit, deactivate or reset a user whose role's permissions are all permissions they hold themselves. The role picker offers only those roles (`GET /api/admin/roles/assignable`).
- Only a Super Administrator manages Super Administrators or gives that role.
- At least one active Super Administrator must remain.
- While a user must change their password, every `/api` request answers `409 password_change_required`. The workspace shows only the change-password screen, with a Sign out link.

## Connection sharing

The owner of a connection shares it from the explorer (right-click → **Share…**), if they have `connections.manage`. They pick active users other than themselves and give each one:

| Level | What the shared user may do on that connection |
|---|---|
| Read-only | Their role's permissions limited to *view structure*, *execute SQL* (run in read-only mode) and *export data*. No record edits, designer, object editor, import or maintenance. |
| Read-write | Their role's permissions, except the owner-only actions below. |

What a shared user gets:

- The connection appears after their own connections with a share mark and "Shared by *owner* · Read-only/Read-write".
- They connect with the owner's saved credentials, in a session of their own. Passwords, keys, passphrases and certificate keys never reach them: not in API responses, exports, errors or the audit log.
- They cannot edit, duplicate, delete, test with new settings, trust an SSH host key or share the connection further.
- Their own query history and saved queries work on it.

Shares change in these ways:

- Lowering or revoking a share ends that user's session on the connection at once. Their queued exports and imports are refused when they run, and a finished export can only be downloaded while they still have access.
- When an owner is deactivated, their shares keep working until an administrator transfers the connection or removes the shares.
- **Users → Connections** shows each user's connections and shares (no secrets) to an administrator. They can change or revoke shares, and transfer ownership to another active user who has `connections.manage`. A transfer never goes to the administrator doing it, and the shares stay. Administrators cannot open or edit another user's connection.

### SQL Server read shares

SQL Server has no read-only session mode, so a read-only share on SQL Server allows browsing and table exports but no SQL. The share dialog shows this warning on SQL Server connections:

> SQL Server has no read-only mode: a read-only share can browse and export tables but cannot run SQL.

## Saved secrets follow their server

This rule applies to every connection, shared or not: a saved password is only ever sent to the server it was typed for.

- Saving or testing a connection whose engine, host, port or user name changed needs the password typed again. Otherwise the answer is "Type the password again: the server or user name changed." A blank password no longer means "keep the saved one" in that case.
- The SSH server decides where host and port lead. So turning the SSH tunnel on or off, or changing the SSH host, port or user, also needs the database password again.
- The SSH password or key must be typed again when the SSH host, port or user changes.
- When both are needed, both fields show the message.

Without this rule, a new owner could point a connection at their own server and receive the saved password.

## Audit log

Sensitive operations are written to the `audit_logs` table and, as before, to `storage/logs/audit-*.log`. Rows are only ever inserted. If the database write fails, the file entry remains and the user's operation still succeeds.

The log covers:

- Sign-in, sign-out, failed sign-in and password changes.
- Connection changes, SQL runs, schema and object changes, exports and imports.
- New in 9A:
  - `user.created`, `user.updated`, `user.role_changed`, `user.deactivated`, `user.reactivated` and `user.password_reset`;
  - `connection.shared`, `connection.share_changed`, `connection.share_revoked` and `connection.ownership_transferred`;
  - `role_permissions.changed` and `audit.pruned`.

Entries never contain passwords, secrets, tokens, keys, passphrases or SQL bindings. The context keeps scalar values only.

**Administration → Audit Log** (needs `audit.view`) shows the newest entries first, 50 per page. You can filter by action prefix and date range, and by a user or connection by clicking it in a row. The log is read-only.

**Retention:** `AUDIT_RETENTION_DAYS` (default 365). `php artisan audit:prune` runs daily from the scheduler and records one `audit.pruned` entry with the number of rows removed.

## API

All endpoints are under `/api`, need a signed-in user, and are rate limited.

| Method and path | Permission |
|---|---|
| `GET /connections/{id}/shares`, `GET /connections/{id}/share-candidates?q=` | owner with `connections.manage` |
| `PUT /connections/{id}/shares/{user}` `{access: read\|write}`, `DELETE /connections/{id}/shares/{user}` | owner with `connections.manage` |
| `GET/POST /admin/users`, `PUT /admin/users/{id}`, `POST /admin/users/{id}/deactivate\|reactivate\|password`, `GET /admin/roles/assignable` | `users.manage` |
| `GET /admin/users/{id}/connections`, `PUT/DELETE /admin/users/{id}/connections/{profile}/shares/{member}`, `POST /admin/users/{id}/connections/{profile}/transfer` `{to}` | `users.manage` |
| `GET /admin/roles` | `users.manage` |
| `PUT /admin/roles/{role}` `{permissions: []}` | Super Administrator |
| `GET /admin/audit?user=&action=&connection=&from=&to=&page=` | `audit.view` |

## Known limits

- Whoever resets a password knows the temporary password and can sign in as that user once. The subset rule keeps this within the administrator's own permissions, and the reset is audited.
- For the same reason, an administrator can create an account whose password they know. The account cannot have more permissions than the administrator.
- A read-only share on SQL Server allows no SQL (see above).
- There is no multi-factor authentication, no email invitation or password-reset email (no mail is configured), and no way to delete users.
- The Audit Log tab has no user picker: an `audit.view` holder may not be allowed to list users. Filter by clicking a user in an entry.
- Backup and restore permissions on shared connections are decided in Phase 9B.

## Tests

- **Unit:**
  - `RolePermissions` (cache and invalidation);
  - `ConnectionAccess` (levels and permission intersection);
  - `AuditLogger` (column mapping and secret filtering).
- **Feature:**
  - every user-management rule (self, subset, Super Administrator only, last Super Administrator);
  - share enforcement on every connection endpoint, including no secrets in responses;
  - sharing and transfer;
  - the password-again rule;
  - roles matrix API, audit API and pruning.
- **Vitest:**
  - Users, Roles & Permissions and Audit Log tabs;
  - share dialog and change-password screen;
  - per-connection permissions in the explorer and tabs.
