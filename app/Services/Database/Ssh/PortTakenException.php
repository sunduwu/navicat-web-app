<?php

declare(strict_types=1);

namespace App\Services\Database\Ssh;

use RuntimeException;

/**
 * Internal: the local port chosen for a tunnel was taken before ssh could bind it.
 */
final class PortTakenException extends RuntimeException {}
