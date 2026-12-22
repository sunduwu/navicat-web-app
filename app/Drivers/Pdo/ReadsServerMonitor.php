<?php

declare(strict_types=1);

namespace App\Drivers\Pdo;

use App\Contracts\Database\ServerMonitorInterface;
use App\Data\Database\Monitor\ServerValue;
use App\Data\Database\Query\BinaryValue;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\ResultColumn;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\NotConnectedException;
use App\Exceptions\Database\QueryExecutionException;

/**
 * What the engines' server monitors have in common (Phase 9C): catalogue reads with a
 * time limit, and values as the monitor shows them.
 */
trait ReadsServerMonitor
{
    /**
     * Rows by lower-case column name.
     *
     * @param  array<int|string, scalar|null>  $bindings
     * @return list<array<string, scalar|null>>
     *
     * @throws DatabaseDriverException
     */
    protected function monitorRows(string $sql, array $bindings = []): array
    {
        $result = $this->executeQuery($sql, $bindings, new QueryOptions(20_000, ServerMonitorInterface::READ_TIMEOUT_SECONDS));
        $names = array_map(static fn (ResultColumn $column): string => strtolower($column->name), $result->columns);

        return array_map(
            static fn (array $row): array => array_combine($names, array_map(static fn (mixed $cell): mixed => $cell instanceof BinaryValue ? null : $cell, $row)),
            $result->rows,
        );
    }

    /**
     * A part the login may not be allowed to read, or that this server version lacks:
     * null instead of an error.
     *
     * @param  array<int|string, scalar|null>  $bindings
     * @return list<array<string, scalar|null>>|null
     *
     * @throws NotConnectedException
     */
    protected function optionalMonitorRows(string $sql, array $bindings = []): ?array
    {
        try {
            return $this->monitorRows($sql, $bindings);
        } catch (QueryExecutionException) {
            return null;
        }
    }

    /**
     * @param  list<array<string, scalar|null>>|null  $rows  With "name" (or "variable_name") and "value".
     * @return array<string, string|null>
     */
    protected function monitorValues(?array $rows): array
    {
        $values = [];
        foreach ($rows ?? [] as $row) {
            $values[(string) ($row['name'] ?? $row['variable_name'] ?? '')] = $this->monitorText($row['value'] ?? null);
        }

        return $values;
    }

    /**
     * @param  array<string, string|null>  $values
     * @return list<ServerValue>
     */
    protected function serverValues(array $values): array
    {
        $list = [];
        foreach ($values as $name => $value) {
            $list[] = new ServerValue((string) $name, $value);
        }

        return $list;
    }

    protected function monitorText(mixed $value): ?string
    {
        return match (true) {
            is_bool($value) => $value ? 'on' : 'off',
            is_scalar($value) => (string) $value,
            default => null,
        };
    }

    /** Text, or null when it is empty. */
    protected function monitorName(mixed $value): ?string
    {
        $text = $this->monitorText($value);

        return $text === null || trim($text) === '' ? null : $text;
    }

    protected function monitorInt(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /** Seconds since something happened; a clock that is a little off gives 0. */
    protected function monitorSeconds(mixed $value): ?int
    {
        return is_numeric($value) ? max(0, (int) $value) : null;
    }

    protected function monitorFloat(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    protected function monitorQuery(mixed $value): ?string
    {
        $text = $this->monitorName($value);

        return $text === null ? null : mb_substr($text, 0, ServerMonitorInterface::QUERY_CHARS);
    }
}
