<?php

declare(strict_types=1);

namespace Tests\Fixtures\Drivers;

use App\Drivers\Oracle\OracleDriver;
use PDO;

/**
 * OracleDriver whose server monitor reads are answered from a table and whose statements go to
 * $fake.
 */
class OracleMonitorWithAnswers extends OracleDriver
{
    use AnswersMonitorQueries;

    public PDO $fake;

    protected function pdo(): PDO
    {
        return $this->fake;
    }
}
