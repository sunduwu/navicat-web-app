<?php

declare(strict_types=1);

namespace App\Data\Database\Objects;

/**
 * One parameter of a procedure or function, as the catalog reports it.
 */
final readonly class RoutineParameter
{
    /**
     * @param  string  $mode  IN, OUT or INOUT.
     */
    public function __construct(
        public int $position,
        public ?string $name,
        public string $mode,
        public string $type,
    ) {}

    public function takesValue(): bool
    {
        return $this->mode !== 'OUT';
    }

    /**
     * @return array{position: int, name: ?string, mode: string, type: string}
     */
    public function toArray(): array
    {
        return ['position' => $this->position, 'name' => $this->name, 'mode' => $this->mode, 'type' => $this->type];
    }
}
