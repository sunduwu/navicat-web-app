# Phase 9A — Users, Permissions, Sharing, Audit Log Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let a team run DB Studio: administrators manage users, the Super Administrator edits role permissions, owners share connections read-only or read-write, and sensitive operations land in a database audit log with a viewer.

**Architecture:** Role permissions move from `Role::permissions()` into a `role_permissions` table behind a cached `RolePermissions` service; `User::hasPermission()` reads it. Every connection-scoped check goes through one `ConnectionAccess` service (owner / write share / read share), wired into the existing Gates by an optional `ConnectionProfile` argument. `AuditLogger` also writes an `audit_logs` table. New admin API under `/api/admin/*` and three workspace tabs (Users, Roles & Permissions, Audit Log).

**Tech Stack:** Laravel 12, PHP 8.2, PHPUnit 11, Larastan 8, Pint; Vue 3 + TypeScript + Inertia, Vitest, vue-tsc.

**Spec:** `docs/superpowers/specs/2026-12-21-phase-9a-users-access-design.md` (approved, dd5d7c9).

## Global Constraints

- Gate ability names stay the `Permission` values; one new case: `Permission::ViewAuditLog = 'audit.view'` ("View audit log"), seeded for Super Administrator and Administrator.
- Super Administrator always has every permission; its permissions are never stored or editable.
- New users default to Read-Only (CLAUDE.md §13.10). Users are never deleted.
- Shared users never receive a password, private key, passphrase, certificate key or SSH secret, in any response, error or audit entry.
- Audit rows are insert-only from the app; context holds scalars only, never secrets, SQL bindings or raw driver messages.
- `AUDIT_RETENTION_DAYS` default 365.
- Read share = role permissions ∩ {`structure.view`, `sql.execute`, `data.export`}, SQL in read-only mode. Write share = role permissions minus {`connections.manage`, `database.backup`, `database.restore`}. Owner = role permissions.
- Migrations for every app-database change; no new dependency; Pint, Larastan (`php -d memory_limit=2G -d extension=pdo_pgsql -d extension=zip -d extension=pdo_sqlsrv_82_ts_x64 vendor/bin/phpstan analyse --no-progress`), Unit+Feature (`php -d extension=pdo_pgsql -d extension=zip -d extension=pdo_sqlsrv_82_ts_x64 vendor/bin/phpunit --testsuite Unit,Feature`), Vitest, vue-tsc and `npm run build` stay green.
- Do not run `prettier --write` on existing files. No commits unless the user asks.

## Review Focus

1. **A read-share user calls write endpoints directly** (`data/changes`, `schema/table/apply`, `schema/object/apply`, `imports` start, `query` with an UPDATE): every one is refused or runs read-only. Test: `test_read_share_cannot_write_through_any_endpoint` (Task 4).
2. **Access removed while work is in flight** (open tab, queued export or import, finished export download): refused at the next request or job run. Tests: `test_revoking_a_share_ends_access_and_queued_work` (Task 5), `test_finished_export_needs_current_access` (Task 4).
3. **Escalation through the editable matrix:** an Administrator whose permissions lack one of the DBA role's creates, edits or resets a DBA; anyone but a Super Administrator touches a Super Administrator; the last active Super Administrator is demoted or deactivated. Test: `test_administrators_cannot_escalate` (Task 6).
4. **Secrets in responses to a shared user** (`connections` index/show, the Inertia `connections` prop, `duplicate`, `test`, share lists): none present. Test: `test_shared_users_never_receive_secrets` (Task 5).
5. **Redirecting a saved password:** an owner (or a new owner after a transfer) changes host, port, type, user name, SSH host, SSH port or SSH user without typing the password (and SSH secret) again: refused with a validation error. Test: `test_changing_the_target_requires_the_password_again` (Task 5).

---

### Task 1: Configurable role permissions

**Files:**
- Create: `database/migrations/2026_12_22_000100_create_role_permissions_table.php`, `app/Services/Access/RolePermissions.php`
- Modify: `app/Enums/Permission.php`, `app/Enums/Role.php`, `app/Models/User.php`, `app/Providers/AppServiceProvider.php`
- Test: `tests/Unit/Access/RolePermissionsTest.php`, `tests/Feature/Access/RolePermissionsMigrationTest.php`

