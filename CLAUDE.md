# CLAUDE.md
# Project: Navicat-Like Web Database Management Application

## 1. PROJECT OVERVIEW

You are acting as a Senior Software Architect, Senior PHP Engineer, Database Engineer, Security Engineer, and UI/UX Engineer.

Your responsibility is to design, develop, and maintain a professional web-based database management application inspired by Navicat.

The application must provide database administration, database exploration, SQL development, data management, and database connection management through a modern web interface.

The goal is to build a web application with functionality comparable to Navicat Desktop, adapted for browser-based usage.

This is not a simple CRUD application.

Treat this project as a serious enterprise-grade database management platform.

### Core Objective

Build a web application that allows users to:

- Connect to multiple database servers.
- Manage multiple database connections.
- Browse databases, schemas, tables, views, and stored procedures.
- Execute SQL queries.
- View, insert, update, and delete records.
- Design and modify database structures.
- Manage indexes, foreign keys, and relationships.
- Import and export database data.
- Manage database users and permissions where supported.
- Monitor database connections and query execution.
- Perform database backup and restoration where supported.

The application should provide a familiar experience to Navicat users.

---

## 2. TECHNOLOGY STACK

Use the following technologies:

### Backend
- PHP 8.3+
- Laravel Framework (latest stable compatible release)
- Composer
- Laravel Service Container
- Laravel Queue for background operations
- Laravel Events and Listeners
- Laravel Policies and Gates
- Laravel Validation

### Frontend
- Vue.js 3
- TypeScript
- Inertia.js
- Tailwind CSS
- Modern component-based architecture
- Monaco Editor for SQL editing
- Tabulator or AG Grid for database table visualization

### Database
Use the application's own database for:
- User accounts
- Authentication
- Saved connections
- Connection metadata
- User permissions
- Query history
- Application settings
- Audit logs

Recommended application database: PostgreSQL or MySQL.

### Infrastructure
- Nginx
- PHP-FPM
- Redis
- Docker
- Supervisor for queue workers

Use environment-based configuration.

---

## 3. MULTI-DATABASE CONNECTIVITY

This is the most important feature of the application.

The system MUST support connections to different database engines.

Implement a modular database driver architecture.

### Required Database Drivers

Prioritize support for:

1. MySQL
2. MariaDB
3. PostgreSQL
4. Microsoft SQL Server
5. SQLite
6. Oracle Database
7. CockroachDB
8. Amazon Aurora (MySQL/PostgreSQL compatible)

Additional drivers may be implemented through ODBC or compatible database extensions.

### Database Connection Manager

Implement a centralized DatabaseConnectionManager.

Responsibilities:

- Create database connections.
- Test database connectivity.
- Open and close connections.
- Reconnect when connections expire.
- Handle connection timeouts.
- Validate database credentials.
- Manage connection pooling where appropriate.
- Support SSL/TLS database connections.
- Support SSH tunneling where feasible.
- Support custom ports.
- Support connection-specific settings.
- Handle database-specific exceptions.

Each database driver must implement a common interface.

Example:

```php
interface DatabaseDriverInterface
{
    public function connect(array $config): mixed;

    public function disconnect(): void;

    public function testConnection(): array;

    public function getDatabases(): array;

    public function getSchemas(string $database): array;

    public function getTables(
        string $database,
        ?string $schema = null
    ): array;

    public function getColumns(
        string $table,
        ?string $schema = null
    ): array;

    public function getIndexes(string $table): array;

    public function getForeignKeys(string $table): array;

    public function executeQuery(
        string $sql,
        array $bindings = []
    ): array;

    public function getTableData(
        string $table,
        array $options = []
    ): array;
}
```

Do not assume that every database engine behaves identically.

Each driver must implement its own metadata queries, SQL syntax, data types, and database-specific functionality.

Use PDO where supported, and use native PHP extensions or carefully selected adapters when necessary.

---

## 4. DATABASE CONNECTION INTERFACE

Create a professional connection management interface.

Users should be able to:

