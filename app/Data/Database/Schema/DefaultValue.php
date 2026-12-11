<?php

declare(strict_types=1);

namespace App\Data\Database\Schema;

use App\Enums\DefaultKind;
use App\Exceptions\Database\SchemaChangeRejectedException;

/**
 * A column default in the table designer. `value` is the literal (Literal), the
 * expression (Expression, checked against the engine's allowlist), or the default as
 * read from the database (Preserved); null for None and Null.
 */
final readonly class DefaultValue
{
    public function __construct(
        public DefaultKind $kind,
        public ?string $value = null,
    ) {}

    public static function none(): self
    {
        return new self(DefaultKind::None);
    }

    public static function null(): self
    {
        return new self(DefaultKind::Null);
    }

    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws SchemaChangeRejectedException
     */
    public static function fromArray(array $data): self
    {
        $kind = DefaultKind::tryFrom(DefinitionInput::string($data, 'kind'));

        if ($kind === null) {
            throw DefinitionInput::invalid('default.kind');
        }

        $value = DefinitionInput::nullableString($data, 'value');

        return match ($kind) {
            DefaultKind::None, DefaultKind::Null => new self($kind),
            default => $value === null ? throw DefinitionInput::invalid('default.value') : new self($kind, $value),
        };
    }

    /**
     * @return array{kind: string, value: string|null}
     */
    public function toArray(): array
    {
        return ['kind' => $this->kind->value, 'value' => $this->value];
    }
}
