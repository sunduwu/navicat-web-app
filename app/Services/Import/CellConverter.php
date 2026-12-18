<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Data\Database\Export\RawBytes;
use App\Data\Database\Import\ImportColumn;
use App\Drivers\SQLServer\SqlServerValues;
use App\Enums\DatabaseType;
use App\Enums\ImportDateOrder;
use App\Enums\ImportValueKind;
use App\Exceptions\Import\ValueRejected;
use App\Support\NumberText;

/**
 * Turns a value of a file into what a column takes, or refuses it. A value is stored as
 * it was in the file or not at all: nothing is cut, rounded or replaced, also where a
 * server would do so without an error (decimals past the scale, fractions of a second,
 * SQLite's numbers).
 */
final readonly class CellConverter
{
    /** Significant digits a double, and so SQLite's NUMERIC, keeps exactly. */
    private const SQLITE_DIGITS = 15;

    private const NUMBER = '/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)(?:[eE][+-]?\d+)?$/D';

    private const TIME = '(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d+)?)?';

    public function __construct(
        private DatabaseType $engine,
        private ImportDateOrder $dateOrder,
    ) {}

    /**
     * @throws ValueRejected
     */
    public function convert(string|bool|RawBytes|null $value, ImportColumn $column): string|int|bool|RawBytes|null
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof RawBytes && $column->kind !== ImportValueKind::Binary) {
            $value = mb_check_encoding($value->bytes, 'UTF-8') ? $value->bytes : throw new ValueRejected('The value is bytes, not text (UTF-8).');
        }

        $converted = match ($column->kind) {
            ImportValueKind::Integer => $this->integer($value, $column),
            ImportValueKind::Decimal => $this->decimal($value, $column->scale),
            ImportValueKind::Float => $this->float($value),
            ImportValueKind::Boolean => self::boolean($value) ?? throw new ValueRejected(self::quote($value).' is not true or false.'),
            ImportValueKind::Date, ImportValueKind::DateTime, ImportValueKind::Time => $this->moment($value, $column),
            ImportValueKind::Binary => self::bytes($value),
            ImportValueKind::Text, ImportValueKind::Other => is_bool($value) ? ($value ? 'true' : 'false') : $value,
        };

        // What SQL Server would store changed, without an error: text outside the column's
        // code page, datetime milliseconds, money beyond four decimals.
        if ($this->engine === DatabaseType::SQLServer && is_string($converted)) {
            $problem = SqlServerValues::check($converted, $column->dataType, $column->collation, $column->codePage);

            if ($problem !== null) {
                throw new ValueRejected($problem);
            }
        }

        return $converted;
    }

    private function integer(string|bool|RawBytes $value, ImportColumn $column): int|string
    {
        if (is_bool($value)) {
            return (int) $value;
        }

        $text = trim(self::text($value));

        // MySQL's BOOLEAN is tinyint(1).
        if (preg_match('/^tinyint\s*\(\s*1\s*\)/i', $column->dataType) === 1 && ! is_numeric($text) && ($flag = self::boolean($text)) !== null) {
            return (int) $flag;
        }

        $number = self::number($text);
        [$whole, $fraction] = explode('.', $number ?? '.1') + [1 => ''];

        // "3.0" is a whole number.
        if ($number === null || trim($fraction, '0') !== '') {
            throw new ValueRejected(self::quote($value).' is not a whole number.');
        }

        $number = $whole === '-0' ? '0' : $whole;

        $int = filter_var($number, FILTER_VALIDATE_INT);

        if (is_int($int)) {
            return $int;
        }

        if ($this->engine === DatabaseType::SQLite) {
            throw new ValueRejected(self::quote($value).' is too large for an integer column of SQLite, which would keep it rounded.');
        }

        return $number; // the server judges its range
    }

    private function decimal(string|bool|RawBytes $value, ?int $scale): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $number = self::number(trim(self::text($value))) ?? throw new ValueRejected(self::quote($value).' is not a number.');
        [$whole, $fraction] = explode('.', $number) + [1 => ''];

        if ($scale !== null && strlen($fraction) > $scale) {
            if (trim(substr($fraction, $scale), '0') !== '') {
                throw new ValueRejected(sprintf('%s has more than %d digits after the point.', self::quote($value), $scale));
            }

            $fraction = substr($fraction, 0, $scale);
            $number = $whole.($fraction === '' ? '' : '.'.$fraction);
        }

        if ($this->engine === DatabaseType::SQLite && strlen(ltrim(str_replace(['-', '.'], '', $number), '0')) > self::SQLITE_DIGITS) {
            throw new ValueRejected(sprintf('%s has more than %d digits, which SQLite would keep rounded.', self::quote($value), self::SQLITE_DIGITS));
        }

        return $number;
    }

    private function float(string|bool|RawBytes $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $text = trim(self::text($value));

        if (preg_match(self::NUMBER, $text) === 1) {
            return $text;
        }

        if ($this->engine === DatabaseType::PostgreSQL && preg_match('/^(?:nan|[+-]?inf(?:inity)?)$/iD', $text) === 1) {
            return $text;
        }

        throw new ValueRejected(self::quote($value).' is not a number.');
    }

    private function moment(string|bool|RawBytes $value, ImportColumn $column): string
    {
        $text = is_string($value) ? trim($value) : throw new ValueRejected(self::quote($value).' is not a '.self::momentName($column->kind).'.');

        if ($column->kind !== ImportValueKind::Time && $this->dateOrder !== ImportDateOrder::Iso) {
            $text = $this->ordered($text, $column, $value);
        } elseif ($this->engine === DatabaseType::SQLite) {
            self::assertSqliteMoment($text, $column, $value);
        } else {
            self::assertKept($text, $column, $value);
        }

        return self::fraction($text, $column, $value);
    }

    /**
     * What MySQL, MariaDB and PostgreSQL would drop without an error: the time of a date,
     * and the time zone of a column that has none (only PostgreSQL's "with time zone" keeps it).
     */
    private static function assertKept(string $text, ImportColumn $column, string $value): void
    {
        if ($column->kind === ImportValueKind::Date && preg_match('/\d[ T]\d{1,2}:\d/', $text) === 1) {
            throw new ValueRejected(self::quote($value).' has a time, which a date column does not keep.');
        }

        if ($column->kind === ImportValueKind::DateTime
            && preg_match('/\d:\d\d(?::\d\d(?:\.\d+)?)?\s*(?:Z|[+-]\d\d(?::?\d\d)?)$/iD', $text) === 1
            && ! str_contains(strtolower($column->dataType), 'with time zone')
            && ! str_starts_with(strtolower($column->dataType), 'timestamptz')
            && ! str_starts_with(strtolower($column->dataType), 'datetimeoffset')) {
            throw new ValueRejected(self::quote($value).' has a time zone, which this column does not keep.');
        }
    }

    /**
     * A date in the order the user chose, as ISO.
     */
    private function ordered(string $text, ImportColumn $column, string $value): string
    {
        $time = $column->kind === ImportValueKind::DateTime ? '(?:[ T]('.self::TIME.'))?' : '';

        if (preg_match('/^(\d{1,2})([\/.-])(\d{1,2})\2(\d{4})'.$time.'$/D', $text, $match) !== 1) {
            throw new ValueRejected(sprintf('%s is not a %s (%s).', self::quote($value), self::momentName($column->kind), $this->dateOrder->label()));
        }

        [$day, $month] = $this->dateOrder === ImportDateOrder::Dmy ? [(int) $match[1], (int) $match[3]] : [(int) $match[3], (int) $match[1]];

        if (! checkdate($month, $day, (int) $match[4])) {
            throw new ValueRejected(sprintf('%s is not a %s (%s).', self::quote($value), self::momentName($column->kind), $this->dateOrder->label()));
        }

        $date = sprintf('%s-%02d-%02d', $match[4], $month, $day);

        if ($column->kind === ImportValueKind::Date) {
            return $date;
        }

        $clock = $match[5] ?? '00:00:00';

        return $date.' '.(strlen($clock) === 5 ? $clock.':00' : $clock);
    }

    /**
     * SQLite keeps any text: only its own forms are taken, an ISO text or a number.
     */
    private static function assertSqliteMoment(string $text, ImportColumn $column, string $value): void
    {
        if (preg_match('/^-?\d+(?:\.\d+)?$/D', $text) === 1 && $column->kind !== ImportValueKind::Time) {
            return; // a Julian day or a Unix time
        }

        $pattern = match ($column->kind) {
            ImportValueKind::Date => '/^(\d{4})-(\d\d)-(\d\d)$/D',
            ImportValueKind::Time => '/^'.self::TIME.'$/D',
            default => '/^(\d{4})-(\d\d)-(\d\d)(?:[ T]'.self::TIME.'(?:Z|[+-]\d\d:\d\d)?)?$/D',
        };

        if (preg_match($pattern, $text, $match) !== 1 || (isset($match[1]) && ! checkdate((int) $match[2], (int) $match[3], (int) $match[1]))) {
            throw new ValueRejected(self::quote($value).' is not a '.self::momentName($column->kind).' in ISO form (YYYY-MM-DD hh:mm:ss).');
        }
    }

    /**
     * Fractions of a second within the column's digits, without the zeros past them.
     */
    private static function fraction(string $text, ImportColumn $column, string $value): string
    {
        if ($column->kind === ImportValueKind::Date || $column->scale === null
            || preg_match('/(\d:\d\d)\.(\d+)/', $text, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return $text;
        }

        $digits = $match[2][0];
        $kept = rtrim($digits, '0');

        if (strlen($kept) > $column->scale) {
            throw new ValueRejected(sprintf('%s has more than %d digits of a second.', self::quote($value), $column->scale));
        }

        $start = $match[2][1] - 1; // the point

        return substr($text, 0, $start).($kept === '' ? '' : '.'.$kept).substr($text, $match[2][1] + strlen($digits));
    }

    private static function bytes(string|bool|RawBytes $value): RawBytes
    {
        if ($value instanceof RawBytes) {
            return $value;
        }

        $text = is_string($value) ? trim($value) : '';

        if (preg_match('/^0[xX]((?:[0-9a-fA-F]{2})*)$/D', $text, $match) !== 1) {
            throw new ValueRejected(self::quote($value).' is not bytes written as 0x and hexadecimal digits.');
        }

        return new RawBytes((string) hex2bin($match[1]));
    }

    private static function boolean(string|bool|RawBytes $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return match (strtolower(trim(self::text($value)))) {
            'true', 't', 'yes', 'y', '1' => true,
            'false', 'f', 'no', 'n', '0' => false,
            default => null,
        };
    }

    /**
     * A plain number without an exponent, a sign only when negative, and a 0 before a
     * point that starts it; null when the text is not a number.
     */
    private static function number(string $text): ?string
    {
        if (preg_match(self::NUMBER, $text) !== 1) {
            return null;
        }

        $number = NumberText::plain(ltrim($text, '+'));

        if (preg_match('/^(-?)(\d*)(?:\.(\d*))?$/D', $number, $match) !== 1) {
            return null; // an exponent too large to write out
        }

        $whole = ltrim($match[2], '0');
        $fraction = $match[3] ?? '';
        // "1.50" keeps its zero, for a decimal column.
        $number = ($whole === '' ? '0' : $whole).($fraction === '' ? '' : '.'.$fraction);

        return ($match[1] === '-' && trim($number, '0.') !== '' ? '-' : '').$number;
    }

    private static function text(string|RawBytes $value): string
    {
        return $value instanceof RawBytes ? $value->bytes : $value;
    }

    private static function momentName(ImportValueKind $kind): string
    {
        return match ($kind) {
            ImportValueKind::Date => 'date',
            ImportValueKind::Time => 'time of day',
            default => 'date and time',
        };
    }

    /**
     * The value in a message, shortened.
     */
    private static function quote(string|bool|RawBytes $value): string
    {
        $text = match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            $value instanceof RawBytes => '0x'.strtoupper(bin2hex(substr($value->bytes, 0, 30))),
            default => $value,
        };

        return '“'.mb_strimwidth(mb_scrub($text, 'UTF-8'), 0, 60, '…', 'UTF-8').'”';
    }
}
