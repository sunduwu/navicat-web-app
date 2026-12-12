# Phase 5 — Data Management

A data tab for each table and view: rows read page by page on the server, sorted, filtered and searched there, and edited in the grid. Edits stay pending in the browser until the user reviews the SQL and applies them, all in one transaction.

## What the user sees

```text
items  Table · localhost_3306 · shop                                         [Structure]
⟳ Refresh │ + Add Row  🗑 Delete  ✓ Apply (3)  ↶ Discard │ ⧩ Filter (1)  🔍 Search all columns  ⤓ Export
Rows where [all ▾] of these are true
  [qty ▾] [> ▾] [35        ] ✕
  + Condition                                                    [Clear] [Apply Filter]
 #   id ▲  name           note                 qty  price
 1   1     Apple edited   note…                1    1.25      ← changed cell tinted
 2   2     item 2         NULL                 2    2.50
 3   3     item 3         …                    3    3.75      ← struck through: to be deleted
 +   (default) brand new  (default)            …              ← new row
|◀ ◀ Page 1 ▶ [500 / page ▾]  Rows 1–500 of ~1,234  # Count   3 pending changes    11 ms
```

- **Opening.**
  - Double-clicking a table or view in the explorer opens its data tab. One tab per object: opening it again focuses the tab.
  - The explorer context menu has **Open Table** / **Open View** (data) and **Open Structure**.
  - The Structure tab has **Open Data**, and the data tab has **Structure**.
  - A trigger's **Open Table** opens the table's data.
- **Paging.** First / previous / next page and a page size (100, 500, 1,000 or 5,000 rows).
  - The server reads one row more than the page, to know whether a next page exists. So there is no `COUNT(*)` on every page.
  - The footer shows the table's row estimate (statistics, `~`) when no filter or search is active.
  - **Count** runs an exact `COUNT(*)` with the current filter and search.
- **Sorting.** Clicking a column header sorts by it ascending, then descending, then back to the table's natural order. Without a sort, rows are ordered by the row key, so pages are stable (views and key-less tables have no default order).
- **Filter.** Conditions on columns combined with **all** (AND) or **any** (OR):
  - `=`, `≠`, `<`, `≤`, `>`, `≥`;
  - contains, does not contain, begins with, ends with;
  - is NULL, is not NULL, is empty, is not empty.
  - **Filter: column = this value** (or `IS NULL`) in a cell's context menu adds a condition.
- **Search.** Rows where any column contains the text. Enter runs it; Escape or ✕ clears it.
  - `%` and `_` are literal, in search and in the text conditions.
  - PostgreSQL compares case-insensitively (`ILIKE`). MySQL/MariaDB and SQLite follow the column collation.
- **Editing.**
  - Double-click or type in a cell to edit it. Long text, multi-line text, and `text`/`json`/`xml` columns open a larger editor (Tab or a click outside commits it).
  - The cell context menu has **Set to NULL** (nullable columns), **Set to Empty String**, **Set to Default** (new rows) and **Revert Cell**.
  - **Add Row** appends a new row whose cells start as `(default)`: omitted from the `INSERT`, so the database fills in defaults, auto-increment and identity values.
  - **Delete** (or Ctrl+Delete, or the row context menu) marks the selected rows for deletion. New rows are simply removed. **Restore Row** undoes the mark.
  - Generated and binary columns are read-only here.
  - Changing a cell back to its loaded value drops the edit.
- **Pending changes.** Changed cells, new rows and deleted rows are marked, and the toolbar shows **Apply (n)**.
  - While edits are pending, paging, sorting, filtering, searching and refreshing are disabled, because the rows would change under the edits.
  - Closing the tab (or the browser page) asks first.
- **Apply** (Ctrl+S) shows the SQL that will run, values written as literals. **Apply Changes** runs it in one transaction.
  - On success the page reloads.
  - On failure nothing is saved. The tab shows the database's message, and the row of the failing change is highlighted. The edits stay so they can be fixed.
- **Copy and export.**
  - Copy Value (Ctrl+C), Copy Row(s) as TSV (Ctrl+Shift+C), with header, or as JSON.
  - **Export** downloads the selected rows (or the page) as CSV or JSON. It needs the *Export data* permission and exports saved values, not pending edits. **All Rows…** and **More Formats…** export on the server; see [Phase 7A](phase-7a-export.md).
- **Read-only cases.** The toolbar says why editing is limited:
  - **Views** are read-only.
  - **Tables without a usable key** allow inserts only (see Row keys).
  - **Users without *Modify records*** can browse but not edit.

