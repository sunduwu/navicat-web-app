<?php

declare(strict_types=1);

namespace Tests\Unit\Database\Records;

use App\Data\Database\Query\QueryResult;
use App\Data\Database\Query\ResultColumn;
use App\Data\Database\Records\BoundStatement;
use PHPUnit\Framework\TestCase;

final class BoundStatementTest extends TestCase
{
    public function test_the_row_count_is_the_reported_one_by_default(): void
    {
        $result = new QueryResult([], [], 1.0, 3);

        $this->assertSame(3, (new BoundStatement('UPDATE t SET a = ?', [1]))->affectedRows($result));
    }

    /**
     * Counts a trigger adds are ignored: the statement selects its own count last.
     */
    public function test_a_selected_row_count_wins_over_the_reported_one(): void
    {
        $count = new QueryResult([new ResultColumn('affected')], [[1]], 1.0);
        $result = new QueryResult([], [], 1.0, 5, moreResults: [$count]);

        $this->assertSame(1, (new BoundStatement('UPDATE t SET a = ?; SELECT @@ROWCOUNT', [1], selectsRowCount: true))->affectedRows($result));
        $this->assertSame(1, (new BoundStatement('x', [], selectsRowCount: true))->affectedRows($count));
        $this->assertNull((new BoundStatement('x', [], selectsRowCount: true))->affectedRows(new QueryResult([], [], 1.0, 5)));
    }
}
