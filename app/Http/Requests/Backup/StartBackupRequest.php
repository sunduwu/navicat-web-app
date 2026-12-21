<?php

declare(strict_types=1);

namespace App\Http\Requests\Backup;

use App\Data\Backup\BackupRequest;
use App\Data\Database\Metadata\TableReference;
use App\Enums\Backup\BackupContent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StartBackupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'database' => ['required', 'string', 'max:255'],
            'tables' => ['nullable', 'array', 'max:500'],
            'tables.*' => ['required', 'array:schema,name'],
            'tables.*.schema' => ['nullable', 'string', 'max:255'],
            'tables.*.name' => ['required', 'string', 'max:255'],
            'content' => ['required', Rule::enum(BackupContent::class)],
        ];
    }

    public function toBackupRequest(): BackupRequest
    {
        /** @var list<array{schema?: string|null, name: string}> $tables */
        $tables = array_values((array) $this->validated('tables', []));

        return new BackupRequest(
            (string) $this->validated('database'),
            array_map(static fn (array $table): TableReference => new TableReference($table['name'], $table['schema'] ?? null), $tables),
            BackupContent::from((string) $this->validated('content')),
        );
    }
}
