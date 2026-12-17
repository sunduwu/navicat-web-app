<?php

declare(strict_types=1);

namespace App\Services\Import\Readers;

use App\Data\Import\ImportLimits;
use App\Data\Import\ImportRecord;
use App\Exceptions\Import\ImportFailedException;
use App\Services\Export\Writers\ValueText;
use App\Support\NumberText;
use DateTimeImmutable;
use OpenSpout\Common\Exception\OpenSpoutException;
use OpenSpout\Common\Helper\Escaper\XLSX as Escaper;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\CachingStrategyFactory;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\MemoryLimit;
use OpenSpout\Reader\XLSX\Manager\SharedStringsManager;
use OpenSpout\Reader\XLSX\Manager\StyleManager;
use OpenSpout\Reader\XLSX\Manager\WorkbookRelationshipsManager;
use OpenSpout\Reader\XLSX\Options;
use Throwable;
use XMLReader as Parser;
use ZipArchive;

/**
 * One sheet of an Excel workbook, as the values it stores. An empty cell is NULL: Excel
 * knows no empty text.
 *
 * The sheet itself is read here, cell by cell: OpenSpout's row reader takes text that
 * starts with "=" for a formula, and reads a formula without a stored value as 0. Shared
 * strings and number formats still come from OpenSpout (its @internal managers; the
 * tests show when an upgrade changes them).
 */
final class XlsxReader implements RecordReader
{
    /** Bytes the entries of the file may unpack to. */
    private const MAX_UNPACKED_BYTES = 2147483648;

    private const RELATIONSHIPS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private string $path = '';

    /** @var array<string, string> Sheet name → entry in the ZIP. */
    private array $sheets = [];

    private ?string $entry = null;

    private bool $date1904 = false;

    private ?SharedStringsManager $strings = null;

    private ?StyleManager $styles = null;

    private Escaper $escaper;

    private ?Parser $parser = null;

    private ?bool $previousErrors = null;

    /** @var list<string> */
    private array $names = [];

    /** @var array{int, non-empty-array<int, string|bool|null>, string|null}|null The first row with something in it, when it is data. */
    private ?array $first = null;

    /** @var array<int, bool> Styles that show numbers as dates. */
    private array $dateStyles = [];

    public function __construct(
        private readonly string $tempDirectory,
        private readonly ?string $sheet,
        private readonly bool $header,
    ) {
        $this->escaper = new Escaper;
    }

    public function open(string $path): void
    {
        $this->close();
        $this->path = (string) realpath($path);
        $this->assertWorkbook($path);
        $this->previousErrors = libxml_use_internal_errors(true);

        try {
            $this->readWorkbook();
            $this->entry = $this->sheet === null ? (reset($this->sheets) ?: null) : ($this->sheets[$this->sheet] ?? null);

            if ($this->entry === null) {
                throw new ImportFailedException('invalid_file', $this->sheet === null ? 'The workbook has no sheets.' : sprintf('The workbook has no sheet “%s”.', $this->sheet));
            }

            $options = new Options;
            $options->setTempFolder($this->tempDirectory);
            $relationships = new WorkbookRelationshipsManager($this->path);
            $this->strings = new SharedStringsManager($this->path, $options, $relationships, new CachingStrategyFactory(new MemoryLimit((string) ini_get('memory_limit'))));

            if ($this->strings->hasSharedStrings()) {
                $this->strings->extractSharedStrings();
            }

            $this->styles = new StyleManager($this->path, $relationships->hasStylesXMLFile() ? $relationships->getStylesXMLFilePath() : null);
            $this->parser = $this->openEntry($this->entry);
            $this->start();
        } catch (ImportFailedException $exception) {
            $this->close();

            throw $exception;
        } catch (OpenSpoutException) {
            $this->close();

            throw new ImportFailedException('invalid_file', 'The workbook is damaged or is not an .xlsx file.');
        }
    }

    /**
     * @return list<string>
     */
    public function sheets(): array
    {
        return array_keys($this->sheets);
    }

    public function fields(): array
    {
        return $this->names;
    }

    public function records(): iterable
    {
        if ($this->first !== null) {
            yield $this->record(...$this->first);
            $this->first = null;
        }

        while (($row = $this->nextRow()) !== null) {
            yield $this->record(...$row);
        }
    }

    public function bytesRead(): int
    {
        return 0; // a ZIP is not read from start to end
    }

    public function close(): void
    {
        $this->parser?->close();
        $this->parser = null;

        try {
            $this->strings?->cleanup();
        } catch (Throwable) {
            // nothing left to clean
        }

        $this->strings = null;
        $this->styles = null;
        $this->first = null;
        $this->sheets = $this->names = $this->dateStyles = [];

        if ($this->previousErrors !== null) {
            libxml_clear_errors();
            libxml_use_internal_errors($this->previousErrors);
            $this->previousErrors = null;
        }
    }