**Interfaces:**
- Produces: `Permission::ViewAuditLog`; `Role::defaultPermissions(): list<Permission>` (today's map, renamed from `permissions()`, plus `audit.view` for super_admin and admin); `RolePermissions::for(Role): list<Permission>`, `RolePermissions::set(Role, list<Permission>): array{added: list<Permission>, removed: list<Permission>}` (throws `InvalidArgumentException` for `Role::SuperAdministrator`), `RolePermissions::matrix(): array<string, list<string>>` (role value → permission values, super_admin = all); `User::hasPermission()` unchanged signature, now `is_active && (isSuperAdministrator() || in RolePermissions::for(role))`.

- [ ] **Step 1: Failing tests.**
  - `test_super_administrator_always_has_everything` (even with an empty table).
  - `test_set_reports_added_and_removed_and_takes_effect_at_once` (cache invalidated: `hasPermission` sees the change in the same process).
  - `test_super_administrator_cannot_be_edited`.
  - `test_migration_seeds_todays_map` (after `migrate:fresh`, every role's rows equal `Role::defaultPermissions()`; admin has `audit.view`).
- [ ] **Step 2: Run; expect FAIL.**
- [ ] **Step 3: Implement.** Table `role_permissions(role string(32), permission string(64))`, unique pair; the migration inserts the defaults. Cache key `access.role_permissions`, forever, forgotten by `set()`. Register `RolePermissions` as a singleton. `Role::can()` delegates to `RolePermissions`.
- [ ] **Step 4: Run Unit+Feature; expect PASS** (existing role tests still pass on the seeded defaults).

### Task 2: Database audit log

**Files:**
- Create: `database/migrations/2026_12_22_000200_create_audit_logs_table.php`, `app/Models/AuditLog.php`, `app/Console/Commands/PruneAuditLog.php`
- Modify: `app/Services/Audit/AuditLogger.php`, `app/Listeners/RecordAuthenticationActivity.php`, `app/Http/Controllers/Settings/PasswordController.php`, `config/logging.php` (or a new `config/audit.php` with `retention_days`), `routes/console.php`, `.env.example`
- Test: `tests/Unit/Audit/AuditLoggerTest.php`, `tests/Feature/Audit/AuditPruneTest.php`

**Interfaces:**
- Produces: table `audit_logs(id, occurred_at, user_id nullable FK nullOnDelete, action string(64), ip string(45) nullable, connection_profile_id nullable (no FK: entries outlive connections), subject_type string(32) nullable, subject_id unsignedBigInteger nullable, context json)`, index (occurred_at), (user_id, occurred_at), (action), (connection_profile_id). `AuditLogger::record(string $action, ?User $user, array $context = []): void` keeps its signature; it reads `connection_id`, `subject_type`, `subject_id` from `$context` into columns. Command `audit:prune` scheduled daily.

- [ ] **Step 1: Failing tests.**
  - `test_record_writes_a_row_and_the_file` (row with action, user, ip, connection column from `connection_id`).
  - `test_context_keeps_scalars_only` (an array value or object is dropped; keys named `password`, `secret`, `token`, `private_key`, `passphrase`, `bindings`, `sql` are dropped).
  - `test_a_failed_database_write_still_writes_the_file` (table dropped in the test → no exception, file entry present, error logged).
  - `test_sign_in_and_password_change_are_recorded` (they go through `AuditLogger` now).
  - `test_prune_removes_rows_older_than_the_retention_and_records_itself` (`AUDIT_RETENTION_DAYS=30`).
- [ ] **Step 2: Run; expect FAIL.**
- [ ] **Step 3: Implement.** `AuditLog` has no `updated_at` and no update/delete methods used anywhere in the app.
- [ ] **Step 4: Run Unit+Feature; expect PASS.**

### Task 3: Connection access core

**Files:**
- Create: `database/migrations/2026_12_22_000300_create_connection_shares_table.php`, `app/Enums/ConnectionAccessLevel.php`, `app/Models/ConnectionShare.php`, `app/Services/Access/ConnectionAccess.php`
- Modify: `app/Models/ConnectionProfile.php` (`shares()` relation, `owner()` relation), `app/Policies/ConnectionProfilePolicy.php`, `app/Providers/AppServiceProvider.php` (Gates), `routes/api.php` (the `connection` binding)
- Test: `tests/Unit/Access/ConnectionAccessTest.php`, `tests/Feature/Access/ConnectionBindingTest.php`

**Interfaces:**
- Produces: `ConnectionAccessLevel: Owner='owner', Write='write', Read='read'`; `connection_shares(id, connection_profile_id FK cascade, user_id FK cascade, access string(8) write|read, granted_by nullable FK nullOnDelete, timestamps)`, unique (profile, user). `ConnectionAccess::level(User, ConnectionProfile): ?ConnectionAccessLevel` (null for inactive users); `ConnectionAccess::allows(User, ConnectionProfile, Permission): bool`; `ConnectionAccess::permissions(User, ConnectionProfile): list<Permission>`; `ConnectionAccess::accessible(User): Builder<ConnectionProfile>` (owned or shared). Gates: `Gate::define($p->value, fn (User $u, ?ConnectionProfile $c = null) => $c === null ? $u->hasPermission($p) : $access->allows($u, $c, $p))`. Policy: `viewAny`, `create` unchanged; `view`/`use` = level ≠ null and `structure.view` on the connection; `update`/`duplicate`/`delete`/`share` = Owner and `connections.manage`.

- [ ] **Step 1: Failing tests.**
  - `test_levels` (owner, write, read, none, inactive user → null).
  - `test_read_share_permissions` (a Developer with a read share: `structure.view`, `sql.execute`, `data.export` only; a Read-Only user with a read share: `structure.view` only).
  - `test_write_share_never_grants_owner_actions` (no `connections.manage`, `database.backup`, `database.restore`).
  - `test_gate_with_a_connection_uses_the_share` (`Gate::forUser($u)->allows('records.modify', $c)` false on a read share, true on own connection).
  - `test_the_binding_resolves_shared_connections_and_404s_others` (`GET /api/connections/{id}` works for a shared user, 404 for an unrelated one).
  - `test_shared_users_cannot_update_duplicate_delete_or_share` (403 each).
  - `test_shares_keep_working_when_the_owner_is_deactivated` (spec §4.3: the shared user's level is unchanged).
- [ ] **Step 2: Run; expect FAIL.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run Unit+Feature; expect PASS.**

### Task 4: Connection-scoped checks everywhere

**Files:**
- Modify (server): the `Gate::authorize(Permission::X->value)` calls with a connection in scope in `ExportController`, `ImportController`, `ObjectController`, `QueryController`, `SchemaController`, `TableDataController`, `QueryHistoryController`, `SavedQueryController` (pass the connection); `QueryExecutionService.php:68`, `ObjectManagementService.php:291`, `TableDataService.php:82,478` (use `ConnectionAccess::allows` with the profile); `ExportRunner::allowed`, `ImportRunner` (pass the profile; the import runner also checks `data.import` and the write permission it needs); `ExportController::download` (requires `use` and `data.export` on the export's connection); `WorkspaceController`, `ConnectionProfileController::index`, `ConnectionSessionController` list (use `ConnectionAccess::accessible`); `SavedQueryRequest` (accept accessible connections); `ConnectionProfilePresenter` (adds `access`, `ownerName` for shared ones, `permissions` = effective list).
- Test: `tests/Feature/Access/ShareEnforcementTest.php`

**Interfaces:**
- Consumes: Task 3.
- Produces: presenter keys `access: 'owner'|'write'|'read'`, `ownerName: string|null`, `permissions: string[]`.

- [ ] **Step 1: Failing tests** (fake drivers as in existing feature tests).
  - `test_read_share_cannot_write_through_any_endpoint` (Review Focus 1: each endpoint 403, or the query runs with `read_only` true in its history entry).
  - `test_write_share_follows_the_role` (a Developer with a write share edits records; a Read-Only user with a write share cannot).
  - `test_queued_export_and_import_are_refused_after_access_is_lost`.
  - `test_finished_export_needs_current_access` (Review Focus 2).
  - `test_saved_query_on_a_shared_connection`.
  - `test_presenter_reports_access_and_effective_permissions`.
- [ ] **Step 2: Run; expect FAIL.**
- [ ] **Step 3: Implement.** Grep afterwards: no `hasPermission(` remains in a code path that has a `ConnectionProfile` (record the remaining account-level ones in the ledger).
- [ ] **Step 4: Run Unit+Feature; expect PASS.**

### Task 5: Sharing API and the secrets-redirect rule

**Files:**
- Create: `app/Http/Controllers/Api/ConnectionShareController.php`, `app/Http/Requests/Connections/ShareConnectionRequest.php`, `app/Services/Access/ConnectionSharing.php`
- Modify: `routes/api.php`, `app/Services/Database/ConnectionProfileService.php` (`update`), `app/Services/Database/DatabaseConnectionRegistry.php` (use `markDisconnected` on revoke)
- Test: `tests/Feature/Access/ConnectionSharingTest.php`, `tests/Feature/Connections/TargetChangeNeedsPasswordTest.php`

**Interfaces:**
- Produces routes (all `can:share,connection`, `throttle:30,1`): `GET connections/{connection}/shares` → `[{userId, name, email, access, grantedAt}]`; `GET connections/{connection}/share-candidates?q=` → active users other than the owner, `{id, name, email}`, max 20; `PUT connections/{connection}/shares/{user}` `{access: read|write}` (create or change); `DELETE connections/{connection}/shares/{user}`. `ConnectionSharing::grant(User $actor, ConnectionProfile, User $to, ConnectionAccessLevel)`, `revoke(User $actor, ConnectionProfile, User $from)`, `transfer(User $actor, ConnectionProfile, User $to)`. Audit actions `connection.shared`, `connection.share_changed`, `connection.share_revoked`, `connection.ownership_transferred`.

- [ ] **Step 1: Failing tests.**
  - `test_owner_shares_with_active_users_only` (not self, not inactive, unknown → 422).
  - `test_revoking_a_share_ends_access_and_queued_work` (Review Focus 2: registry entry gone, next request 404, a queued export fails as refused).
  - `test_lowering_to_read_takes_effect_on_the_next_request`.
  - `test_shared_users_never_receive_secrets` (Review Focus 4: responses and the Inertia prop contain no `password`, `ssh_password`, `ssh_private_key`, `ssh_passphrase`, key PEM).
  - `test_changing_the_target_requires_the_password_again` (Review Focus 5: each of host, port, type, username, ssh_host, ssh_port, ssh_username changed with `replace_password` false → 422 on `password`; with the password → saved; SSH secret required when `ssh_enabled` and an SSH field changed). Validation message: `Type the password again: the server or user name changed.`
  - `test_audit_rows_for_sharing`.
- [ ] **Step 2: Run; expect FAIL.**
- [ ] **Step 3: Implement.** Target fields: `type, host, port, username, ssh_host, ssh_port, ssh_username`.
- [ ] **Step 4: Run Unit+Feature; expect PASS.**

### Task 6: User administration API and must-change-password

**Files:**
- Create: `database/migrations/2026_12_22_000400_add_must_change_password_to_users_table.php` (`must_change_password` boolean default false, `password_reset_at` nullable timestamp; `passwordResetByAdmin` = must change and `password_reset_at` set), `app/Services/Access/UserAdministration.php`, `app/Http/Controllers/Api/Admin/UserController.php`, `app/Http/Controllers/Api/Admin/UserConnectionController.php`, `app/Http/Requests/Admin/SaveUserRequest.php`, `app/Http/Requests/Admin/ResetPasswordRequest.php`, `app/Http/Middleware/EnsurePasswordIsCurrent.php`
- Modify: `routes/api.php`, `routes/web.php`, `bootstrap/app.php` (alias `password.current` on the web and api auth groups, except `settings/password` and `logout`), `app/Http/Middleware/HandleInertiaRequests.php` (`auth.user.mustChangePassword`, `auth.user.passwordResetByAdmin`), `app/Http/Controllers/Settings/PasswordController.php` (clears the flag), `app/Console/Commands/CreateUserCommand.php` (unchanged behaviour)
- Test: `tests/Feature/Admin/UserAdministrationTest.php`, `tests/Feature/Admin/UserConnectionsTest.php`

**Interfaces:**
- Produces routes under `/api/admin` (`can:users.manage`, `throttle:30,1`): `GET users?q=` → `[{id, name, email, role, roleLabel, active, lastLoginAt, mustChangePassword}]`; `POST users` `{name, email, role, password, password_confirmation}`; `PUT users/{user}` `{name, email, role}`; `POST users/{user}/deactivate`; `POST users/{user}/reactivate`; `POST users/{user}/password` `{password, password_confirmation}`; `GET users/{user}/connections` → `[{id, name, engine, host, shares: [{userId, name, access}]}]`; `PUT|DELETE users/{owner}/connections/{connection}/shares/{user}`; `POST users/{owner}/connections/{connection}/transfer` `{to: userId}`; `GET roles/assignable` → roles the actor may give. `UserAdministration::assertCanManage(User $actor, User $target)`, `assertCanAssign(User $actor, Role $role)`, `create`, `update`, `deactivate`, `reactivate`, `resetPassword`. Errors are 422 (`ValidationException`) with field `user` or `role` and these messages: `You cannot change your own role or deactivate yourself.`, `Only a Super Administrator can manage Super Administrators.`, `That role has permissions you do not have.`, `At least one active Super Administrator must remain.` Audit actions `user.created`, `user.updated`, `user.role_changed`, `user.deactivated`, `user.reactivated`, `user.password_reset`.

- [ ] **Step 1: Failing tests.**
  - `test_administrators_cannot_escalate` (Review Focus 3: matrix edited so DBA has `schema.modify` and Administrator does not → admin cannot create, edit, reset or assign DBA; admin cannot touch a Super Administrator; the last active Super Administrator cannot be demoted or deactivated, also by themselves).
  - `test_deactivation_ends_sessions` (rows in `sessions` gone, registry forgotten, next API request 403 by `active`).
  - `test_new_and_reset_users_must_change_their_password` (API 409 `password_change_required` and Inertia page props until `settings/password` succeeds; then normal).
  - `test_transfer_never_goes_to_the_actor_and_requires_connections_manage`.
  - `test_admin_sees_other_users_connections_without_secrets_and_cannot_connect`.
  - `test_users_manage_is_required` (403 for a Developer).
- [ ] **Step 2: Run; expect FAIL.**
- [ ] **Step 3: Implement.** Sessions: `DB::table('sessions')->where('user_id', $id)->delete()` plus `DatabaseConnectionRegistry::forgetUser($id)`.
- [ ] **Step 4: Run Unit+Feature; expect PASS.**

### Task 7: Roles matrix and audit log API

**Files:**
- Create: `app/Http/Controllers/Api/Admin/RolePermissionController.php`, `app/Http/Controllers/Api/Admin/AuditLogController.php`, `app/Http/Requests/Admin/UpdateRolePermissionsRequest.php`, `app/Http/Requests/Admin/AuditLogRequest.php`
- Modify: `routes/api.php`
- Test: `tests/Feature/Admin/RolePermissionApiTest.php`, `tests/Feature/Admin/AuditLogApiTest.php`

**Interfaces:**
- Produces: `GET /api/admin/roles` → `{roles: [{value, label, editable}], permissions: [{value, label}], matrix: {role: [permission]}}` (any `users.manage` holder can read); `PUT /api/admin/roles/{role}` `{permissions: string[]}` (Super Administrator only; 422 for `super_admin`) → `{added, removed}`, audit `role_permissions.changed` with `role`, `added`, `removed` (comma-separated). `GET /api/admin/audit?user=&action=&connection=&from=&to=&page=` (`can:audit.view`) → 50 per page, newest first, `{data: [{id, occurredAt, user: {id, name}|null, action, ip, connection: {id, name}|null, context}], meta: {page, lastPage, total}}`; `action` filter is a prefix match (`connection.` finds all connection actions).

- [ ] **Step 1: Failing tests.**
  - `test_only_the_super_administrator_edits_the_matrix`.
  - `test_matrix_change_is_audited_with_its_diff`.
  - `test_audit_filters_and_pagination` (user, action prefix, connection, date range, page 2).
  - `test_audit_needs_audit_view` (403 for Developer; DBA by default 403).
  - `test_audit_has_no_update_or_delete_route`.
- [ ] **Step 2: Run; expect FAIL.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run Unit+Feature; expect PASS.**

### Task 8: Per-connection permissions in the frontend

**Files:**
- Create: `resources/js/composables/useConnectionPermissions.ts`
- Modify: `resources/js/types/index.ts` (`ConnectionProfile.access`, `ownerName`, `permissions`), the 14 connection-scoped reads of `auth.permissions`: `QueryResults.vue`, `ExplorerPanel.vue` (connection-node items; `canManage` for "New Connection" stays global), `NewObjectTab.vue`, `ObjectTab.vue`, `QueryTab.vue`, `StructureTab.vue`, `TableDataTab.vue`, `useAppCommands.ts` (import/export wizard targets), `AppLayout.vue` (keep global for the Exports/Imports tabs)
- Test: `resources/js/composables/useConnectionPermissions.spec.ts`, additions to `StructureTab.spec.ts`, `TableDataTab.spec.ts`, `QueryTab`-free coverage through `QueryResults.spec.ts`

**Interfaces:**
- Produces: `useConnectionPermissions(connectionId: MaybeRefOrGetter<number | null | undefined>): { can: (permission: string) => boolean; access: ComputedRef<'owner'|'write'|'read'|null> }` (falls back to the global list when the profile is not loaded yet).

- [ ] **Step 1: Failing tests.**
  - `uses the connection's effective permissions` (global has `records.modify`, connection read share lacks it → `can('records.modify')` false).
  - `StructureTab`: a schema editor on a read-shared table gets the read-only structure, not the designer.
  - `TableDataTab`: a read share shows the grid read-only (no insert, no import button).
  - `QueryResults`: export hidden when the connection's permissions lack `data.export`.
- [ ] **Step 2: Run Vitest; expect FAIL.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run Vitest and vue-tsc; expect PASS.**

### Task 9: Administration tabs

**Files:**
- Create: `resources/js/services/admin.ts`, `resources/js/types/admin.ts`, `resources/js/components/workspace/tabs/UsersTab.vue`, `RolesTab.vue`, `AuditLogTab.vue`, `resources/js/components/admin/UserDialog.vue`, `ResetPasswordDialog.vue`, `UserConnectionsPanel.vue`
- Modify: `resources/js/types/workspace.ts` (`TabKind` += `users`, `roles`, `audit`), `resources/js/components/workspace/tabRegistry.ts`, `resources/js/composables/useAppCommands.ts` (an **Administration** menu: Users…, Roles & Permissions…, Audit Log…, each `unavailable` with the missing-permission hint and hidden when the user holds neither `users.manage` nor `audit.view`)
- Test: `UsersTab.spec.ts`, `RolesTab.spec.ts`, `AuditLogTab.spec.ts`

- [ ] **Step 1: Failing tests.**
  - Users: list and search; create with role picker limited to `roles/assignable`; deactivate asks for confirmation; server 422 messages shown on the field; own row has role and deactivate disabled; connections panel revokes a share and transfers (target picker excludes the actor).
  - Roles: grid of roles × permissions; Super Administrator column locked; Save shows a confirmation listing added and removed per role; only the Super Administrator gets Save (others see it read-only).
  - Audit: filters send the query; pagination; context shown as key/value; no edit or delete controls.
- [ ] **Step 2: Run; expect FAIL.**
- [ ] **Step 3: Implement** (layout like ExportsTab: toolbar, table, empty state).
- [ ] **Step 4: Run Vitest and vue-tsc; expect PASS.**

### Task 10: Sharing in the connection dialog, shared markers, password-change screen

**Files:**
- Create: `resources/js/components/dialogs/ShareConnectionDialog.vue`, `resources/js/components/dialogs/ChangePasswordRequired.vue`
- Modify: `resources/js/services/connections.ts`, `ExplorerPanel.vue` (owner-only "Share…" item on a connection node; shared connections show a share icon, "Shared by {ownerName}" and "Read-only" for read shares; Edit/Duplicate/Delete/Forget host key hidden for shared ones), `ConnectionDialog.vue` (target fields changed → password field required, message as Task 5), `AppLayout.vue` (renders `ChangePasswordRequired` over everything when `auth.user.mustChangePassword`; says "An administrator reset your password." when `passwordResetByAdmin`)
- Test: `ShareConnectionDialog.spec.ts`, additions to `ConnectionDialog.spec.ts`, `ChangePasswordRequired.spec.ts`

- [ ] **Step 1: Failing tests.**
  - Share dialog: search candidates, add read/write, change, remove; on a SQL Server connection a read share shows `SQL Server has no read-only mode: a read-only share can browse and export tables but cannot run SQL.`
  - Connection dialog: editing host without a new password blocks Save with the Task 5 message.
  - Password screen blocks the workspace until the change succeeds.
- [ ] **Step 2: Run; expect FAIL.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run Vitest and vue-tsc; expect PASS.**

### Task 11: Docs and all checks

**Files:**
- Create: `docs/phase-9a-users-access.md` (roles and the matrix, user management rules, sharing levels and what each allows, SQL Server read shares, the password-redirect rule, audit log and retention, known limits from spec §6)
- Modify: `README.md` (status: Phase 9 in progress, 9A done; a Phase 9A bullet), `.env.example` (`AUDIT_RETENTION_DAYS=365`), `CreateUserCommand` help text if it mentions fixed roles

- [ ] **Step 1: Write the docs.**
- [ ] **Step 2: All checks:** Pint, Larastan, Unit+Feature, Vitest, vue-tsc, `npm run build`; the Integration suite in the background (no driver change; expected unchanged). Expected: green apart from servers that are not running.
- [ ] **Step 3: Browser** (dev app DB migrated after a backup copy): Super Administrator creates a Developer; shares a SQLite or PostgreSQL connection read-only; signs in as the Developer (must change password), sees the shared connection read-only, a write in the SQL editor is refused; the Audit Log shows these steps.
