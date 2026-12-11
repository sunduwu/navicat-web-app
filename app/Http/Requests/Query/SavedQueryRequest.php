<?php

declare(strict_types=1);

namespace App\Http\Requests\Query;

use App\Data\Database\Editor\EditorLimits;
use App\Models\ConnectionProfile;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/saved-queries and PUT /api/saved-queries/{savedQuery}
 */
class SavedQueryRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:150', 'regex:/\S/u', 'regex:/^[^\x00-\x1F\x7F]+$/u'],
            'sql' => ['required', 'string', static function (string $attribute, mixed $value, Closure $fail) use ($limits): void {
                if (is_string($value) && (! mb_check_encoding($value, 'UTF-8') || strlen($value) > $limits->maxScriptBytes)) {
                    $fail(sprintf('The SQL must be valid UTF-8 text of at most %d KB.', intdiv($limits->maxScriptBytes, 1024)));
                }
            }],
            'connectionId' => ['nullable', 'integer', function (string $attribute, mixed $value, Closure $fail): void {
                $user = $this->user();

                if ($user instanceof User && ! ConnectionProfile::query()->whereKey($value)->where('user_id', $user->id)->exists()) {
                    $fail('The selected connection does not exist.');
                }
            }],
            'database' => ['nullable', 'string', 'max:255', 'regex:/^[^\x00-\x1F\x7F]+$/u'],
        ];
    }

    /**
     * @return array{name: string, sql: string, connection_profile_id: int|null, database: string|null}
     */
    public function values(): array
    {
        return [
            'name' => trim($this->string('name')->toString()),
            'sql' => $this->string('sql')->toString(),
            'connection_profile_id' => $this->filled('connectionId') ? $this->integer('connectionId') : null,
            'database' => $this->filled('database') ? $this->string('database')->toString() : null,
        ];
    }
}