    /**
     * The first row that holds something gives the names, or their number.
     *
     * @throws ImportFailedException
     */
    private function start(): void
    {
        $row = $this->nextRow();

        if ($row === null) {
            throw new ImportFailedException('empty_file', 'The sheet is empty.');
        }

        $width = max(array_keys($row[1])) + 1;

        if ($width > ImportLimits::MAX_COLUMNS) {
            throw new ImportFailedException('too_many_columns', sprintf('The sheet has more than %d columns.', ImportLimits::MAX_COLUMNS));
        }

        $names = [];

        for ($index = 0; $index < $width; $index++) {
            $value = $this->header ? ($row[1][$index] ?? null) : null;
            $value = is_bool($value) ? ValueText::of($value) : $value;
            $names[] = $value === null || $value === '' ? 'column'.($index + 1) : $value;
        }

        $this->names = ValueText::uniqueNames($names);
        $this->first = $this->header ? null : $row;
    }

    /**
     * @param  non-empty-array<int, string|bool|null>  $cells  By column index.
     */
    private function record(int $number, array $cells, ?string $error): ImportRecord
    {
        $values = [];

        foreach ($this->names as $index => $name) {
            $values[$name] = $cells[$index] ?? null;
        }

        $width = max(array_keys($cells)) + 1;

        if ($error === null && $width > count($this->names)) {
            $error = sprintf('The row has %d cells, but the sheet has %d columns.', $width, count($this->names));
        }

        return new ImportRecord($number, $values, $error);
    }

    /**
     * The next row with at least one value.
     *
     * @return array{int, non-empty-array<int, string|bool|null>, string|null}|null
     *
     * @throws ImportFailedException
     */
    private function nextRow(): ?array
    {
        $parser = $this->parser;

        while ($parser !== null && $this->read($parser)) {
            if (! self::opens($parser, 'row')) {
                continue;
            }

            $number = (int) $parser->getAttribute('r');
            $cells = [];
            $error = null;

            if (! $parser->isEmptyElement) {
                $depth = $parser->depth;
                $next = 0;

                while ($this->read($parser) && ! self::closes($parser, $depth)) {
                    if (self::opens($parser, 'c')) {
                        $index = self::column($parser->getAttribute('r')) ?? $next;
                        $next = $index + 1;

                        if ($index >= ImportLimits::MAX_COLUMNS) {
                            throw new ImportFailedException('too_many_columns', sprintf('The sheet has more than %d columns.', ImportLimits::MAX_COLUMNS));
                        }

                        $cells[$index] = $this->cell($parser, $index, $error);
                    }
                }
            }

            $filled = array_filter($cells, static fn (string|bool|null $value): bool => $value !== null);

            if ($cells !== [] && ($filled !== [] || $error !== null)) {
                // Empty cells at the end of a row are no columns.
                $last = $filled === [] ? max(array_keys($cells)) : max(array_keys($filled));
                $kept = array_filter($cells, static fn (int $index): bool => $index <= $last, ARRAY_FILTER_USE_KEY);

                if ($kept !== []) {
                    return [$number, $kept, $error];
                }
            }
        }

        return null;
    }

    /**
     * @throws ImportFailedException
     */
    private function cell(Parser $parser, int $index, ?string &$error): string|bool|null
    {
        $type = $parser->getAttribute('t') ?? 'n';
        $style = (int) $parser->getAttribute('s');
        $value = null;
        $inline = '';
        $formula = false;
        // Phonetic hints (<rPh><t>…) are not part of the value.
        $phonetic = null;

        if (! $parser->isEmptyElement) {
            $depth = $parser->depth;

            while ($this->read($parser) && ! self::closes($parser, $depth)) {
                if ($phonetic !== null && self::closes($parser, $phonetic)) {
                    $phonetic = null;
                }

                if (! self::opens($parser)) {
                    continue;
                }

                match ($parser->localName) {
                    'v' => $value = $parser->readString(),
                    'f' => $formula = true,
                    'rPh' => $phonetic = self::isEmpty($parser) ? $phonetic : $parser->depth,
                    't' => $inline .= $phonetic === null ? $parser->readString() : '',
                    default => null,
                };
            }
        }

        if ($type === 'inlineStr') {
            return $this->escaper->unescape($inline);
        }

        if ($value === null) {
            if ($formula) {
                $this->fail($error, $index, 'The formula in “%s” has no value stored with it. Open the file in Excel and save it again.');
            }

            return null;
        }

        try {
            return match ($type) {
                's' => $this->escaper->unescape($this->strings?->getStringAtIndex((int) $value) ?? ''),
                'str' => $this->escaper->unescape($value),
                'b' => $value === '1',
                'd' => $value,
                'e' => $this->fail($error, $index, 'The cell in “%s” holds an error: '.str_replace('%', '%%', $value).'.'),
                default => $this->number($value, $style, $index, $error),
            };
        } catch (OpenSpoutException) {
            return $this->fail($error, $index, 'The cell in “%s” refers to text the workbook does not have.');
        }
    }

    private function number(string $text, int $style, int $index, ?string &$error): ?string
    {
        if (! is_numeric($text)) {
            return $this->fail($error, $index, 'The cell in “%s” holds no valid number.');
        }

        $this->dateStyles[$style] ??= $style !== 0 && ($this->styles?->shouldFormatNumericValueAsDate($style) ?? false);

        return $this->dateStyles[$style] ? $this->date((float) $text) : NumberText::plain($text);
    }

