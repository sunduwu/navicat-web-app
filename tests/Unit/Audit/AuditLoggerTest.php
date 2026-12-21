<?php

declare(strict_types=1);

namespace Tests\Unit\Audit;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Tests\TestCase;

class AuditLoggerTest extends TestCase
{
    use RefreshDatabase;

    private TestHandler $file;

    private function logger(): AuditLogger
    {
        $this->file = new TestHandler;

        return new AuditLogger(new Logger('audit', [$this->file]), Request::create('/', 'POST', server: ['REMOTE_ADDR' => '10.1.2.3']));
    }

    public function test_record_writes_a_row_and_the_file(): void
    {
        $user = User::factory()->create();

        $this->logger()->record('connection.updated', $user, ['connection_id' => 7, 'subject_type' => 'export', 'subject_id' => 42, 'fields' => 'host']);

        $row = AuditLog::query()->sole();
        $this->assertSame('connection.updated', $row->action);
        $this->assertSame($user->id, $row->user_id);
        $this->assertSame('10.1.2.3', $row->ip);
        $this->assertSame(7, $row->connection_profile_id);
        $this->assertSame('export', $row->subject_type);
        $this->assertSame(42, $row->subject_id);
        $this->assertSame(['fields' => 'host'], $row->context);
        $this->assertTrue($row->occurred_at->isToday());
        $this->assertTrue($this->file->hasInfoThatContains('connection.updated'));
    }

    public function test_context_keeps_scalars_only(): void
    {
        $this->logger()->record('x.y', null, [
            'kept' => 'yes', 'count' => 3, 'flag' => false, 'none' => null,
            'list' => ['a'], 'object' => new \stdClass,
            'password' => 'p', 'secret' => 's', 'token' => 't', 'private_key' => 'k', 'passphrase' => 'pp', 'bindings' => 'b',
        ]);

        $this->assertSame(['kept' => 'yes', 'count' => 3, 'flag' => false, 'none' => null], AuditLog::query()->sole()->context);
        $record = $this->file->getRecords()[0];
        foreach (['password', 'secret', 'token', 'private_key', 'passphrase', 'bindings', 'list', 'object'] as $key) {
            $this->assertArrayNotHasKey($key, $record->context, $key);
        }
    }

    public function test_a_failed_database_write_still_writes_the_file(): void
    {
        Schema::drop('audit_logs');

        $this->logger()->record('connection.deleted', null, ['connection_id' => 3]);

        $this->assertTrue($this->file->hasInfoThatContains('connection.deleted'));
        $this->assertTrue($this->file->hasErrorThatContains('audit.database_write_failed'));
    }
}
