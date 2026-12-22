<?php

declare(strict_types=1);

namespace App\Data\Database\Monitor;

final readonly class VariableList
{
    /**
     * @param  list<ServerValue>  $variables
     */
    public function __construct(public array $variables, public ?string $notice = null) {}
}
