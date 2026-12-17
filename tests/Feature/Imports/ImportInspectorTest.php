<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Data\Database\Import\ImportColumn;
use App\Data\Database\Import\ImportTable;
use App\Data\Database\Metadata\TableReference;
use App\Enums\ImportFormat;
use App\Enums\ImportStatus;
use App\Enums\ImportValueKind;
use App\Jobs\InspectImport;
use App\Models\DataImport;
use App\Services\Import\ImportInspector;
use App\Services\Import\ImportStorage;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\Drivers\FakeDriver;

final class ImportInspectorTest extends ImportTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FakeDriver::$importTables = ['people' => new ImportTable(new TableReference('people', null, 'shop'), [
            new ImportColumn('id', 'int', ImportValueKind::Integer, null, false, true, false),
            new ImportColumn('name', 'varchar(50)', ImportValueKind::Text, null, true, false, false),
        ], [['id']], true)];
    }

    /**
     * @param  array<string, mixed>  $reader
     */
    private function inspecting(string $content, ImportFormat $format = ImportFormat::Csv, ?string $table = 'people', array $reader = []): DataImport
    {
        $import = $this->import([
            'status' => ImportStatus::Inspecting,
            'format' => $format,
            'target' => ['database' => 'shop', 'schema' => null, 'table' => $table],
            'file_bytes' => strlen($content),
        ]);
        $import->forceFill(['file_path' => 'f'.$import->id, 'options' => ['reader' => $reader]])->save();
        Storage::disk('imports')->put('f'.$import->id, $content);

        return $import;
    }

    private function inspect(DataImport $import): DataImport
    {
        $this->app->make(ImportInspector::class)->inspect($import->id);

        return $import->refresh();
    }

    public function test_fields_types_rows_and_the_table_are_found(): void
    {
        $content = "id,name,joined\n";

        for ($i = 1; $i <= 60; $i++) {
            $content .= "{$i},n{$i},2024-02-0".($i % 9 + 1)."\n";
        }

        $import = $this->inspect($this->inspecting($content));
        $inspection = (array) $import->inspection;

        $this->assertSame([ImportStatus::Ready, null], [$import->status, $import->heartbeat_at]);
        $this->assertNull($inspection['error']);
        $this->assertSame([
            ['name' => 'id', 'type' => 'integer', 'maxLength' => 2, 'nullable' => false, 'suggestedType' => null],
            ['name' => 'name', 'type' => 'text', 'maxLength' => 3, 'nullable' => false, 'suggestedType' => null],
            ['name' => 'joined', 'type' => 'date', 'maxLength' => 10, 'nullable' => false, 'suggestedType' => null],
        ], $inspection['fields']);
        $this->assertCount(50, $inspection['rows']);
        $this->assertSame(['1', 'n1', '2024-02-02'], $inspection['rows'][0]);
        $this->assertSame([], $inspection['sheets']);
        $this->assertSame([], $inspection['badRows']);
        $this->assertSame(FakeDriver::$importTables['people']->version(), $inspection['table']['version']);
        $this->assertSame(['id', 'name'], array_column($inspection['table']['columns'], 'name'));
        $this->assertSame([['id']], $inspection['table']['keys']);
        $this->assertTrue($inspection['table']['transactional']);
        $this->assertTrue(Storage::disk('imports')->exists('f'.$import->id), 'the file stays for the import');
    }

    public function test_a_new_table_gets_suggested_types(): void
    {
        $import = $this->inspect($this->inspecting("id,name\n1,a\n2,\n", table: null));
        $inspection = (array) $import->inspection;

        $this->assertNull($inspection['table']);
        $this->assertSame(['fake_integer', 'fake_text'], array_column($inspection['fields'], 'suggestedType'));
        $this->assertSame([['1', 'a'], ['2', null]], $inspection['rows']);
    }

    public function test_values_are_shown_as_text(): void
    {
        $import = $this->inspect($this->inspecting('[{"a": true, "b": null, "c": 1.50}]', ImportFormat::Json, table: null));

        $this->assertSame([['true', null, '1.50']], ((array) $import->inspection)['rows']);
    }

    public function test_bad_rows_among_the_first_records_are_listed(): void
    {
        $import = $this->inspect($this->inspecting("id,name\n1,a\n2,b,c\n3,d\n"));
        $inspection = (array) $import->inspection;

        $this->assertSame(3, $inspection['badRows'][0]['position']);
        $this->assertCount(2, $inspection['rows']);
    }

    public function test_options_that_do_not_fit_the_file_leave_it_ready(): void
    {
        $import = $this->inspect($this->inspecting("id,name\n1,a\n", ImportFormat::Json));
        $inspection = (array) $import->inspection;

        $this->assertSame(ImportStatus::Ready, $import->status);
        $this->assertNotNull($inspection['error']);
        $this->assertNotSame('', $inspection['error']['message']);
        $this->assertSame([], $inspection['fields']);
        $this->assertTrue(Storage::disk('imports')->exists('f'.$import->id));
    }

    public function test_a_missing_table_is_reported(): void
    {
        FakeDriver::$importTables = [];
        $import = $this->inspect($this->inspecting("id\n1\n"));

        $this->assertSame([ImportStatus::Ready, 'table_not_found'], [$import->status, ((array) $import->inspection)['error']['code']]);
    }

    public function test_an_sql_file_shows_its_first_statements(): void
    {
        $import = $this->inspect($this->inspecting("CREATE TABLE t (a int);\n\nINSERT INTO t VALUES (1);", ImportFormat::Sql, table: null));
        $inspection = (array) $import->inspection;

        $this->assertNull($inspection['error']);
        $this->assertSame([['line' => 1, 'text' => 'CREATE TABLE t (a int)'], ['line' => 3, 'text' => 'INSERT INTO t VALUES (1)']], $inspection['statements']);
        $this->assertSame([], FakeDriver::$log, 'an SQL file is read without connecting');
    }

    public function test_a_cancelled_import_ends(): void
    {
        $import = $this->inspecting("id\n1\n");
        $import->forceFill(['cancel_requested' => true])->save();

        $import = $this->inspect($import);

        $this->assertSame(ImportStatus::Cancelled, $import->status);
        $this->assertSame([], $this->importFiles());
    }

    public function test_revoked_access_ends_the_import(): void
    {
        $import = $this->inspecting("id\n1\n");
        $this->user->forceFill(['is_active' => false])->save();

        $import = $this->inspect($import);

        $this->assertSame([ImportStatus::Failed, 'access_revoked'], [$import->status, $import->error_code]);
        $this->assertSame([], $this->importFiles());
    }

    public function test_a_second_delivery_does_nothing(): void
    {
        $import = $this->inspecting("id\n1\n");
        $import->forceFill(['heartbeat_at' => now()])->save();

        $this->assertSame(ImportStatus::Inspecting, $this->inspect($import)->status);
    }

    public function test_the_job_runs_the_inspector(): void
    {
        $import = $this->inspecting("id\n1\n");

        (new InspectImport($import->id))->handle($this->app->make(ImportInspector::class), $this->app->make(ImportStorage::class));

        $this->assertSame(ImportStatus::Ready, $import->refresh()->status);
    }
}
