<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\Unit;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2187: the api group's binding middleware maps an invalid bigint/uuid path
 * segment (PostgreSQL 22P02) and a bigint overflow (22003) to the same 404 an
 * unbound model produces, while every other database error still 500s.
 *
 * #2188 constrained every existing bigint/uuid segment, so there is no
 * production route left to exercise the central guard. These routes are
 * registered without a constraint on purpose — they pin the defence for
 * future routes, not the current route table.
 */
class ApiQueryExceptionMappingTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();

        Route::middleware('api')->prefix('api/__test')->group(function () {
            Route::get('/binding/{unit}', fn (Unit $unit) => response()->json(['id' => $unit->id]));
            Route::get('/binding-notification/{notification}', fn (Notification $notification) => response()->json(['id' => $notification->id]));
            Route::get('/db-error', fn () => DB::select('select * from __missing_table__'));
        });
    }

    public function test_non_numeric_binding_segment_returns_404(): void
    {
        // 22P02: not a number.
        $this->getJson('/api/__test/binding/abc')->assertNotFound();
    }

    public function test_decimal_binding_segment_returns_404(): void
    {
        // 22P02: not an integer. One invalid query per test method: the failed
        // statement aborts the RefreshDatabase transaction until it rolls back.
        $this->getJson('/api/__test/binding/12.5')->assertNotFound();
    }

    public function test_overflowing_bigint_binding_segment_returns_404(): void
    {
        // 22003: 20 digits, beyond bigint's range.
        $this->getJson('/api/__test/binding/99999999999999999999')->assertNotFound();
    }

    public function test_invalid_uuid_binding_segment_returns_404(): void
    {
        // `notifications.id` is a uuid; the same 22P02 applies.
        $this->getJson('/api/__test/binding-notification/abc')->assertNotFound();
    }

    public function test_other_database_errors_still_return_500(): void
    {
        // 42P01: undefined table. Not a bad identifier in a path segment, so it
        // must keep surfacing as a server error rather than being swallowed.
        $this->getJson('/api/__test/db-error')->assertStatus(500);
    }

    public function test_valid_implicit_binding_still_resolves(): void
    {
        $unit = Unit::factory()->create();

        $this->getJson("/api/__test/binding/{$unit->id}")
            ->assertOk()
            ->assertJson(['id' => $unit->id]);
    }

    public function test_existing_constrained_unit_route_still_returns_200(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $token = $this->createApiToken($user, ['units:read']);

        $this->apiGet('/api/units/'.$unit->id, $token)
            ->assertOk()
            ->assertJsonStructure(['data' => ['id', 'name']]);
    }
}
