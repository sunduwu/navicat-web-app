<?php

declare(strict_types=1);

namespace Tests\Fixtures\Drivers;

use App\Exceptions\Database\QueryExecutionException;

/**
 * Answers a driver's server monitor reads from a table of SQL fragments instead of a
 * server. For subclasses of the real drivers.
 */
trait AnswersMonitorQueries
{
    /** @var array<string, list<array<string, scalar|null>>|QueryExecutionException> */
    public array $answers = [];

    /** @var list<string> */
    public array $asked = [];

    protected function monitorRows(string $sql, array $bindings = []): array
    {
        $this->asked[] = $sql;

        foreach ($this->answers as $fragment => $answer) {
            if (stripos($sql, $fragment) !== false) {
                return $answer instanceof QueryExecutionException ? throw $answer : $answer;
            }
        }

        return [];
    }

    public function serverVersion(): ?string
    {
        return '1.2.3';
    }
}
