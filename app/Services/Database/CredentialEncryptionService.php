<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Exceptions\Database\CredentialUnavailableException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use RuntimeException;
use SensitiveParameter;

/**
 * Encrypts saved database credentials at rest (AES-256-GCM, authenticated).
 *
 * A dedicated key (DB_CREDENTIALS_KEY) can be configured so that credentials are not
 * tied to APP_KEY; previous keys allow rotation without losing saved passwords. When no
 * dedicated key is set, APP_KEY is used.
 */
final class CredentialEncryptionService
{
    private readonly Encrypter $encrypter;

    /**
     * @param  string  $key  Raw or "base64:"-prefixed 32-byte key.
     * @param  list<string>  $previousKeys
     */
    public function __construct(#[SensitiveParameter] string $key, #[SensitiveParameter] array $previousKeys = [])
    {
        $this->encrypter = (new Encrypter($this->parseKey($key), 'aes-256-gcm'))
            ->previousKeys(array_map($this->parseKey(...), $previousKeys));
    }

    public function encrypt(#[SensitiveParameter] string $secret): string
    {
        return $this->encrypter->encryptString($secret);
    }

    /**
     * @throws CredentialUnavailableException When the ciphertext was tampered with or the key changed.
     */
    public function decrypt(string $ciphertext): string
    {
        try {
            return $this->encrypter->decryptString($ciphertext);
        } catch (DecryptException) {
            // Never include the payload or the underlying message.
            throw new CredentialUnavailableException;
        }
    }

    private function parseKey(#[SensitiveParameter] string $key): string
    {
        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);

            if ($decoded === false) {
                throw new RuntimeException('The credential encryption key is not valid base64.');
            }

            $key = $decoded;
        }

        if (strlen($key) !== 32) {
            throw new RuntimeException('The credential encryption key must be 32 bytes.');
        }

        return $key;
    }
}
