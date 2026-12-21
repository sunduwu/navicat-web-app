# Phase 9A — Users, permissions, connection sharing and the audit log (design)

Status: approved by the user on 2026-12-21. Phase 9 (Administration, CLAUDE.md §11–§13, §20) is split in three: **9A** users, configurable permissions, connection sharing and the audit log (this document); **9B** backup and restore with scheduled backups; **9C** monitoring.

## 1. Intent

DB Studio is used by **a team** (the user's answer). Today it behaves like a single-person tool:

- Accounts can only be made with an artisan command (`CreateUserCommand`); nobody can change a role, deactivate a user or reset a password from the app.
- The five roles and their permissions are fixed in code (`Role::permissions()`), though CLAUDE.md §12 says permissions should be configurable.
- A connection is visible only to the user who made it (`ConnectionProfilePolicy`): a team cannot share "Production MySQL" without handing out its password.
- The audit log is a text file (`storage/logs/audit.log`) that no one can read from the app; `AuditLogger` itself says the database-backed log arrives in Phase 9.

9A makes the app usable by a team that an administrator runs, without weakening any security rule.

## 2. Goals, non-goals, anti-goals

**Goals**

1. Administrators manage accounts in the app: create, edit, change role, deactivate and reactivate, reset password.
2. The Super Administrator edits which permissions each role has (a roles × permissions table). Each user has exactly one role. (User's choice: "I-edit ang matag role".)
3. The owner of a connection shares it with chosen users, each with a level: **read-only** or **read-write**. (User's choice: "Sa piniling user".) Shared users never see the password or other secrets.
4. Sensitive operations are recorded in the application database, and authorised users read them on an Audit Log page with filters.

**Non-goals (9A)**

- Per-user permission overrides beyond the role (user chose role-only).
- Groups or team-owned connections (user chose per-user shares).
- Multi-factor authentication, SSO/LDAP, email invitations or password-reset emails (no mail is configured; MFA is "where appropriate" in CLAUDE.md and is left for a later phase).
- Deleting users (deactivation keeps the audit trail intact).
- Backup/restore (9B) and monitoring (9C), although their permissions already exist.

**Anti-goals** (failure even if it "works")

- Any path where a user gains a permission or a role above what an administrator gave them (privilege escalation), including through a share.
- A shared user obtaining a connection's password, private key, passphrase, certificate key or SSH secrets — through an API response, an export, a duplicate, an error message or the audit log.
- An audit entry that can be edited or deleted from the app, or that contains a secret, SQL bindings or raw driver messages.
- Locking everyone out: removing or deactivating the last active Super Administrator.

## 3. Approaches

| | Approach | Trade-off | Chosen |
|---|---|---|---|
| **A** | In the app, on the existing Gates: role permissions move to an app table (seeded from today's map, same Gate names); a `connection_shares` table; an `audit_logs` table written by `AuditLogger`. | Uses what exists (Gates, policies, presenters, the readOnly query path); no new dependency. | **Yes** (user: "Oo, A") |
| B | spatie/laravel-permission | Ready role/permission tables, but a new dependency with its own model beside the Gates, and no help with sharing or the audit log (CLAUDE.md §21.9). | No |
| C | Groups/teams owning connections | Rejected by the user's choice of per-user shares. | No |

## 4. Design

### 4.1 Roles and permissions

- New table `role_permissions (role, permission)`, unique pair. A migration seeds it from today's `Role::permissions()` so nothing changes for existing users on upgrade.
- **Super Administrator always has every permission**; its row set is not stored or editable (it cannot be locked out by an edit).
- New permission **`audit.view`** ("View audit log"), seeded for Super Administrator and Administrator.
- `User::hasPermission()` reads the table through a cache that is invalidated when the matrix changes. Gate names (`Permission` values) do not change.
- Only the Super Administrator edits the matrix ("Roles & Permissions" page): a grid of roles × permissions with checkboxes, saved as one change with a confirmation that lists what is added and removed. The Read-Only role can be given permissions too (it is a default, not a hard rule); new users still get Read-Only (CLAUDE.md §13.10).
- The new permissions take effect on each user's next request; the frontend gets fresh permissions with the next Inertia page props.

### 4.2 User management

An **Administration** menu (menu bar) opens workspace tabs, shown only to users who hold the matching permission:

- **Users** (`users.manage`): list with name, email, role, active, last login; search. Actions:
  - **Create**: name, email, role (default Read-Only), initial password typed by the administrator (same password rules as today). The user must change it at first sign-in (new column `must_change_password`; a middleware sends them to the change-password screen and allows nothing else).
  - **Edit**: name, email, role.
  - **Deactivate / Reactivate**: deactivation ends the user's sessions at once (database sessions deleted, `DatabaseConnectionRegistry::forgetUser`), and their running work is refused at the next check (exports and imports re-check access when they run).
  - **Reset password**: the administrator types a new temporary password; must-change applies; the user's sessions end. A reset is audited, and the user's next sign-in says their password was reset by an administrator. (Known limit: whoever resets a password can sign in as that user once, as in any admin-reset system; the subset rule above keeps that within the administrator's own permissions.)
- Rules (enforced on the server, mirrored in the UI):
  - Nobody changes their own role or deactivates themselves.
  - **No escalation through roles** (my call, builder check): a user who is not a Super Administrator may only give a role, create a user in a role, or edit, deactivate or reset a user whose role's permissions are **all permissions they hold themselves**. Otherwise an Administrator without `schema.modify` could create a DBA account with a password they chose and sign in as it. The role picker offers only those roles.
  - Only a Super Administrator creates, edits, deactivates or resets a Super Administrator, or gives the Super Administrator role.
  - At least one active Super Administrator must remain (role change and deactivation refused otherwise).
  - Email stays unique; users are never deleted.
- `CreateUserCommand` stays for bootstrapping the first Super Administrator.

### 4.3 Connection sharing

- New table `connection_shares (connection_profile_id, user_id, access: read|write, granted_by, timestamps)`, unique per profile and user, cascading with the profile.
- **Who shares:** the owner, when they hold `connections.manage`. A share goes only to active users other than the owner. Shared users cannot share further.
- **What a shared user gets:**
  - The connection appears in their explorer, marked as shared, with the owner's name and the level.
  - They connect with the owner's stored credentials; each user keeps their own session (sessions are already keyed by user and profile).
  - They never see secrets: the presenter already omits passwords; shared users additionally get no edit, duplicate (a duplicate would copy the credentials), delete, test-with-new-settings, SSH host-key trust or sharing actions.
  - Their own query history and saved queries work on the shared connection (today `SavedQueryRequest` accepts only owned connections: it accepts shared ones too).
- **Effective permissions on a connection** = the user's role permissions, limited by the level:
  - **owner** and **write**: the role's permissions (except the owner-only actions above).
  - **read**: the role's permissions intersected with {view structure, execute SQL, export data}; SQL runs in the existing read-only mode; no record edits, designer, object editor, import, or maintenance.
  - Backup and restore on shared connections are decided in 9B.
- One central check, e.g. `ConnectionAccess::level(User, ConnectionProfile): owner|write|read|null` and `ConnectionAccess::allows(User, ConnectionProfile, Permission): bool`. Every server-side permission check that concerns a connection (about 45 call sites: controllers, form requests, services, queued jobs) uses it instead of `User::hasPermission`. Account-level checks (manage users, view audit log, create connections) keep `hasPermission`.
- The frontend gets, for each connection, its `access` level and its effective `permissions`. Connection-scoped UI (about 14 places that read `page.props.auth.permissions` today) uses those instead of the global list.
- **Revoking or lowering a share** ends that user's session on the connection (registry entry dropped); queued exports or imports they started are refused when they run. **What they already made** (my call, builder check): downloading a finished export needs current access to its connection; their query history and saved queries are their own text and stay, but running them needs access. The same applies after an ownership transfer.
- **SQL Server and read shares** (my call, builder check): SQL Server has no read-only mode, so a read share there allows structure browsing and table exports but no SQL (as for Read-Only users today). The share dialog says so when a read share is given on a SQL Server connection; it is documented.
- **Ownership transfer:** a user with `users.manage` can transfer a connection to another active user with `connections.manage` (for example when the owner leaves); existing shares stay. A transfer never goes to the person doing it (my call, builder check).
- **Secrets cannot be redirected** (my call, builder check, applies to every connection, not only shared or transferred ones): saving a connection whose host, port, type, user name, SSH host, SSH port or SSH user changed requires the password (and the SSH password or key, when SSH is on) to be typed again; a blank password is no longer "keep the saved one" in that case. Otherwise a new owner could point the connection at their own server and receive the saved password.
- **Administrators and other users' connections** (my call, builder check): the Users tab shows, for each user, their connections (name, engine, host, shares; no secrets) and lets a `users.manage` holder revoke or change shares and transfer ownership. Administrators cannot open, edit or connect to another user's connection from there.
- When the owner is deactivated, their connections and shares keep working for the shared users until an administrator transfers or the shares are removed (my call: a team connection should not vanish because one person left).

### 4.4 Audit log

- New table `audit_logs (id, occurred_at, user_id nullable, action, ip, connection_profile_id nullable, subject_type nullable, subject_id nullable, context json)`. Rows are only inserted: no update or delete from the app.
- `AuditLogger::record()` writes the row **and** keeps writing the file channel. If the database write fails, the file entry still exists and the error is logged; the user's operation is not failed by the audit write (my call). Context stays scalars only, never secrets, bindings or raw driver messages (CLAUDE.md §13.12, unchanged).
- Everything logged today goes in (sign-in, sign-out, failed sign-in, password change, connection changes, SQL runs, schema and object changes, exports, imports). New actions: user created / updated / role changed / deactivated / reactivated / password reset; role permissions changed (with the added and removed permissions); connection shared / share changed / share revoked / ownership transferred.
- **Audit Log page** (`audit.view`): server-side paginated table (time, user, action, connection, IP, details), filters by user, action, connection and date range, newest first. Read-only. Details show the context keys and values (already secret-free).
- **Retention:** `AUDIT_RETENTION_DAYS` (default 365), pruned daily by the scheduler; each prune writes one audit entry with the number of rows removed.

### 4.5 Security summary

- Every new endpoint: authentication, authorisation (policy or permission), validation, rate limiting like other admin endpoints, CSRF as today.
- Escalation rules of §4.2 and the share rules of §4.3 are server-side; the UI only mirrors them.
- Shared users: secrets never leave the server; a test checks every connection endpoint's response for a shared user.
- Deactivation and share revocation take effect on the next request, not at session expiry.

## 5. Testing

- Unit: the permission matrix cache and its invalidation; `ConnectionAccess` levels and permission intersection; escalation rules; audit context sanitising.
- Feature: every user-management rule (self-edit, last Super Administrator, only Super Admin touches Super Admins, the permission-subset rule for roles, creation, edits, deactivation and resets); transfer never to oneself; a changed host/port/type/user name/SSH target without the password again is refused; admins list, revoke and transfer other users' connections without seeing secrets or connecting; export downloads after a revoke are refused; must-change-password middleware; matrix editing (Super Administrator only); sharing (owner only, active users only, no re-share), shared-user access on every connection endpoint (read vs write: read-only SQL, record edits refused, designer refused, import refused, export allowed), no secrets in any response to a shared user; revocation ends access; queued export/import refused after revocation; audit rows written for each new action and readable only with `audit.view`; retention prune.
- Frontend (Vitest): Users, Roles & Permissions and Audit Log tabs; sharing section of the connection dialog; per-connection permissions gating the explorer and tabs.
- Integration: unchanged (no driver changes); run the suite as usual.

## 6. Known limits (to document)

- Whoever resets a password can sign in as that user once (within their own permissions, by the subset rule).
- A read share on SQL Server allows no SQL (the engine has no read-only mode).
- No MFA, email invitations or user deletion in 9A.

## 7. Constraints

- Laravel 12, existing Gates and `Permission` names stay; migrations for every app-database change; Pint, Larastan, vue-tsc, Vitest and the build stay green.
- No new dependency.
- Read-only stays the default role for new users.

## 8. Left to the builder

- Exact class and file names (`ConnectionAccess`, controllers, Vue components) and how the per-connection permissions reach the frontend.
- The audit page's details layout and the list of action names (keep today's names).
- Cache store and key for the permission matrix.
