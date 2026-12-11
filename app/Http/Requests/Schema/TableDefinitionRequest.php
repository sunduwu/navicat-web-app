<?php

declare(strict_types=1);

namespace App\Http\Requests\Schema;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Schema\SchemaLimits;
use App\Data\Database\Schema\TableDefinition;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/connections/{connection}/schema/table/preview and …/apply
 *
 * { database, schema, table (null to create), baseVersion, definition, planHash (apply) }
 *
 * The shape of `definition` is TableDefinition::toArray(). Names are checked here
 * (no control characters, bounded lengths and list sizes); the rest is read strictly by
 * TableDefinition::fromArray() and checked by the engine's generator.
 */
class TableDefinitionRequest extends FormRequest
{
    private const NAME = ['string', 'max:128', 'regex:/^[^\x00-\x1F\x7F]+$/u'];

    private const TEXT = ['nullable', 'string', 'max:4096', 'regex:/^[^\x00]*$/u'];

    private const HASH = ['string', 'regex:/^[0-9a-f]{64}$/'];

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $limits = SchemaLimits::fromConfig((array) config('database-connections.schema', []));
        $apply = str_ends_with((string) $this->route()?->getName(), '.apply');

        return [
            'database' => ['required', ...self::NAME],
            'schema' => ['nullable', ...self::NAME],
            'table' => ['nullable', ...self::NAME],
            'baseVersion' => ['nullable', ...self::HASH],
            'planHash' => $apply ? ['required', ...self::HASH] : ['prohibited'],
            'definition' => ['required', 'array'],
            'definition.name' => ['required', ...self::NAME],
            'definition.columns' => ['required', 'array', 'list', 'min:1', 'max:'.$limits->maxColumns],
            'definition.columns.*' => ['array'],
            'definition.columns.*.name' => ['required', ...self::NAME],
            'definition.columns.*.originalName' => ['nullable', ...self::NAME],
            'definition.columns.*.type' => ['required', 'string', 'max:512', 'regex:/^[^\x00-\x1F\x7F]+$/u'],
            'definition.columns.*.comment' => self::TEXT,
            'definition.columns.*.default.value' => self::TEXT,
            'definition.primaryKey' => ['sometimes', 'array', 'list', 'max:64'],
            'definition.primaryKey.*' => self::NAME,
            'definition.primaryKeyName' => ['nullable', ...self::NAME],
            'definition.indexes' => ['sometimes', 'array', 'list', 'max:'.$limits->maxIndexes],
            'definition.indexes.*.name' => ['required', ...self::NAME],
            'definition.indexes.*.originalName' => ['nullable', ...self::NAME],
            'definition.indexes.*.columns' => ['required', 'array', 'list', 'max:64'],
            'definition.foreignKeys' => ['sometimes', 'array', 'list', 'max:'.$limits->maxForeignKeys],
            'definition.foreignKeys.*.name' => ['required', ...self::NAME],
            'definition.foreignKeys.*.originalName' => ['nullable', ...self::NAME],
            'definition.foreignKeys.*.referencedSchema' => ['nullable', ...self::NAME],
            'definition.foreignKeys.*.referencedTable' => ['required', ...self::NAME],
            'definition.foreignKeys.*.columns' => ['required', 'array', 'list', 'max:64'],
            'definition.foreignKeys.*.referencedColumns' => ['required', 'array', 'list', 'max:64'],
            'definition.options' => ['sometimes', 'array'],
            'definition.options.comment' => self::TEXT,
            'definition.checkConstraints' => ['sometimes', 'array', 'list', 'max:256'],
        ];
    }

    /**
     * The table being edited, or null when the definition creates a new table.
     */
    public function existing(): ?TableReference
    {
        $table = $this->validated('table');

        return is_string($table) && $table !== '' ? new TableReference($table, $this->schemaName(), $this->database()) : null;
    }

    /**
     * Where the table lives after the change (its name comes from the definition).
     */
    public function target(): TableReference
    {
        return new TableReference((string) $this->validated('definition.name'), $this->schemaName(), $this->database());
    }

    public function definition(): TableDefinition
    {
        // The whole submitted structure (validated() keeps only the fields with rules);
        // fromArray() reads it strictly and rejects anything malformed.
        $definition = $this->input('definition');

        return TableDefinition::fromArray(is_array($definition) ? $definition : [], $this->target());
    }

    public function baseVersion(): ?string
    {
        $version = $this->validated('baseVersion');

        return is_string($version) ? $version : null;
    }

    public function planHash(): string
    {
        return (string) $this->validated('planHash');
    }

    private function database(): string
    {
        return (string) $this->validated('database');
    }

    private function schemaName(): ?string
    {
        $schema = $this->validated('schema');

        return is_string($schema) && $schema !== '' ? $schema : null;
    }
}
