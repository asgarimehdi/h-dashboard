<?php

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * #2176 — the additive migration must give every PRE-EXISTING token its own
 * random family and then enforce that no row can be stored without one.
 *
 * The columns are dropped and the real migration is re-run inside the test
 * transaction (PostgreSQL DDL is transactional, so the schema is restored on
 * rollback). No application code is involved: rows are inserted as the old
 * schema's raw shape.
 */
test('the family migration backfills one independent family per existing token', function () {
    Schema::table('personal_access_tokens', function (Blueprint $table) {
        $table->dropIndex(['family_id']);
        $table->dropColumn(['family_id', 'rotated_at', 'revoked_at']);
    });

    DB::table('personal_access_tokens')->insert([
        [
            'tokenable_type' => User::class,
            'tokenable_id' => 1,
            'name' => 'legacy-one',
            'token' => hash('sha256', Str::random(40)),
            'abilities' => '["*"]',
            'created_at' => now(),
            'updated_at' => now(),
            'expires_at' => now()->addDay(),
        ],
        [
            'tokenable_type' => User::class,
            'tokenable_id' => 1,
            'name' => 'legacy-two',
            'token' => hash('sha256', Str::random(40)),
            'abilities' => '["*"]',
            'created_at' => now(),
            'updated_at' => now(),
            'expires_at' => now()->addDay(),
        ],
    ]);

    $migration = require database_path('migrations/2026_12_09_000001_add_token_family_to_personal_access_tokens.php');
    $migration->up();

    $families = DB::table('personal_access_tokens')->orderBy('id')->pluck('family_id');

    expect($families)->toHaveCount(2);

    foreach ($families as $family) {
        expect($family)->toBeString()->not->toBe('')
            ->and(Str::isUuid($family))->toBeTrue();
    }

    expect($families[0])->not->toBe($families[1]);

    $column = DB::selectOne(
        "select is_nullable from information_schema.columns
         where table_name = 'personal_access_tokens' and column_name = 'family_id'"
    );

    expect($column?->is_nullable)->toBe('NO');
});
