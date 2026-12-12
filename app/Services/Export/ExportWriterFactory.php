<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\RowExportInterface;
use App\Contracts\System\ExtensionInspector;
use App\Data\Export\SqlExportOptions;
use App\Enums\ExportEncoding;
use App\Enums\ExportFormat;
use App\Enums\SqlExportContent;
use App\Exceptions\Export\ExportFailedException;
use App\Services\Export\Writers\CsvWriter;
use App\Services\Export\Writers\JsonWriter;
use App\Services\Export\Writers\RowWriter;
use App\Services\Export\Writers\SqlWriter;
use App\Services\Export\Writers\TxtWriter;
use App\Services\Export\Writers\XlsxWriter;
use App\Services\Export\Writers\XmlWriter;

/**
 * The writer for a format and the options the user chose (validated when stored).
 */
final readonly class ExportWriterFactory
{
    public function __construct(private ExtensionInspector $extensions) {}

    /**
     * @param  array<string, mixed>  $options
     *
     * @throws ExportFailedException
     */
    public function make(ExportFormat $format, array $options, DatabaseDriverInterface&RowExportInterface $driver, string $tempDirectory): RowWriter
    {
        $header = (bool) ($options['header'] ?? true);
        $encoding = ExportEncoding::tryFrom((string) ($options['encoding'] ?? '')) ?? ExportEncoding::Utf8;

        if ($format->needsZip()) {
            $this->requireZip();
        }

        return match ($format) {
            ExportFormat::Csv => new CsvWriter(
                (string) ($options['delimiter'] ?? ','),
                $header,
                (string) ($options['nullText'] ?? ''),
                (bool) ($options['protectFormulas'] ?? true),
                $encoding,
            ),
            ExportFormat::Txt => new TxtWriter($header, $encoding),
            ExportFormat::Json => new JsonWriter(($options['layout'] ?? 'array') === 'lines'),
            ExportFormat::Xml => new XmlWriter,
            ExportFormat::Sql => $this->sql($driver),
            ExportFormat::Xlsx => new XlsxWriter($header, $tempDirectory),
        };
    }

    public function sql(DatabaseDriverInterface&RowExportInterface $driver): SqlWriter
    {
        return new SqlWriter($driver->exportLiteral(...), $driver->quoteIdentifier(...));
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function sqlOptions(array $options): SqlExportOptions
    {
        return new SqlExportOptions(
            SqlExportContent::tryFrom((string) ($options['content'] ?? '')) ?? SqlExportContent::StructureAndData,
            (bool) ($options['dropTables'] ?? false),
        );
    }

    /**
     * @throws ExportFailedException
     */
    public function requireZip(): void
    {
        if (! $this->extensions->isLoaded('zip')) {
            throw new ExportFailedException('extension_missing', 'This export needs the PHP extension "zip", which the export worker does not have.');
        }
    }
}
