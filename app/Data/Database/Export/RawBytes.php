<?php

declare(strict_types=1);

namespace App\Data\Database\Export;

/**
 * A whole binary value of an exported row (query results only keep a preview).
 */
final readonly class RawBytes
{
    public function __construct(public string $bytes) {}
}
