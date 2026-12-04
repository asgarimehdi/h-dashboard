<?php

namespace Tests\Feature;

use App\Exports\UnitsExport;
use App\Http\Controllers\Api\UnitsExportController;
use App\Http\Middleware\ValidateUnitContext;
use App\Models\Unit;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\Concerns\InteractsWithSignedDownloads;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(UnitsExportController::class);

class UnitsExportTest extends TestCase
{
    use InteractsWithSignedDownloads;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Session::flush();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();

        $this->seedUnitTypes();
        $this->seedRegions();
    }

    protected function seedUnitTypes(): void
    {
        DB::table('unit_types')->insert([
            ['id' => 1, 'name' => 'وزارت بهداشت', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'دانشگاه علوم پزشکی', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'name' => 'معاونت بهداشت', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 4, 'name' => 'شبکه بهداشت', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->resyncSequence('unit_types');
    }

    protected function seedRegions(): void
    {
        DB::table('regions')->insert([
            ['id' => 1, 'name' => 'استان تست', 'type' => 'province', 'parent_id' => null, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'شهرستان الف', 'type' => 'county', 'parent_id' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->resyncSequence('regions');
    }

    /**
     * Download the real xlsx and return its data rows (headings excluded),
     * each row keyed A..Z so columns can be read by heading.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function rowsFromRoute(): array
    {
        $path = $this->downloadedFilePath();

        $spreadsheet = IOFactory::load($path);
        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, true);
        array_shift($rows);

        $spreadsheet->disconnectWorksheets();

        return array_values($rows);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, mixed>
     */
    protected function column(array $rows, string $heading): array
    {
        $column = array_search($heading, (new UnitsExport(collect(), []))->headings(), true);

        $this->assertNotFalse($column, "Unknown heading [{$heading}].");
        $letter = Coordinate::stringFromColumnIndex($column + 1);

        return array_map(
            fn (array $row) => $row[$letter] ?? null,
            $rows
        );
    }

    protected function downloadedFilePath(): string
    {
        $response = $this->get($this->signedDownloadUrl('units.export'));
        $response->assertOk();

        $path = $response->baseResponse->getFile()->getPathname();
        copy($path, $tmp = tempnam(sys_get_temp_dir(), 'units-export-').'.xlsx');

        return $tmp;
    }

    // -----------------------------------------------------------
    //  Slice 1 — route + authorization
    // -----------------------------------------------------------

    public function test_export_route_exists(): void
    {
        $this->assertTrue(
            Route::has('units.export'),
            'Route units.export is not registered.'
        );
    }

    public function test_export_route_requires_auth(): void
    {
        $this->get(route('units.export'))->assertRedirect(route('login'));
    }

    public function test_export_route_requires_organization_permission(): void
    {
        ['user' => $basicUser] = $this->createUserWithUnit();
        $this->actingAs($basicUser);

        $this->get(route('units.export'))->assertForbidden();
    }

    public function test_export_route_returns_xlsx_for_authorized_user(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['unit_type_id' => 2, 'is_active' => true]);
        $this->actingAs($user);

        $response = $this->get($this->signedDownloadUrl('units.export'));

        $response->assertOk();
        $response->assertDownload();
    }

    // -----------------------------------------------------------
    //  Slice 2 — headings + row shape
    // -----------------------------------------------------------

    public function test_export_headings_are_the_eight_persian_labels(): void
    {
        $export = new UnitsExport(collect(), []);

        $this->assertSame([
            'شناسه',
            'نام واحد',
            'نوع واحد',
            'شهرستان',
            'والد مستقیم',
            'مسیر کامل',
            'سطح',
            'وضعیت',
        ], $export->headings());
    }

    public function test_export_title_is_persian(): void
    {
        $this->assertSame('واحدها', (new UnitsExport(collect(), []))->title());
    }

    public function test_export_map_returns_one_row_per_column(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['unit_type_id' => 2, 'name' => 'دانشگاه تست', 'region_id' => 1, 'is_active' => true]);
        $this->actingAs($user);

        $export = new UnitsExport(
            collect([$unit->fresh()]),
            [$unit->id => ['path' => 'دانشگاه تست', 'depth' => 0, 'parent_name' => '']]
        );

        $row = $export->map($unit->fresh());

        $this->assertCount(8, $row);
        $this->assertSame($unit->id, $row[0]);
        $this->assertSame('دانشگاه تست', $row[1]);
        $this->assertSame('دانشگاه علوم پزشکی', $row[2]);
        $this->assertSame('-', $row[3], 'the unit is in a province, not a county');
        $this->assertSame('-', $row[4], 'a root unit has no parent name');
        $this->assertSame('دانشگاه تست', $row[5]);
        $this->assertSame(0, $row[6]);
        $this->assertSame('فعال', $row[7]);
    }

    public function test_export_marks_inactive_units(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['unit_type_id' => 2, 'name' => 'واحد غیرفعال', 'is_active' => false]);
        $this->actingAs($user);

        $export = new UnitsExport(
            collect([$unit->fresh()]),
            [$unit->id => ['path' => 'واحد غیرفعال', 'depth' => 0, 'parent_name' => '']]
        );

        $this->assertSame('غیرفعال', $export->map($unit->fresh())[7]);
    }

    public function test_export_map_uses_unit_type_name(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['unit_type_id' => 3, 'is_active' => true]);
        $this->actingAs($user);

        $unit = $unit->fresh('unitType');
        $export = new UnitsExport(
            collect([$unit]),
            [$unit->id => ['path' => $unit->name, 'depth' => 0, 'parent_name' => '']]
        );

        $this->assertSame('معاونت بهداشت', $export->map($unit)[2]);
    }

    // -----------------------------------------------------------
    //  Slice 3 — access scoping
    // -----------------------------------------------------------

    public function test_export_contains_only_units_inside_the_callers_scope(): void
    {
        ['user' => $user, 'unit' => $root] = $this->createUserWithUnit(['organization']);
        $root->update(['unit_type_id' => 1, 'name' => 'وزارت تست', 'is_active' => true]);

        $child = Unit::factory()->create([
            'name' => 'زیرمجموعه تست',
            'unit_type_id' => 2,
            'parent_id' => $root->id,
            'region_id' => 1,
            'is_active' => true,
        ]);

        $outsider = Unit::factory()->create([
            'name' => 'واحد بیرون از دسترس',
            'unit_type_id' => 2,
            'parent_id' => null,
            'region_id' => 1,
            'is_active' => true,
        ]);

        $this->actingAs($user);

        $rows = $this->column($this->rowsFromRoute(), 'نام واحد');

        $this->assertContains('وزارت تست', $rows);
        $this->assertContains('زیرمجموعه تست', $rows);
        $this->assertNotContains('واحد بیرون از دسترس', $rows);
        $this->assertNotNull($child);
    }

    public function test_export_returns_only_headers_when_scope_is_empty(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['unit_type_id' => 2, 'is_active' => true]);
        $this->actingAs($user);

        // Drop the session context so accessibleUnitIds() resolves to the
        // user's own units only — still scoped, so force a truly empty scope.
        Session::forget('current_unit_id');
        $user->units()->detach();
        $user->person->update(['u_id' => null]);

        // Over HTTP the export route sits behind `unit_context`, so a
        // memberless caller is bounced to the picker before the controller
        // ever runs (#1830, owner decision D1=B) — it gets no file at all.
        $this->get(route('units.export'))->assertRedirect('/select-context');

        // The controller's own guard is what keeps an empty scope from
        // exporting the whole table (`whereRaw('1 = 0')`). It is pinned here
        // with only the `unit_context` middleware taken out of the way.
        $this->withoutMiddleware(ValidateUnitContext::class);

        $response = $this->get($this->signedDownloadUrl('units.export'));

        $response->assertOk();
        $response->assertDownload();
        $this->assertSame([], $this->rowsFromRoute());
    }

    // -----------------------------------------------------------
    //  Slice 4 — breadcrumb, depth, depth-first order
    // -----------------------------------------------------------

    public function test_export_builds_full_path_depth_and_parent_name(): void
    {
        ['user' => $user, 'unit' => $ministry] = $this->createUserWithUnit(['organization']);
        $ministry->update(['unit_type_id' => 1, 'name' => 'وزارت بهداشت', 'is_active' => true]);

        $university = Unit::factory()->create([
            'name' => 'دانشگاه علوم پزشکی زنجان',
            'unit_type_id' => 2,
            'parent_id' => $ministry->id,
            'region_id' => 1,
            'is_active' => true,
        ]);

        $hospital = Unit::factory()->create([
            'name' => 'بیمارستان شهید فهمیده',
            'unit_type_id' => 4,
            'parent_id' => $university->id,
            'region_id' => 2,
            'is_active' => true,
        ]);

        $this->actingAs($user);

        $rows = $this->rowsFromRoute();

        $this->assertSame(
            [
                'وزارت بهداشت',
                'وزارت بهداشت > دانشگاه علوم پزشکی زنجان',
                'وزارت بهداشت > دانشگاه علوم پزشکی زنجان > بیمارستان شهید فهمیده',
            ],
            $this->column($rows, 'مسیر کامل')
        );
        $this->assertSame(
            ['وزارت بهداشت', 'دانشگاه علوم پزشکی زنجان', 'بیمارستان شهید فهمیده'],
            $this->column($rows, 'نام واحد')
        );
        $this->assertSame([0, 1, 2], array_map('intval', $this->column($rows, 'سطح')));
        $this->assertSame(
            ['-', 'وزارت بهداشت', 'دانشگاه علوم پزشکی زنجان'],
            $this->column($rows, 'والد مستقیم')
        );
        $this->assertSame(['وزارت بهداشت', 'دانشگاه علوم پزشکی', 'شبکه بهداشت'], $this->column($rows, 'نوع واحد'));
        $this->assertSame(['فعال', 'فعال', 'فعال'], $this->column($rows, 'وضعیت'));
        $this->assertNotNull($hospital);
    }

    public function test_export_orders_parents_before_children(): void
    {
        ['user' => $user, 'unit' => $ministry] = $this->createUserWithUnit(['organization']);
        $ministry->update(['unit_type_id' => 1, 'name' => 'الف', 'is_active' => true]);

        // Deliberately create the child before the parent in id order.
        $child = Unit::factory()->create([
            'name' => 'ب فرزند',
            'unit_type_id' => 2,
            'parent_id' => $ministry->id,
            'region_id' => 1,
            'is_active' => true,
        ]);
        $ministry->update(['name' => 'ج والد']);

        $this->actingAs($user);

        $order = $this->column($this->rowsFromRoute(), 'نام واحد');

        $this->assertLessThan(
            array_search('ب فرزند', $order, true),
            array_search('ج والد', $order, true),
            'Parent must be listed before its child.'
        );
        $this->assertNotNull($child);
    }

    public function test_export_breadcrumb_keeps_ancestors_above_the_callers_scope(): void
    {
        // Caller is scoped to a leaf unit; its ancestors are not in scope but
        // still name the path, matching what the tree page renders.
        $ministry = Unit::factory()->create([
            'name' => 'وزارت بالادست',
            'unit_type_id' => 1,
            'parent_id' => null,
            'is_active' => true,
        ]);
        $university = Unit::factory()->create([
            'name' => 'دانشگاه بالادست',
            'unit_type_id' => 2,
            'parent_id' => $ministry->id,
            'is_active' => true,
        ]);

        ['user' => $user, 'unit' => $leaf] = $this->createUserWithUnit(['organization']);
        $leaf->update([
            'name' => 'واحد برگ',
            'unit_type_id' => 3,
            'parent_id' => $university->id,
            'is_active' => true,
        ]);

        $this->actingAs($user);

        $paths = $this->column($this->rowsFromRoute(), 'مسیر کامل');

        $this->assertSame(['وزارت بالادست > دانشگاه بالادست > واحد برگ'], $paths);
        $this->assertSame([2], array_map('intval', $this->column($this->rowsFromRoute(), 'سطح')));
    }

    // -----------------------------------------------------------
    //  Slice 5 — county column
    // -----------------------------------------------------------

    public function test_export_headings_include_the_county_column(): void
    {
        $headings = (new UnitsExport(collect(), []))->headings();

        $this->assertContains('شهرستان', $headings);
    }

    public function test_export_writes_the_county_name_for_a_unit_in_a_county(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['unit_type_id' => 4, 'name' => 'شبکه بهداشت الف', 'region_id' => 2, 'is_active' => true]);
        $this->actingAs($user);

        $rows = $this->rowsFromRoute();

        $this->assertSame(['شهرستان الف'], $this->column($rows, 'شهرستان'));
    }

    public function test_export_county_column_is_dash_for_a_unit_in_a_province(): void
    {
        // A unit attached to a PROVINCE has no county of its own — the county
        // column must not silently inherit the province name.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['unit_type_id' => 2, 'name' => 'دانشگاه تست', 'region_id' => 1, 'is_active' => true]);
        $this->actingAs($user);

        $rows = $this->rowsFromRoute();

        $this->assertSame(['-'], $this->column($rows, 'شهرستان'));
    }

    public function test_export_county_column_is_dash_when_the_unit_has_no_region(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['unit_type_id' => 2, 'name' => 'واحد بدون منطقه', 'region_id' => null, 'is_active' => true]);
        $this->actingAs($user);

        $rows = $this->rowsFromRoute();

        $this->assertSame(['-'], $this->column($rows, 'شهرستان'));
    }

    public function test_export_county_column_groups_units_of_the_same_county_together(): void
    {
        // The point of the column: filtering in Excel by one county name must
        // select every unit in that county.
        $county = DB::table('regions')->insertGetId([
            'name' => 'شهرستان مشترک',
            'type' => 'county',
            'parent_id' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->resyncSequence('regions');

        $other = DB::table('regions')->insertGetId([
            'name' => 'شهرستان دیگر',
            'type' => 'county',
            'parent_id' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->resyncSequence('regions');

        ['user' => $user, 'unit' => $root] = $this->createUserWithUnit(['organization']);
        $root->update(['unit_type_id' => 1, 'name' => 'وزارت تست', 'region_id' => null, 'is_active' => true]);

        Unit::factory()->create([
            'name' => 'شبکه الف', 'unit_type_id' => 4, 'parent_id' => $root->id,
            'region_id' => $county, 'is_active' => true,
        ]);
        Unit::factory()->create([
            'name' => 'بیمارستان ب', 'unit_type_id' => 4, 'parent_id' => $root->id,
            'region_id' => $county, 'is_active' => true,
        ]);
        Unit::factory()->create([
            'name' => 'شبکه ج', 'unit_type_id' => 4, 'parent_id' => $root->id,
            'region_id' => $other, 'is_active' => true,
        ]);

        $this->actingAs($user);

        $counties = $this->column($this->rowsFromRoute(), 'شهرستان');

        $this->assertCount(4, $counties, 'the ministry plus its three children');
        $this->assertSame(['-'], [$counties[0]], 'the ministry has no county');
        $this->assertSame(
            2,
            count(array_filter($counties, fn ($c) => $c === 'شهرستان مشترک')),
            'filtering the column by one county must select every unit in it'
        );
        $this->assertContains('شهرستان دیگر', $counties);
    }

    // -----------------------------------------------------------
    //  Slice 6 — cycle guard on user-editable parent_id
    // -----------------------------------------------------------

    public function test_export_does_not_issue_a_query_per_row(): void
    {
        // The map walk is in-memory: adding units must not add queries. The
        // bound is measured on the current code, not guessed.
        ['user' => $user, 'unit' => $ministry] = $this->createUserWithUnit(['organization']);
        $ministry->update(['unit_type_id' => 1, 'name' => 'وزارت شمارش', 'is_active' => true]);

        foreach (range(1, 5) as $i) {
            Unit::factory()->create([
                'name' => "واحد شمارش {$i}",
                'unit_type_id' => 2,
                'parent_id' => $ministry->id,
                'region_id' => 1,
                'is_active' => true,
            ]);
        }

        $this->actingAs($user);

        // #2105 adds one constant `user_units` membership check per request.
        $this->assertNoNPlusOne(fn () => $this->rowsFromRoute(), 8);
    }

    public function test_export_paths_for_self_parent_and_cycle_are_exact(): void
    {
        // User-editable parent_id can point at itself or form a cycle. These
        // are the values produced today (traced from the walk, not previously
        // pinned): the migration to the shared helper changes them on purpose.
        $self = new Unit(['name' => 'الف']);
        $self->id = 1;
        $self->parent_id = 1;

        $a = new Unit(['name' => 'الف']);
        $a->id = 2;
        $a->parent_id = 3;

        $b = new Unit(['name' => 'ب']);
        $b->id = 3;
        $b->parent_id = 2;

        $map = [
            1 => ['name' => 'الف', 'parent_id' => 1],
            2 => ['name' => 'الف', 'parent_id' => 3],
            3 => ['name' => 'ب', 'parent_id' => 2],
        ];

        $hierarchy = $this->invokeBuildHierarchy(collect([$self, $a, $b]), $map);

        // Decision ه (issue #1302): on corrupt data the chain is cut as soon as
        // it would repeat a node, so a name appears once. This is the only
        // intentional behaviour change, and only on self-parent/cyclic rows —
        // acyclic paths are identical.
        $this->assertSame(['path' => 'الف', 'depth' => 0, 'parent_name' => ''], $hierarchy[1]);
        $this->assertSame(['path' => 'ب > الف', 'depth' => 1, 'parent_name' => 'ب'], $hierarchy[2]);
        $this->assertSame(['path' => 'الف > ب', 'depth' => 1, 'parent_name' => 'الف'], $hierarchy[3]);
    }

    public function test_export_survives_a_cyclic_parent_chain(): void
    {
        // Built from in-memory models, not seeded rows: a real cyclic row is a
        // hazard for every recursive walk over the tree (Unit::descendantIds()
        // survives it only because its CTE uses UNION — see
        // docs/agents/features.md), so the export's own guard is proved without
        // writing that corruption into the database. The guard under test is
        // the export's.
        $a = new Unit(['name' => 'الف']);
        $a->id = 1;
        $a->parent_id = 2;
        $a->is_active = true;

        $b = new Unit(['name' => 'ب']);
        $b->id = 2;
        $b->parent_id = 1; // A -> B -> A
        $b->is_active = true;

        $map = [
            1 => ['name' => 'الف', 'parent_id' => 2],
            2 => ['name' => 'ب', 'parent_id' => 1],
        ];

        $hierarchy = $this->invokeBuildHierarchy(collect([$a, $b]), $map);
        $ordered = $this->invokeOrderDepthFirst(collect([$a, $b]));

        $this->assertCount(2, $ordered, 'No unit may be dropped or duplicated by a cycle.');
        $this->assertEqualsCanonicalizing([1, 2], $ordered->pluck('id')->all());

        foreach ($hierarchy as $meta) {
            $this->assertNotEmpty($meta['path'], 'A cycle must still produce a breadcrumb.');
            $this->assertLessThanOrEqual(2, $meta['depth']);
        }
    }

    public function test_export_order_terminates_when_a_cycle_is_reachable_from_a_root(): void
    {
        // In-memory only, like the root-less A<->B test above: a real cyclic
        // row is a hazard for every walk over the tree, so the export's guard
        // is proved without writing that corruption into the database.
        //
        // A single-valued parent_id graph cannot reach a cycle from a root,
        // but `orderDepthFirst()` builds its children map keyed by id, so a
        // collection carrying a repeated id under a second parent is the
        // shape that re-entered walk() forever: R -> A -> B -> A.
        $root = new Unit(['name' => 'ریشه']);
        $root->id = 10;
        $root->parent_id = null;

        $a = new Unit(['name' => 'الف']);
        $a->id = 20;
        $a->parent_id = 10;

        $b = new Unit(['name' => 'ب']);
        $b->id = 30;
        $b->parent_id = 20;

        $repeated = new Unit(['name' => 'الف']);
        $repeated->id = 20;
        $repeated->parent_id = 30; // closes the cycle back onto A

        $ordered = $this->invokeOrderDepthFirst(collect([$root, $a, $b, $repeated]));

        $this->assertSame(
            [10, 20, 30],
            $ordered->pluck('id')->all(),
            'A root-reachable cycle must terminate with each unit once, in root-first order.'
        );
    }

    /**
     * @param  Collection<int, Unit>  $units
     * @param  array<int, array{name: string, parent_id: int|null}>  $map
     * @return array<int, array{path: string, depth: int, parent_name: string}>
     */
    protected function invokeBuildHierarchy(Collection $units, array $map): array
    {
        $controller = new UnitsExportController;
        $method = new \ReflectionMethod($controller, 'buildHierarchy');
        $method->setAccessible(true);

        return $method->invoke($controller, $units, $map);
    }

    /**
     * @param  Collection<int, Unit>  $units
     * @return Collection<int, Unit>
     */
    protected function invokeOrderDepthFirst(Collection $units): Collection
    {
        $controller = new UnitsExportController;
        $method = new \ReflectionMethod($controller, 'orderDepthFirst');
        $method->setAccessible(true);

        return $method->invoke($controller, $units, []);
    }

    // -----------------------------------------------------------
    //  Slice 6 — export button on the management page
    // -----------------------------------------------------------

    public function test_units_page_shows_the_export_button(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['unit_type_id' => 2, 'is_active' => true]);
        $this->actingAs($user);

        $html = (string) $this->get('/units')->assertOk()->getContent();

        // #2076: the href is a relative signed URL, so assert the page renders
        // one that actually downloads rather than the bare route path.
        $this->get($this->renderedSignedUrl($html, '/units/export'))
            ->assertOk()
            ->assertDownload();
    }

    public function test_export_button_is_a_plain_link_not_a_livewire_action(): void
    {
        // Livewire cannot return a file download, so the button must not use
        // wire:click — it has to be a normal anchor.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['unit_type_id' => 2, 'is_active' => true]);
        $this->actingAs($user);

        $html = (string) $this->get('/units')->assertOk()->getContent();

        // The href is relative and signed (#2076), so match the path + query
        // instead of the absolute route() URL.
        $this->assertTrue(
            (bool) preg_match('/<a[^>]+href="[^"]*\/units\/export\?[^"]*signature=[^"]*"[^>]*>/', $html),
            'Export control must be an <a href> pointing at the signed export route.'
        );
    }
}
