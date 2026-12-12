<?php

declare(strict_types=1);

namespace Tests\Unit\Database\Objects;

use App\Data\Database\Objects\ObjectApplyResult;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Schema\SchemaWarning;
use PHPUnit\Framework\TestCase;

final class ObjectSavePlanTest extends TestCase
{
    public function test_hash_changes_with_any_field(): void
    {
        $base = new ObjectSavePlan(['DROP VIEW v', 'CREATE VIEW v AS SELECT 1'], [], false, 'drop_create', ['CREATE VIEW v AS SELECT 0'], 0, null);
        $hashes = [
            $base->hash(),
            (new ObjectSavePlan(['DROP VIEW v', 'CREATE VIEW v AS SELECT 2'], [], false, 'drop_create', ['CREATE VIEW v AS SELECT 0'], 0, null))->hash(),
            (new ObjectSavePlan(['DROP VIEW v', 'CREATE VIEW v AS SELECT 1'], [], false, 'drop_create', ['CREATE VIEW v AS SELECT 9'], 0, null))->hash(),
            (new ObjectSavePlan(['DROP VIEW v', 'CREATE VIEW v AS SELECT 1'], [], false, 'drop_create', ['CREATE VIEW v AS SELECT 0'], 0, 'DROP FUNCTION f(int)'))->hash(),
            (new ObjectSavePlan(['DROP VIEW v', 'CREATE VIEW v AS SELECT 1'], [], false, 'replace', ['CREATE VIEW v AS SELECT 0'], 0, null))->hash(),
            (new ObjectSavePlan(['DROP VIEW v', 'CREATE VIEW v AS SELECT 1'], [new SchemaWarning('creates_copy', 'A copy is created.', false)], false, 'drop_create', ['CREATE VIEW v AS SELECT 0'], 0, null))->hash(),
            (new ObjectSavePlan(['DROP VIEW v', 'CREATE VIEW v AS SELECT 1'], [], true, 'drop_create', ['CREATE VIEW v AS SELECT 0'], 0, null))->hash(),
            (new ObjectSavePlan(['DROP VIEW v', 'CREATE VIEW v AS SELECT 1'], [], false, 'drop_create', ['CREATE VIEW v AS SELECT 0'], 0, null, ['DROP VIEW IF EXISTS t']))->hash(),
        ];

        $this->assertCount(count($hashes), array_unique($hashes));
        $this->assertSame($base->hash(), (new ObjectSavePlan(['DROP VIEW v', 'CREATE VIEW v AS SELECT 1'], [], false, 'drop_create', ['CREATE VIEW v AS SELECT 0'], 0, null))->hash());
    }

    public function test_apply_result_status(): void
    {
        $this->assertSame('succeeded', (new ObjectApplyResult(true, ['a', 'b']))->status());
        $this->assertSame('failed', (new ObjectApplyResult(false, [], 0))->status());
        $this->assertSame('partial', (new ObjectApplyResult(false, ['a'], 1))->status());
    }
}
