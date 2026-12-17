<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\PersonController;
use App\Models\Hardware;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Services\AccessService;
use App\Services\CacheInvalidationServiceInterface;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(PersonController::class);

class PersonApiTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    /** Issue #1880: internal generated Persian-search columns. */
    private const FOLDED = ['f_name_folded', 'l_name_folded', 'full_name_folded', 'full_name_rev_folded'];

    protected function setUp(): void
    {
        parent::setUp();
        Session::flush();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    public function test_unauthenticated_user_cannot_access_persons(): void
    {
        $response = $this->getJson('/api/persons');
        $response->assertStatus(401);
    }

    public function test_authenticated_user_can_list_persons(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $token = $this->createApiToken($user, ['persons:read']);

        $response = $this->apiGet('/api/persons', $token);

        $response->assertStatus(200)
            ->assertJsonStructure(['data', 'meta']);
    }

    public function test_user_can_show_person(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $person = Person::where('u_id', $unit->id)->first();
        $token = $this->createApiToken($user, ['persons:read']);

        $response = $this->apiGet("/api/persons/{$person->n_code}", $token);

        $response->assertStatus(200)
            ->assertJson(['data' => ['n_code' => $person->n_code]]);
    }

    public function test_user_gets_404_for_person_outside_scope(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $otherUnit = Unit::factory()->create();
        $other = Person::factory()->create(['u_id' => $otherUnit->id]);
        $token = $this->createApiToken($user, ['persons:read']);

        // API audit: out-of-scope reads answer 404, not 403.
        $this->apiGet("/api/persons/{$other->n_code}", $token)->assertNotFound();
    }

    public function test_user_can_create_person(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $existingPerson = Person::first();
        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);

        $response = $this->apiPost('/api/persons', [
            'n_code' => '1111111111',
            'f_name' => 'John',
            'l_name' => 'Doe',
            't_id' => $existingPerson->t_id,
            'e_id' => $existingPerson->e_id,
            's_id' => $existingPerson->s_id,
            'r_id' => $existingPerson->r_id,
            'u_id' => $unit->id,
        ], $token);

        $response->assertStatus(201)
            ->assertJson(['success' => true]);
        $this->assertDatabaseHas('persons', ['n_code' => '1111111111']);
    }

    public function test_user_can_update_person(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $person = Person::where('u_id', $unit->id)->first();
        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);

        $response = $this->apiPut("/api/persons/{$person->n_code}", [
            'f_name' => 'Updated',
        ], $token);

        $response->assertStatus(200)
            ->assertJson(['data' => ['f_name' => 'Updated']]);
        $this->assertDatabaseHas('persons', ['n_code' => $person->n_code, 'f_name' => 'Updated']);
    }

    /**
     * #2192: the five lookup ids are bigint FKs. Without `integer` a
     * non-numeric or overflowing value reached the existence verifier and
     * PostgreSQL raised `22P02`/`22003`, answered as a 500. These rules are
     * shared with the Livewire form, so both write paths are pinned here.
     *
     * @return array<string, array{string}>
     */
    public static function malformedLookupIdProvider(): array
    {
        return [
            'non-numeric string' => ['abc'],
            'overflowing integer' => ['9999999999999999999'],
        ];
    }

    #[DataProvider('malformedLookupIdProvider')]
    public function test_store_rejects_non_integer_lookup_ids(string $value): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $existing = Person::where('u_id', $unit->id)->firstOrFail();
        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);

        $payload = [
            'n_code' => '2192000001',
            'f_name' => 'John',
            'l_name' => 'Doe',
            't_id' => $existing->t_id,
            'e_id' => $existing->e_id,
            's_id' => $existing->s_id,
            'r_id' => $existing->r_id,
            'u_id' => $unit->id,
        ];

        foreach (['t_id', 'e_id', 's_id', 'r_id', 'u_id'] as $field) {
            $body = $payload;
            $body[$field] = $value;

            $this->apiPost('/api/persons', $body, $token)
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        $this->assertDatabaseMissing('persons', ['n_code' => '2192000001']);
    }

    #[DataProvider('malformedLookupIdProvider')]
    public function test_update_rejects_non_integer_lookup_ids(string $value): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $person = Person::where('u_id', $unit->id)->firstOrFail();
        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);

        foreach (['t_id', 'e_id', 's_id', 'r_id', 'u_id'] as $field) {
            $this->apiPut("/api/persons/{$person->n_code}", [$field => $value], $token)
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        $this->assertSame($person->u_id, $person->fresh()->u_id);
    }

    /**
     * #2218: `filter_var(true, FILTER_VALIDATE_INT)` returns `1`, so the raw
     * `integer` rule accepts a JSON boolean; the loose `in_array(true, …)`
     * scope check then matches ANY non-zero unit id and `Person::create()`
     * binds `true` as the bigint `1`. Unit 1 is deliberately out of scope.
     */
    public function test_store_rejects_a_boolean_unit_id_with_422(): void
    {
        // Unit 1 exists (so post-fix 422 is the type rejection, not `exists`)
        // but is outside the actor's scope: only the unit created below is
        // accessible.
        Unit::factory()->create(['id' => 1]);
        $this->resyncSequence('units');

        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $this->assertNotSame(1, $unit->id);

        $existing = Person::where('u_id', $unit->id)->firstOrFail();
        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);

        $this->apiPost('/api/persons', [
            'n_code' => '2218000001',
            'f_name' => 'John',
            'l_name' => 'Doe',
            't_id' => $existing->t_id,
            'e_id' => $existing->e_id,
            's_id' => $existing->s_id,
            'r_id' => $existing->r_id,
            'u_id' => true,
        ], $token)->assertStatus(422)
            ->assertJsonValidationErrors('u_id');

        $this->assertDatabaseMissing('persons', ['n_code' => '2218000001']);
    }

    /**
     * #2218: the update path shares the same hole — a boolean `u_id` passed
     * validation and the loose scope check, moving the person into unit 1.
     */
    public function test_update_rejects_a_boolean_unit_id_with_422(): void
    {
        Unit::factory()->create(['id' => 1]);
        $this->resyncSequence('units');

        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $this->assertNotSame(1, $unit->id);

        $person = Person::where('u_id', $unit->id)->firstOrFail();
        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);

        $this->apiPut("/api/persons/{$person->n_code}", ['u_id' => true], $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('u_id');

        $this->assertSame($unit->id, $person->fresh()->u_id);
    }

    /**
     * #1896: an API transfer must move the linked user's primary unit too.
     *
     * `persons.u_id` and `user_units.is_primary` are one invariant; before the
     * fix the pivot kept the old unit, so `TodoController`'s fallback created
     * new todos there and the moved user's scope stayed on the old unit.
     */
    public function test_update_person_transfer_syncs_linked_users_primary_unit(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $target = Unit::create(['name' => 'واحد فرزند', 'parent_id' => $unit->id]);

        $nCode = (string) fake()->unique()->numerify('##########');
        $person = Person::factory()->create(['n_code' => $nCode, 'u_id' => $unit->id]);
        $linked = User::factory()->create(['n_code' => $nCode]);
        $linked->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        $token = $this->createApiToken($actor, ['persons:read', 'persons:write']);

        $this->apiPut("/api/persons/{$nCode}", ['u_id' => $target->id], $token)->assertOk();

        $this->assertSame($target->id, $person->fresh()->u_id);
        $this->assertSame($target->id, $linked->fresh()->primaryUnit()?->id);
        // Proves the scope now comes from the NEW pivot row, not the stale one.
        $this->assertContains(
            $target->id,
            app(AccessService::class)->accessibleUnitIds($linked->fresh())
        );
    }

    /**
     * #1896 no-op contract: a person edit that does not change `u_id` (absent
     * or equal) must not rewrite the pivot and must not invalidate the access
     * cache — otherwise editing a phone number silently rewrites authorization
     * reach.
     */
    public function test_update_person_without_unit_change_leaves_primary_and_cache_untouched(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        $nCode = (string) fake()->unique()->numerify('##########');
        $person = Person::factory()->create(['n_code' => $nCode, 'u_id' => $unit->id]);
        $linked = User::factory()->create(['n_code' => $nCode]);
        $linked->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        $token = $this->createApiToken($actor, ['persons:read', 'persons:write']);
        $cache = app(CacheInvalidationServiceInterface::class);
        $versionBefore = $cache->getVersion('unit_hierarchy');

        // (a) payload without u_id
        $this->apiPut("/api/persons/{$nCode}", ['f_name' => 'Updated'], $token)->assertOk();
        // (b) payload with u_id equal to the stored value
        $this->apiPut("/api/persons/{$nCode}", ['f_name' => 'Updated Again', 'u_id' => $unit->id], $token)->assertOk();

        $this->assertSame($unit->id, $linked->fresh()->primaryUnit()?->id);
        $this->assertSame(1, DB::table('user_units')->where('user_id', $linked->id)->count());
        $this->assertSame($versionBefore, $cache->getVersion('unit_hierarchy'));
        $this->assertDatabaseHas('persons', ['n_code' => $nCode, 'f_name' => 'Updated Again']);
    }

    public function test_user_can_delete_person(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $existingPerson = Person::first();

        // Create a person not linked to any user account to avoid FK constraint, using same ref IDs
        $person = Person::factory()->create([
            'n_code' => '2222222222',
            'u_id' => $unit->id,
            't_id' => $existingPerson->t_id,
            'e_id' => $existingPerson->e_id,
            's_id' => $existingPerson->s_id,
            'r_id' => $existingPerson->r_id,
        ]);

        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);
        $response = $this->apiDelete("/api/persons/{$person->n_code}", $token);

        $response->assertStatus(200);
        $this->assertDatabaseMissing('persons', ['n_code' => $person->n_code]);
    }

    /**
     * Issue #959: hardwares.n_code has no FK, so deleting the person would
     * silently orphan every hardware row. Refuse the delete while any exist.
     */
    public function test_delete_person_with_hardware_is_refused(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $existingPerson = Person::first();

        $person = Person::factory()->create([
            'n_code' => '3333333333',
            'u_id' => $unit->id,
            't_id' => $existingPerson->t_id,
            'e_id' => $existingPerson->e_id,
            's_id' => $existingPerson->s_id,
            'r_id' => $existingPerson->r_id,
        ]);
        $this->createHardware(['n_code' => $person->n_code]);

        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);
        $response = $this->apiDelete("/api/persons/{$person->n_code}", $token);

        $response->assertStatus(422);
        // Neither the person nor the hardware row is touched.
        $this->assertDatabaseHas('persons', ['n_code' => $person->n_code]);
        $this->assertDatabaseHas('hardwares', ['n_code' => $person->n_code]);
        $this->assertNotNull(Hardware::where('n_code', $person->n_code)->first()->person);
    }

    public function test_delete_person_with_user_account_is_refused(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $existingPerson = Person::first();

        $person = Person::factory()->create([
            'n_code' => '4444444444',
            'u_id' => $unit->id,
            't_id' => $existingPerson->t_id,
            'e_id' => $existingPerson->e_id,
            's_id' => $existingPerson->s_id,
            'r_id' => $existingPerson->r_id,
        ]);
        $account = User::factory()->create(['n_code' => $person->n_code]);

        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);
        $response = $this->apiDelete("/api/persons/{$person->n_code}", $token);

        // Issue #1720: users.n_code is a RESTRICT FK — refuse with a reason, never 500.
        $response->assertStatus(422);
        $this->assertStringContainsString('user account', (string) $response->json('message'));
        $this->assertDatabaseHas('persons', ['n_code' => $person->n_code]);
        $this->assertDatabaseHas('users', ['id' => $account->id, 'n_code' => $person->n_code]);
    }

    /**
     * Issue #1720: "deleting" a user only soft-deletes it, so the users row
     * survives and still trips the RESTRICT FK. The pre-check must see it.
     */
    public function test_delete_person_with_deactivated_user_account_is_refused(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $existingPerson = Person::first();

        $person = Person::factory()->create([
            'n_code' => '5555555555',
            'u_id' => $unit->id,
            't_id' => $existingPerson->t_id,
            'e_id' => $existingPerson->e_id,
            's_id' => $existingPerson->s_id,
            'r_id' => $existingPerson->r_id,
        ]);
        $account = User::factory()->create(['n_code' => $person->n_code]);
        $account->delete();
        $this->assertSoftDeleted('users', ['id' => $account->id]);

        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);
        $response = $this->apiDelete("/api/persons/{$person->n_code}", $token);

        // Same reason as the active-account case, not the generic race-catch message.
        $response->assertStatus(422);
        $this->assertStringContainsString('user account', (string) $response->json('message'));
        $this->assertStringContainsString('deactivated accounts included', (string) $response->json('message'));
        $this->assertDatabaseHas('persons', ['n_code' => $person->n_code]);
    }

    public function test_delete_person_still_maps_a_fk_violation_to_422(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $existingPerson = Person::first();

        $person = Person::factory()->create([
            'n_code' => '5656565656',
            'u_id' => $unit->id,
            't_id' => $existingPerson->t_id,
            'e_id' => $existingPerson->e_id,
            's_id' => $existingPerson->s_id,
            'r_id' => $existingPerson->r_id,
        ]);

        // Simulate the #1720 race: a users row appears between the locked
        // pre-check and DELETE, so the database rejects it with 23503.
        Person::deleting(fn () => throw $this->fakeQueryException('23503'));

        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);
        $response = $this->apiDelete("/api/persons/{$person->n_code}", $token);

        $response->assertStatus(422);
        $this->assertStringContainsString('user account', (string) $response->json('message'));
        $this->assertDatabaseHas('persons', ['n_code' => $person->n_code]);
    }

    public function test_delete_person_does_not_map_non_fk_database_errors_to_422(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $existingPerson = Person::first();

        $person = Person::factory()->create([
            'n_code' => '5757575757',
            'u_id' => $unit->id,
            't_id' => $existingPerson->t_id,
            'e_id' => $existingPerson->e_id,
            's_id' => $existingPerson->s_id,
            'r_id' => $existingPerson->r_id,
        ]);

        // A deadlock (40P01) or infrastructure failure is not "a user account
        // is linked" — it must surface as a 500 instead of a misleading 422.
        Person::deleting(fn () => throw $this->fakeQueryException('40P01'));

        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);
        $response = $this->apiDelete("/api/persons/{$person->n_code}", $token);

        $response->assertStatus(500);
        $this->assertDatabaseHas('persons', ['n_code' => $person->n_code]);
    }

    private function fakeQueryException(string $sqlstate): QueryException
    {
        $previous = new \PDOException('simulated database failure: '.$sqlstate);
        (new \ReflectionProperty(\Exception::class, 'code'))->setValue($previous, $sqlstate);

        return new QueryException('pgsql', 'delete from "persons"', [], $previous);
    }

    public function test_create_person_requires_required_fields(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);

        $response = $this->apiPost('/api/persons', [], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['n_code', 'f_name', 'l_name', 't_id', 'e_id', 's_id', 'r_id', 'u_id']);
    }

    /**
     * Issue #532: scope check must happen AFTER validation, not before.
     * Sending an invalid u_id should get a 422 (validation), not a 403 (scope).
     */
    public function test_update_person_with_invalid_unit_returns_validation_error_not_scope_error(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $person = Person::where('u_id', $unit->id)->first();
        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);

        // u_id=999999 doesn't exist in units table → should be 422 (validation)
        // Before the fix, this could return 403 (scope check ran first, leaking info)
        $response = $this->apiPut("/api/persons/{$person->n_code}", [
            'u_id' => 999999,
        ], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['u_id']);
    }

    /**
     * Issue #959: n_code is immutable on the update path. hardwares.n_code
     * has no FK, so a rename would silently orphan every hardware row of
     * that person (invisible to every unit, uneditable by anyone).
     */
    public function test_update_person_cannot_change_n_code(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $person = Person::where('u_id', $unit->id)->first();
        $this->createHardware(['n_code' => $person->n_code]);
        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);

        $response = $this->apiPut("/api/persons/{$person->n_code}", [
            'n_code' => '9999999999',
        ], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['n_code']);

        // The stored n_code is untouched and the hardware row still resolves
        // its person — the exact orphaning #959 forbids.
        $this->assertDatabaseHas('persons', ['n_code' => $person->n_code]);
        $this->assertNotNull(Hardware::where('n_code', $person->n_code)->first()->person);
    }

    /**
     * Issue #959: a full-payload PUT that echoes the unchanged n_code (the
     * normal Flutter request shape) must keep working — only a real change
     * is refused.
     */
    public function test_update_person_with_unchanged_n_code_still_succeeds(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $person = Person::where('u_id', $unit->id)->first();
        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);

        $response = $this->apiPut("/api/persons/{$person->n_code}", [
            'n_code' => $person->n_code,
            'f_name' => 'Updated',
        ], $token);

        $response->assertStatus(200)
            ->assertJson(['data' => ['f_name' => 'Updated']]);
        $this->assertDatabaseHas('persons', ['n_code' => $person->n_code, 'f_name' => 'Updated']);
    }

    /**
     * Issue #532: updating person to a unit outside accessible scope → 403,
     * but only AFTER validation passes.
     */
    public function test_update_person_to_inaccessible_unit_returns_403(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $person = Person::where('u_id', $unit->id)->first();
        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);

        // Create a unit that EXISTS but is NOT in the user's accessible scope
        $otherUnit = Unit::create(['name' => 'Inaccessible Unit']);

        $response = $this->apiPut("/api/persons/{$person->n_code}", [
            'u_id' => $otherUnit->id,
        ], $token);

        $response->assertStatus(403)
            ->assertJson(['message' => 'Unit not accessible.']);
    }

    /**
     * Issue #1745: the API validated eight fields and never validated `phone`,
     * so a submitted phone was silently dropped behind a 201 that claimed
     * success. The shared `PersonRules` closes the gap.
     */
    public function test_create_person_stores_the_phone(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $existingPerson = Person::first();
        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);

        $response = $this->apiPost('/api/persons', [
            'n_code' => '1111111111',
            'f_name' => 'John',
            'l_name' => 'Doe',
            't_id' => $existingPerson->t_id,
            'e_id' => $existingPerson->e_id,
            's_id' => $existingPerson->s_id,
            'r_id' => $existingPerson->r_id,
            'u_id' => $unit->id,
            'phone' => '09123456789',
        ], $token);

        $response->assertStatus(201)->assertJsonPath('data.phone', '09123456789');
        $this->assertDatabaseHas('persons', ['n_code' => '1111111111', 'phone' => '09123456789']);
    }

    public function test_update_person_stores_the_phone(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $person = Person::where('u_id', $unit->id)->first();
        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);

        $response = $this->apiPut("/api/persons/{$person->n_code}", ['phone' => '09123456789'], $token);

        $response->assertStatus(200)->assertJsonPath('data.phone', '09123456789');
        $this->assertDatabaseHas('persons', ['id' => $person->id, 'phone' => '09123456789']);
    }

    public function test_create_person_rejects_an_over_long_phone(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $existingPerson = Person::first();
        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);

        $response = $this->apiPost('/api/persons', [
            'n_code' => '1111111111',
            'f_name' => 'John',
            'l_name' => 'Doe',
            't_id' => $existingPerson->t_id,
            'e_id' => $existingPerson->e_id,
            's_id' => $existingPerson->s_id,
            'r_id' => $existingPerson->r_id,
            'u_id' => $unit->id,
            'phone' => str_repeat('9', 21),
        ], $token);

        $response->assertStatus(422)->assertJsonValidationErrors(['phone']);
        $this->assertDatabaseMissing('persons', ['n_code' => '1111111111']);
    }

    public function test_update_person_rejects_an_over_long_phone(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $person = Person::where('u_id', $unit->id)->first();
        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);

        $this->apiPut("/api/persons/{$person->n_code}", ['phone' => str_repeat('9', 21)], $token)
            ->assertStatus(422)->assertJsonValidationErrors(['phone']);

        $this->assertNull($person->fresh()->phone);
    }

    public function test_list_rejects_non_integer_unit_id(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $token = $this->createApiToken($user, ['persons:read']);

        $this->apiGet('/api/persons?unit_id=abc', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('unit_id');
    }

    public function test_list_rejects_non_integer_semat_id(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $token = $this->createApiToken($user, ['persons:read']);

        $this->apiGet('/api/persons?semat_id=abc', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('semat_id');
    }

    public function test_list_rejects_array_search(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $token = $this->createApiToken($user, ['persons:read']);

        $this->apiGet('/api/persons?search[]=x', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('search');
    }

    public function test_list_rejects_array_sort_dir(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $token = $this->createApiToken($user, ['persons:read']);

        $this->apiGet('/api/persons?sort_dir[]=x', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort_dir');
    }

    public function test_list_filters_by_unit_id(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $token = $this->createApiToken($user, ['persons:read']);

        $response = $this->apiGet("/api/persons?unit_id={$unit->id}", $token);

        $response->assertStatus(200);
        $data = $response->json('data');
        $this->assertNotEmpty($data);
        foreach ($data as $person) {
            $this->assertSame($unit->id, (int) $person['u_id']);
        }
    }

    // ==================== #1880: internal folded columns stay out of the payload ====================

    public function test_person_list_does_not_expose_folded_columns(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $token = $this->createApiToken($user, ['persons:read']);

        $item = $this->apiGet("/api/persons?unit_id={$unit->id}", $token)
            ->assertOk()
            ->json('data.0');

        foreach (self::FOLDED as $key) {
            $this->assertArrayNotHasKey($key, $item);
        }

        foreach (['id', 'n_code', 'f_name', 'l_name', 't_id', 'e_id', 's_id', 'r_id', 'u_id', 'phone', 'birth_date', 'hire_date', 'status', 'created_at', 'updated_at', 'unit', 'semat', 'tahsil', 'estekhdam', 'radif'] as $key) {
            $this->assertArrayHasKey($key, $item);
        }
        $this->assertSame($unit->name, $item['unit']['name']);
    }

    public function test_person_show_does_not_expose_folded_columns(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $person = Person::where('u_id', $unit->id)->first();
        $token = $this->createApiToken($user, ['persons:read']);

        $data = $this->apiGet("/api/persons/{$person->n_code}", $token)
            ->assertOk()
            ->json('data');

        foreach (self::FOLDED as $key) {
            $this->assertArrayNotHasKey($key, $data);
        }

        foreach (['n_code', 'f_name', 'l_name', 'phone', 'birth_date', 'hire_date', 'status', 'unit', 'semat'] as $key) {
            $this->assertArrayHasKey($key, $data);
        }
    }

    public function test_person_update_does_not_expose_folded_columns(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $person = Person::where('u_id', $unit->id)->first();
        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);

        $response = $this->apiPut("/api/persons/{$person->n_code}", ['f_name' => 'Updated'], $token)
            ->assertOk();

        $data = $response->json('data');
        foreach (self::FOLDED as $key) {
            $this->assertArrayNotHasKey($key, $data);
        }

        $this->assertSame('Updated', $data['f_name']);
        $this->assertArrayHasKey('phone', $data);
        $this->assertArrayHasKey('status', $data);
    }

    public function test_person_create_response_never_contains_folded_columns(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $existingPerson = Person::first();
        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);

        $response = $this->apiPost('/api/persons', [
            'n_code' => '1111111111',
            'f_name' => 'John',
            'l_name' => 'Doe',
            't_id' => $existingPerson->t_id,
            'e_id' => $existingPerson->e_id,
            's_id' => $existingPerson->s_id,
            'r_id' => $existingPerson->r_id,
            'u_id' => $unit->id,
        ], $token);

        $response->assertStatus(201);
        foreach (self::FOLDED as $key) {
            $this->assertArrayNotHasKey($key, $response->json('data'));
        }
        $this->assertSame('1111111111', $response->json('data.n_code'));
    }

    public function test_person_column_allowlist_matches_the_schema_minus_folded_columns(): void
    {
        $expected = array_values(array_diff(Schema::getColumnListing('persons'), self::FOLDED));

        $this->assertEqualsCanonicalizing($expected, PersonController::PERSON_COLUMNS);
    }

    public function test_pagination_adds_links_without_changing_data_meta_or_scope(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        for ($i = 0; $i < 24; $i++) {
            Person::factory()->create(['u_id' => $unit->id]);
        }

        $otherUnit = Unit::factory()->create();
        $outsiders = Person::factory()->count(5)->create(['u_id' => $otherUnit->id]);
        $outsiderIds = $outsiders->pluck('id')->all();

        $token = $this->createApiToken($user, ['persons:read']);

        $first = $this->apiGet('/api/persons?per_page=10&page=1', $token)->assertOk();
        $first->assertJsonStructure([
            'data',
            'links' => ['first', 'last', 'prev', 'next'],
            'meta' => ['current_page', 'last_page', 'per_page', 'total'],
        ]);

        $this->assertCount(10, $first->json('data'));
        $this->assertSame(1, $first->json('meta.current_page'));
        $this->assertSame(3, $first->json('meta.last_page'));
        $this->assertSame(10, $first->json('meta.per_page'));
        $this->assertSame(25, $first->json('meta.total'));

        $firstLinks = $first->json('links');
        $this->assertNull($firstLinks['prev']);
        $this->assertSame(1, (int) $this->queryValue($firstLinks['first'], 'page'));
        $this->assertSame(2, (int) $this->queryValue($firstLinks['next'], 'page'));
        $this->assertSame(3, (int) $this->queryValue($firstLinks['last'], 'page'));
        $this->assertSame('10', $this->queryValue($firstLinks['next'], 'per_page'));

        $middle = $this->apiGet('/api/persons?per_page=10&page=2', $token)->assertOk();
        $middle->assertJsonPath('meta.current_page', 2);
        $this->assertCount(10, $middle->json('data'));

        $middleIds = collect($middle->json('data'))->pluck('id')->all();
        $this->assertEmpty(array_intersect($middleIds, $outsiderIds));

        $middleLinks = $middle->json('links');
        $this->assertSame(1, (int) $this->queryValue($middleLinks['prev'], 'page'));
        $this->assertSame(3, (int) $this->queryValue($middleLinks['next'], 'page'));

        $last = $this->apiGet('/api/persons?per_page=10&page=3', $token)->assertOk();
        $last->assertJsonPath('meta.current_page', 3);
        $this->assertCount(5, $last->json('data'));
        $this->assertNull($last->json('links.next'));
        $this->assertSame(2, (int) $this->queryValue($last->json('links.prev'), 'page'));
    }

    public function test_pagination_default_size_max_and_authorization_are_unchanged(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        for ($i = 0; $i < 24; $i++) {
            Person::factory()->create(['u_id' => $unit->id]);
        }

        $token = $this->createApiToken($user, ['persons:read']);

        $default = $this->apiGet('/api/persons', $token)->assertOk();
        $this->assertSame(20, $default->json('meta.per_page'));
        $this->assertSame(25, $default->json('meta.total'));
        $this->assertCount(20, $default->json('data'));

        $this->apiGet('/api/persons?per_page=100', $token)
            ->assertOk()
            ->assertJsonPath('meta.per_page', 100);

        $this->apiGet('/api/persons?per_page=101', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        // Pagination is still behind the persons:read ability.
        $withoutAbility = $this->createApiToken($user, ['tickets:read']);
        $this->apiGet('/api/persons?per_page=10&page=2', $withoutAbility)
            ->assertForbidden();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidPerPageProvider(): array
    {
        return [
            'boolean true' => ['true'],
            'float' => ['1.5'],
            'quoted decimal' => ['"1.5"'],
            'zero' => ['0'],
            'negative' => ['-1'],
            'malformed string' => ['abc'],
            'scientific notation' => ['1e2'],
        ];
    }

    /**
     * T4 (#2211): persons use the same strict `per_page` contract as tickets
     * and notifications, so a sloppy value is a 422 rather than a fallback.
     */
    #[DataProvider('invalidPerPageProvider')]
    public function test_pagination_rejects_non_strict_per_page(string $value): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        Person::factory()->create(['u_id' => $unit->id]);

        $token = $this->createApiToken($user, ['persons:read']);
        $countBefore = Person::count();

        $this->apiGet('/api/persons?per_page='.urlencode($value), $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        $this->assertSame($countBefore, Person::count());
    }

    public function test_pagination_rejects_an_array_per_page(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        Person::factory()->create(['u_id' => $unit->id]);

        $token = $this->createApiToken($user, ['persons:read']);

        $this->apiGet('/api/persons?per_page[]=1', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);
    }

    public function test_pagination_accepts_the_full_strict_integer_range(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        for ($i = 0; $i < 24; $i++) {
            Person::factory()->create(['u_id' => $unit->id]);
        }

        $token = $this->createApiToken($user, ['persons:read']);

        $one = $this->apiGet('/api/persons?per_page=1', $token)->assertOk();
        $this->assertSame(1, $one->json('meta.per_page'));
        $this->assertCount(1, $one->json('data'));
        $this->assertSame(25, $one->json('meta.total'));

        $hundred = $this->apiGet('/api/persons?per_page=100', $token)->assertOk();
        $this->assertSame(100, $hundred->json('meta.per_page'));
        $this->assertCount(25, $hundred->json('data'));

        // Omitting the parameter still uses the endpoint default (20).
        $default = $this->apiGet('/api/persons', $token)->assertOk();
        $this->assertSame(20, $default->json('meta.per_page'));
        $this->assertCount(20, $default->json('data'));
    }

    /**
     * Read the value of one query-string key from a pagination URL.
     */
    private function queryValue(?string $url, string $key): ?string
    {
        if ($url === null) {
            return null;
        }

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return isset($query[$key]) ? (string) $query[$key] : null;
    }
}
