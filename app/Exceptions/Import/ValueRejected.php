<?php

declare(strict_types=1);

namespace App\Exceptions\Import;

use RuntimeException;

/**
 * A value of a file that its column cannot take as it is. The message says why, for the
 * report of bad rows.
 */
final class ValueRejected extends RuntimeException {}
