<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

use RuntimeException;

/**
 * Base exception for all database-driver failures. Messages must be safe to show to
 * the user: drivers are responsible for stripping credentials/DSNs before throwing.
 */
class DatabaseDriverException extends RuntimeException {}
