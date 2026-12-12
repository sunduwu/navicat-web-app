<?php

declare(strict_types=1);

namespace App\Services\Export\Writers;

use App\Enums\ExportEncoding;

/**
 * What the text formats share: their file.
 */
abstract class TextRowWriter implements RowWriter
{
    protected readonly TextOutput $output;

    public function __construct(ExportEncoding $encoding = ExportEncoding::Utf8)
    {
        $this->output = new TextOutput($encoding);
    }

    public function open(string $path): void
    {
        $this->output->open($path);
    }

    public function endTable(): void {}

    public function close(): void
    {
        $this->output->close();
    }

    public function abort(): void
    {
        $this->output->abort();
    }

    public function bytesWritten(): int
    {
        return $this->output->bytesWritten();
    }

    public function warnings(): array
    {
        return $this->output->warnings();
    }
}
