<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Contracts\System\ExtensionInspector;
use App\Enums\ExportEncoding;
use App\Enums\ImportFormat;
use App\Exceptions\Import\ImportFailedException;
use App\Services\Import\Readers\CsvReader;
use App\Services\Import\Readers\JsonReader;
use App\Services\Import\Readers\RecordReader;
use App\Services\Import\Readers\TxtReader;
use App\Services\Import\Readers\XlsxReader;
use App\Services\Import\Readers\XmlReader;

final readonly class ReaderFactory
{
    public function __construct(private ExtensionInspector $extensions) {}

    /**
     * @param  array<string, mixed>  $options  delimiter, header, encoding, nullText, undoFormulaProtection, sheet
     *
     * @throws ImportFailedException
     */
    public function make(ImportFormat $format, array $options, string $tempDirectory): RecordReader
    {
        $header = (bool) ($options['header'] ?? true);
        $encoding = ExportEncoding::tryFrom((string) ($options['encoding'] ?? '')) ?? ExportEncoding::Utf8;

        if ($format->needsZip() && ! $this->extensions->isLoaded('zip')) {
            throw new ImportFailedException('extension_missing', 'This import needs the PHP extension "zip", which the worker does not have.');
        }

        return match ($format) {
            ImportFormat::Csv => new CsvReader(
                (string) ($options['delimiter'] ?? ','),
                $header,
                $encoding,
                (string) ($options['nullText'] ?? ''),
                (bool) ($options['undoFormulaProtection'] ?? false),
            ),
            ImportFormat::Txt => new TxtReader($header, $encoding),
            ImportFormat::Json => new JsonReader,
            ImportFormat::Xml => new XmlReader,
            ImportFormat::Xlsx => new XlsxReader($tempDirectory, isset($options['sheet']) ? (string) $options['sheet'] : null, $header),
            ImportFormat::Sql => throw new ImportFailedException('invalid_format', 'An SQL file has no rows to read.'),
        };
    }
}
