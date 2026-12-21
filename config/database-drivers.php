<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Database Engine Drivers
|--------------------------------------------------------------------------
|
| Maps a DatabaseType value to a class implementing
| App\Contracts\Database\DatabaseDriverInterface. Drivers live in
| app/Drivers/<Engine>/ and are added phase by phase (CLAUDE.md §20).
|
| An engine is usable only when its driver is registered here AND its PHP
| extension is loaded at runtime (App\Contracts\System\ExtensionInspector).
| Engines without a driver are reported as "planned" in the UI.
|
*/

use App\Drivers\CockroachDB\CockroachDbDriver;
use App\Drivers\MariaDB\MariaDbDriver;
use App\Drivers\MySQL\MySqlDriver;
use App\Drivers\Oracle\OracleDriver;
use App\Drivers\PostgreSQL\PostgreSqlDriver;
use App\Drivers\SQLite\SqliteDriver;
use App\Drivers\SQLServer\SqlServerDriver;
use App\Enums\DatabaseType;

return [

    'drivers' => [
        DatabaseType::MySQL->value => MySqlDriver::class,
        DatabaseType::MariaDB->value => MariaDbDriver::class,
        DatabaseType::PostgreSQL->value => PostgreSqlDriver::class,
        DatabaseType::CockroachDB->value => CockroachDbDriver::class,
        DatabaseType::SQLite->value => SqliteDriver::class,
        DatabaseType::SQLServer->value => SqlServerDriver::class,
        // Phase 8C: core only (no designer, object editor, export or import), untested on a real server.
        DatabaseType::Oracle->value => OracleDriver::class,
    ],

];
