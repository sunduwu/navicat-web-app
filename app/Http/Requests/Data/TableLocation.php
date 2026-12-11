<?php

declare(strict_types=1);

namespace App\Http\Requests\Data;

use App\Data\Database\Metadata\TableReference;

/**
 * The table fields shared by the table data requests (names are only ever bound or
 * quoted as identifiers; validation rejects control characters and absurd lengths).
 */
trait TableLocation
{
    /** @var list<string> */
    private static array $name = ['string', 'max:128', 'regex:/^[^\x00-\x1F\x7F]+$/u'];

    /**
     * @return array<string, list<mixed>>
     */
    protected function tableRules(): array
    {
        return [
            'database' => ['required', ...self::$name],
            'schema' => ['nullable', ...self::$name],
            'table' => ['required', ...self::$name],
        ];
    }

    public function table(): TableReference
    {
        $schema = $this->validated('schema');

        return new TableReference(
            (string) $this->validated('table'),
            is_string($schema) && $schema !== '' ? $schema : null,
            (string) $this->validated('database'),
        );
    }
}