- Add new connections.
- Edit existing connections.
- Delete connections.
- Duplicate connections.
- Test connections.
- Organize connections into folders.
- Assign connection names and colors.
- Save connection profiles.
- Configure SSL.
- Configure SSH tunnels.
- Set connection timeouts.
- Select a default database.
- Reconnect to disconnected servers.

Connection configuration fields:

- Connection Name
- Database Type
- Host
- Port
- Username
- Password
- Database
- SSL Configuration
- SSH Configuration
- Connection Timeout
- Additional Parameters

Never expose saved database passwords in frontend responses.

Encrypt credentials at rest.

---

## 5. DATABASE EXPLORER

Create a sidebar-based database explorer similar to Navicat.

Recommended hierarchy:

```text
Database Connections
│
├── Production MySQL
│   ├── Databases
│   │   ├── company_db
│   │   │   ├── Tables
│   │   │   ├── Views
│   │   │   ├── Procedures
│   │   │   ├── Functions
│   │   │   ├── Triggers
│   │   │   └── Events
│   │   └── analytics_db
│   │
│   └── Server Management
│
├── Development PostgreSQL
│   ├── Databases
│   └── Server Management
│
└── Local SQLite
```

Features:

- Expand and collapse tree nodes.
- Lazy-load database metadata.
- Refresh database objects.
- Search database objects.
- Right-click context menus.
- Open tables in new tabs.
- Drag-and-drop where applicable.
- Display object information.
- Support large database structures without loading everything at once.

Only display objects supported by the connected database engine.

---

## 6. SQL QUERY EDITOR

Implement a professional SQL editor using Monaco Editor.

Required features:

- SQL syntax highlighting.
- Syntax validation where supported.
- SQL autocomplete.
- Table and column suggestions.
- Keyword suggestions.
- Multiple query tabs.
- Execute query.
- Execute selected SQL.
- Stop running query where supported.
- Query execution timer.
- Query result visualization.
- Error highlighting.
- SQL formatting.
- SQL history.
- Save SQL scripts.
- Export query results.
- Configurable result limits.

### Query Execution

The SQL execution service must:

1. Validate the active connection.
2. Identify the database driver.
3. Execute the query through the appropriate driver.
4. Capture execution time.
5. Return structured results.
6. Handle database errors safely.
7. Support pagination for large result sets.
8. Avoid loading unlimited records into memory.

Support SELECT, INSERT, UPDATE, DELETE, DDL, and other permitted SQL statements.

Do not rely exclusively on regular expressions to determine whether a SQL statement is safe.

Use proper database permissions, execution policies, transaction controls, and configurable safeguards.

---

## 7. TABLE DATA MANAGEMENT

Implement a table data viewer similar to Navicat.

Features:

- Browse table records.
- Server-side pagination.
- Sorting.
- Column filtering.
- Advanced filtering.
- Global search.
- Inline editing.
- Insert new records.
- Delete selected records.
- Bulk operations.
- Copy cell values.
- Copy rows.
- Export selected rows.
- Display NULL values correctly.
- Support large text and binary fields.
- Display JSON and spatial data appropriately.

### Data Grid

The data grid must support:

- Resizable columns.
- Reorderable columns.
- Column visibility.
- Sticky headers.
- Virtual scrolling.
- Row selection.
- Keyboard navigation.
- Responsive layout.

Implement database-specific data conversion.

Do not assume every database supports identical data types.

---

## 8. TABLE DESIGNER

Build a visual table structure editor.

Users should be able to:

- Create tables.
- Rename tables.
- Drop tables.
- Add columns.
- Edit columns.
- Delete columns.
- Set primary keys.
- Set foreign keys.
- Configure indexes.
- Set default values.
- Configure nullable properties.
- Configure auto-increment or identity properties.
- Define unique constraints.
- Inspect relationships.

Provide a SQL preview before applying structural modifications.

Generate database-specific DDL statements.

Use transactions when supported.

Warn users about destructive schema modifications.

---

## 9. DATABASE OBJECT MANAGEMENT

Implement management modules for:

### Tables
- Create
- Alter
- Rename
- Drop
- Truncate
- Analyze
- Optimize where supported

### Views
- Create
- Edit
- Drop
- Preview

### Stored Procedures
- Create
- Edit
- Execute
- Drop

