# Phase 3 — Database Explorer

The sidebar explorer browses a connected server one level at a time. Table and view structure, and procedure, function and trigger definitions, open in workspace tabs. Everything is read-only metadata; table data is Phase 5 and schema changes are Phase 6.

## What the user sees

```text
Connections
└── Prod PG                       (expanding a disconnected connection connects first)
    ├── shop                      databases ("system" ones dimmed)
    │   ├── public                schemas — engines with schemas only (PostgreSQL)
    │   │   ├── Tables            object groups
    │   │   │   └── orders  ≈1.5k row estimate from statistics, never COUNT(*)
    │   │   ├── Views
    │   │   ├── Materialized Views (PostgreSQL)
    │   │   ├── Procedures        (MySQL/MariaDB, PostgreSQL 11+)
    │   │   ├── Functions         (MySQL/MariaDB, PostgreSQL)
    │   │   └── Triggers          (all three engines)
    │   └── sales
    └── template1  system
```

- **Only what the engine has.** The server sends each connection's object groups (`objectTypes`, from `DatabaseType::explorerObjectTypes()`): MySQL/MariaDB show Tables, Views, Procedures, Functions, Triggers; PostgreSQL adds Materialized Views; SQLite shows Tables, Views, Triggers.
- **Lazy loading.** Each level is fetched on first expand only.
- **Search.** Typing in the search box (`/`) filters the nodes already loaded, with no server query. To find objects the tree has not loaded yet, select a database (or use **Search Objects…** on a database or schema) and press **Enter**. The server searches every non-system schema of that database, across all object kinds, case-insensitively, and returns at most 200 results. Clicking a result opens the object.
- **Large databases.** The tree renders only the visible rows (virtual scrolling, fixed 22 px rows). Keyboard navigation scrolls hidden rows into view.
- **Open an object.** Double-click, Enter or **Open Structure** opens a **Structure** tab with three sections:
  - **Columns:** position, native type, nullability, default, auto-increment or generated, collation, comment.
  - **Indexes:** columns, primary / unique, method, partial-index condition.
  - **Foreign keys:** columns, referenced table, ON UPDATE / ON DELETE. Click the referenced table to open its structure.
- **Procedures, functions and triggers** open a **Definition** tab with the CREATE statement (read-only, with Copy and Refresh). The tree tooltip shows a routine's arguments, return type and language. Trigger rows show their table, and disabled triggers (PostgreSQL) are dimmed. A trigger's tab links to its table. When the database account may not read a routine body (MySQL without `SHOW_ROUTINE`/definer rights), the tab says so instead of showing an empty statement.
- **Context menus.**
  - Connection: Refresh, plus the Phase 2 actions.
  - Database, schema or group: Refresh, Copy Name.
  - Database or schema: also Search Objects….
  - Table or view: Open Structure, Copy Name.
  - Procedure or function: Open Definition, Copy Name. Trigger: also Open Table.
- **Restored tabs** (after a page reload) load their object only when first shown, so many saved tabs do not all query the server at once.
- **Disconnecting** collapses the connection and drops its loaded objects. Re-expanding connects and loads again.
- **Session expiry.** If a session expires (idle limit, or disconnected in another tab), the API answers `409 not_connected`. The explorer then refreshes that connection's status, and the Structure tab offers **Connect**.

## API

All endpoints sit under `/api/connections/{id}/explorer/`, in the authenticated session API (CSRF, `auth`, `active`). They are rate-limited per user (`DB_CONNECTIONS_METADATA_REQUESTS`, default 240/min). `search` also has its own tighter limit (`DB_CONNECTIONS_METADATA_SEARCHES`, default 30/min), because one search may read every schema's catalogue. Object names are **query parameters**, so names containing `/`, `.` or spaces work.

| Method | Path | Parameters | Returns |
|--------|------|------------|---------|
| GET | `databases` | `refresh?` | `[{name, isSystem, charset, collation, sizeBytes}]` |
| GET | `schemas` | `database`, `refresh?` | `[{name, isSystem, owner}]`. `[]` for engines without schemas, without a query |
| GET | `objects` | `database`, `schema?`, `refresh?` | `[{name, schema, kind: table\|view\|materialized_view, comment, rowEstimate, engine}]` |
| GET | `routines` | `database`, `schema?`, `refresh?` | `[{name, schema, kind: procedure\|function, specificName, arguments, returnType, language, comment}]`. `[]` without a query on engines without routines |
| GET | `triggers` | `database`, `schema?`, `refresh?` | `[{name, schema, table, timing, events, enabled}]` |
| GET | `structure` | `database`, `schema?`, `table`, `refresh?` | `{columns, indexes, foreignKeys}`. `404 object_not_found` when the object has no readable columns |
| GET | `definition` | `database`, `schema?`, `type: procedure\|function\|trigger`, `name`, `table` (triggers only), `refresh?` | `{definition}` (null when the body may not be read). `404 object_not_found` when it does not exist |
| GET | `search` | `database`, `q` | `{results: [{type, name, schema, table, specificName, detail}], truncated}` |
| POST | `refresh` | — | `204`. Clears this user's cached metadata of the connection |

Every endpoint applies these checks:
- Ownership-scoped route binding: another user's connection is `404`.
- `ConnectionProfilePolicy::use`, which needs `structure.view`.
- The profile must be **connected for this user**, otherwise `409 not_connected`. This is checked **before** the cache, so a disconnected or expired session never gets cached metadata.

Driver errors use the Phase 2 `{error: {code, message}}` shape with sanitized messages.

