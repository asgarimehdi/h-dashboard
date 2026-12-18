<?php

namespace Tests\Feature;

use App\Support\DatabaseSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * #2345: chunked OFFSET exports must read from one REPEATABLE READ snapshot so
 * a concurrent insert/delete cannot shift pages between chunks.
 */
class DatabaseSnapshotTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    public function test_read_uses_a_repeatable_read_read_only_transaction(): void
    {
        $seen = DatabaseSnapshot::read(fn (): array => [
            'isolation' => DB::selectOne('SHOW transaction_isolation')->transaction_isolation,
            'read_only' => DB::selectOne('SHOW transaction_read_only')->transaction_read_only,
            'depth' => DB::transactionLevel(),
        ]);

        $this->assertSame('repeatable read', $seen['isolation']);
        $this->assertSame('on', $seen['read_only']);
        $this->assertSame(1, $seen['depth']);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_read_joins_an_existing_transaction_without_setting_isolation(): void
    {
        DB::beginTransaction();

        try {
            $depth = DatabaseSnapshot::read(fn (): int => DB::transactionLevel());

            // Nested `DB::transaction` joins via a savepoint.
            $this->assertSame(2, $depth);
        } finally {
            DB::rollBack();
        }
    }
}