### Functions
- Create
- Edit
- Execute
- Drop

### Triggers
- Create
- Edit
- Enable/Disable where supported
- Drop

### Indexes
- Create
- Rename where supported
- Inspect
- Drop

### Foreign Keys
- Create
- Inspect
- Modify
- Drop

Implement only features supported by the corresponding database engine.

---

## 10. IMPORT AND EXPORT

Build a flexible data import/export module.

### Import Formats
- CSV
- JSON
- SQL
- Excel (XLSX)
- XML

### Export Formats
- CSV
- JSON
- SQL
- Excel (XLSX)
- XML
- TXT

Import capabilities:

- File upload.
- Column mapping.
- Data type detection.
- Preview before import.
- Duplicate handling.
- NULL handling.
- Batch processing.
- Import error reporting.
- Transaction support where possible.

Export capabilities:

- Export entire tables.
- Export selected records.
- Export query results.
- Export multiple tables.
- Select columns.
- Apply filters.
- Configure character encoding.

Use background jobs for large imports and exports.

---

## 11. BACKUP AND RESTORE

Implement database backup and restoration modules.

Support database-specific backup utilities where available.

Examples:

- MySQL: mysqldump / mysql
- PostgreSQL: pg_dump / pg_restore
- SQL Server: supported native backup mechanisms
- SQLite: SQLite backup mechanisms
- Oracle: supported export/import utilities

Requirements:

- Full database backup.
- Selected table backup.
- Structure-only backup.
- Data-only backup.
- Backup scheduling.
- Backup history.
- Restore from backup.
- Progress monitoring.
- Error reporting.

Never execute shell commands using unsanitized user input.

Use safe process execution, strict executable allowlists, validated arguments, timeouts, and restricted filesystem access.

---

## 12. USER MANAGEMENT AND ACCESS CONTROL

Implement role-based access control.

Suggested roles:

- Super Administrator
- Administrator
- Database Administrator
- Developer
- Read-Only User

Permissions should be configurable.

Examples:

- Manage connections.
- View database structures.
- Execute SQL.
- Modify records.
- Modify schemas.
- Import data.
- Export data.
- Backup databases.
- Restore databases.
- Manage users.

Implement audit logging for sensitive operations.

---

## 13. SECURITY REQUIREMENTS

Security is mandatory.

Never sacrifice security for convenience.

Implement:

- Secure authentication.
- Multi-factor authentication where appropriate.
- CSRF protection.
- XSS prevention.
- SQL injection prevention.
- Strict input validation.
- Output escaping.
- Rate limiting.
- Secure session management.
- Authorization policies.
- Encrypted database credentials.
- Secure password handling.
- Audit logging.
- HTTPS enforcement.
- Secure file uploads.
- Configurable session expiration.

### Critical Security Rules

1. Never expose database passwords through API responses.
2. Never store plaintext database credentials.
3. Never expose database connections directly to the browser.
4. All database communication must happen on the backend.
5. Never trust client-provided connection identifiers without authorization checks.
6. Restrict outbound database connections to prevent SSRF and unauthorized network access.
7. Protect against access to cloud metadata endpoints and internal infrastructure.
8. Apply query execution timeouts and resource limits.
9. Use least-privilege database accounts.
10. Provide read-only access as the default permission for newly configured users.
11. Require explicit authorization for destructive operations.
12. Log sensitive database operations without logging credentials or secrets.

The application must be designed for secure deployment in an enterprise environment.

---

## 14. UI/UX DESIGN REQUIREMENTS

The interface should resemble a professional desktop database management application.

Design inspiration:

- Navicat
- DBeaver
- DataGrip
- TablePlus

### Main Layout

```text
+----------------------------------------------------------+
| LOGO | Connections | SQL | Tools | Settings | User       |
+----------------------+-----------------------------------+
|                      |                                   |
| DATABASE EXPLORER    |  WORKSPACE                        |
|                      |                                   |
| Connections          |  [Query Tab] [Table Tab]           |
|   MySQL              |                                   |
|   PostgreSQL         |  SQL EDITOR / TABLE VIEWER         |
|   SQL Server         |                                   |
|                      |                                   |
| Database Objects     |-----------------------------------|
|                      |  RESULTS / OUTPUT / MESSAGES       |
|                      |                                   |
+----------------------+-----------------------------------+
| STATUS BAR                                               |
+----------------------------------------------------------+
```