## Row keys

An `UPDATE` or `DELETE` names the row by its key, never by all of its values. The key is, in order of preference:

1. the primary key;
2. otherwise, a unique index without a predicate whose columns are all `NOT NULL` and not binary.

A table with neither allows inserts only.

The server checks every change against this key: the key columns must be exactly the table's key. Each `UPDATE` and `DELETE` must change exactly one row.

- **0 rows:** the change fails as `row_not_found` (someone else changed or deleted it). MySQL reports 0 affected rows for an `UPDATE` that sets the same values, so the server then counts the rows with that key before deciding.
- **More than 1 row:** the change fails as `key_not_unique`.

Either way the whole transaction is rolled back.

## How it works

```text
TableDataTab.vue ──▶ services/data.ts ──▶ TableDataController ──▶ TableDataService ──▶ driver
      │                                     (Gate use, ModifyRecords)   │                 ├ getTableData()  (QueryExecutor)
useRowChanges.ts (pending edits)                                       │                 └ RecordEditorInterface
TableDataGrid.vue (AG Grid)                                            └ ExplorerCatalog (cached columns, indexes, kind)
```

- **`TableDataService`** builds a `TableShape` from the explorer's cached metadata: columns, row key, what may be edited and why. It reads the cache again once when the table is not found, so a table created a moment ago opens.
  - **`page()`** reads rows with read-only query options.
  - **`count()`** runs the exact count.
  - **`apply()`** validates the change set, then runs it in one transaction.
- **Drivers** (`AbstractPdoDriver`) build the SQL.
  - `getTableData()` validates the selected, sort and filter column names against the table's real columns, and binds every value.
  - `RecordEditorInterface` builds `INSERT` / `UPDATE` / `DELETE` statements with bindings (`rowChangeStatement`), the literal preview (`rowChangePreview`), and the transaction calls.
  - Engines differ in the details:
    - MySQL uses `START TRANSACTION`, `INSERT … () VALUES ()` and `CAST(… AS CHAR)`.
    - PostgreSQL uses `ILIKE`.
    - SQLite writes booleans as `1`/`0`.
    - Others use `DEFAULT VALUES` and `CAST(… AS TEXT)`.
  - Engines without `RecordEditorInterface` and the `record_editing` capability are browse-only.
- **MySQL/MariaDB strict mode.** Edits run with `STRICT_ALL_TABLES` added to the session's `sql_mode`, whatever the server's setting. So `'abc'` in an `INT` column, a value that is too long, or `NULL` in a `NOT NULL` column is an error that rolls the change set back, not a silent conversion with a warning. The session's mode is restored afterwards.
- **Values.** Edited cells are sent as text (or `null`), and the database converts them to the column type.
  - So the request middleware does not trim strings or turn `""` into `null` for the data endpoints: an empty string and surrounding spaces are kept.
  - Existing keys are sent back with the types the server returned.

## API

All endpoints are `POST`, under `/api/connections/{connection}/data`. They are throttled by `database-data` and need the connection's `use` gate.

| Endpoint | Body | Response |
|---|---|---|
| `rows` | `database`, `schema`, `table`, `page`, `perPage`, `sort[] {column, direction}`, `filter {matchAll, conditions[] {column, operator, value}}`, `search`, `refresh` | `table`, `columns`, `rows`, `page`, `perPage`, `hasMore`, `rowEstimate`, `orderBy`, `key`, `editing {insert, update, delete, reason}`, `timeMs` |
| `count` | location, `filter`, `search` | `{ total }` |
| `changes` | location, `changes[]`, `dryRun` | dry run: `{ preview: string[] }`; applied: `inserted`, `updated`, `deleted`, `timeMs` |

`changes` also needs the *Modify records* permission. The change types are:

- `{ type: 'insert', values }`
- `{ type: 'update', key, values }`
- `{ type: 'delete', key }`

Errors use the usual `{ error: { code, message } }` shape:

| Code | Status | Meaning |
|---|---|---|
| `object_not_found` | 404 | The table or view does not exist, or cannot be read. |
| `invalid_changes` | 422 | Empty or too large change set, unknown or non-writable column, wrong key columns. |
| `editing_not_allowed` | 422 | The table is a view, has no key (for update/delete), or the user lacks *Modify records*. |
| `editing_unsupported` | 422 | The engine cannot edit rows. |
| `query_failed` | 422 | The database rejected a change. |
| `row_not_found` | 422 | An update or delete matched no row. |
| `key_not_unique` | 422 | An update or delete matched more than one row. |

