<?php

declare(strict_types=1);

namespace App\Http\Requests\Query;

use App\Data\Database\Editor\EditorLimits;
use App\Data\Database\Editor\ScriptRequest;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/connections/{connection}/query
 */
class RunQueryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $limits = app(EditorLimits::class);

        return [
            'runId' => ['required', 'uuid'],
            'sql' => ['required', 'string', $this->maxBytes($limits->maxScriptBytes)],
            'database' => ['nullable', 'string', 'max:255', 'regex:/^[^\x00-\x1F\x7F]+$/u'],
            'maxRows' => ['nullable', 'integer', 'min:1', 'max:'.max(1, (int) config('database-connections.results.hard_max_rows', 50000))],
            'stopOnError' => ['sometimes', 'boolean'],
            'cursor' => ['nullable', 'array:line,column'],
            'cursor.line' => ['required_with:cursor', 'integer', 'min:1'],
            'cursor.column' => ['required_with:cursor', 'integer', 'min:1'],
        ];
    }

    public function script(): ScriptRequest
    {
        $cursor = $this->input('cursor');

        return new ScriptRequest(
            runId: strtolower($this->string('runId')->toString()),
            sql: $this->string('sql')->toString(),
            database: $this->filled('database') ? $this->string('database')->toString() : null,
            maxRows: $this->filled('maxRows') ? $this->integer('maxRows') : null,
            stopOnError: $this->boolean('stopOnError', true),
            cursorLine: is_array($cursor) ? (int) $cursor['line'] : null,
            cursorColumn: is_array($cursor) ? (int) $cursor['column'] : null,
        );
    }

    /**
     * The limit is in bytes (what the server holds), and the text must be valid UTF-8.
     */
    private function maxBytes(int $bytes): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($bytes): void {
            if (! is_string($value)) {
                return;
            }

            if (! mb_check_encoding($value, 'UTF-8')) {
                $fail('The SQL must be valid UTF-8 text.');
            } elseif (strlen($value) > $bytes) {
                $fail(sprintf('The SQL is larger than %d KB.', intdiv($bytes, 1024)));
            }
        };
    }
}
