<?php

declare(strict_types=1);

namespace App\Data\Database\Query;

use JsonSerializable;

/**
 * Cell value for binary or non-UTF-8 data. Only a bounded preview is kept so large
 * BLOBs are never fully loaded into a result set; full download is a separate request.
 */
final readonly class BinaryValue implements JsonSerializable
{
    public const PREVIEW_BYTES = 256;

    public function __construct(
        public int $sizeBytes,
        public string $preview,
    ) {}

    public static function fromBytes(string $bytes): self
    {
        return new self(strlen($bytes), substr($bytes, 0, self::PREVIEW_BYTES));
    }

    /**
     * @return array{type: string, size: int, previewBase64: string, truncated: bool}
     */
    public function jsonSerialize(): array
    {
        return [
            'type' => 'binary',
            'size' => $this->sizeBytes,
            'previewBase64' => base64_encode($this->preview),
            'truncated' => $this->sizeBytes > strlen($this->preview),
        ];
    }
}
