<?php

declare(strict_types=1);

namespace App\Services\Import;

use RuntimeException;

/**
 * The import was cancelled, or ended by someone else, while a worker had it.
 */
final class ImportStopped extends RuntimeException {}
