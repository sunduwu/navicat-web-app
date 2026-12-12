<?php

declare(strict_types=1);

namespace App\Http\Requests\Objects;

use App\Data\Database\Objects\ObjectReference;
use App\Enums\DatabaseObjectType;
use Illuminate\Validation\Rule;

/**
 * Where an object editor request points: database, schema, kind and (for an existing
 * object) its name, plus a trigger's table and a routine's lookup name. Names are only
 * ever bound or quoted as identifiers; validation rejects control characters.
 */
trait ObjectLocation
{
    /** @var list<string> */
    private static array $objectName = ['string', 'max:128', 'regex:/^[^\x00-\x1F\x7F]+$/u'];

    /** The kinds the object editor handles. */
    public const KINDS = ['view', 'materialized_view', 'procedure', 'function', 'trigger'];

    /**
     * @return array<string, list<mixed>>
     */
    protected function locationRules(bool $nameRequired = false): array
    {
        return [
            'database' => ['required', ...self::$objectName],
            'schema' => ['nullable', ...self::$objectName],
            'kind' => ['required', Rule::in(self::KINDS)],
            'name' => [$nameRequired ? 'required' : 'nullable', ...self::$objectName],
            'table' => [Rule::requiredIf(fn (): bool => $this->input('kind') === 'trigger' && $this->filled('name')), 'nullable', ...self::$objectName],
            'lookupName' => ['nullable', ...self::$objectName],
        ];
    }

    public function kind(): DatabaseObjectType
    {
        return DatabaseObjectType::from((string) $this->validated('kind'));
    }

    /**
     * The object the request names; null when it names none (a new object).
     */
    public function existing(): ?ObjectReference
    {
        $name = $this->validated('name');

        return is_string($name) && $name !== '' ? $this->location()->withName($name) : null;
    }

    /**
     * The location, with the name when one was given ('' otherwise).
     */
    public function location(): ObjectReference
    {
        $text = function (string $key): ?string {
            $value = $this->validated($key);

            return is_string($value) && $value !== '' ? $value : null;
        };

        return new ObjectReference(
            (string) $this->validated('database'),
            $text('schema'),
            $this->kind(),
            $text('name') ?? '',
            $text('table'),
            $text('lookupName'),
        );
    }
}
