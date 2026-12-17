<?php

declare(strict_types=1);

namespace App\Data\Import;

use App\Enums\DetectedType;

/**
 * A field of a file, judged by the records that were looked at.
 */
final readonly class DetectedField
{
    /**
     * @param  int  $maxLength  Characters of the longest value.
     * @param  int  $digits  Digits a decimal type needs for the values seen, both sides of the point.
     * @param  int  $scale  Digits after the point, or of a second for a date and time.
     * @param  bool  $nullable  Whether a value was NULL or missing.
     */
    public function __construct(
        public string $name,
        public DetectedType $type,
        public int $maxLength = 0,
        public int $digits = 0,
        public int $scale = 0,
        public bool $nullable = true,
    ) {}
}
