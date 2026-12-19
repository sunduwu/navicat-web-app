<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Data\Database\Metadata\ColumnInfo;
use App\Data\Database\Metadata\DatabaseInfo;
use App\Data\Database\Metadata\ForeignKeyInfo;
use App\Data\Database\Metadata\IndexInfo;
use App\Data\Database\Metadata\RoutineInfo;
use App\Data\Database\Metadata\SchemaInfo;
use App\Data\Database\Metadata\TableInfo;
use App\Data\Database\Metadata\TriggerInfo;

/**
 * JSON shape of explorer metadata. One shape for every engine; values the engine does
 * not report are null. Engine data types are passed through unchanged (not normalised).
 */
final class MetadataPresenter
{
    /**
     * @param  list<DatabaseInfo>  $databases
     * @return list<array{name: string, isSystem: bool, charset: string|null, collation: string|null, sizeBytes: int|null}>
     */
    public function databases(array $databases): array
    {
        return array_map(static fn (DatabaseInfo $database): array => [
            'name' => $database->name,
            'isSystem' => $database->isSystem,
            'charset' => $database->charset,
            'collation' => $database->collation,
            'sizeBytes' => $database->sizeBytes,
        ], $databases);
    }

    /**
     * @param  list<SchemaInfo>  $schemas
     * @return list<array{name: string, isSystem: bool, owner: string|null}>
     */
    public function schemas(array $schemas): array
    {
        return array_map(static fn (SchemaInfo $schema): array => [
            'name' => $schema->name,
            'isSystem' => $schema->isSystem,
            'owner' => $schema->owner,
        ], $schemas);
    }

    /**
     * @param  list<TableInfo>  $objects
     * @return list<array{name: string, schema: string|null, kind: string, comment: string|null, rowEstimate: int|null, engine: string|null}>
     */
    public function objects(array $objects): array
    {
        return array_map(static fn (TableInfo $object): array => [
            'name' => $object->name,
            'schema' => $object->schema,
            'kind' => $object->kind->value,
            'comment' => $object->comment,
            'rowEstimate' => $object->rowEstimate,
            'engine' => $object->engine,
        ], $objects);
    }

    /**
     * @param  list<ColumnInfo>  $columns
     * @param  list<IndexInfo>  $indexes
     * @param  list<ForeignKeyInfo>  $foreignKeys
     * @return array{columns: list<array<string, mixed>>, indexes: list<array<string, mixed>>, foreignKeys: list<array<string, mixed>>}
     */
    public function structure(array $columns, array $indexes, array $foreignKeys): array
    {
        return [
            'columns' => array_map(static fn (ColumnInfo $column): array => [
                'name' => $column->name,
                'position' => $column->position,
                'dataType' => $column->dataType,
                'nullable' => $column->nullable,
                'default' => $column->defaultExpression,
                'autoIncrement' => $column->autoIncrement,
                'primaryKey' => $column->primaryKey,
                'length' => $column->length,
                'precision' => $column->precision,
                'scale' => $column->scale,
                'collation' => $column->collation,
                'comment' => $column->comment,
                'generationExpression' => $column->generationExpression,
                'hidden' => $column->hidden,
            ], $columns),
            'indexes' => array_map(static fn (IndexInfo $index): array => [
                'name' => $index->name,
                'columns' => $index->columns,
                'unique' => $index->unique,
                'primary' => $index->primary,
                'method' => $index->method,
                'predicate' => $index->predicate,
                'included' => $index->included,
            ], $indexes),
            'foreignKeys' => array_map(static fn (ForeignKeyInfo $key): array => [
                'name' => $key->name,
                'columns' => $key->columns,
                'referencedTable' => [
                    'name' => $key->referencedTable->name,
                    'schema' => $key->referencedTable->schema,
                    'database' => $key->referencedTable->database,
                ],
                'referencedColumns' => $key->referencedColumns,
                'onUpdate' => $key->onUpdate,
                'onDelete' => $key->onDelete,
            ], $foreignKeys),
        ];
    }

    /**
     * @param  list<RoutineInfo>  $routines
     * @return list<array{name: string, schema: string|null, kind: string, specificName: string, arguments: string|null, returnType: string|null, language: string|null, comment: string|null}>
     */
    public function routines(array $routines): array
    {
        return array_map(static fn (RoutineInfo $routine): array => [
            'name' => $routine->name,
            'schema' => $routine->schema,
            'kind' => $routine->kind->value,
            'specificName' => $routine->specificName,
            'arguments' => $routine->arguments,
            'returnType' => $routine->returnType,
            'language' => $routine->language,
            'comment' => $routine->comment,
        ], $routines);
    }

    /**
     * @param  list<TriggerInfo>  $triggers
     * @return list<array{name: string, schema: string|null, table: string, timing: string|null, events: list<string>, enabled: bool|null}>
     */
    public function triggers(array $triggers): array
    {
        return array_map(static fn (TriggerInfo $trigger): array => [
            'name' => $trigger->name,
            'schema' => $trigger->schema,
            'table' => $trigger->table,
            'timing' => $trigger->timing,
            'events' => $trigger->events,
            'enabled' => $trigger->enabled,
        ], $triggers);
    }
}
