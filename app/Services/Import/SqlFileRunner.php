<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Query\QueryOptions;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Import\ImportFailedException;
use App\Support\Database\ErrorMessageSanitizer;
use App\Support\Sql\SqlDialect;
use App\Support\Sql\SqlFileReader;
use App\Support\Sql\SqlSecretRedactor;
use App\Support\Sql\SqlStatement;

/**
 * Runs an SQL file statement by statement on one connection, and stops at the first
 * error. The file's own transactions are respected; one it leaves open is rolled back.
 * The engine's own rules for what a statement may do (ATTACH on SQLite…) apply, as in
 * the query tab.
 */
final readonly class SqlFileRunner
{
    private const SHOWN_CHARACTERS = 80;

    public function __construct(private ErrorMessageSanitizer $sanitizer) {}

    /**
     * @return list<string> Warnings.
     *
     * @throws ImportFailedException|ImportStopped|DatabaseDriverException
     */
    public function run(DatabaseDriverInterface $driver, string $path, ImportProgress $progress, ?ConnectionConfig $config): array
    {
        $reader = new SqlFileReader($path, SqlDialect::for($driver->type()));
        $number = 0;

        try {
            foreach ($reader->statements() as $statement) {
                $number++;
                $this->assertSupported($statement, $number);

                try {
                    $driver->executeQuery($statement->sql, [], new QueryOptions(maxRows: 1, timeoutSeconds: $progress->remaining()));
                } catch (DatabaseDriverException $exception) {
                    throw new ImportFailedException('statement_failed', sprintf(
                        'Statement %d on line %d failed: %s It starts with: %s',
                        $number,
                        $statement->startLine,
                        rtrim($this->sanitizer->sanitize(SqlSecretRedactor::redact($exception->getMessage()), $config), '.').'.',
                        self::start($statement),
                    ));
                }

                $progress->statement($reader->bytesRead());
            }
        } finally {
            $open = $this->rollBackOpenTransaction($driver);
        }

        // Reached only when the file ended normally.
        return $open ? ['The file left a transaction open at its end. It was rolled back, so the statements after its BEGIN were undone.'] : [];
    }

    /**
     * @throws ImportFailedException
     */
    private function assertSupported(SqlStatement $statement, int $number): void
    {
        if (str_starts_with($statement->sql, '\\')) {
            throw new ImportFailedException('unsupported_statement', sprintf('Statement %d on line %d is a command of the psql program (%s), which a database server does not understand. Remove such lines from the file.', $number, $statement->startLine, strtok($statement->sql, " \t\r\n")));
        }

        if (preg_match('/^COPY\b.+?\bFROM\s+STDIN\b/is', $statement->sql) === 1) {
            throw new ImportFailedException('unsupported_statement', sprintf('Statement %d on line %d is COPY … FROM stdin, whose rows only the psql program can send. Export the data as INSERT statements instead (pg_dump --inserts).', $number, $statement->startLine));
        }
    }

    private function rollBackOpenTransaction(DatabaseDriverInterface $driver): bool
    {
        try {
            if ($driver->isConnected() && $driver->inTransaction()) {
                $driver->rollBackTransaction();

                return true;
            }
        } catch (DatabaseDriverException) {
            // The connection is closed afterwards in any case.
        }

        return false;
    }

    private static function start(SqlStatement $statement): string
    {
        $text = (string) preg_replace('/\s+/', ' ', SqlSecretRedactor::redact(mb_substr($statement->sql, 0, self::SHOWN_CHARACTERS * 4, 'UTF-8')));

        return '“'.mb_strimwidth(mb_scrub($text, 'UTF-8'), 0, self::SHOWN_CHARACTERS, '…', 'UTF-8').'”';
    }
}
