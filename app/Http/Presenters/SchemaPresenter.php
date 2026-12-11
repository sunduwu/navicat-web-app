<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Data\Database\Schema\ReferencingForeignKey;
use App\Data\Database\Schema\SchemaApplyResult;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\SchemaWarning;
use App\Data\Database\Schema\TableDefinition;

/**
 * JSON shapes of the table designer API.
 */
final class SchemaPresenter
{
    /**
     * @param  array{definition: TableDefinition, version: string, info: array<string, mixed>, referencedBy: list<ReferencingForeignKey>}  $read
     * @return array<string, mixed>
     */
    public function definition(array $read): array
    {
        return [
            'definition' => $read['definition']->toArray(),
            'version' => $read['version'],
            'info' => $read['info'],
            'referencedBy' => array_map(static fn (ReferencingForeignKey $key): array => [
                'name' => $key->name,
                'schema' => $key->source->schema,
                'table' => $key->source->name,
                'columns' => $key->referencedColumns,
            ], $read['referencedBy']),
        ];
    }

    /**
     * For a new table: no definition yet, only what the engine offers.
     *
     * @param  array<string, mixed>  $info
     * @return array<string, mixed>
     */
    public function editorInfo(array $info): array
    {
        return ['definition' => null, 'version' => null, 'info' => $info, 'referencedBy' => []];
    }

    /**
     * @return array<string, mixed>
     */
    public function plan(SchemaChangePlan $plan): array
    {
        return [
            'statements' => $plan->statements,
            'warnings' => array_map(static fn (SchemaWarning $warning): array => $warning->toArray(), $plan->warnings),
            'atomic' => $plan->atomic,
            'rebuild' => $plan->rebuild,
            'destructive' => $plan->destructive(),
            'empty' => $plan->isEmpty(),
            'planHash' => $plan->hash(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function applied(SchemaApplyResult $result, ?TableDefinition $definition = null): array
    {
        return [
            'applied' => $result->applied,
            'timeMs' => round($result->timeMs, 2),
            ...($definition === null ? [] : ['definition' => $definition->toArray(), 'version' => $definition->version()]),
        ];
    }

    /**
     * @return array{code: string, message: string, details: array{applied: list<string>, failedIndex: int|null}}
     */
    public function failure(SchemaApplyResult $result): array
    {
        return [
            'code' => $result->errorCode ?? 'schema_change_failed',
            'message' => $result->message ?? 'The change could not be applied.',
            'details' => ['applied' => $result->applied, 'failedIndex' => $result->failedIndex],
        ];
    }
}
