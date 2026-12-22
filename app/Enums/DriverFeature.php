<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Runtime features a connected driver reports. Unlike DatabaseType (static catalogue
 * facts), these may depend on the server version, e.g. MySQL 5.7 vs 8.0.
 *
 * Services must check a feature before using it and show the action as unavailable
 * otherwise (CLAUDE.md §9 "Implement only features supported by the engine").
 */
enum DriverFeature: string
{
    case Schemas = 'schemas';
    case MultipleDatabases = 'multiple_databases';
    case Transactions = 'transactions';
    case TransactionalDdl = 'transactional_ddl';
    case Savepoints = 'savepoints';
    case ReadOnlySessions = 'read_only_sessions';
    case QueryCancellation = 'query_cancellation';
    case Explain = 'explain';
    case StoredProcedures = 'stored_procedures';
    case StoredFunctions = 'stored_functions';
    case Triggers = 'triggers';
    case Events = 'events';
    case Sequences = 'sequences';
    case MaterializedViews = 'materialized_views';
    case Ssl = 'ssl';
    /** Editing table rows in the data viewer (RecordEditorInterface). */
    case RecordEditing = 'record_editing';
    /** Phase 6A: the table designer (create/alter tables) and table actions (SchemaEditorInterface). */
    case SchemaEditing = 'schema_editing';
    case ObjectEditing = 'object_editing';
    /** Phase 7A: every row of a table or query for background exports (RowExportInterface). */
    case DataExport = 'data_export';
    /** Phase 7B: rows written into a table for background imports (RowImportInterface). */
    case DataImport = 'data_import';
    /** Phase 9C: the server's sessions, status and variables (ServerMonitorInterface). */
    case ServerMonitoring = 'server_monitoring';
}
