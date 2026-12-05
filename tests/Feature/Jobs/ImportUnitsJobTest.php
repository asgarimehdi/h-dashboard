<?php

namespace Tests\Feature\Jobs;

use App\Imports\UnitsImport;
use App\Jobs\ImportUnitsJob;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Support\ImportStatus;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2108: the units wizard shares the commit boundary of the other two
 * importers, but it had no job-level test of its own. The durable run row and
 * the worker-death report are pinned here.
 */
class ImportUnitsJobTest extends TestCase
{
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
        Storage::fake('local');
    }

    private function seedUnitFixtures(): void
    {
        DB::table('unit_types')->insert([
            ['id' => 1, 'name' => 'وزارت بهداشت', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'دانشگاه علوم پزشکی', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->resyncSequence('unit_types');

        DB::table('unit_type_relationships')->insert([
            ['child_unit_type_id' => 2, 'allowed_parent_unit_type_id' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('regions')->insert([
            ['id' => 1, 'name' => 'استان تست', 'type' => 'province', 'parent_id' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->resyncSequence('regions');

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

    private function adminUser(): User
    {
        $person = Person::factory()->create(['u_id' => 1]);
        $user = User::factory()->create(['n_code' => $person->n_code]);
        $user->assignRole('admin');
        $user->givePermissionTo('organization');
        $user->units()->attach(1, ['role' => 'staff', 'is_primary' => true]);
        Session::put('current_unit_id', 1);
        $this->actingAs($user);

        return $user;
    }

    private function sheet(string $name): string
    {
        return implode("\t", self::HEADERS)."\n"
            ."وزارت بهداشت > {$name}\t{$name}\tدانشگاه علوم پزشکی\tاستان تست\t\tوزارت بهداشت\t1\tفعال\t0\t\t\t\n";
    }

    public function test_the_job_writes_the_tree_and_records_a_committed_run(): void
    {
        $user = $this->adminUser();

        $token = 'units-run-row';
        $this->assertTrue(ImportStatus::claim($user->id, $token));

        $path = 'imports/units-run-row.csv';
        Storage::disk('local')->put($path, $this->sheet('دانشگاه علوم پزشکی'));

        (new ImportUnitsJob(
            path: $path,
            compareKey: 'full_path',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [1],
            userId: $user->id,
            statusToken: $token,
        ))->handle();

        $this->assertSame(1, Unit::query()->where('name', 'دانشگاه علوم پزشکی')->count());
        Storage::disk('local')->assertMissing($path);

        $run = DB::table('import_runs')->where('token', $token)->first();

        $this->assertNotNull($run, 'a committed import must leave a durable run row');
        $this->assertSame($user->id, (int) $run->user_id);
        $this->assertSame('units', $run->entity);
        $this->assertSame($path, $run->path);
        $this->assertSame(1, (int) $run->created);
        $this->assertNotNull($run->committed_at);
        $this->assertNotNull($run->published_at);
    }

    /**
     * #2108: a worker that dies after the commit but before the publish must
     * still be reported as the stored success, not as a failure.
     */
    public function test_a_worker_that_died_before_publishing_reports_the_stored_success(): void
    {
        $user = $this->adminUser();

        $token = 'units-worker-death';
        $this->assertTrue(ImportStatus::claim($user->id, $token));

        $path = 'imports/units-worker-death.csv';
        Storage::disk('local')->put($path, $this->sheet('دانشگاه علوم پزشکی'));

        $job = new ImportUnitsJob(
            path: $path,
            compareKey: 'full_path',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [1],
            userId: $user->id,
            statusToken: $token,
        );

        $job->handle();

        // Simulate the worker dying between the sheet commit and the publish.
        ImportStatus::forget($user->id, $token);
        DB::table('import_runs')->where('token', $token)->update(['published_at' => null]);

        $job->failed(new MaxAttemptsExceededException('ImportUnitsJob has been attempted too many times.'));

        $result = ImportStatus::read($user->id, $token);

        $this->assertNotNull($result, 'the durable run must be republished');
        $this->assertSame('done', $result['state']);
        $this->assertTrue($result['committed']);
        $this->assertSame(1, $result['created']);
        $this->assertArrayNotHasKey('error', $result);
        $this->assertNotNull(
            DB::table('import_runs')->where('token', $token)->value('published_at'),
            'republishing must stamp published_at'
        );
    }

    /**
     * #2108: the run-row insert is part of the sheet transaction, so a failure
     * writing it rolls the imported unit back with it.
     */
    public function test_a_failed_run_row_insert_rolls_the_sheet_back(): void
    {
        $user = $this->adminUser();

        $token = 'units-run-insert-failure';
        $this->assertTrue(ImportStatus::claim($user->id, $token));

        $path = 'imports/units-run-insert-failure.csv';
        Storage::disk('local')->put($path, $this->sheet('دانشگاه علوم پزشکی'));

        DB::connection()->beforeExecuting(function (string $query): void {
            if (preg_match('/^insert\s+into\s+"?import_runs"?/i', $query)) {
                throw new \RuntimeException('forced run insert failure');
            }
        });

        $job = new ImportUnitsJob(
            path: $path,
            compareKey: 'full_path',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [1],
            userId: $user->id,
            statusToken: $token,
        );

        try {
            $job->handle();
            $this->fail('the forced run insert failure must surface');
        } catch (\RuntimeException $exception) {
            $this->assertSame('forced run insert failure', $exception->getMessage());
        }

        $this->assertSame(0, Unit::query()->where('name', 'دانشگاه علوم پزشکی')->count());
        $this->assertDatabaseMissing('import_runs', ['token' => $token]);
    }

    /**
     * #2133: the worker has no session and no `actingAs` user. The region set
     * must come from the re-validated `accessibleUnitIds` scope, so a row the
     * preview rejects for an out-of-scope region is also rejected in confirm,
     * while an in-scope region is written — same verdict on both sides.
     */
    public function test_region_scope_matches_preview_without_a_session_or_acting_as(): void
    {
        DB::table('regions')->insert([
            ['id' => 2, 'name' => 'شهرستان الف', 'type' => 'county', 'parent_id' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'name' => 'شهرستان ب', 'type' => 'county', 'parent_id' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->resyncSequence('regions');

        DB::table('unit_types')->insert([
            ['id' => 3, 'name' => 'معاونت بهداشت', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->resyncSequence('unit_types');

        DB::table('unit_type_relationships')->insert([
            ['child_unit_type_id' => 3, 'allowed_parent_unit_type_id' => 2, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $unit = Unit::factory()->create([
            'name' => 'دانشگاه علوم پزشکی',
            'unit_type_id' => 2,
            'parent_id' => 1,
            'region_id' => 2,
            'is_active' => true,
            'can_receive_tickets' => false,
            'description' => null,
        ]);

        // Membership in the university only; the root (ministry) is NOT in
        // scope. Deliberately no `actingAs` and no `current_unit_id` session.
        $person = Person::factory()->create(['u_id' => $unit->id]);
        $user = User::factory()->create(['n_code' => $person->n_code]);
        $user->assignRole('admin');
        $user->givePermissionTo('organization');
        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        $csv = implode("\t", self::HEADERS)."\n"
            ."وزارت بهداشت > دانشگاه علوم پزشکی\tدانشگاه علوم پزشکی\tدانشگاه علوم پزشکی\tاستان تست\tشهرستان الف\tوزارت بهداشت\t1\tفعال\t0\tبه‌روزرسانی\t\t\n"
            ."وزارت بهداشت > دانشگاه علوم پزشکی > معاونت بهداشت\tمعاونت بهداشت\tمعاونت بهداشت\tاستان تست\tشهرستان ب\tدانشگاه علوم پزشکی\t2\tفعال\t0\t\t\t\n";

        $path = 'imports/units-region-parity.csv';
        Storage::disk('local')->put($path, $csv);

        $preview = new UnitsImport;
        $preview->setAccessibleUnitIds([$unit->id]);
        $preview->setCanCreateRoot(false);
        Excel::import($preview, Storage::path($path));

        $previewed = $preview->getImportResults();
        $this->assertSame('update', $previewed['preview'][0]['status']);
        $this->assertSame('error', $previewed['preview'][1]['status'], 'county 3 belongs to no unit in scope');
        $this->assertStringContainsString('منطقه', $previewed['errors'][0]['error']);

        $token = 'units-region-parity';
        $this->assertTrue(ImportStatus::claim($user->id, $token));

        (new ImportUnitsJob(
            path: $path,
            compareKey: 'full_path',
            selectedActions: ['row_2' => 'update', 'row_3' => 'create'],
            accessibleUnitIds: [$unit->id],
            userId: $user->id,
            statusToken: $token,
        ))->handle();

        $unit->refresh();
        $this->assertSame(2, (int) $unit->region_id);
        $this->assertSame('به‌روزرسانی', $unit->description);
        $this->assertSame(0, Unit::query()->where('name', 'معاونت بهداشت')->count());
        $this->assertSame(0, (int) DB::table('import_runs')->where('token', $token)->value('created'));
        $this->assertSame(1, (int) DB::table('import_runs')->where('token', $token)->value('updated'));
    }
}
