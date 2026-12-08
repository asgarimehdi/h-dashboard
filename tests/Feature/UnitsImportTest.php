<?php

namespace Tests\Feature;

use App\Imports\UnitsImport;
use App\Jobs\ImportUnitsJob;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Support\ImportStatus;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Support\Concerns\InteractsWithSignedDownloads;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(UnitsImport::class);

/**
 * Issue #2055 — the units import pins.
 *
 * Owner decisions exercised here: `full_path` is the identity; `province` and
 * `county` are separate columns; the export's `id` is ignored; an existing
 * path is an upsert; the gate is ministry/admin (not `organization` alone);
 * `is_active`, `can_receive_tickets`, `description`, `lat`/`lng` are part of
 * the contract.
 */
class UnitsImportTest extends TestCase
{
    use InteractsWithSignedDownloads;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    private const HEADERS = [
        'full_path',
        'name',
        'unit_type',
        'province',
        'county',
        'parent_name',
        'depth',
        'status',
        'can_receive_tickets',
        'description',
        'lat',
        'lng',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Session::flush();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();

        $this->seedUnitFixtures();
    }

    private function seedUnitFixtures(): void
    {
        DB::table('unit_types')->insert([
            ['id' => 1, 'name' => 'وزارت بهداشت', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'دانشگاه علوم پزشکی', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'name' => 'معاونت بهداشت', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 4, 'name' => 'شبکه بهداشت', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->resyncSequence('unit_types');

        DB::table('unit_type_relationships')->insert([
            ['child_unit_type_id' => 2, 'allowed_parent_unit_type_id' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['child_unit_type_id' => 3, 'allowed_parent_unit_type_id' => 2, 'created_at' => now(), 'updated_at' => now()],
            ['child_unit_type_id' => 4, 'allowed_parent_unit_type_id' => 3, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('regions')->insert([
            ['id' => 1, 'name' => 'استان تست', 'type' => 'province', 'parent_id' => null, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'شهرستان الف', 'type' => 'county', 'parent_id' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->resyncSequence('regions');

        // The ministry anchor (id 1) — the exact unit `units.index` treats as
        // ministry level and the anchor a subtree import hangs under.
        DB::table('units')->insert([
            'id' => 1,
            'name' => 'وزارت بهداشت',
            'unit_type_id' => 1,
            'parent_id' => null,
            'region_id' => null,
            'is_active' => true,
            'can_receive_tickets' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->resyncSequence('units');
    }

    /**
     * #2133: a second province/county pair that no in-scope unit sits in, so
     * the region is genuinely outside the importer's derived scope.
     */
    private function seedOutOfScopeRegion(): void
    {
        DB::table('regions')->insert([
            ['id' => 3, 'name' => 'استان دوم', 'type' => 'province', 'parent_id' => null, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 4, 'name' => 'شهرستان ب', 'type' => 'county', 'parent_id' => 3, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->resyncSequence('regions');
    }

    /**
     * An in-scope university in the given region. Its id is the import scope,
     * so only regions its own accessible units sit in are allowed.
     */
    private function scopedUnit(int $regionId): Unit
    {
        return Unit::factory()->create([
            'name' => 'دانشگاه علوم پزشکی',
            'unit_type_id' => 2,
            'parent_id' => 1,
            'region_id' => $regionId,
            'is_active' => true,
            'can_receive_tickets' => false,
            'description' => null,
        ]);
    }

    /**
     * @param  array<int, string>  $permissions
     * @return array{0: User, 1: Person}
     */
    private function userForUnit(int $unitId, array $permissions = ['organization'], ?string $role = null): array
    {
        $person = Person::factory()->create(['u_id' => $unitId]);
        $user = User::factory()->create(['n_code' => $person->n_code]);

        if ($role !== null) {
            $user->assignRole($role);
        }

        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        $user->units()->attach($unitId, ['role' => 'staff', 'is_primary' => true]);
        Session::put('current_unit_id', $unitId);

        return [$user, $person];
    }

    private function adminUser(): User
    {
        [$user] = $this->userForUnit(1, ['organization'], 'admin');

        $this->actingAs($user);

        return $user;
    }

    private function ministryUser(): User
    {
        [$user] = $this->userForUnit(1, ['organization']);

        $this->actingAs($user);

        return $user;
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<int, string>  $headers
     * @param  array<int, int>  $scope
     * @param  array<string, string>|null  $actions
     * @return array<string, mixed>
     */
    private function importSheet(
        array $rows,
        array $headers = self::HEADERS,
        array $scope = [1],
        ?array $actions = null,
        bool $canCreateRoot = false,
    ): array {
        $path = $this->writeSheet($rows, $headers);

        $import = new UnitsImport;
        $import->setAccessibleUnitIds($scope);
        $import->setCanCreateRoot($canCreateRoot);

        if ($actions !== null) {
            $import->setSelectedActions($actions);
        }

        Excel::import($import, $path);

        @unlink($path);

        return $import->getImportResults();
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<int, string>  $headers
     */
    private function writeSheet(array $rows, array $headers): string
    {
        $content = implode("\t", $headers)."\n";

        foreach ($rows as $row) {
            $content .= implode("\t", array_map(static fn ($cell): string => (string) $cell, $row))."\n";
        }

        $path = tempnam(sys_get_temp_dir(), 'units-import-').'.csv';
        file_put_contents($path, $content);

        return $path;
    }

    /**
     * Turn a preview into the confirm action map the wizard would send.
     *
     * @param  array<string, mixed>  $preview
     * @return array<string, string>
     */
    private function confirmActions(array $preview): array
    {
        $actions = [];

        foreach ($preview['preview'] as $index => $row) {
            $actions['row_'.($index + 2)] = match ($row['status']) {
                'create' => 'create',
                'update' => 'update',
                default => 'skip',
            };
        }

        return $actions;
    }

    private function importAndConfirm(array $rows, array $scope = [1], bool $canCreateRoot = false, array $headers = self::HEADERS): array
    {
        $preview = $this->importSheet($rows, $headers, $scope, null, $canCreateRoot);

        return $this->importSheet($rows, $headers, $scope, $this->confirmActions($preview), $canCreateRoot);
    }

    // ------------------------------------------------------------------
    // Happy path
    // ------------------------------------------------------------------

    public function test_parent_and_child_rows_create_the_tree_with_correct_parent_ids(): void
    {
        $this->adminUser();

        $rows = [
            ['وزارت بهداشت > دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'استان تست', 'شهرستان الف', 'وزارت بهداشت', 1, 'فعال', '0', '', '', ''],
            ['وزارت بهداشت > دانشگاه علوم پزشکی > معاونت بهداشت', 'معاونت بهداشت', 'معاونت بهداشت', 'استان تست', 'شهرستان الف', 'دانشگاه علوم پزشکی', 2, 'فعال', '1', 'معاونت اصلی', '36.5', '52.1'],
        ];

        $preview = $this->importSheet($rows);
        $this->assertSame(2, $preview['created']);
        $this->assertCount(0, $preview['errors'], 'a valid sheet must preview without errors');
        $this->assertSame('create', $preview['preview'][0]['status']);
        $this->assertSame(0, Unit::query()->where('name', 'دانشگاه علوم پزشکی')->count(), 'preview must not write');

        $this->importSheet($rows, self::HEADERS, [1], $this->confirmActions($preview));

        $university = Unit::query()->where('name', 'دانشگاه علوم پزشکی')->firstOrFail();
        $deputy = Unit::query()->where('name', 'معاونت بهداشت')->firstOrFail();

        $this->assertSame(1, (int) $university->parent_id);
        $this->assertSame($university->id, (int) $deputy->parent_id);
        $this->assertSame(2, (int) $university->unit_type_id);
        $this->assertSame(3, (int) $deputy->unit_type_id);
        $this->assertSame(2, (int) $university->region_id, 'the county resolves to regions.id=2');
        $this->assertSame(2, (int) $deputy->region_id);
        $this->assertTrue((bool) $deputy->can_receive_tickets);
        $this->assertSame('معاونت اصلی', $deputy->description);
        $this->assertNotNull($deputy->lat);
        $this->assertEqualsWithDelta(36.5, (float) $deputy->lat, 0.0001);
    }

    public function test_child_can_precede_its_parent_row_in_the_sheet(): void
    {
        $this->adminUser();

        $rows = [
            // Child first: the sheet index must still resolve the queued parent.
            ['وزارت بهداشت > دانشگاه علوم پزشکی > معاونت بهداشت', 'معاونت بهداشت', 'معاونت بهداشت', '', '', 'دانشگاه علوم پزشکی', 2, 'فعال', '0', '', '', ''],
            ['وزارت بهداشت > دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', '', '', 'وزارت بهداشت', 1, 'فعال', '0', '', '', ''],
        ];

        $results = $this->importAndConfirm($rows);

        $this->assertSame(2, $results['created']);
        $this->assertCount(0, $results['errors']);

        $deputy = Unit::query()->where('name', 'معاونت بهداشت')->firstOrFail();
        $university = Unit::query()->where('name', 'دانشگاه علوم پزشکی')->firstOrFail();

        $this->assertSame($university->id, (int) $deputy->parent_id);
    }

    // ------------------------------------------------------------------
    // Contract: id is ignored, unknown headers are rejected
    // ------------------------------------------------------------------

    public function test_the_export_id_column_is_ignored(): void
    {
        $this->adminUser();

        $headers = array_merge(['id'], self::HEADERS);
        $row = ['999', 'وزارت بهداشت > دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', '', '', 'وزارت بهداشت', 1, 'فعال', '0', '', '', ''];

        $results = $this->importAndConfirm([$row], [1], false, $headers);

        $this->assertSame(1, $results['created']);

        $unit = Unit::query()->where('name', 'دانشگاه علوم پزشکی')->firstOrFail();

        $this->assertNotSame(999, (int) $unit->id, 'the system id must never be taken from the sheet');
    }

    public function test_unknown_headers_reject_every_row_and_write_nothing(): void
    {
        $this->adminUser();

        $headers = array_merge(self::HEADERS, ['surprise_column']);
        $row = ['وزارت بهداشت > دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', '', '', 'وزارت بهداشت', 1, 'فعال', '0', '', '', '', 'x'];

        $preview = $this->importSheet([$row], $headers);

        $this->assertSame(0, $preview['created']);
        $this->assertNotEmpty($preview['errors']);
        $this->assertStringContainsString('surprise_column', $preview['errors'][0]['error']);

        $this->importSheet([$row], $headers, [1], $this->confirmActions($preview));
        $this->assertSame(0, Unit::query()->where('name', 'دانشگاه علوم پزشکی')->count());
    }

    // ------------------------------------------------------------------
    // Bad parent, duplicate path, cycles
    // ------------------------------------------------------------------

    public function test_a_missing_parent_is_rejected_in_preview_and_nothing_is_written(): void
    {
        $this->adminUser();

        $rows = [
            ['وزارت بهداشت > دانشگاه علوم پزشکی > شبکه بهداشت', 'شبکه بهداشت', 'شبکه بهداشت', '', '', 'دانشگاه علوم پزشکی', 2, 'فعال', '0', '', '', ''],
        ];

        $preview = $this->importSheet($rows);

        $this->assertSame(0, $preview['created']);
        $this->assertSame('error', $preview['preview'][0]['status']);
        $this->assertStringContainsString('والد', $preview['errors'][0]['error']);

        $this->importSheet($rows, self::HEADERS, [1], $this->confirmActions($preview));
        $this->assertSame(0, Unit::query()->where('name', 'شبکه بهداشت')->count());
    }

    public function test_a_duplicated_path_is_rejected_for_every_row_sharing_it(): void
    {
        $this->adminUser();

        $rows = [
            ['وزارت بهداشت > دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', '', '', 'وزارت بهداشت', 1, 'فعال', '0', '', '', ''],
            ['وزارت بهداشت > دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', '', '', 'وزارت بهداشت', 1, 'فعال', '0', 'توضیح دوم', '', ''],
        ];

        $preview = $this->importSheet($rows);

        $this->assertSame(0, $preview['created']);
        $this->assertCount(2, $preview['errors']);
        $this->assertStringContainsString('تکراری', $preview['errors'][0]['error']);

        $this->importSheet($rows, self::HEADERS, [1], $this->confirmActions($preview));
        $this->assertSame(0, Unit::query()->where('name', 'دانشگاه علوم پزشکی')->count());
    }

    public function test_a_row_cannot_declare_itself_or_its_descendant_as_parent(): void
    {
        $this->adminUser();

        // A `parent_id` cycle is structurally impossible when the parent is
        // the prefix of `full_path`; this pins that a self-referential
        // declaration is rejected instead of creating one.
        $rows = [
            ['وزارت بهداشت > دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', '', '', 'وزارت بهداشت > دانشگاه علوم پزشکی', 1, 'فعال', '0', '', '', ''],
        ];

        $preview = $this->importSheet($rows);

        $this->assertSame(0, $preview['created']);
        $this->assertStringContainsString('والد مستقیم', $preview['errors'][0]['error']);
        $this->assertSame(0, Unit::query()->where('name', 'دانشگاه علوم پزشکی')->count());
    }

    // ------------------------------------------------------------------
    // Upsert (owner decision 4)
    // ------------------------------------------------------------------

    public function test_an_existing_path_is_updated_instead_of_skipped_or_duplicated(): void
    {
        $this->adminUser();

        $child = Unit::factory()->create([
            'name' => 'دانشگاه علوم پزشکی',
            'unit_type_id' => 2,
            'parent_id' => 1,
            'is_active' => true,
            'can_receive_tickets' => false,
            'description' => null,
        ]);

        $rows = [
            ['وزارت بهداشت > دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'استان تست', 'شهرستان الف', 'وزارت بهداشت', 1, 'غیرفعال', '1', 'به‌روزرسانی شد', '', ''],
        ];

        $preview = $this->importSheet($rows, self::HEADERS, [1, $child->id]);
        $this->assertSame('update', $preview['preview'][0]['status']);

        $results = $this->importSheet($rows, self::HEADERS, [1, $child->id], $this->confirmActions($preview));

        $this->assertSame(1, $results['updated']);
        $this->assertSame(1, Unit::query()->where('name', 'دانشگاه علوم پزشکی')->count());

        $child->refresh();
        $this->assertFalse((bool) $child->is_active);
        $this->assertTrue((bool) $child->can_receive_tickets);
        $this->assertSame('به‌روزرسانی شد', $child->description);
        $this->assertSame(2, (int) $child->region_id);
    }

    // ------------------------------------------------------------------
    // Scope and root privilege
    // ------------------------------------------------------------------

    public function test_a_unit_outside_the_importers_scope_is_rejected(): void
    {
        $this->adminUser();

        $outOfScope = Unit::factory()->create([
            'name' => 'دانشگاه علوم پزشکی',
            'unit_type_id' => 2,
            'parent_id' => 1,
        ]);

        $rows = [
            ['وزارت بهداشت > دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', '', '', 'وزارت بهداشت', 1, 'فعال', '0', 'دستکاری', '', ''],
        ];

        // Scope deliberately excludes the unit's own id.
        $preview = $this->importSheet($rows, self::HEADERS, [1]);

        $this->assertSame(0, $preview['updated']);
        $this->assertStringContainsString('دامنه دسترسی', $preview['errors'][0]['error']);

        $outOfScope->refresh();
        $this->assertNotSame('دستکاری', $outOfScope->description);
    }

    public function test_a_create_under_an_out_of_scope_parent_is_rejected(): void
    {
        $this->adminUser();

        $outOfScopeParent = Unit::factory()->create([
            'name' => 'دانشگاه علوم پزشکی',
            'unit_type_id' => 2,
            'parent_id' => 1,
        ]);

        $rows = [
            ['وزارت بهداشت > دانشگاه علوم پزشکی > شبکه بهداشت', 'شبکه بهداشت', 'شبکه بهداشت', '', '', 'دانشگاه علوم پزشکی', 2, 'فعال', '0', '', '', ''],
        ];

        // The root is in scope, the created parent is not: the row must be
        // refused even though the caller can see the top of the tree.
        $preview = $this->importSheet($rows, self::HEADERS, [1]);

        $this->assertSame(0, $preview['created']);
        $this->assertStringContainsString('دامنه دسترسی', $preview['errors'][0]['error']);
    }

    // ------------------------------------------------------------------
    // Region scope (#2133)
    // ------------------------------------------------------------------

    public function test_a_create_in_a_region_outside_the_importers_scope_is_rejected(): void
    {
        $this->seedOutOfScopeRegion();
        $parent = $this->scopedUnit(1);

        $rows = [
            ['وزارت بهداشت > دانشگاه علوم پزشکی > معاونت بهداشت', 'معاونت بهداشت', 'معاونت بهداشت', 'استان دوم', 'شهرستان ب', 'دانشگاه علوم پزشکی', 2, 'فعال', '0', '', '', ''],
        ];

        // The parent is in scope (its region 1 is allowed); the target county 4
        // belongs to no accessible unit, so the row must be refused.
        $preview = $this->importSheet($rows, self::HEADERS, [$parent->id]);

        $this->assertSame(0, $preview['created']);
        $this->assertStringContainsString('منطقه', $preview['errors'][0]['error']);
        $this->assertSame(0, Unit::query()->where('name', 'معاونت بهداشت')->count());

        $results = $this->importSheet($rows, self::HEADERS, [$parent->id], $this->confirmActions($preview));

        $this->assertSame(0, $results['created']);
        $this->assertSame(0, Unit::query()->where('name', 'معاونت بهداشت')->count());
    }

    public function test_moving_an_in_scope_unit_to_an_out_of_scope_region_is_rejected(): void
    {
        $this->seedOutOfScopeRegion();
        $unit = $this->scopedUnit(2);

        $rows = [
            ['وزارت بهداشت > دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'استان دوم', 'شهرستان ب', 'وزارت بهداشت', 1, 'فعال', '0', 'دستکاری', '', ''],
        ];

        $preview = $this->importSheet($rows, self::HEADERS, [$unit->id]);

        $this->assertSame(0, $preview['updated']);
        $this->assertStringContainsString('منطقه', $preview['errors'][0]['error']);

        $unit->refresh();
        $this->assertSame(2, (int) $unit->region_id);
        $this->assertNull($unit->description);
    }

    public function test_resubmitting_the_stored_region_is_allowed(): void
    {
        $unit = $this->scopedUnit(2);

        $rows = [
            ['وزارت بهداشت > دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'استان تست', 'شهرستان الف', 'وزارت بهداشت', 1, 'فعال', '0', 'به‌روزرسانی', '', ''],
        ];

        $preview = $this->importSheet($rows, self::HEADERS, [$unit->id]);
        $this->assertSame('update', $preview['preview'][0]['status']);

        $results = $this->importSheet($rows, self::HEADERS, [$unit->id], $this->confirmActions($preview));

        $this->assertSame(1, $results['updated']);
        $unit->refresh();
        $this->assertSame(2, (int) $unit->region_id);
        $this->assertSame('به‌روزرسانی', $unit->description);
    }

    public function test_a_row_without_a_region_is_allowed(): void
    {
        $parent = $this->scopedUnit(1);

        $rows = [
            ['وزارت بهداشت > دانشگاه علوم پزشکی > معاونت بهداشت', 'معاونت بهداشت', 'معاونت بهداشت', '', '', 'دانشگاه علوم پزشکی', 2, 'فعال', '0', '', '', ''],
        ];

        $preview = $this->importSheet($rows, self::HEADERS, [$parent->id]);
        $this->assertSame(1, $preview['created']);

        $results = $this->importSheet($rows, self::HEADERS, [$parent->id], $this->confirmActions($preview));

        $this->assertSame(1, $results['created']);
        $this->assertNull(Unit::query()->where('name', 'معاونت بهداشت')->firstOrFail()->region_id);
    }

    public function test_an_org_wide_scope_may_use_any_region(): void
    {
        $this->seedOutOfScopeRegion();

        $rows = [
            ['وزارت بهداشت > دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'استان دوم', 'شهرستان ب', 'وزارت بهداشت', 1, 'فعال', '0', '', '', ''],
        ];

        // The root unit is in scope: the caller sees the whole organization, so
        // there is no "outside" region to enforce.
        $preview = $this->importSheet($rows, self::HEADERS, [1]);
        $this->assertSame(1, $preview['created']);

        $results = $this->importSheet($rows, self::HEADERS, [1], $this->confirmActions($preview));

        $this->assertSame(1, $results['created']);
        $this->assertSame(4, (int) Unit::query()->where('name', 'دانشگاه علوم پزشکی')->firstOrFail()->region_id);
    }

    public function test_creating_a_root_unit_requires_the_admin_role(): void
    {
        $this->ministryUser();

        $rows = [
            ['ریشه تازه', 'ریشه تازه', 'وزارت بهداشت', '', '', '', 0, 'فعال', '0', '', '', ''],
        ];

        $preview = $this->importSheet($rows, self::HEADERS, [1], null, false);

        $this->assertSame(0, $preview['created']);
        $this->assertStringContainsString('مدیر سیستم', $preview['errors'][0]['error']);
        $this->assertSame(0, Unit::query()->where('name', 'ریشه تازه')->count());
    }

    // ------------------------------------------------------------------
    // Type compatibility
    // ------------------------------------------------------------------

    public function test_a_unit_type_incompatible_with_its_parent_is_rejected(): void
    {
        $this->adminUser();

        // شبکه بهداشت (4) may only sit under معاونت بهداشت (3), never directly
        // under the ministry (1).
        $rows = [
            ['وزارت بهداشت > شبکه بهداشت', 'شبکه بهداشت', 'شبکه بهداشت', '', '', 'وزارت بهداشت', 1, 'فعال', '0', '', '', ''],
        ];

        $preview = $this->importSheet($rows);

        $this->assertSame(0, $preview['created']);
        $this->assertStringContainsString('مجاز نیست', $preview['errors'][0]['error']);
    }

    // ------------------------------------------------------------------
    // Round-trip: export → import (admin only, #2055 Step 3)
    // ------------------------------------------------------------------

    public function test_export_then_import_reproduces_the_deleted_subtree(): void
    {
        $this->adminUser();

        $university = Unit::factory()->create([
            'name' => 'دانشگاه علوم پزشکی',
            'unit_type_id' => 2,
            'parent_id' => 1,
            'region_id' => 2,
            'description' => 'دانشگاه',
        ]);
        $network = Unit::factory()->create([
            'name' => 'معاونت بهداشت',
            'unit_type_id' => 3,
            'parent_id' => $university->id,
            'region_id' => 2,
        ]);

        $downloaded = $this->downloadedExport();
        $this->assertFileExists($downloaded);

        // A "fresh" target for the subtree: only the ministry anchor survives.
        $network->delete();
        $university->delete();
        $this->assertSame(0, Unit::query()->where('name', 'دانشگاه علوم پزشکی')->count());

        $preview = $this->importSheetFromFile($downloaded, [1], true);

        $this->assertCount(0, $preview['errors'], 'the export file must import without errors');
        $this->assertSame(2, $preview['created'], 'the two deleted units come back');

        $this->importSheetFromFile($downloaded, [1], true, $this->confirmActions($preview));

        $restoredUniversity = Unit::query()->where('name', 'دانشگاه علوم پزشکی')->firstOrFail();
        $restoredNetwork = Unit::query()->where('name', 'معاونت بهداشت')->firstOrFail();

        $this->assertSame(1, (int) $restoredUniversity->parent_id);
        $this->assertSame($restoredUniversity->id, (int) $restoredNetwork->parent_id);
        $this->assertSame(2, (int) $restoredUniversity->unit_type_id);
        $this->assertSame(3, (int) $restoredNetwork->unit_type_id);
        $this->assertSame(2, (int) $restoredUniversity->region_id);
        $this->assertSame(2, (int) $restoredNetwork->region_id);

        @unlink($downloaded);
    }

    private function downloadedExport(): string
    {
        $response = $this->get($this->signedDownloadUrl('units.export'));
        $response->assertOk();

        $file = $response->baseResponse->getFile();
        $this->assertNotNull($file);

        $target = tempnam(sys_get_temp_dir(), 'units-export-').'.xlsx';
        copy($file->getPathname(), $target);

        return $target;
    }

    /**
     * @param  array<int, int>  $scope
     * @param  array<string, string>|null  $actions
     * @return array<string, mixed>
     */
    private function importSheetFromFile(string $path, array $scope, bool $canCreateRoot, ?array $actions = null): array
    {
        $import = new UnitsImport;
        $import->setAccessibleUnitIds($scope);
        $import->setCanCreateRoot($canCreateRoot);

        if ($actions !== null) {
            $import->setSelectedActions($actions);
        }

        Excel::import($import, $path);

        return $import->getImportResults();
    }

    public function test_is_active_column_overrides_the_status_column(): void
    {
        $this->adminUser();

        $headers = array_merge(self::HEADERS, ['is_active']);
        $row = ['وزارت بهداشت > دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', '', '', 'وزارت بهداشت', 1, 'فعال', '0', '', '', '', 'false'];

        $results = $this->importAndConfirm([$row], [1], false, $headers);

        $this->assertSame(1, $results['created']);

        $unit = Unit::query()->where('name', 'دانشگاه علوم پزشکی')->firstOrFail();

        // `status` says فعال but the explicit `is_active` column wins.
        $this->assertFalse((bool) $unit->is_active);
    }

    /**
     * #2121: a child of a parent row the preview rejects can never be written.
     * The preview must say so (not offer a green `create`) and the confirm
     * pass must skip it with its own error instead of throwing at flush time
     * and rolling the whole sheet back.
     */
    public function test_a_child_of_a_rejected_parent_is_rejected_without_failing_the_sheet(): void
    {
        $this->adminUser();

        $rows = [
            // The parent is rejected for an unknown province; its type is
            // otherwise valid, so the child's own checks pass.
            ['وزارت بهداشت > دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'استان ناموجود', '', 'وزارت بهداشت', 1, 'فعال', '0', '', '', ''],
            ['وزارت بهداشت > دانشگاه علوم پزشکی > معاونت بهداشت', 'معاونت بهداشت', 'معاونت بهداشت', '', '', 'دانشگاه علوم پزشکی', 2, 'فعال', '0', '', '', ''],
        ];

        $preview = $this->importSheet($rows);

        $this->assertSame(0, $preview['created'], 'the child cannot be written, so it must not preview as a create');
        $this->assertSame('error', $preview['preview'][1]['status']);
        $this->assertCount(2, $preview['errors']);
        $this->assertSame(3, $preview['errors'][1]['row']);
        $this->assertStringContainsString('والد', $preview['errors'][1]['error']);
        $this->assertStringContainsString('دانشگاه علوم پزشکی', $preview['errors'][1]['error']);

        // Confirming must not throw: the child is skipped, not the whole sheet.
        $results = $this->importSheet($rows, self::HEADERS, [1], $this->confirmActions($preview));

        $this->assertSame(0, $results['created']);
        $this->assertSame(2, $results['skipped']);
        $this->assertCount(2, $results['errors']);
        $this->assertSame(0, Unit::query()->whereIn('name', ['دانشگاه علوم پزشکی', 'معاونت بهداشت'])->count());
    }

    /**
     * #2121: skipping the parent row in the preview leaves the child without a
     * parent, so the child is skipped with its own error while the rest of the
     * sheet is written.
     */
    public function test_skipping_a_parent_row_skips_its_child_and_keeps_the_rest_of_the_sheet(): void
    {
        $this->adminUser();

        $rows = [
            ['وزارت بهداشت > دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', '', '', 'وزارت بهداشت', 1, 'فعال', '0', '', '', ''],
            ['وزارت بهداشت > دانشگاه علوم پزشکی > معاونت بهداشت', 'معاونت بهداشت', 'معاونت بهداشت', '', '', 'دانشگاه علوم پزشکی', 2, 'فعال', '0', '', '', ''],
            ['وزارت بهداشت > دانشگاه علوم پزشکی تبریز', 'دانشگاه علوم پزشکی تبریز', 'دانشگاه علوم پزشکی', '', '', 'وزارت بهداشت', 1, 'فعال', '0', '', '', ''],
        ];

        $preview = $this->importSheet($rows);
        $this->assertSame(3, $preview['created']);

        $actions = $this->confirmActions($preview);
        $actions['row_2'] = 'skip';

        $results = $this->importSheet($rows, self::HEADERS, [1], $actions);

        $this->assertSame(1, $results['created'], 'the unrelated row must still be created');
        $this->assertSame(2, $results['skipped']);
        $this->assertCount(1, $results['errors']);
        $this->assertSame(3, $results['errors'][0]['row']);
        $this->assertStringContainsString('والد', $results['errors'][0]['error']);
        $this->assertStringContainsString('دانشگاه علوم پزشکی', $results['errors'][0]['error']);

        $this->assertSame(1, Unit::query()->where('name', 'دانشگاه علوم پزشکی تبریز')->count());
        $this->assertSame(0, Unit::query()->whereIn('name', ['دانشگاه علوم پزشکی', 'معاونت بهداشت'])->count());
    }

    /**
     * #2121: the writability check is a transitive closure over the sheet's
     * parent graph — a grandchild of a skipped ancestor must be skipped too,
     * each descendant with its own error.
     */
    public function test_skipping_an_ancestor_skips_every_descendant_in_the_chain(): void
    {
        $this->adminUser();

        $rows = [
            ['وزارت بهداشت > دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', '', '', 'وزارت بهداشت', 1, 'فعال', '0', '', '', ''],
            ['وزارت بهداشت > دانشگاه علوم پزشکی > معاونت بهداشت', 'معاونت بهداشت', 'معاونت بهداشت', '', '', 'دانشگاه علوم پزشکی', 2, 'فعال', '0', '', '', ''],
            ['وزارت بهداشت > دانشگاه علوم پزشکی > معاونت بهداشت > شبکه بهداشت', 'شبکه بهداشت', 'شبکه بهداشت', '', '', 'معاونت بهداشت', 3, 'فعال', '0', '', '', ''],
            ['وزارت بهداشت > دانشگاه علوم پزشکی تبریز', 'دانشگاه علوم پزشکی تبریز', 'دانشگاه علوم پزشکی', '', '', 'وزارت بهداشت', 1, 'فعال', '0', '', '', ''],
        ];

        $preview = $this->importSheet($rows);
        $this->assertSame(4, $preview['created']);

        $actions = $this->confirmActions($preview);
        $actions['row_2'] = 'skip';

        $results = $this->importSheet($rows, self::HEADERS, [1], $actions);

        $this->assertSame(1, $results['created']);
        $this->assertSame(3, $results['skipped']);
        $this->assertSame([3, 4], array_column($results['errors'], 'row'));
        $this->assertSame(0, Unit::query()->whereIn('name', ['دانشگاه علوم پزشکی', 'معاونت بهداشت', 'شبکه بهداشت'])->count());
        $this->assertSame(1, Unit::query()->where('name', 'دانشگاه علوم پزشکی تبریز')->count());
    }

    /**
     * #2121: the wizard accepts `update` for any row, including one the preview
     * calls `create`. That row is not written either, so its child is skipped
     * with the same clear error.
     */
    public function test_choosing_update_for_a_parent_row_that_is_created_skips_its_child(): void
    {
        $this->adminUser();

        $rows = [
            ['وزارت بهداشت > دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', '', '', 'وزارت بهداشت', 1, 'فعال', '0', '', '', ''],
            ['وزارت بهداشت > دانشگاه علوم پزشکی > معاونت بهداشت', 'معاونت بهداشت', 'معاونت بهداشت', '', '', 'دانشگاه علوم پزشکی', 2, 'فعال', '0', '', '', ''],
        ];

        $preview = $this->importSheet($rows);

        $actions = $this->confirmActions($preview);
        $actions['row_2'] = 'update';

        $results = $this->importSheet($rows, self::HEADERS, [1], $actions);

        $this->assertSame(0, $results['created']);
        $this->assertSame(2, $results['skipped']);
        $this->assertCount(1, $results['errors']);
        $this->assertSame(3, $results['errors'][0]['row']);
        $this->assertSame(0, Unit::query()->whereIn('name', ['دانشگاه علوم پزشکی', 'معاونت بهداشت'])->count());
    }

    public function test_the_queued_job_writes_the_tree_and_deletes_the_stored_sheet(): void
    {
        $user = $this->adminUser();

        $csv = implode("\t", self::HEADERS)."\n"
            ."وزارت بهداشت > دانشگاه علوم پزشکی\tدانشگاه علوم پزشکی\tدانشگاه علوم پزشکی\t\t\tوزارت بهداشت\t1\tفعال\t0\t\t\t\n";

        $path = 'imports/units-job-test.csv';
        Storage::disk()->put($path, $csv);

        $job = new ImportUnitsJob(
            path: $path,
            compareKey: 'full_path',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [1],
            userId: $user->id,
        );

        $job->handle();

        $this->assertSame(1, Unit::query()->where('name', 'دانشگاه علوم پزشکی')->count());
        $this->assertFalse(Storage::disk()->exists($path), 'a successful run deletes the stored sheet');
    }

    /**
     * #2078: the units importer shares the same commit boundary as the other
     * two wizards. A failing post-commit cleanup must keep the published
     * success and only add a warning.
     */
    public function test_a_post_commit_cleanup_failure_keeps_the_committed_success(): void
    {
        Storage::fake('local');

        $user = $this->adminUser();

        $csv = implode("\t", self::HEADERS)."\n"
            ."وزارت بهداشت > دانشگاه علوم پزشکی\tدانشگاه علوم پزشکی\tدانشگاه علوم پزشکی\t\t\tوزارت بهداشت\t1\tفعال\t0\t\t\t\n";

        $path = 'imports/units-post-commit.csv';
        Storage::disk('local')->put($path, $csv);

        $token = 'units-post-commit';
        $this->assertTrue(ImportStatus::claim($user->id, $token));

        $this->failStoredSheetDeletion();

        (new ImportUnitsJob(
            path: $path,
            compareKey: 'full_path',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [1],
            userId: $user->id,
            statusToken: $token,
        ))->handle();

        $this->assertSame(1, Unit::query()->where('name', 'دانشگاه علوم پزشکی')->count());

        $result = ImportStatus::read($user->id, $token);
        $this->assertNotNull($result);
        $this->assertSame('done', $result['state']);
        $this->assertTrue($result['committed']);
        $this->assertSame(1, $result['created']);
        $this->assertNotEmpty($result['warnings'] ?? []);
        $this->assertTrue(ImportStatus::claim($user->id, 'next-token'));
    }

    // ------------------------------------------------------------------
    // Wizard authorization (route + component)
    // ------------------------------------------------------------------

    public function test_the_wizard_renders_for_an_admin(): void
    {
        $this->adminUser();

        $this->get(route('units.import'))->assertOk();
    }

    public function test_organization_permission_alone_is_not_enough(): void
    {
        $unit = Unit::factory()->create([
            'name' => 'دانشگاه علوم پزشکی',
            'unit_type_id' => 2,
            'parent_id' => 1,
        ]);

        [$user] = $this->userForUnit($unit->id, ['organization']);
        $this->actingAs($user);

        $this->get(route('units.import'))->assertForbidden();
    }

    public function test_the_ministry_level_account_may_open_the_wizard(): void
    {
        $this->ministryUser();

        $this->get(route('units.import'))->assertOk();
    }

    public function test_a_preview_with_a_bad_parent_writes_nothing(): void
    {
        $this->adminUser();

        $csv = implode("\t", self::HEADERS)."\n"
            ."وزارت بهداشت > دانشگاه علوم پزشکی > شبکه بهداشت\tشبکه بهداشت\tشبکه بهداشت\t\t\tدانشگاه علوم پزشکی\t2\tفعال\t0\t\t\t\n";

        Livewire::test('units.import-units.import-units')
            ->set('file', UploadedFile::fake()->createWithContent('units.csv', $csv))
            ->call('importPreview')
            ->assertSet('showPreview', true)
            ->assertSee('پیش‌نمایش تغییرات');

        $this->assertSame(0, Unit::query()->where('name', 'شبکه بهداشت')->count());
    }

    public function test_the_wizard_preview_and_confirm_write_the_child_unit(): void
    {
        $this->adminUser();

        $csv = implode("\t", self::HEADERS)."\n"
            ."وزارت بهداشت > دانشگاه علوم پزشکی\tدانشگاه علوم پزشکی\tدانشگاه علوم پزشکی\tاستان تست\tشهرستان الف\tوزارت بهداشت\t1\tفعال\t0\t\t\t\n";

        Livewire::test('units.import-units.import-units')
            ->set('file', UploadedFile::fake()->createWithContent('units.csv', $csv))
            ->call('importPreview')
            ->assertSet('showPreview', true)
            ->call('confirmImport');

        $this->assertDatabaseHas('units', [
            'name' => 'دانشگاه علوم پزشکی',
            'parent_id' => 1,
        ]);
    }

    // ==================== #2175: shared tri-state boolean parser ====================

    /**
     * Per-column pin: «فعال» means active=true for units (both `status` and
     * the explicit `can_receive_tickets` column), while the same token is
     * false for hardware `shutdown`/`mark`. The shared parser must not merge
     * those token policies.
     */
    public function test_faal_is_true_for_units_in_both_boolean_columns(): void
    {
        $this->adminUser();

        $rows = [
            ['وزارت بهداشت > دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', '', '', 'وزارت بهداشت', 1, 'فعال', 'فعال', '', '', ''],
        ];

        $results = $this->importAndConfirm($rows);

        $this->assertSame(1, $results['created']);
        $this->assertSame([], $results['errors']);

        $unit = Unit::query()->where('name', 'دانشگاه علوم پزشکی')->firstOrFail();
        $this->assertTrue((bool) $unit->is_active);
        $this->assertTrue((bool) $unit->can_receive_tickets);
    }

    /**
     * The units importer already rejected an unknown token; delegating to the
     * shared parser must keep that row-rejection contract in both passes.
     */
    public function test_an_unknown_boolean_token_rejects_the_unit_row(): void
    {
        $this->adminUser();

        $rows = [
            ['وزارت بهداشت > دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', 'دانشگاه علوم پزشکی', '', '', 'وزارت بهداشت', 1, 'فعال', 'شاید', '', '', ''],
        ];

        $preview = $this->importSheet($rows);

        $this->assertSame(0, $preview['created']);
        $this->assertSame('error', $preview['preview'][0]['status']);
        $this->assertStringContainsString('معتبر نیست', $preview['errors'][0]['error']);

        $results = $this->importSheet($rows, self::HEADERS, [1], $this->confirmActions($preview));

        $this->assertSame(0, $results['created']);
        $this->assertSame(1, $results['skipped']);
        $this->assertSame(0, Unit::query()->where('name', 'دانشگاه علوم پزشکی')->count());
    }
}
