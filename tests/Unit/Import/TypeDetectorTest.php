<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use App\Data\Database\Export\RawBytes;
use App\Data\Import\DetectedField;
use App\Data\Import\ImportRecord;
use App\Enums\DetectedType;
use App\Services\Import\TypeDetector;
use App\Support\NumberText;
use PHPUnit\Framework\TestCase;

class TypeDetectorTest extends TestCase
{
    /**
     * @param  list<string|bool|RawBytes|null>  $values
     */
    private function field(array $values): DetectedField
    {
        $detector = new TypeDetector;

        foreach ($values as $index => $value) {
            $detector->add(new ImportRecord($index + 1, ['a' => $value]));
        }

        return $detector->fields()[0];
    }

    public function test_types(): void
    {
        foreach ([
            [['1', '-20'], DetectedType::Integer],
            [['0', '1'], DetectedType::Integer],
            [['1', '2.50'], DetectedType::Decimal],
            [['1e3', '2.5'], DetectedType::Decimal],
            [['00123'], DetectedType::Text],
            [['1', ''], DetectedType::Text],
            [['true', 'FALSE'], DetectedType::Boolean],
            [[true, false], DetectedType::Boolean],
            [[true, '1'], DetectedType::Text],
            [['2024-02-29'], DetectedType::Date],
            [['2023-02-29'], DetectedType::Text],
            [['2024-02-29', '2024-02-29 13:05'], DetectedType::DateTime],
            [['2024-02-29T13:05:00.123'], DetectedType::DateTime],
            [['2024-02-29T13:05:00Z'], DetectedType::Text],
            [['1', 'x'], DetectedType::Text],
            [['1', '2024-02-29'], DetectedType::Text],
            [[null], DetectedType::Text],
            [[new RawBytes('x')], DetectedType::Binary],
        ] as [$values, $type]) {
            $this->assertSame($type, $this->field($values)->type, (string) json_encode($values));
        }
    }

    public function test_sizes(): void
    {
        $decimal = $this->field(['1', '2.50', '-100']);
        $this->assertSame([5, 2], [$decimal->digits, $decimal->scale]);
        $this->assertSame(20, $this->field(['12345678901234567890'])->digits);
        $this->assertSame(3, $this->field(['日本é', 'a'])->maxLength);
        $this->assertFalse($this->field(['a'])->nullable);
        $this->assertTrue($this->field(['a', null])->nullable);
        $this->assertSame(3, $this->field(['2024-02-29 13:05:00.123', '2024-02-29 13:05'])->scale);
        $this->assertSame([0, 0], [$this->field(['2024-02-29', 'x.12'])->scale, $this->field(['2024-02-29'])->digits]);
    }

    public function test_fields_are_listed_in_order_of_appearance(): void
    {
        $detector = new TypeDetector(['x', '2024']);
        $detector->add(new ImportRecord(1, ['x' => '1', '2024' => '1']));
        $detector->add(new ImportRecord(2, ['y' => '1', 'x' => '2']));

        $this->assertSame(['x', '2024', 'y'], array_map(static fn (DetectedField $field): string => $field->name, $detector->fields()));
        $this->assertSame([false, true, true], array_map(static fn (DetectedField $field): bool => $field->nullable, $detector->fields()));
    }

    public function test_numbers_without_an_exponent(): void
    {
        foreach (['1e3' => '1000', '-1.25E+1' => '-12.5', '1.0e-5' => '0.00001', '1.50e1' => '15', '12' => '12', '1.5e0' => '1.5', '0e5' => '0', '1e9999' => '1e9999', 'abc' => 'abc'] as $number => $plain) {
            $this->assertSame($plain, NumberText::plain((string) $number));
        }
    }
}
