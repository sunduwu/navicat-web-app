<?php

declare(strict_types=1);

namespace App\Data\Backup;

/**
 * Whether backups can be made for an engine on this server, and why not.
 */
final readonly class BackupAvailability
{
    /**
     * @param  list<array{tool: string, found: bool, version: string|null}>  $tools
     */
    public function __construct(
        public bool $available,
        public ?string $reason,
        public array $tools,
    ) {}

    /**
     * @return array{available: bool, reason: string|null, tools: list<array{tool: string, found: bool, version: string|null}>}
     */
    public function toArray(): array
    {
        return ['available' => $this->available, 'reason' => $this->reason, 'tools' => $this->tools];
    }
}