    private function date(float $serial): string
    {
        $days = (int) floor($serial);
        $seconds = (int) round(($serial - $days) * 86400);

        if ($seconds === 86400) {
            $days++;
            $seconds = 0;
        }

        $date = (new DateTimeImmutable($this->date1904 ? '1904-01-01' : '1899-12-30'))->modify(sprintf('%+d days %+d seconds', $days, $seconds));

        return match (true) {
            $days === 0 && ! $this->date1904 => $date->format('H:i:s'),
            $seconds === 0 => $date->format('Y-m-d'),
            default => $date->format('Y-m-d H:i:s'),
        };
    }

    /**
     * @param  string  $message  With one %s for the column's name.
     *
     * @param-out string $error
     */
    private function fail(?string &$error, int $index, string $message): null
    {
        $error ??= sprintf($message, $this->names[$index] ?? 'column'.($index + 1));

        return null;
    }

    /**
     * Whether the parser is at the start of an element (of this name). A call, so that
     * the parser's state is read anew after each read().
     */
    private static function opens(Parser $parser, ?string $name = null): bool
    {
        return $parser->nodeType === Parser::ELEMENT && ($name === null || $parser->localName === $name);
    }

    private static function closes(Parser $parser, int $depth): bool
    {
        return $parser->nodeType === Parser::END_ELEMENT && $parser->depth === $depth;
    }

    private static function isEmpty(Parser $parser): bool
    {
        return $parser->isEmptyElement;
    }

    /**
     * "AB12" → 27. Null when there is no reference.
     */
    private static function column(?string $reference): ?int
    {
        if ($reference === null || preg_match('/^([A-Z]{1,3})\d*$/', $reference, $match) !== 1) {
            return null;
        }

        $index = 0;

        foreach (str_split($match[1]) as $letter) {
            $index = $index * 26 + ord($letter) - 64;
        }

        return $index - 1;
    }

    /**
     * Sheets, in workbook order, and the date system.
     *
     * @throws ImportFailedException
     */
    private function readWorkbook(): void
    {
        $targets = [];
        $parser = $this->openEntry('xl/_rels/workbook.xml.rels');

        while ($this->read($parser)) {
            if (self::opens($parser, 'Relationship')) {
                $target = (string) $parser->getAttribute('Target');
                $targets[(string) $parser->getAttribute('Id')] = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
            }
        }

        $parser->close();
        $parser = $this->openEntry('xl/workbook.xml');

        while ($this->read($parser)) {
            if (! self::opens($parser)) {
                continue;
            }

            if ($parser->localName === 'workbookPr') {
                $this->date1904 = in_array($parser->getAttribute('date1904'), ['1', 'true'], true);
            } elseif ($parser->localName === 'sheet') {
                $target = $targets[(string) $parser->getAttributeNs('id', self::RELATIONSHIPS)] ?? null;

                if ($target !== null) {
                    $this->sheets[(string) $parser->getAttribute('name')] = $target;
                }
            }
        }

        $parser->close();
    }

    /**
     * @throws ImportFailedException
     */
    private function openEntry(string $entry): Parser
    {
        $parser = new Parser;

        if (! @$parser->open('zip://'.$this->path.'#'.$entry, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new ImportFailedException('invalid_file', 'The workbook is damaged or is not an .xlsx file.');
        }

        return $parser;
    }

    /**
     * @phpstan-impure
     *
     * @throws ImportFailedException
     */
    private function read(Parser $parser): bool
    {
        $read = @$parser->read();

        if ($read && $parser->nodeType === Parser::DOC_TYPE) {
            throw new ImportFailedException('invalid_file', 'The workbook has a document type (DOCTYPE). Such files are not accepted for security reasons.');
        }

        $error = libxml_get_last_error();

        if ($error !== false && $error->level >= LIBXML_ERR_ERROR) {
            libxml_clear_errors();

            throw new ImportFailedException('invalid_file', 'The workbook is damaged or is not an .xlsx file.');
        }

        return $read;
    }

    /**
     * A workbook, and not a "ZIP bomb" by the sizes its directory announces; the ZIP
     * library does not unpack more than that.
     *
     * @throws ImportFailedException
     */
    private function assertWorkbook(string $path): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new ImportFailedException('invalid_file', 'The file is not an Excel workbook (.xlsx).');
        }

        $bytes = 0;

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $bytes += (int) ($zip->statIndex($index)['size'] ?? 0);
        }

        $workbook = $zip->locateName('xl/workbook.xml') !== false && $zip->locateName('xl/_rels/workbook.xml.rels') !== false;
        $zip->close();

        if (! $workbook) {
            throw new ImportFailedException('invalid_file', 'The file is not an Excel workbook (.xlsx).');
        }

        if ($bytes > self::MAX_UNPACKED_BYTES) {
            throw new ImportFailedException('file_too_large', 'The workbook unpacks to more than 2 GB. Save the sheet as CSV instead.');
        }
    }
}
