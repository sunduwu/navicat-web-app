<?php

declare(strict_types=1);

namespace App\Data\Database\Schema;

/**
 * A warning shown in the schema change preview. Destructive warnings (data may be
 * lost) must be acknowledged before the change is applied.
 */
final readonly class SchemaWarning
{
    public function __construct(
        public string $code,
        public string $message,
        public bool $destructive,
    ) {}

    /**
     * @return array{code: string, message: string, destructive: bool}
     */
    public function toArray(): array
    {
        return ['code' => $this->code, 'message' => $this->message, 'destructive' => $this->destructive];
    }
}
