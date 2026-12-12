<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Data\Database\Objects\ObjectApplyResult;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Objects\RoutineParameter;
use App\Data\Database\Schema\SchemaApplyResult;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\SchemaWarning;

/**
 * JSON shapes of the object editor API.
 */
final class ObjectPresenter
{
    /**
     * @param  array{definition: ?string, version: ?string, info: array<string, mixed>, parameters: list<RoutineParameter>|null}  $read
     * @return array<string, mixed>
     */
    public function read(array $read): array
    {
        return [
            'definition' => $read['definition'],
            'version' => $read['version'],
            'info' => $read['info'],
            'parameters' => $read['parameters'] === null ? null : array_map(static fn (RoutineParameter $parameter): array => $parameter->toArray(), $read['parameters']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function savePlan(ObjectSavePlan $plan): array
    {
        return [
            'statements' => $plan->statements,
            'warnings' => self::warnings($plan->warnings),
            'atomic' => $plan->atomic,
            'path' => $plan->path,
            'restore' => $plan->restore,
            'dropOldOverload' => $plan->dropOldOverload,
            'destructive' => $plan->destructive(),
            'planHash' => $plan->hash(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function plan(SchemaChangePlan $plan): array
    {
        return [
            'statements' => $plan->statements,
            'warnings' => self::warnings($plan->warnings),
            'atomic' => $plan->atomic,
            'destructive' => $plan->destructive(),
        ];
    }

    /**
     * @param  array{result: ObjectApplyResult, object: ObjectReference, definition: ?string}  $saved
     * @return array<string, mixed>
     */
    public function saved(array $saved): array
    {
        return [
            'result' => [
                'status' => $saved['result']->status(),
                'applied' => $saved['result']->applied,
                'timeMs' => round($saved['result']->timeMs, 2),
            ],
            'object' => self::object($saved['object']),
            'definition' => $saved['definition'],
            'version' => $saved['definition'] === null ? null : hash('sha256', $saved['definition']),
        ];
    }

    /**
     * @return array{code: string, message: string, details: array<string, mixed>}
     */
    public function saveFailure(ObjectApplyResult $result): array
    {
        return [
            'code' => $result->errorCode ?? 'object_save_failed',
            'message' => $result->message ?? 'The object could not be saved.',
            'details' => [
                'status' => $result->status(),
                'applied' => $result->applied,
                'failedIndex' => $result->failedIndex,
                'restored' => $result->restored,
                'original' => $result->original,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function applied(SchemaApplyResult $result, ?ObjectReference $object): array
    {
        return [
            'applied' => $result->applied,
            'timeMs' => round($result->timeMs, 2),
            'object' => $object === null ? null : self::object($object),
        ];
    }

    /**
     * @return array{code: string, message: string, details: array{applied: list<string>, failedIndex: int|null}}
     */
    public function failure(SchemaApplyResult $result): array
    {
        return [
            'code' => $result->errorCode ?? 'object_action_failed',
            'message' => $result->message ?? 'The action could not be completed.',
            'details' => ['applied' => $result->applied, 'failedIndex' => $result->failedIndex],
        ];
    }

    /**
     * @return array{database: string, schema: ?string, kind: string, name: string, table: ?string, lookupName: ?string}
     */
    public static function object(ObjectReference $object): array
    {
        return [
            'database' => $object->database,
            'schema' => $object->schema,
            'kind' => $object->kind->value,
            'name' => $object->name,
            'table' => $object->table,
            'lookupName' => $object->lookupName,
        ];
    }

    /**
     * @param  list<SchemaWarning>  $warnings
     * @return list<array<string, mixed>>
     */
    private static function warnings(array $warnings): array
    {
        return array_map(static fn (SchemaWarning $warning): array => $warning->toArray(), $warnings);
    }
}
