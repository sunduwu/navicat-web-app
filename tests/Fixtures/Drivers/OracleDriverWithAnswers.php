<?php

declare(strict_types=1);

namespace Tests\Fixtures\Drivers;

use App\Drivers\Oracle\OracleDriver;
use App\Exceptions\Database\QueryExecutionException;

/**
 * Answers dictionary queries from a table of fragments instead of a server.
 */
class OracleDriverWithAnswers extends OracleDriver
{
    /** @var array<string, list<array<string, mixed>>|QueryExecutionException> */
    public array $answers = [];

    /** @var list<array{string, array<int|string, scalar|null>}> */
    public array $asked = [];

    protected function select(string $sql, array $params = []): array
    {
        $this->asked[] = [$sql, $params];

        foreach ($this->answers as $fragment => $answer) {
            if (stripos($sql, $fragment) !== false) {
                if ($answer instanceof QueryExecutionException) {
                    throw $answer;
                }

                return $answer;
            }
        }

        return [];
    }
}
