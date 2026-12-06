<?php

declare(strict_types=1);

namespace App\Data\Database;

use App\Enums\DriverFeature;
use JsonSerializable;

final readonly class DriverCapabilities implements JsonSerializable
{
    /** @var list<DriverFeature> */
    public array $features;

    /**
     * @param  list<DriverFeature>  $features
     * @param  int  $maxIdentifierLength  Longest table/column name the engine accepts.
     */
    public function __construct(array $features, public int $maxIdentifierLength = 64)
    {
        $this->features = array_values(array_unique($features, SORT_REGULAR));
    }

    public function supports(DriverFeature $feature): bool
    {
        return in_array($feature, $this->features, true);
    }

    /**
     * @return array{features: list<string>, maxIdentifierLength: int}
     */
    public function jsonSerialize(): array
    {
        return [
            'features' => array_map(static fn (DriverFeature $feature): string => $feature->value, $this->features),
            'maxIdentifierLength' => $this->maxIdentifierLength,
        ];
    }
}
