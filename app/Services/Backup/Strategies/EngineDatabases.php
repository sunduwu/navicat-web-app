<?php

declare(strict_types=1);

namespace App\Services\Backup\Strategies;

use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Metadata\TableReference;
use App\Exceptions\Backup\BackupFailedException;
use App\Services\Database\DatabaseConnectionManager;
use Throwable;

/**
 * Creating, finding and emptying databases through the app's own driver connection,
 * for the network engines.
 */
trait EngineDatabases
{
    abstract protected function connections(): DatabaseConnectionManager;

    abstract protected function quote(string $identifier): string;

    /**
     * @param  list<TableReference>  $tables
     * @return list<string>
     */
    abstract protected function emptyTableStatements(array $tables): array;

    public function databaseExists(ConnectionConfig $config, string $name): bool
    {
        foreach ($this->connections()->connection($config)->getDatabases() as $database) {
            if (strcasecmp($database->name, $name) === 0) {
                return true;
            }
        }

        return false;
    }

    public function createDatabase(ConnectionConfig $config, string $name): void
    {
        if ($this->databaseExists($config, $name)) {
            throw new BackupFailedException('database_exists', sprintf('Database %s already exists.', $name));
        }

        try {
            $this->connections()->connection($config)->executeQuery('CREATE DATABASE '.$this->quote($name));
        } catch (Throwable $exception) {
            throw new BackupFailedException('create_database_failed', sprintf('Database %s could not be created: %s', $name, $exception->getMessage()));
        }
    }

    public function emptyTables(ConnectionConfig $config, string $database, array $tables): void
    {
        $driver = $this->connections()->connection($config, $database);
        foreach ($this->emptyTableStatements($tables) as $statement) {
            $driver->executeQuery($statement);
        }
    }
}
