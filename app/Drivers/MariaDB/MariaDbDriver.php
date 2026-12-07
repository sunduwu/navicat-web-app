<?php

declare(strict_types=1);

namespace App\Drivers\MariaDB;

use App\Drivers\MySQL\MySqlDriver;
use App\Enums\DatabaseType;

/**
 * MariaDB driver.
 *
 * MariaDB speaks the MySQL protocol and shares most of the information_schema
 * catalogue, so it reuses MySqlDriver. The MariaDB-specific behaviour (statement
 * timeouts via max_statement_time, quoted column defaults, sequences from 10.3) is
 * selected from the *detected* server flavour in MySqlDriver, so it also applies when a
 * MariaDB server is registered as "MySQL". Engine differences that cannot be detected
 * at runtime belong in this class.
 */
class MariaDbDriver extends MySqlDriver
{
    public function type(): DatabaseType
    {
        return DatabaseType::MariaDB;
    }
}
