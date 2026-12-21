<?php

declare(strict_types=1);

namespace App\Drivers\Oracle;

use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\ExportRowStream;
use App\Data\Database\Export\RawBytes;
use App\Data\Database\Export\TableStructure;
use App\Data\Database\Import\ImportBatchResult;
use App\Data\Database\Import\ImportTable;
use App\Data\Database\Import\ImportWrite;
use App\Data\Database\Metadata\ColumnInfo;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectApplyResult;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Objects\RoutineRunResult;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\TableDataRequest;
use App\Data\Database\Schema\SchemaApplyResult;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\TableDefinition;
use App\Data\Import\DetectedField;
use App\Enums\DatabaseType;
use App\Enums\DriverFeature;
use App\Enums\ImportValueKind;
use App\Enums\MaintenanceAction;
use App\Enums\ObjectAction;
use App\Enums\TableAction;
use App\Exceptions\Database\UnsupportedFeatureException;
use App\Support\Sql\CreateStatementHead;
use PDOException;

/**
 * Phase 8C builds the Oracle core only (spec "Non-goals"): the table designer, the
 * object editor, export and import are refused here as well as by the capability checks
 * of the services, so no path generates or runs SQL for them on Oracle.
 */
trait OracleClosedFeatures
{
    private static function closed(DriverFeature $feature): UnsupportedFeatureException
    {
        return UnsupportedFeatureException::feature(DatabaseType::Oracle, $feature);
    }

    // Table designer (SchemaEditorInterface).

    public function readTableDefinition(TableReference $table): ?TableDefinition
    {
        throw self::closed(DriverFeature::SchemaEditing);
    }

    public function planTableChange(?TableDefinition $current, TableDefinition $desired): SchemaChangePlan
    {
        throw self::closed(DriverFeature::SchemaEditing);
    }

    public function applySchemaPlan(SchemaChangePlan $plan, QueryOptions $options): SchemaApplyResult
    {
        throw self::closed(DriverFeature::SchemaEditing);
    }

    public function planTableAction(TableReference $table, TableAction $action, ?string $newName, bool $cascade): SchemaChangePlan
    {
        throw self::closed(DriverFeature::SchemaEditing);
    }

    public function referencingForeignKeys(TableReference $table): array
    {
        throw self::closed(DriverFeature::SchemaEditing);
    }

    public function schemaEditorInfo(): array
    {
        throw self::closed(DriverFeature::SchemaEditing);
    }

    // Object editor (ObjectEditorInterface).

    public function readObjectDefinition(ObjectReference $object): ?string
    {
        throw self::closed(DriverFeature::ObjectEditing);
    }

    public function objectExists(ObjectReference $object): bool
    {
        throw self::closed(DriverFeature::ObjectEditing);
    }

    public function planObjectSave(?ObjectReference $existing, ?string $currentDefinition, ObjectReference $target, CreateStatementHead $head): ObjectSavePlan
    {
        throw self::closed(DriverFeature::ObjectEditing);
    }

    public function applyObjectPlan(ObjectSavePlan $plan, ObjectReference $target, QueryOptions $options): ObjectApplyResult
    {
        throw self::closed(DriverFeature::ObjectEditing);
    }

    public function planObjectAction(ObjectReference $object, ObjectAction $action, ?string $newName): SchemaChangePlan
    {
        throw self::closed(DriverFeature::ObjectEditing);
    }

    public function planMaintenance(TableReference $table, MaintenanceAction $action): SchemaChangePlan
    {
        throw self::closed(DriverFeature::ObjectEditing);
    }

    public function runMaintenance(SchemaChangePlan $plan, QueryOptions $options): array
    {
        throw self::closed(DriverFeature::ObjectEditing);
    }

    public function routineParameters(ObjectReference $routine): array
    {
        throw self::closed(DriverFeature::ObjectEditing);
    }

    public function runRoutine(ObjectReference $routine, array $arguments, QueryOptions $options, int $maxResultSets, int $maxRows): RoutineRunResult
    {
        throw self::closed(DriverFeature::ObjectEditing);
    }

    public function objectEditorInfo(): array
    {
        throw self::closed(DriverFeature::ObjectEditing);
    }

    // Export (RowExportInterface).

    public function beginExport(int $timeoutSeconds): void
    {
        throw self::closed(DriverFeature::DataExport);
    }

    public function streamTable(TableReference $table, TableDataRequest $request, array $keys = []): ExportRowStream
    {
        throw self::closed(DriverFeature::DataExport);
    }

    public function streamQuery(string $sql): ExportRowStream
    {
        throw self::closed(DriverFeature::DataExport);
    }

    public function exportLiteral(bool|int|float|string|RawBytes|null $value, ExportColumn $column): string
    {
        throw self::closed(DriverFeature::DataExport);
    }

    public function tableStructure(TableReference $table): TableStructure
    {
        throw self::closed(DriverFeature::DataExport);
    }

    public function exportScriptFrame(bool $forQuery = false): array
    {
        throw self::closed(DriverFeature::DataExport);
    }

    protected function openSnapshot(QueryOptions $options): void
    {
        throw self::closed(DriverFeature::DataExport);
    }

    protected function closeSnapshot(QueryOptions $options): void {}

    protected function exportColumn(string $name, ?string $resultType, ?string $declaredType): ExportColumn
    {
        throw self::closed(DriverFeature::DataExport);
    }

    // Import (RowImportInterface).

    public function importTable(TableReference $table): ?ImportTable
    {
        throw self::closed(DriverFeature::DataImport);
    }

    public function importColumnType(DetectedField $field): string
    {
        throw self::closed(DriverFeature::DataImport);
    }

    public function beginImport(ImportWrite $write): void
    {
        throw self::closed(DriverFeature::DataImport);
    }

    public function insertRows(array $rows): ImportBatchResult
    {
        throw self::closed(DriverFeature::DataImport);
    }

    public function commitImport(): void
    {
        throw self::closed(DriverFeature::DataImport);
    }

    protected function importValueKind(string $dataType): ImportValueKind
    {
        throw self::closed(DriverFeature::DataImport);
    }

    protected function importScale(ColumnInfo $column, ImportValueKind $kind): ?int
    {
        throw self::closed(DriverFeature::DataImport);
    }

    protected function importIsTransactional(TableReference $table): bool
    {
        throw self::closed(DriverFeature::DataImport);
    }

    protected function openImport(ImportWrite $write, QueryOptions $options): void
    {
        throw self::closed(DriverFeature::DataImport);
    }

    protected function closeImport(QueryOptions $options): void {}

    protected function writeRows(ImportWrite $write, array $rows): ImportBatchResult
    {
        throw self::closed(DriverFeature::DataImport);
    }

    protected function isRowRejection(PDOException $exception): bool
    {
        return false;
    }
}
