# Database drivers

One sub-directory per engine. Each driver implements
`App\Contracts\Database\DatabaseDriverInterface` and is registered in
`config/database-drivers.php`. Drivers own all engine-specific SQL, metadata
queries and type conversion — nothing engine-specific belongs in controllers or
generic services.

| Engine       | Directory     | Planned phase |
|--------------|---------------|---------------|
| MySQL        | `MySQL/`      | 2             |
| MariaDB      | `MariaDB/`    | 2             |
| PostgreSQL   | `PostgreSQL/` | 2             |
| SQLite       | `SQLite/`     | 2             |
| SQL Server   | `SQLServer/`  | 8             |
| Oracle       | `Oracle/`     | 8             |
| CockroachDB  | `CockroachDB/`| 8             |

No driver is implemented in Phase 1, so `EngineCatalog` reports every engine as
unavailable.