Engine notes:
- **PostgreSQL** opens one connection per database. Browsing a database other than the profile's default works, with the same credentials and network policy.
- **MySQL / MariaDB / SQLite** have no schemas. The `schema` parameter is ignored for them.
- **SQLite** "databases" are the attached databases (`main`, plus `temp` when used). SQLite has no stored routines. Trigger timing and event are read from the stored CREATE statement, since SQLite keeps no trigger catalogue.
- **Routine identity.** `specificName` names one routine. On PostgreSQL it is the function's oid, so overloads such as `f(int)` and `f(int, numeric)` stay distinct. On MySQL it is the name, and `type` tells a procedure from a function of the same name.
- **Definitions.**
  - MySQL routines use `SHOW CREATE PROCEDURE|FUNCTION` (identifiers quoted, the routine's existence checked first with bound parameters).
  - MySQL triggers are rebuilt from `information_schema.TRIGGERS`.
  - PostgreSQL uses `pg_get_functiondef` / `pg_get_triggerdef`.
  - SQLite returns the stored `sql`.

## Metadata cache

`App\Services\Database\MetadataCache` caches the presented arrays (never DTO objects, never credentials) in the application cache for `DB_CONNECTIONS_METADATA_CACHE_SECONDS` (default 300; `0` disables it). An entry is keyed by:

- **user and connection:** nothing is shared between users;
- **the profile's settings hash:** editing host, port, credentials, etc. never serves the old server's metadata;
- **a per-connection generation:** bumped on **connect / reconnect**, on explorer **Refresh** (`POST …/refresh`), and on delete.

`App\Services\Database\ExplorerCatalog` owns the cache keys. The tree, the tabs and the search all read the same entries, so a search reuses (and warms) what the tree loaded. A search reads each schema's tables, routines and triggers at most once per cache lifetime, for at most 100 schemas.

`refresh=1` on a GET bypasses and rewrites that one entry. The Structure tab's Refresh button uses it.

## Code map

| Layer | Files |
|-------|-------|
| HTTP | `Http/Controllers/Api/ExplorerController.php`, `Http/Requests/Explorer/MetadataRequest.php`, `Http/Presenters/MetadataPresenter.php`, `routes/api.php` |
| Drivers | `getRoutines`, `getTriggers`, `getRoutineDefinition`, `getTriggerDefinition` in `SchemaIntrospectorInterface` and each driver; `Data/Database/Metadata/RoutineInfo.php`, `TriggerInfo.php` |
| Services | `Services/Database/ExplorerCatalog.php` (cached lists, definitions, search), `Services/Database/DatabaseMetadataService.php` (drivers, connected check), `Services/Database/MetadataCache.php` |
| Frontend | `services/explorer.ts`, `utils/explorerNodes.ts` (metadata → tree nodes), `components/explorer/ExplorerPanel.vue` (loader, menus, search), `ExplorerTree.vue` (virtual scrolling), `ExplorerSearchResults.vue`, `composables/useObjectTabs.ts`, `components/workspace/tabs/StructureTab.vue`, `DefinitionTab.vue` |

## Tests

| Suite | Covers | Needs |
|-------|--------|-------|
| `tests/Feature/Explorer/ExplorerApiTest.php` | Guests, other users (404), not connected (409), cache served only while connected, cache keyed per user/settings/generation, refresh endpoint, validation, rate limit, search matching and cap, definitions (found, hidden body, missing), object groups per engine | nothing |
| `tests/Integration/Explorer/ExplorerApiIntegrationTest.php` | Full tree and structure over HTTP on **real MariaDB, PostgreSQL and SQLite**. Includes names with `/` and `.`, views, materialized views, partial indexes, cross-schema FKs, browsing a non-default PostgreSQL database, refresh / reconnect invalidation, 409 after disconnect. Procedures, functions (PostgreSQL overloads by oid), triggers (timing, events, disabled state, quoted SQLite names), their definitions, wrong-kind / wrong-schema lookups (404), and search across schemas | `DB_IT_MARIADB_*`, `DB_IT_PGSQL_*` + pdo_pgsql |
| `resources/js/**/*.spec.ts` | Node building and id encoding (overloads, triggers per table), virtual tree rendering, tree reset, Structure tab (sections, FK navigation, refresh, not-connected), Definition tab (routine and trigger lookups, hidden body, table link, invalid tabs) | nothing |

Integration tests create and drop only `dbstudio_it_*` databases and files.

## Known limitations

- **Events (MySQL), sequences and packages** are not listed yet. The explorer only shows the groups it can load. Creating, editing, executing and dropping routines and triggers is Phase 6. The Definition tab is read-only plain text; syntax highlighting arrives with the Phase 4 editor.
- **Extension functions** (e.g. PostGIS in `public`) are listed with the schema's own functions, as PostgreSQL stores them there.
- **Search** matches names only (not comments or definitions), within one database at a time.
- **Incoming foreign keys** ("referenced by") are not shown. Only a table's own outgoing keys are.
- **Object lists are not paginated.** A database with a very large number of tables is returned in one response. The tree renders it virtually, but the payload grows with the table count.
- **Row counts are statistics estimates** (`≈`) and can be stale or missing (e.g. SQLite has none).
- **Not verified on real MySQL 8.** As in Phase 2, the MySQL driver is only tested against MariaDB 10.1.

## Audit notes (before commit)

- **Catalogue queries** bind every name. The few statements that cannot be bound (`SHOW CREATE …` on MySQL, `sqlite_master` of an attached database) quote identifiers, check the routine's existence first, and accept only attached database names.
- **Definitions.** On MySQL, only a server refusal (privileges) is reported as "body not readable". Timeouts and lost connections propagate as errors, so they are never cached as "hidden".
- **PostgreSQL routines.** A `specificName` outside the oid range is "not found", not a server error.
- **Authorization.** Routine and trigger bodies need the same `structure.view` permission as table structure. Responses never include connection credentials.

