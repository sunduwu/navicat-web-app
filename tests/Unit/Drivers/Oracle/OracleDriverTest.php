<?php

declare(strict_types=1);

namespace Tests\Unit\Drivers\Oracle;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectReference;
use App\Drivers\Oracle\OracleDriver;
use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\DriverFeature;
use App\Enums\MaintenanceAction;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\UnsupportedFeatureException;
use PHPUnit\Framework\TestCase;

final class OracleDriverTest extends TestCase
{
    public function test_version_gate(): void
    {
        foreach (['12.2.0.1.0', '19.3.0.0.0', '23.4.0.24.05', '21.3.0.0.0'] as $version) {
            OracleDriver::ensureVersion($version);
        }

        $this->expectException(ConnectionFailedException::class);
        $this->expectExceptionMessage('Oracle 12.2 or later is required.');

        OracleDriver::ensureVersion('12.1.0.2.0');
    }

    public function test_capabilities_are_core_only(): void
    {
        $driver = new OracleDriver;
        $capabilities = $driver->capabilities();

        $this->assertSame(DatabaseType::Oracle, $driver->type());

        foreach ([DriverFeature::Schemas, DriverFeature::Transactions, DriverFeature::Savepoints, DriverFeature::RecordEditing, DriverFeature::StoredProcedures, DriverFeature::StoredFunctions, DriverFeature::Triggers, DriverFeature::MaterializedViews] as $feature) {
            $this->assertTrue($capabilities->supports($feature), $feature->value);
        }

        foreach ([DriverFeature::SchemaEditing, DriverFeature::ObjectEditing, DriverFeature::DataExport, DriverFeature::DataImport, DriverFeature::ReadOnlySessions, DriverFeature::Ssl, DriverFeature::TransactionalDdl, DriverFeature::MultipleDatabases, DriverFeature::QueryCancellation, DriverFeature::Explain] as $feature) {
            $this->assertFalse($capabilities->supports($feature), $feature->value);
        }
    }

    public function test_an_open_oracle_transaction_is_detected(): void
    {
        $driver = new class extends OracleDriver
        {
            /** @var list<array<string, mixed>> */
            public array $answers = [];

            /** @var list<string> */
            public array $asked = [];

            protected function select(string $sql, array $params = []): array
            {
                $this->asked[] = $sql;

                return [array_shift($this->answers) ?? []];
            }

            public function isConnected(): bool
            {
                return true;
            }
        };
        $driver->answers = [['LOCAL_TRANSACTION_ID' => '5.3.1234'], ['LOCAL_TRANSACTION_ID' => null]];

        $this->assertTrue($driver->inTransaction());
        $this->assertFalse($driver->inTransaction());
        $this->assertSame([OracleDriver::OPEN_TRANSACTION_SQL, OracleDriver::OPEN_TRANSACTION_SQL], $driver->asked);
    }

    public function test_closed_features_refuse_without_a_connection(): void
    {
        $driver = new OracleDriver;
        $table = new TableReference('EMP', 'HR', 'ORCLPDB1');
        $object = new ObjectReference('ORCLPDB1', 'HR', DatabaseObjectType::View, 'V');
        $calls = [
            'readTableDefinition' => static fn () => $driver->readTableDefinition($table),
            'referencingForeignKeys' => static fn () => $driver->referencingForeignKeys($table),
            'readObjectDefinition' => static fn () => $driver->readObjectDefinition($object),
            'planMaintenance' => static fn () => $driver->planMaintenance($table, MaintenanceAction::Analyze),
            'routineParameters' => static fn () => $driver->routineParameters(new ObjectReference('ORCLPDB1', 'HR', DatabaseObjectType::Procedure, 'P')),
            'beginExport' => static fn () => $driver->beginExport(10),
            'streamQuery' => static fn () => $driver->streamQuery('SELECT 1 FROM dual'),
            'importTable' => static fn () => $driver->importTable($table),
            'insertRows' => static fn () => $driver->insertRows([]),
            'schemaEditorInfo' => static fn () => $driver->schemaEditorInfo(),
            'objectEditorInfo' => static fn () => $driver->objectEditorInfo(),
        ];

        foreach ($calls as $name => $call) {
            try {
                $call();
                $this->fail($name.' did not refuse.');
            } catch (UnsupportedFeatureException $exception) {
                $this->assertStringContainsString('Oracle Database does not support', $exception->getMessage(), $name);
            }
        }
    }

    public function test_engine_messages_lose_the_client_prefix_and_source_file(): void
    {
        $driver = new class extends OracleDriver
        {
            public function message(\PDOException $exception): string
            {
                return $this->engineMessage($exception);
            }
        };
        $exception = new \PDOException('x');
        $exception->errorInfo = ['HY000', 942, "OCIStmtExecute: ORA-00942: table or view does not exist\n (ext\\pdo_oci\\oci_statement.c:159)"];

        $this->assertSame('ORA-00942: table or view does not exist', $driver->message($exception));
    }
}
