<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Enums\ImportFormat;
use App\Enums\ImportStatus;
use App\Enums\Role;
use App\Exceptions\Database\QueryExecutionException;
use App\Models\DataImport;
use App\Services\Import\ImportRunner;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\Drivers\FakeDriver;

final class SqlImportRunnerTest extends ImportTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->recordAudit();
    }

    private function runSql(string $content): DataImport
    {
        $import = $this->import([
            'status' => ImportStatus::Queued,
            'format' => ImportFormat::Sql,
            'name' => 'dump.sql',
            'target' => ['database' => 'shop', 'schema' => null, 'table' => null],
            'file_bytes' => strlen($content),
        ]);
        $import->forceFill(['file_path' => 'f'.$import->id, 'options' => ['plan' => []]])->save();
        Storage::disk('imports')->put('f'.$import->id, $content);
        $this->app->make(ImportRunner::class)->run($import->id);
        $import->refresh();

        $this->assertFalse(Storage::disk('imports')->exists('f'.$import->id));
        $this->assertTrue(FakeDriver::$log === [] || end(FakeDriver::$log) === 'disconnect', 'the connection is closed afterwards');

        return $import;
    }

    /**
     * @return list<string>
     */
    private static function executed(): array
    {
        return array_column(FakeDriver::$executed, 'sql');
    }

    public function test_statements_run_in_order(): void
    {
        $content = "CREATE TABLE t (a int);\nINSERT INTO t VALUES (1);\n-- done\n";
        $import = $this->runSql($content);

        $this->assertSame([ImportStatus::Completed, null], [$import->status, $import->error_code]);
        $this->assertSame(['CREATE TABLE t (a int)', 'INSERT INTO t VALUES (1)'], self::executed());
        $this->assertSame(1, FakeDriver::$executed[0]['options']?->maxRows);
        $this->assertSame([2, strlen($content)], [$import->statements_run, $import->bytes_read]);
        $this->assertSame([], $import->warnings);

        $entry = $this->audited('import.finish');
        $this->assertSame([hash('sha256', $content), 2, 'sql'], [$entry['sha256'], $entry['statements_run'], $entry['format']]);
        $this->assertStringNotContainsString('INSERT', (string) json_encode($this->audit));
    }

    public function test_the_first_error_stops_the_file(): void
    {
        FakeDriver::$queryResults['INSERT INTO t VALUES (2)'] = new QueryExecutionException('Duplicate entry “2” for key PRIMARY');
        $import = $this->runSql("INSERT INTO t VALUES (1);\n\nINSERT INTO t VALUES (2);\nINSERT INTO t VALUES (3);");

        $this->assertSame([ImportStatus::Failed, 'statement_failed'], [$import->status, $import->error_code]);
        $this->assertSame(['INSERT INTO t VALUES (1)', 'INSERT INTO t VALUES (2)'], self::executed());
        $this->assertSame('Statement 2 on line 3 failed: Duplicate entry “2” for key PRIMARY. It starts with: “INSERT INTO t VALUES (2)”', $import->error_message);
        $this->assertSame(1, $import->statements_run);
    }

    public function test_an_open_transaction_is_rolled_back(): void
    {
        $import = $this->runSql("BEGIN;\nINSERT INTO t VALUES (1);");

        $this->assertSame(ImportStatus::Completed, $import->status);
        $this->assertFalse(FakeDriver::$transactionOpen);
        $this->assertStringContainsString('rolled back', implode(' ', (array) $import->warnings));
    }

    public function test_an_open_transaction_is_rolled_back_after_an_error(): void
    {
        FakeDriver::$queryResults['INSERT INTO t VALUES (2)'] = new QueryExecutionException('no');
        $import = $this->runSql("BEGIN;\nINSERT INTO t VALUES (2);");

        $this->assertSame('statement_failed', $import->error_code);
        $this->assertFalse(FakeDriver::$transactionOpen);
    }

    public function test_passwords_are_redacted_from_the_message(): void
    {
        $statement = "CREATE USER bob IDENTIFIED BY 'hunter2secret'";
        FakeDriver::$queryResults[$statement] = new QueryExecutionException("Operation CREATE USER failed near IDENTIFIED BY 'hunter2secret'");
        $import = $this->runSql($statement.';');

        $this->assertSame('statement_failed', $import->error_code);
        $this->assertStringNotContainsString('hunter2secret', (string) $import->error_message);
        $this->assertStringNotContainsString('hunter2secret', (string) json_encode($this->audit));
    }

    public function test_copy_from_stdin_is_explained(): void
    {
        $import = $this->runSql("CREATE TABLE t (a int);\nCOPY public.t (a) FROM stdin;\n1\n\\.\n");

        $this->assertSame('unsupported_statement', $import->error_code);
        $this->assertStringContainsString('pg_dump --inserts', (string) $import->error_message);
        $this->assertSame(['CREATE TABLE t (a int)'], self::executed());
    }

    public function test_psql_commands_are_explained(): void
    {
        $import = $this->runSql("\\connect shop\nSELECT 1;");

        $this->assertSame('unsupported_statement', $import->error_code);
        $this->assertStringContainsString('\\connect', (string) $import->error_message);
        $this->assertSame([], self::executed());
    }

    public function test_permissions_are_checked_again(): void
    {
        $this->user->forceFill(['role' => Role::Developer])->save();
        $import = $this->runSql('SELECT 1;');

        $this->assertSame('access_revoked', $import->error_code);
        $this->assertSame([], self::executed());
    }
}
