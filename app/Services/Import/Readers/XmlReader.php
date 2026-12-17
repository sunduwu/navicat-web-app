<?php

declare(strict_types=1);

namespace App\Services\Import\Readers;

use App\Data\Database\Export\RawBytes;
use App\Data\Import\ImportLimits;
use App\Data\Import\ImportRecord;
use App\Exceptions\Import\ImportFailedException;
use XMLReader as Parser;

/**
 * The children of the root are the rows. A row's fields are its attributes and child
 * elements; <field name="…"> as the exports write it is called by that name. An
 * attribute of a field becomes a field "<element>.<attribute>".
 *
 * A document type is refused before anything it declares can be used, and libxml's own
 * limit of 10 MB for one value stays on.
 */
final class XmlReader implements RecordReader
{
    private const XSI = 'http://www.w3.org/2001/XMLSchema-instance';

    private const XMLNS = 'http://www.w3.org/2000/xmlns/';

    private const TEXT_NODES = [Parser::TEXT, Parser::CDATA, Parser::WHITESPACE, Parser::SIGNIFICANT_WHITESPACE];

    private ?Parser $parser = null;

    private bool $emptyRoot = false;

    private ?bool $previousErrors = null;

    /** @var array<array-key, string|RawBytes|null> */
    private array $values = [];

    private ?string $error = null;

    private int $bytes = 0;

    public function open(string $path): void
    {
        $this->close();

        if (@filesize($path) === 0) {
            throw new ImportFailedException('empty_file', 'The file is empty.');
        }

        $this->previousErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $parser = new Parser;

        if (! @$parser->open($path, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new ImportFailedException('file_unreadable', 'The uploaded file could not be read.');
        }

        $this->parser = $parser;

        do {
            if (! $this->read($parser)) {
                throw new ImportFailedException('invalid_file', 'The file is not an XML document.');
            }
        } while ($parser->nodeType !== Parser::ELEMENT);

        $this->emptyRoot = $parser->isEmptyElement;
    }

    public function fields(): array
    {
        return [];
    }

    public function records(): iterable
    {
        $parser = $this->parser;
        $number = 0;

        while ($parser !== null && ! $this->emptyRoot && $this->read($parser)) {
            if ($parser->nodeType === Parser::ELEMENT) {
                $this->row($parser);

                yield new ImportRecord(++$number, $this->values, $this->error);
            } elseif ($this->hasText($parser)) {
                throw new ImportFailedException('invalid_file', 'The children of the root element must be the rows.');
            }
        }
    }

    public function bytesRead(): int
    {
        return 0; // the parser does not tell
    }

    public function close(): void
    {
        $this->parser?->close();
        $this->parser = null;

        if ($this->previousErrors !== null) {
            libxml_clear_errors();
            libxml_use_internal_errors($this->previousErrors);
            $this->previousErrors = null;
        }
    }

    /**
     * @throws ImportFailedException
     */
    private function row(Parser $parser): void
    {
        $this->values = [];
        $this->error = null;
        $this->bytes = 0;
        $empty = $parser->isEmptyElement;
        $depth = $parser->depth;
        $this->attributes($parser, '');

        while (! $empty && $this->read($parser) && ! ($parser->nodeType === Parser::END_ELEMENT && $parser->depth === $depth)) {
            if ($parser->nodeType === Parser::ELEMENT) {
                $this->field($parser);
            } elseif ($this->hasText($parser)) {
                $this->error ??= 'The row has text outside its fields.';
            }
        }
    }

    /**
     * @throws ImportFailedException
     */
    private function field(Parser $parser): void
    {
        $exported = $parser->localName === 'field' ? $parser->getAttribute('name') : null;
        $name = $exported ?? $parser->localName;
        $null = in_array($parser->getAttributeNs('nil', self::XSI), ['true', '1'], true);
        $base64 = $exported !== null && $parser->getAttribute('encoding') === 'base64';
        $empty = $parser->isEmptyElement;
        $depth = $parser->depth;

        if ($exported === null) {
            $this->attributes($parser, $name.'.');
        }

        $text = '';

        while (! $empty && $this->read($parser) && ! ($parser->nodeType === Parser::END_ELEMENT && $parser->depth === $depth)) {
            if ($parser->nodeType === Parser::ELEMENT) {
                $this->error ??= sprintf('The field “%s” has elements inside it.', $name);
            } elseif (in_array($parser->nodeType, self::TEXT_NODES, true)) {
                $text .= $parser->value;
            }
        }

        $value = $null ? null : $text;

        if ($base64 && ! $null) {
            $bytes = base64_decode($text, true);
            $value = new RawBytes((string) $bytes);

            if ($bytes === false) {
                $this->error ??= sprintf('The field “%s” is not valid base64.', $name);
            }
        }

        $this->add($name, $value, strlen($text));
    }

    /**
     * @throws ImportFailedException
     */
    private function attributes(Parser $parser, string $prefix): void
    {
        while ($parser->moveToNextAttribute()) {
            if ($parser->namespaceURI !== self::XMLNS && $parser->namespaceURI !== self::XSI) {
                $this->add($prefix.$parser->localName, $parser->value, strlen($parser->value));
            }
        }

        $parser->moveToElement();
    }

    /**
     * @throws ImportFailedException
     */
    private function add(string $name, string|RawBytes|null $value, int $bytes): void
    {
        if (array_key_exists($name, $this->values)) {
            $this->error ??= sprintf('The row has the field “%s” more than once.', $name);
        }

        $this->values[$name] = $value;
        $this->bytes += $bytes;

        if (count($this->values) > ImportLimits::MAX_COLUMNS) {
            throw new ImportFailedException('too_many_columns', sprintf('A row of the file has more than %d fields.', ImportLimits::MAX_COLUMNS));
        }

        if ($this->bytes > ImportLimits::MAX_ROW_BYTES) {
            throw new ImportFailedException('row_too_large', sprintf('A row of the file is larger than %d MB.', ImportLimits::MAX_ROW_BYTES / 1048576));
        }
    }

    private function hasText(Parser $parser): bool
    {
        return in_array($parser->nodeType, self::TEXT_NODES, true) && trim($parser->value) !== '';
    }

    /**
     * @throws ImportFailedException
     */
    private function read(Parser $parser): bool
    {
        $read = @$parser->read();

        if ($read && $parser->nodeType === Parser::DOC_TYPE) {
            throw new ImportFailedException('invalid_file', 'The file has a document type (DOCTYPE). Such files are not accepted for security reasons.');
        }

        $error = libxml_get_last_error();

        if ($error !== false && $error->level >= LIBXML_ERR_ERROR) {
            throw new ImportFailedException('invalid_file', sprintf('The file is not valid XML at line %d: %s', $error->line, trim($error->message)));
        }

        return $read;
    }
}
