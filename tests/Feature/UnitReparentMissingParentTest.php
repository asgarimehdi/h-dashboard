<?php

namespace Tests\Feature;

use App\Exceptions\UnitParentMissingException;
use App\Models\Unit;
use App\Services\UnitReparentService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2345: a reparent whose parent row was deleted between the controller's
 * pre-flight checks and the locked transaction used to hit the foreign key as
 * an unhandled 500. The service now rejects a missing parent from the locked
 * set with a domain exception, which both surfaces map to a clean 422/toast.
 */
class UnitReparentMissingParentTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    public function test_service_rejects_a_parent_deleted_before_the_lock(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit();
        $parent = Unit::create(['name' => 'واحد والد']);
        $parentId = $parent->id;

        // Simulate the parent being deleted after validation, before the lock.
        $parent->delete();

        expect(fn () => app(UnitReparentService::class)->update($unit, ['parent_id' => $parentId], $user))
            ->toThrow(UnitParentMissingException::class);

        expect($unit->fresh()->parent_id)->toBeNull();
    }

    public function test_api_maps_a_missing_parent_to_422(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $parent = Unit::create(['name' => 'واحد والد']);
        $user->units()->attach($parent->id, ['role' => 'staff', 'is_primary' => false]);
        // Drop the single-unit session preference so scope is both memberships.
        session()->forget('current_unit_id');

        $this->mock(UnitReparentService::class)
            ->shouldReceive('update')
            ->once()
            ->andThrow(new UnitParentMissingException((int) $unit->id, (int) $parent->id));

        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $this->apiPut('/api/units/'.$unit->id, ['parent_id' => $parent->id], $token)
            ->assertStatus(422)
            ->assertJson(['message' => 'Parent unit not found.']);
    }
}
