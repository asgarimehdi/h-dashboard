<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\HardwareAuditController;
use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Observers\HardwareAuditObserver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Spatie\Permission\Models\Permission;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(HardwareAuditController::class);

class HardwareAuditDetailTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected $tId;

    protected $eId;

    protected $sId;

    protected $rId;

    protected $unit;

    protected $user;

    protected $hardware;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedLookupTables();
        Session::flush();

        $this->tId = DB::table('tahsils')->first()->id;
        $this->eId = DB::table('estekhdams')->first()->id;
        $this->sId = DB::table('semats')->first()->id;
        $this->rId = DB::table('radifs')->first()->id;

        $nCode = (string) fake()->unique()->numerify('##########');
        $this->unit = Unit::create(['name' => 'Test Unit']);
        Person::create([
            'n_code' => $nCode,
            'f_name' => 'Test',
            'l_name' => 'User',
            't_id' => $this->tId,
            'e_id' => $this->eId,
            's_id' => $this->sId,
            'r_id' => $this->rId,
            'u_id' => $this->unit->id,
        ]);
        $this->user = User::create([
            'n_code' => $nCode,
            'password' => Hash::make('password'),
        ]);
        // Rollback requires manage_hardware permission (route middleware, #309)
        $permission = Permission::firstOrCreate(['name' => 'manage_hardware', 'guard_name' => 'web']);
        $this->user->givePermissionTo($permission);
        $this->user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);
        Session::put('current_unit_id', $this->unit->id);

        $this->actingAs($this->user);

        $this->hardware = Hardware::create([
            'n_code' => $nCode,
            'pc_name' => 'TEST-PC-001',
            'type' => 'pc',
            'os' => 'Windows 11',
            'cpu' => 'Intel i5',
            'ram' => '8192',
        ]);
    }

    protected function headers(): array
    {
        $token = $this->user->createToken('test')->plainTextToken;

        return ['Authorization' => 'Bearer '.$token];
    }

    // ---- Filters on index ----

    public function test_index_filters_by_field(): void
    {
        // setUp()'s `created` audit records both cpu and ram, so clear it
        // before creating the rows this filter has to tell apart.
        HardwareAudit::where('hardware_id', $this->hardware->id)->delete();

        $this->hardware->update(['cpu' => 'Intel i7']);
        $cpuAudit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->firstOrFail();

        $this->hardware->update(['ram' => '16384']);
        $ramAudit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->whereKeyNot($cpuAudit->id)
            ->firstOrFail();

        $response = $this->withHeaders($this->headers())
            ->getJson("/api/hardware/{$this->hardware->id}/audits?field=cpu");

        $response->assertStatus(200)
            ->assertJsonPath('meta.total', 1);

        $data = $response->json('data');
        $this->assertCount(1, $data);
        $this->assertSame($cpuAudit->id, $data[0]['id']);
        $this->assertContains('cpu', array_column($data[0]['changes'], 'field'));
        $this->assertNotContains($ramAudit->id, array_column($data, 'id'));
    }

    public function test_index_filters_by_source(): void
    {
        $this->hardware->update(['cpu' => 'Intel i7']); // web source

        $response = $this->withHeaders($this->headers())
            ->getJson("/api/hardware/{$this->hardware->id}/audits?source=web");

        $response->assertStatus(200);
        foreach ($response->json('data') as $entry) {
            $this->assertEquals('web', $entry['source']);
        }
    }

    public function test_index_filters_by_user(): void
    {
        $this->hardware->update(['cpu' => 'Intel i7']);

        $response = $this->withHeaders($this->headers())
            ->getJson("/api/hardware/{$this->hardware->id}/audits?user_id={$this->user->id}");

        $response->assertStatus(200);
        foreach ($response->json('data') as $entry) {
            $this->assertEquals($this->user->id, $entry['user']['id']);
        }

        // Nonexistent user -> empty
        $response = $this->withHeaders($this->headers())
            ->getJson("/api/hardware/{$this->hardware->id}/audits?user_id=999999");

        $response->assertStatus(200);
        $this->assertCount(0, $response->json('data'));
    }

    public function test_index_filters_by_date_range(): void
    {
        $response = $this->withHeaders($this->headers())
            ->getJson("/api/hardware/{$this->hardware->id}/audits?date_from=2000-01-01&date_to=2000-01-02");

        $response->assertStatus(200);
        $this->assertCount(0, $response->json('data'));

        $response = $this->withHeaders($this->headers())
            ->getJson("/api/hardware/{$this->hardware->id}/audits?date_from=".now()->toDateString());

        $response->assertStatus(200);
        $this->assertNotEmpty($response->json('data'));
    }

    public function test_index_respects_max_per_page(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->hardware->update(['comments' => "Update {$i}"]);
        }

        $url = "/api/hardware/{$this->hardware->id}/audits";

        // Issue #894: over the cap is now a 422 rather than a silent clamp, and
        // the cap itself is pinned with a row count rather than `meta` alone.
        $this->withHeaders($this->headers())
            ->getJson("{$url}?per_page=10000")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        $response = $this->withHeaders($this->headers())
            ->getJson("{$url}?per_page=50");

        $response->assertStatus(200);
        $this->assertEquals(50, $response->json('meta.per_page')); // capped at 50
    }

    /**
     * Issue #894: this endpoint caps at 50, and the cap was enforced from above
     * only. A negative `per_page` is truthy, survives `paginate()`'s `?:`
     * fallback and reaches `limit(-1)`, which the query builder drops — the SQL
     * loses its LIMIT clause and returns every audit. Out-of-range values are
     * now a 422, like `ReportDays` for `?days`; 50 stays valid because the rule
     * is parametrised to this endpoint's own cap.
     */
    /**
     * #2293: the audits list carries the T4 envelope (`data` + `links` +
     * `meta`), and its links preserve the caller's filters and window.
     */
    public function test_index_includes_links_preserving_filters_and_window(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->hardware->update(['comments' => "Update {$i}"]);
        }

        $url = "/api/hardware/{$this->hardware->id}/audits?source=web&per_page=2&page=1";

        $first = $this->withHeaders($this->headers())->getJson($url);
        $first->assertStatus(200)
            ->assertJsonStructure([
                'data',
                'links' => ['first', 'last', 'prev', 'next'],
                'meta' => ['current_page', 'last_page', 'per_page', 'total'],
            ]);

        $this->assertCount(2, $first->json('data'));
        $this->assertSame(1, $first->json('meta.current_page'));
        $this->assertSame(3, $first->json('meta.last_page'));
        $this->assertSame(2, $first->json('meta.per_page'));
        $this->assertSame(5, $first->json('meta.total'));

        $links = $first->json('links');
        $this->assertNull($links['prev']);
        $this->assertSame(1, (int) $this->queryValue($links['first'], 'page'));
        $this->assertSame(2, (int) $this->queryValue($links['next'], 'page'));
        $this->assertSame(3, (int) $this->queryValue($links['last'], 'page'));
        $this->assertSame('2', $this->queryValue($links['next'], 'per_page'));
        $this->assertSame('web', $this->queryValue($links['next'], 'source'));

        $middle = $this->withHeaders($this->headers())
            ->getJson("/api/hardware/{$this->hardware->id}/audits?source=web&per_page=2&page=2");
        $middle->assertStatus(200)->assertJsonPath('meta.current_page', 2);
        $this->assertSame(1, (int) $this->queryValue($middle->json('links.prev'), 'page'));
        $this->assertSame(3, (int) $this->queryValue($middle->json('links.next'), 'page'));
        $this->assertSame('web', $this->queryValue($middle->json('links.next'), 'source'));
    }

    public function test_index_rejects_out_of_range_per_page(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->hardware->update(['comments' => "Update {$i}"]);
        }

        $url = "/api/hardware/{$this->hardware->id}/audits";

        $this->withHeaders($this->headers())
            ->getJson("{$url}?per_page=-1")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        $this->withHeaders($this->headers())->getJson("{$url}?per_page=0")->assertStatus(422);

        // Above this endpoint's own cap of 50.
        $this->withHeaders($this->headers())->getJson("{$url}?per_page=51")->assertStatus(422);

        // The cap itself is still accepted, while non-strict input is a 422
        // (#2293): booleans/floats/junk no longer fall back to the default.
        $this->withHeaders($this->headers())->getJson("{$url}?per_page=50")->assertStatus(200);
        foreach (['abc', 'true', '1.5', '1e2'] as $value) {
            $response = $this->withHeaders($this->headers())
                ->getJson("{$url}?per_page=".urlencode($value));

            $this->assertSame(422, $response->status(), "accepted per_page={$value}");
            $response->assertJsonValidationErrors(['per_page']);
        }
        $this->withHeaders($this->headers())->getJson("{$url}?per_page[]=1")->assertStatus(422);
    }

    // ---- Show / detail ----

    public function test_show_returns_full_diff(): void
    {
        $this->hardware->update(['cpu' => 'Intel i7', 'ram' => '16384']);

        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->first();

        $response = $this->withHeaders($this->headers())
            ->getJson("/api/hardware/{$this->hardware->id}/audits/{$audit->id}");

        $response->assertStatus(200)
            ->assertJsonPath('data.id', $audit->id)
            ->assertJsonPath('data.action', 'updated')
            ->assertJsonPath('data.action_label', 'بروزرسانی')
            ->assertJsonPath('data.source_label', 'وب')
            ->assertJsonStructure(['data' => ['changes', 'diff_summary', 'created_at_jalali', 'user']]);
    }

    public function test_show_returns_404_for_audit_of_another_hardware(): void
    {
        $hw2 = Hardware::create([
            'n_code' => $this->hardware->n_code,
            'pc_name' => 'TEST-PC-002',
            'type' => 'pc',
        ]);
        $audit2 = HardwareAudit::where('hardware_id', $hw2->id)->where('action', 'created')->first();

        $response = $this->withHeaders($this->headers())
            ->getJson("/api/hardware/{$this->hardware->id}/audits/{$audit2->id}");

        $response->assertStatus(404);
    }

    public function test_show_respects_org_scope(): void
    {
        $otherUnit = Unit::create(['name' => 'Other']);
        $otherNCode = (string) fake()->unique()->numerify('##########');
        Person::create(['n_code' => $otherNCode, 'f_name' => 'O', 'l_name' => 'U', 't_id' => $this->tId, 'e_id' => $this->eId, 's_id' => $this->sId, 'r_id' => $this->rId, 'u_id' => $otherUnit->id]);
        $otherUser = User::create(['n_code' => $otherNCode, 'password' => Hash::make('password')]);
        $otherUser->units()->attach($otherUnit->id, ['role' => 'staff', 'is_primary' => true]);
        $otherHardware = Hardware::create(['n_code' => $otherNCode, 'pc_name' => 'OTHER-PC', 'type' => 'pc']);
        $audit = HardwareAudit::where('hardware_id', $otherHardware->id)->where('action', 'created')->first();

        $response = $this->withHeaders($this->headers())
            ->getJson("/api/hardware/{$otherHardware->id}/audits/{$audit->id}");

        // API audit: out-of-scope reads answer 404, not 403.
        $response->assertNotFound();
    }

    // ---- Rollback error cases ----

    public function test_rollback_requires_field(): void
    {
        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)->where('action', 'created')->first();

        $response = $this->withHeaders($this->headers())
            ->postJson("/api/hardware/{$this->hardware->id}/audits/{$audit->id}/rollback", []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('field');
    }

    public function test_rollback_rejects_field_not_in_changes(): void
    {
        $this->hardware->update(['cpu' => 'Intel i7']);
        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)->where('action', 'updated')->first();

        // 'switch' is fillable but not in the updated audit (only cpu changed)
        $response = $this->withHeaders($this->headers())
            ->postJson("/api/hardware/{$this->hardware->id}/audits/{$audit->id}/rollback", [
                'field' => 'switch',
            ]);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Field not found in audit record.']);
    }

    public function test_rollback_returns_404_for_audit_of_other_hardware(): void
    {
        $hw2 = Hardware::create(['n_code' => $this->hardware->n_code, 'pc_name' => 'TEST-PC-002', 'type' => 'pc']);
        $audit2 = HardwareAudit::where('hardware_id', $hw2->id)->where('action', 'created')->first();

        $response = $this->withHeaders($this->headers())
            ->postJson("/api/hardware/{$this->hardware->id}/audits/{$audit2->id}/rollback", ['field' => 'cpu']);

        $response->assertStatus(404);
    }

    // ---- Export ----

    public function test_export_downloads_excel(): void
    {
        $this->hardware->update(['cpu' => 'Intel i7']);

        $response = $this->withHeaders($this->headers())
            ->get("/api/hardware/{$this->hardware->id}/audits/export");

        $response->assertStatus(200);
        $this->assertNotEmpty($response->baseResponse->headers->get('Content-Disposition') ?? $response->getContent());
    }

    public function test_export_respects_org_scope(): void
    {
        $otherUnit = Unit::create(['name' => 'Other']);
        $otherNCode = (string) fake()->unique()->numerify('##########');
        Person::create(['n_code' => $otherNCode, 'f_name' => 'O', 'l_name' => 'U', 't_id' => $this->tId, 'e_id' => $this->eId, 's_id' => $this->sId, 'r_id' => $this->rId, 'u_id' => $otherUnit->id]);
        $otherUser = User::create(['n_code' => $otherNCode, 'password' => Hash::make('password')]);
        $otherUser->units()->attach($otherUnit->id, ['role' => 'staff', 'is_primary' => true]);
        $otherHardware = Hardware::create(['n_code' => $otherNCode, 'pc_name' => 'PC-OTHER', 'type' => 'pc']);

        $response = $this->withHeaders($this->headers())
            ->get("/api/hardware/{$otherHardware->id}/audits/export");

        // API audit: out-of-scope reads answer 404, not 403.
        $response->assertNotFound();
    }

    // ---- Observer helpers ----

    public function test_record_bulk_audit_helper(): void
    {
        $observer = app(HardwareAuditObserver::class);
        $observer->recordBulkAudit($this->hardware, 'bulk_mark', [
            ['field' => 'mark', 'old' => false, 'new' => true],
        ]);

        $this->assertDatabaseHas('hardware_audits', [
            'hardware_id' => $this->hardware->id,
            'action' => 'bulk_mark',
            'source' => 'bulk',
        ]);
    }

    public function test_record_rollback_audit_helper(): void
    {
        $observer = app(HardwareAuditObserver::class);
        $observer->recordRollbackAudit($this->hardware, [
            ['field' => 'cpu', 'old' => 'Intel i7', 'new' => 'Intel i5'],
        ], $this->user->id);

        $this->assertDatabaseHas('hardware_audits', [
            'hardware_id' => $this->hardware->id,
            'action' => 'rollback',
            'source' => 'web',
        ]);
    }

    // ---- Source detection ----

    public function test_updated_via_api_sets_api_source(): void
    {
        $token = $this->user->createToken('test')->plainTextToken;
        $this->withHeaders($this->headers())
            ->putJson("/api/hardware/{$this->hardware->id}", [
                'cpu' => 'Intel Xeon',
            ])
            ->assertStatus(200);

        $this->assertDatabaseHas('hardware_audits', [
            'hardware_id' => $this->hardware->id,
            'action' => 'updated',
            'source' => 'api',
        ]);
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
