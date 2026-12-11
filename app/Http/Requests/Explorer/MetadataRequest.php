<?php

declare(strict_types=1);

namespace App\Http\Requests\Explorer;

use App\Data\Database\Metadata\TableReference;
use App\Enums\DatabaseObjectType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Query parameters of the explorer metadata endpoints.
 *
 * Object names travel as query parameters (not path segments) so names containing "/",
 * "." or spaces work. They are only ever passed to drivers as bound parameters or quoted
 * identifiers; this validation just rejects control characters and absurd lengths.
 * Authorization is done by the controller (ConnectionProfilePolicy "use").
 */
class MetadataRequest extends FormRequest
{
    private const NAME = ['string', 'max:128', 'regex:/^[^\x00-\x1F\x7F]+$/u'];

    /** Object types the definition endpoint serves. */
    private const DEFINITION_TYPES = [DatabaseObjectType::Procedure, DatabaseObjectType::Function, DatabaseObjectType::Trigger];

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $endpoint = (string) str((string) $this->route()?->getName())->afterLast('.');
        $isDefinition = $endpoint === 'definition';

        return [
            'database' => $endpoint === 'databases' ? ['prohibited'] : ['required', ...self::NAME],
            'schema' => ['nullable', ...self::NAME],
            'table' => match (true) {
                $endpoint === 'structure' => ['required', ...self::NAME],
                $isDefinition => ['required_if:type,trigger', 'prohibited_unless:type,trigger', ...self::NAME],
                default => ['prohibited'],
            },
            'type' => $isDefinition
                ? ['required', Rule::in(array_map(static fn (DatabaseObjectType $type): string => $type->value, self::DEFINITION_TYPES))]
                : ['prohibited'],
            'name' => $isDefinition ? ['required', ...self::NAME] : ['prohibited'],
            'q' => $endpoint === 'search' ? ['required', 'regex:/\S/u', ...self::NAME] : ['prohibited'],
            'refresh' => ['sometimes', 'boolean'],
        ];
    }

    public function database(): string
    {
        return (string) $this->validated('database');
    }

    public function schema(): ?string
    {
        $schema = $this->validated('schema');

        return is_string($schema) && $schema !== '' ? $schema : null;
    }

    public function table(): TableReference
    {
        return new TableReference((string) $this->validated('table'), $this->schema(), $this->database());
    }

    /** Definition endpoint: procedure, function or trigger. */
    public function objectType(): DatabaseObjectType
    {
        return DatabaseObjectType::from((string) $this->validated('type'));
    }

    /** Definition endpoint: a routine's specificName or a trigger's name. */
    public function objectName(): string
    {
        return (string) $this->validated('name');
    }

    /** Definition endpoint: the table a trigger belongs to. */
    public function tableName(): ?string
    {
        $table = $this->validated('table');

        return is_string($table) ? $table : null;
    }

    public function searchQuery(): string
    {
        return trim((string) $this->validated('q'));
    }

    /**
     * True when the user asked to bypass the metadata cache (explorer "Refresh").
     */
    public function refresh(): bool
    {
        return $this->boolean('refresh');
    }
}
