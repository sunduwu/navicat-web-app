<?php

declare(strict_types=1);

namespace App\Data\Database\Monitor;

/**
 * One line of the server's status or variables.
 */
final readonly class ServerValue
{
    public function __construct(public string $name, public ?string $value) {}
}
