<?php

declare(strict_types=1);

namespace App\Services\Export;

use RuntimeException;

/**
 * The export was cancelled, or ended by someone else, while it ran.
 */
final class ExportStopped extends RuntimeException {}
