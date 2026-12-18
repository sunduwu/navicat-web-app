<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Data\Database\Metadata\IndexInfo;
use App\Http\Presenters\MetadataPresenter;
use PHPUnit\Framework\TestCase;

class MetadataPresenterTest extends TestCase
{
    public function test_indexes_carry_their_included_columns(): void
    {
        $structure = (new MetadataPresenter)->structure([], [
            new IndexInfo('ix_orders', ['customer_id'], method: 'NONCLUSTERED', predicate: '([total]>(100))', included: ['total', 'note']),
            new IndexInfo('pk_orders', ['id'], unique: true, primary: true),
        ], []);

        $this->assertSame(['total', 'note'], $structure['indexes'][0]['included']);
        $this->assertSame('([total]>(100))', $structure['indexes'][0]['predicate']);
        $this->assertSame([], $structure['indexes'][1]['included']);
    }
}
