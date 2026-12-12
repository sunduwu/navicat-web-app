<?php

declare(strict_types=1);

namespace App\Drivers\Pdo;

use App\Data\Database\Metadata\TriggerInfo;

/**
 * Wording and number rules the engines' SQL exports share.
 */
final class ExportText
{
    /**
     * Whether a number the server sent as text can stand in SQL without quotes. NaN,
     * exponents and -0 cannot without changing.
     */
    public static function isPlainNumber(string $value): bool
    {
        return preg_match('/^-?\d+(\.\d+)?$/', $value) === 1 && preg_match('/^-0+(\.0+)?$/', $value) !== 1;
    }

    /**
     * The line for something the file does not have.
     */
    public static function view(string $name): string
    {
        return sprintf('"%s" is a view: the file has its rows but does not create it.', $name);
    }

    /**
     * @param  list<TriggerInfo>  $triggers  Of the whole database or schema.
     * @return list<string>
     */
    public static function triggers(string $table, array $triggers): array
    {
        $lines = [];

        foreach ($triggers as $trigger) {
            if ($trigger->table === $table) {
                $lines[] = sprintf('The trigger "%s" of "%s" is not in the file.', $trigger->name, $table);
            }
        }

        return $lines;
    }
}