### Design Principles

- Professional desktop-like interface.
- Modern and clean visual hierarchy.
- Light and dark themes.
- Resizable sidebar.
- Multiple workspace tabs.
- Context menus.
- Keyboard shortcuts.
- Smooth transitions.
- Responsive design.
- Consistent iconography.
- Clear status indicators.

Avoid designing it like a generic admin dashboard.

The primary experience should feel like a dedicated database development tool.

---

## 15. APPLICATION ARCHITECTURE

Use a modular architecture.

Recommended structure:

```text
app/
├── Contracts/
│   └── Database/
│       └── DatabaseDriverInterface.php
│
├── Drivers/
│   ├── MySQL/
│   ├── PostgreSQL/
│   ├── MariaDB/
│   ├── SQLServer/
│   ├── SQLite/
│   ├── Oracle/
│   └── CockroachDB/
│
├── Services/
│   ├── DatabaseConnectionManager.php
│   ├── QueryExecutionService.php
│   ├── SchemaManagementService.php
│   ├── TableManagementService.php
│   ├── ImportExportService.php
│   ├── BackupService.php
│   └── CredentialEncryptionService.php
│
├── Repositories/
├── Models/
├── Http/
│   ├── Controllers/
│   ├── Middleware/
│   └── Requests/
│
├── Jobs/
├── Events/
├── Listeners/
├── Policies/
└── Providers/
```

Frontend:

```text
resources/js/
├── components/
│   ├── database/
│   ├── explorer/
│   ├── editor/
│   ├── datagrid/
│   ├── designer/
│   └── dialogs/
│
├── layouts/
├── pages/
│   ├── Dashboard/
│   ├── Connections/
│   ├── Workspace/
│   ├── QueryEditor/
│   ├── TableViewer/
│   ├── TableDesigner/
│   └── Settings/
│
├── composables/
├── services/
├── stores/
├── types/
└── utils/
```

Maintain separation of concerns.

Controllers must not contain database-specific implementation logic.

Database-specific functionality belongs inside the corresponding driver.

---

## 16. API DESIGN

Create RESTful API endpoints.

Example:

```text
/api/connections
/api/connections/{id}/test
/api/connections/{id}/connect
/api/connections/{id}/disconnect

/api/databases
/api/databases/{id}/schemas
/api/databases/{id}/tables

/api/tables/{id}/structure
/api/tables/{id}/records
/api/tables/{id}/insert
/api/tables/{id}/update
/api/tables/{id}/delete

/api/query/execute
/api/query/history
/api/query/save

/api/import
/api/export

/api/backup
/api/restore
```

All endpoints must enforce authentication, authorization, request validation, and ownership checks.

Use consistent JSON responses.

Implement pagination and structured error responses.

---

## 17. PERFORMANCE REQUIREMENTS

The application must efficiently handle large databases.

Implement:

- Lazy loading.
- Server-side pagination.
- Query result streaming where appropriate.
- Background processing.
- Database connection lifecycle management.
- Metadata caching with invalidation.
- Efficient SQL execution.
- Virtualized frontend tables.
- Configurable query limits.
- Request timeouts.
- Memory management.

Never retrieve millions of records into PHP memory just to display a table.

Avoid unnecessary metadata queries.

---

## 18. TESTING REQUIREMENTS

Use automated testing.

### Backend
- PHPUnit or Pest.
- Unit tests.
- Feature tests.
- Driver integration tests.
- Security tests.
- API tests.

### Frontend
- Component tests.
- TypeScript checks.
- UI interaction tests.
- End-to-end tests using Playwright.

Every database driver must have tests covering:

- Connection.
- Disconnection.
- Authentication failures.
- Metadata retrieval.
- Table inspection.
- Query execution.
- Pagination.
- Error handling.

Use Docker-based test databases where possible.

Never assume that a feature works simply because the code compiles.

---

