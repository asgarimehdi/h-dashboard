<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2176 — the additive lineage migration must backfill pre-existing tokens
 * with their own family (`family_id = id`) so unrelated historical tokens
 * never share a chain.
 */
#[CoversNothing]
class TokenLineageMigrationTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    public function test_backfill_gives_each_existing_token_its_own_family(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        // Recreate the pre-#2176 shape: no lineage columns, two raw rows.
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropColumn(['family_id', 'rotated_at', 'revoked_at']);
        });

        $ids = [];

        for ($i = 0; $i < 2; $i++) {
            $ids[] = DB::table('personal_access_tokens')->insertGetId([
                'tokenable_type' => User::class,
                'tokenable_id' => $user->id,
                'name' => 'flutter-app',
                'token' => hash('sha256', Str::random(40)),
                'abilities' => '["notifications:read"]',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        /** @var Migration $migration */
        $migration = require database_path(
            'migrations/2026_12_09_000001_add_token_lineage_to_personal_access_tokens_table.php'
        );

        $migration->up();

        $rows = DB::table('personal_access_tokens')->whereIn('id', $ids)->orderBy('id')->get();

        $this->assertCount(2, $rows);
        $this->assertSame((int) $rows[0]->id, (int) $rows[0]->family_id);
        $this->assertSame((int) $rows[1]->id, (int) $rows[1]->family_id);
        $this->assertNotSame((int) $rows[0]->family_id, (int) $rows[1]->family_id);
        $this->assertNull($rows[0]->rotated_at);
        $this->assertNull($rows[0]->revoked_at);
    }
}
