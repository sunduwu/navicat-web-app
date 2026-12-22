<?php

declare(strict_types=1);

namespace Tests\Fixtures\Drivers;

use App\Drivers\SQLServer\SqlServerDriver;
use PDO;

/**
 * SqlServerDriver whose server monitor reads are answered from a table and whose statements go to
 * $fake.
 */
class SqlServerDriverWithAnswers extends SqlServerDriver
{
    use AnswersMonitorQueries;

    public PDO $fake;

    protected function pdo(): PDO
    {
        return $this->fake;
    }
}