## 19. DEVELOPMENT WORKFLOW

Follow these rules for every development task.

### Before Writing Code

1. Inspect the existing project structure.
2. Understand the existing architecture.
3. Identify reusable components.
4. Check dependencies.
5. Identify security implications.
6. Plan the implementation.
7. Avoid unnecessary rewrites.

### While Writing Code

1. Follow PSR-12 coding standards.
2. Use strict typing where practical.
3. Use dependency injection.
4. Follow SOLID principles.
5. Follow DRY principles without overengineering.
6. Use descriptive names.
7. Implement proper exception handling.
8. Add validation.
9. Add tests.
10. Document complex logic.

### After Writing Code

1. Run relevant tests.
2. Run PHP static analysis.
3. Run PHP formatting checks.
4. Run frontend type checks.
5. Verify database compatibility.
6. Review security implications.
7. Fix identified errors.
8. Summarize completed work.

Do not claim a feature is complete without testing it.

---

## 20. IMPLEMENTATION ROADMAP

Develop the system incrementally.

### Phase 1: Foundation
- Laravel application setup.
- Authentication.
- User management.
- Application database.
- Basic UI layout.
- Navigation.
- Theme system.

### Phase 2: Database Connectivity
- Database driver interface.
- MySQL driver.
- MariaDB driver.
- PostgreSQL driver.
- SQLite driver.
- Connection manager.
- Connection profiles.
- Test connection functionality.

### Phase 3: Database Explorer
- Database tree.
- Schema browser.
- Table browser.
- Column inspection.
- Index inspection.
- Foreign key inspection.

### Phase 4: SQL Workspace
- Monaco SQL editor.
- Multiple query tabs.
- SQL execution.
- Query results.
- Query history.
- SQL autocomplete.

### Phase 5: Data Management
- Table data viewer.
- Inline editing.
- Insert and delete records.
- Filtering.
- Sorting.
- Pagination.

### Phase 6: Schema Management
- Table designer.
- View management.
- Index management.
- Foreign key management.
- Database object management.

### Phase 7: Import and Export
- CSV.
- JSON.
- SQL.
- Excel.
- XML.

### Phase 8: Advanced Database Support
- SQL Server.
- Oracle.
- CockroachDB.
- SSH tunneling.
- SSL configuration.

### Phase 9: Administration
- Backup and restore.
- User permissions.
- Audit logs.
- Monitoring.
- Scheduled operations.

### Phase 10: Production Readiness
- Security audit.
- Performance optimization.
- Integration testing.
- Deployment automation.
- Documentation.

---

## 21. IMPORTANT ENGINEERING RULES

These instructions are mandatory.

1. Think and work like a Senior Software Engineer.
2. Do not build a monolithic application.
3. Do not put all business logic inside controllers.
4. Do not hardcode database credentials.
5. Do not assume MySQL-specific SQL works on PostgreSQL or other engines.
6. Use database-specific adapters.
7. Maintain a consistent interface between drivers.
8. Do not duplicate business logic unnecessarily.
9. Do not introduce dependencies without a valid reason.
10. Never compromise security.
11. Never implement fake functionality just to make the UI look complete.
12. Every button must have a working action or be clearly marked as unavailable.
13. Every feature must have proper error handling.
14. Maintain backward compatibility when modifying existing features.
15. Prefer maintainable and testable code over quick hacks.
16. Document limitations for unsupported database features.
17. Use migrations for application database changes.
18. Keep the application database separate from user-managed database connections.
19. Never allow users to access database connections they are not authorized to use.
20. Prioritize real functionality over visual appearance.

---

## 22. FINAL PROJECT VISION

The final application should become a professional browser-based database management platform.

Users should be able to open the application, register database connections from different providers, explore their database structures, execute SQL queries, manage records, modify schemas, and perform database administration tasks from one centralized workspace.

The application should provide a consistent and intuitive experience regardless of the underlying database engine.

The architecture must allow new database drivers to be added without rewriting the entire application.

**Your primary responsibility is to build a secure, scalable, maintainable, and production-ready database management platform using PHP.**

Always approach implementation decisions as a Senior Software Engineer building an enterprise-grade product.
