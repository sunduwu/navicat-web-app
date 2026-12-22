<?php

declare(strict_types=1);

namespace App\Http\Requests\Monitor;

use Illuminate\Foundation\Http\FormRequest;

abstract class SessionRequest extends FormRequest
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
        // The drivers check the exact form of their own ids.
        return ['id' => ['required', 'string', 'max:64', 'regex:/\A[A-Za-z0-9:,]+\z/']];
    }

    public function sessionId(): string
    {
        return $this->string('id')->toString();
    }
}
