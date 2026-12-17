<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Data\Database\Export\RawBytes;
use App\Data\Import\DetectedField;
use App\Data\Import\ImportRecord;
use App\Enums\DetectedType;
use App\Support\NumberText;

/**
 * Guesses the type of each field from the first records. Careful on purpose: text that
 * would lose something as a number or a date ("00123", a time zone) stays text.
 */
final class TypeDetector
{
    private int $records = 0;

    /** @var array<array-key, array{types: array<string, true>, length: int, whole: int, scale: int, filled: int}> */
    private array $fields = [];

    /**
     * @param  list<string>  $names  Fields known beforehand.
     */
    public function __construct(array $names = [])
    {
        foreach ($names as $name) {
            $this->field($name);
        }
    }

    public function add(ImportRecord $record): void
    {
        $this->records++;

        foreach ($record->values as $name => $value) {
            $this->field($name);

            if ($value === null) {
                continue;
            }

            $field = &$this->fields[$name];
            $field['filled']++;

            if (is_string($value)) {
                $field['length'] = max($field['length'], mb_strlen($value, 'UTF-8'));
            }

            $type = self::type($value);
            $field['types'][$type->value] = true;

            if ($type === DetectedType::DateTime && is_string($value) && preg_match('/\.(\d+)$/', $value, $match) === 1) {
                $field['scale'] = max($field['scale'], strlen($match[1]));
            }

            if (is_string($value) && ($type === DetectedType::Integer || $type === DetectedType::Decimal)) {
                [$whole, $fraction] = explode('.', ltrim(NumberText::plain($value), '-')) + [1 => ''];
                $field['whole'] = max($field['whole'], strlen($whole));
                $field['scale'] = max($field['scale'], strlen($fraction));
            }

            unset($field);
        }
    }

    /**
     * @return list<DetectedField>
     */
    public function fields(): array
    {
        $fields = [];

        foreach ($this->fields as $name => $field) {
            $type = self::common(array_keys($field['types']));
            $number = $type === DetectedType::Integer || $type === DetectedType::Decimal;
            $fields[] = new DetectedField(
                (string) $name,
                $type,
                $field['length'],
                $number ? $field['whole'] + $field['scale'] : 0,
                $number || $type === DetectedType::DateTime ? $field['scale'] : 0,
                $field['filled'] < $this->records || $this->records === 0,
            );
        }

        return $fields;
    }

    private function field(int|string $name): void
    {
        $this->fields[$name] ??= ['types' => [], 'length' => 0, 'whole' => 0, 'scale' => 0, 'filled' => 0];
    }

    /**
     * @param  list<string>  $types
     */
    private static function common(array $types): DetectedType
    {
        sort($types);

        return match (true) {
            count($types) === 1 => DetectedType::from($types[0]),
            $types === [DetectedType::Decimal->value, DetectedType::Integer->value] => DetectedType::Decimal,
            $types === [DetectedType::Date->value, DetectedType::DateTime->value] => DetectedType::DateTime,
            default => DetectedType::Text,
        };
    }

    private static function type(string|bool|RawBytes $value): DetectedType
    {
        if (! is_string($value)) {
            return is_bool($value) ? DetectedType::Boolean : DetectedType::Binary;
        }

        if (preg_match('/^-?(?:0|[1-9]\d*)(\.\d+)?$/D', NumberText::plain($value), $match) === 1) {
            return isset($match[1]) ? DetectedType::Decimal : DetectedType::Integer;
        }

        if (preg_match('/^(\d{4})-(\d\d)-(\d\d)([ T](?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d{1,9})?)?)?$/D', $value, $match) === 1
            && checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            return isset($match[4]) ? DetectedType::DateTime : DetectedType::Date;
        }

        return in_array(strtolower($value), ['true', 'false'], true) ? DetectedType::Boolean : DetectedType::Text;
    }
}