For `query_failed`, `row_not_found` and `key_not_unique`, the error also carries `index` (the failing change) and `sqlState`. Nothing was applied.

## Configuration

| Variable | Default | Meaning |
|---|---|---|
| `DB_CONNECTIONS_DATA_PAGE_SIZE` | 500 | Rows per page when none is given. |
| `DB_CONNECTIONS_DATA_MAX_PAGE_SIZE` | 5000 | Largest page a client may ask for. |
| `DB_CONNECTIONS_DATA_MAX_CHANGES` | 1000 | Changes applied in one request. |
| `DB_CONNECTIONS_DATA_MAX_FILTER_CONDITIONS` | 20 | Filter conditions per request. |
| `DB_CONNECTIONS_DATA_REQUESTS` | 120 | Data requests per user per minute. |

## Security

- **No SQL from the client.** Table and column names are checked against the table's real columns and quoted by the driver. Values are always bound.
  - The literal preview is for display only and is never executed.
  - Filter operators come from a fixed enum, and `LIKE` wildcards in user text are escaped.
- **Permissions.**
  - Browsing needs the connection's `use` gate.
  - Changing rows also needs *Modify records*, checked in the controller and again in the service, which also refuses views and key-less updates.
  - Pages are always read in read-only transactions.
- **Limits.** Page size, change count, filter size, value size (1 MB per value, valid UTF-8, scalar only) and a rate limit.
- **Audit.** Each apply logs `records.change` with the connection, table, status and counts. It never logs values or keys.

## Tests

- `tests/Feature/Data/TableDataApiTest.php` (fake driver): authorization and permissions, validation, filters and sort passed to the driver, the shape (key choice, editing reasons), transactions and rollback, row-count checks, dry runs, audit without values.
- `tests/Integration/Data/TableDataApiIntegrationTest.php` (real servers, `dbstudio_it_*` only): the whole API on MariaDB, PostgreSQL and SQLite — paging, filters, search, count, inserts with defaults, updates, deletes, a failing change rolled back, key-less tables and views.
- Driver integration tests:
  - bound filter values;
  - literal `%`/`_`;
  - `hasMore`;
  - unknown filter columns;
  - insert/update/delete of one row;
  - rollback of a change set;
  - the literal preview;
  - MySQL/MariaDB strict mode and the restored `sql_mode`.
- Vitest:
  - `composables/useRowChanges.spec.ts`: edits, NULL vs empty string, ordering of deletes/updates/inserts, restore, key-less tables.
  - `components/workspace/tabs/TableDataTab.spec.ts`: paging, sorting, search and clearing it, filter by value, locking while edits are pending, review and apply, failures pointing at the row, read-only tables, the close confirmation.
  - `stores/workspace.spec.ts`: close guards.
- Checked in the browser against MariaDB 10.1 and PostgreSQL 18:
  - edit, set NULL, delete, add row, review and apply;
  - strict-mode failure and rollback;
  - search with `%`/`_`;
  - AND/OR filters and Count;
  - sort and page 2;
  - the close confirmation;
  - a read-only view;
  - boolean, `jsonb` and default values on PostgreSQL.

## Changes to earlier phases

- **MySQL/MariaDB foreign keys.** The foreign key metadata query joined two `information_schema` views. MariaDB evaluates that join by reading the metadata of every table on the server, which took 2.5–4 s per table on a server with many databases. It is now two queries (≈1 ms). This speeds up the Structure tab too.
- **Closing tabs.** The workspace store has close guards. A tab with unsaved work asks before it is closed, for Close, Close Others, Close to the Right and Close All.

## Known limitations

- **Stable paging needs a key.** Views and tables without a row key have no default order, so a row can move between pages while paging; sort by a column to page them predictably.
- **Pending edits belong to the page.** Paging, sorting, filtering and refreshing wait until edits are applied or discarded.
- **Concurrent changes are detected only by key.** An update overwrites a value someone else changed in the meantime, as long as the row still exists with the same key. There is no optimistic locking on the old values.
- **Binary and generated columns** are shown but not edited here. Large values are shown truncated in the grid (the full value is copied).
- **Views are read-only,** including updatable views.
- **Tables without a primary key or a NOT NULL unique key** accept inserts only.
- **CSV and JSON cover the loaded page** (or the selected rows), with saved values. Whole-table and multi-table exports run on the server; see [Phase 7A](phase-7a-export.md).
- **Search casts every column to text,** so it cannot use indexes. On large tables, prefer filters on indexed columns.
- **Row estimates** come from table statistics and can be far off. **Count** gives the exact number.
