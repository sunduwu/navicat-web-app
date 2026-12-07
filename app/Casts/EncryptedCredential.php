<?php

declare(strict_types=1);

namespace App\Casts;

use App\Services\Database\CredentialEncryptionService;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Stores a credential encrypted with CredentialEncryptionService; reads decrypt lazily.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
final class EncryptedCredential implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->service()->decrypt((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        // Non-string values fail with a TypeError (strict types) before anything is stored.
        return $this->service()->encrypt($value);
    }

    private function service(): CredentialEncryptionService
    {
        return app(CredentialEncryptionService::class);
    }
}
