<?php

declare(strict_types=1);

namespace App\Data\Backup;

/**
 * How a restore ended when it did not fail: the warnings it gave, if any.
 */
final readonly class RestoreOutcome
{
    /**
     * @param  list<string>  $warnings
     */
    public function __construct(public array $warnings = []) {}
}
