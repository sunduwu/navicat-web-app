<?php

declare(strict_types=1);

/*
 * Child process for the query cancellation integration test: connects with a real
 * driver, prints its session id, then runs a slow statement and prints how it ended.
 * Settings come from environment variables (never argv), set by the parent test.
 */

use App\Contracts\Database\DatabaseDriverInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Query\QueryOptions;
use App\Enums\DatabaseType;
use App\Exceptions\Database\DatabaseDriverException;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$env = static fn (string $key): string => is_string(getenv($key)) ? (string) getenv($key) : '';

$class = $env('IT_DRIVER_CLASS');
$driver = new $class;
assert($driver instanceof DatabaseDriverInterface);

$driver->connect(new ConnectionConfig(
    id: 'profile:cancel-child',
    type: DatabaseType::from($env('IT_TYPE')),
    host: $env('IT_HOST'),
    port: (int) $env('IT_PORT'),
    username: $env('IT_USERNAME'),
    password: $env('IT_PASSWORD'),
    database: $env('IT_DATABASE'),
    queryTimeoutSeconds: 30,
));

fwrite(STDOUT, ($driver->sessionId() ?? '')."\n");
fflush(STDOUT);

try {
    $driver->executeQuery($env('IT_SLOW_SQL'), [], new QueryOptions(timeoutSeconds: 30));
    fwrite(STDOUT, "finished\n");
} catch (DatabaseDriverException $exception) {
    fwrite(STDOUT, 'error:'.$exception->errorCode().':'.$exception->getMessage()."\n");
}
