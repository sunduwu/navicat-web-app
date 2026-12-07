<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

/**
 * A saved credential cannot be decrypted: the ciphertext was altered, or the encryption
 * key (DB_CREDENTIALS_KEY / APP_KEY) changed without listing the old key in
 * DB_CREDENTIALS_PREVIOUS_KEYS. The user can fix it by entering the password again.
 */
class CredentialUnavailableException extends DatabaseConnectionException
{
    public function __construct()
    {
        parent::__construct('The saved password could not be decrypted (the encryption key may have changed). Edit the connection and enter the password again.');
    }

    public function errorCode(): string
    {
        return 'credential_unavailable';
    }
}
