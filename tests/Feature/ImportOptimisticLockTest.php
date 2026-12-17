<?php

namespace Tests\Feature;

use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Support\ImportStatus;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2311: an import confirm must be an optimistic-lock apply.
 *
 * Preview captures a server-side snapshot of every matched record. If that
 * record changes between preview and confirm, the whole sheet is rejected with
 * a clear message and no partial writes — a stale diff must never overwrite a
 * concurrent edit (or write an audit row derived from that stale diff).
 */
class ImportOptimisticLockTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Session::flush();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    /**
     * @return array<int, string>
     */
    private function toastTitles($component): array
    {
        $titles = [];

        foreach (array_column($component->effects['xjs'] ?? [], 'expression') as $expression) {
            $inner = json_decode(substr($expression, strlen('toast('), -1), true);

            if (is_array($inner) && isset($inner['toast']['title'])) {
                $titles[] = (string) $inner['toast']['title'];
            }
        }

        return $titles;
    }

    private function assertToastContains($component, string $needle): void
    {
        $titles = $this->toastTitles($component);

        $this->assertNotEmpty($titles, 'Expected at least one toast.');
        $this->assertTrue(
            array_any($titles, fn (string $title): bool => str_contains($title, $needle)),
            'No toast contained "'.$needle.'"; got: '.implode(' | ', $titles)
        );
    }

    private function hardwareCsv(string $nCode, string $pcName, string $cpu, string $os = 'Windows 11'): string
    {
        return "n_code\tpc_name\ttype\tos\tcpu\tram\thdd\tmac\n"
            ."{$nCode}\t{$pcName}\tpc\t{$os}\t{$cpu}\t16384\tSSD 512GB\t11:22:33:44:55:66\n";
    }

    public function test_confirm_rejects_a_concurrently_edited_hardware_row_and_writes_no_stale_audit(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($user);

        $existing = Hardware::create([
            'n_code' => $user->n_code,
            'pc_name' => 'PC-STALE',
            'type' => 'pc',
            'os' => 'Windows 10',
            'cpu' => 'Old CPU',
        ]);
        HardwareAudit::where('hardware_id', $existing->id)->delete();

        $component = Livewire::test('hardware.import-hardware.import-hardware')
            ->set('file', UploadedFile::fake()->createWithContent(
                'hardware.csv',
                $this->hardwareCsv($user->n_code, 'PC-STALE', 'Import CPU')
            ))
            ->call('importPreview')
            ->assertSet('showPreview', true);

        $existing->refresh()->update(['cpu' => 'Concurrent CPU']);
        $auditCount = HardwareAudit::where('hardware_id', $existing->id)->count();

        $component->call('confirmImport');

        $status = ImportStatus::read($user->id, $component->instance()->statusToken ?? '');
        $this->assertIsArray($status, 'the job must publish a result');
        $this->assertSame('failed', $status['state'] ?? null);
        $this->assertStringContainsString('تغییر', (string) ($status['error'] ?? ''));

        $component->call('checkImportStatus');

        $fresh = $existing->fresh();
        $this->assertSame('Concurrent CPU', $fresh->cpu, 'the concurrent edit must win');
        $this->assertSame('Windows 10', $fresh->os, 'the stale imported row must not be applied');
        $this->assertSame(
            $auditCount,
            HardwareAudit::where('hardware_id', $existing->id)->count(),
            'no audit row may be derived from the stale preview diff'
        );
        $this->assertSame(0, DB::table('import_runs')->count());
        $this->assertToastContains($component, 'تغییر');
    }

    public function test_stale_hardware_confirm_rejects_the_whole_sheet_without_partial_writes(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($user);

        $existing = Hardware::create([
            'n_code' => $user->n_code,
            'pc_name' => 'PC-STALE-ROW',
            'type' => 'pc',
            'os' => 'Windows 10',
            'cpu' => 'Old CPU',
        ]);

        $csv = "n_code\tpc_name\ttype\tos\tcpu\tram\thdd\tmac\n"
            ."{$user->n_code}\tPC-STALE-ROW\tpc\tWindows 11\tImport CPU\t16384\tSSD 512GB\t11:22:33:44:55:66\n"
            ."{$user->n_code}\tPC-FRESH-ROW\tpc\tWindows 11\tFresh CPU\t16384\tSSD 512GB\t22:33:44:55:66:77\n";

        $component = Livewire::test('hardware.import-hardware.import-hardware')
            ->set('file', UploadedFile::fake()->createWithContent('hardware.csv', $csv))
            ->call('importPreview')
            ->assertSet('showPreview', true);

        $existing->refresh()->update(['cpu' => 'Concurrent CPU']);

        $component->call('confirmImport');

        $status = ImportStatus::read($user->id, $component->instance()->statusToken ?? '');
        $this->assertIsArray($status, 'the job must publish a result');
        $this->assertSame('failed', $status['state'] ?? null);

        $component->call('checkImportStatus');

        $this->assertSame('Concurrent CPU', $existing->fresh()->cpu);
        $this->assertDatabaseMissing('hardwares', ['pc_name' => 'PC-FRESH-ROW']);
        $this->assertSame(0, DB::table('import_runs')->count());
        $this->assertToastContains($component, 'تغییر');
    }

    public function test_confirm_rejects_a_concurrently_edited_person_row(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        $person = Person::create([
            'n_code' => '9000000010',
            'f_name' => 'قدیمی',
            'l_name' => 'خانواده',
            't_id' => 1,
            'e_id' => 1,
            'r_id' => 1,
            's_id' => 1,
            'u_id' => $unit->id,
        ]);

        $csv = "n_code\tf_name\tl_name\tt_id\te_id\ts_id\tr_id\tu_id\n"
            ."9000000010\tایمپورتی\tجدید\t1\t1\t1\t1\t{$unit->id}\n";

        $component = Livewire::test('kargozini.import-persons.import-persons')
            ->set('file', UploadedFile::fake()->createWithContent('persons.csv', $csv))
            ->call('importPreview')
            ->assertSet('showPreview', true);

        $person->refresh()->update(['f_name' => 'ویرایش همزمان']);

        $component->call('confirmImport');

        $status = ImportStatus::read($user->id, $component->instance()->statusToken ?? '');
        $this->assertIsArray($status, 'the job must publish a result');
        $this->assertSame('failed', $status['state'] ?? null);

        $component->call('checkImportStatus');

        $fresh = $person->fresh();
        $this->assertSame('ویرایش همزمان', $fresh->f_name);
        $this->assertSame('خانواده', $fresh->l_name, 'the stale imported row must not be applied');
        $this->assertSame(0, DB::table('import_runs')->count());
        $this->assertToastContains($component, 'تغییر');
    }

    public function test_confirm_rejects_a_concurrently_edited_unit_row(): void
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

        $child = Unit::factory()->create([
            'name' => 'دانشگاه علوم پزشکی',
            'unit_type_id' => 2,
            'parent_id' => 1,
            'region_id' => null,
            'is_active' => true,
            'can_receive_tickets' => false,
            'description' => 'توضیح قدیمی',
        ]);

        $person = Person::factory()->create(['u_id' => 1]);
        $user = User::factory()->create(['n_code' => $person->n_code]);
        $user->assignRole('admin');
        $user->givePermissionTo('organization');
        $user->units()->attach(1, ['role' => 'staff', 'is_primary' => true]);
        Session::put('current_unit_id', 1);
        $this->actingAs($user);

        $csv = implode("\t", [
            'full_path', 'name', 'unit_type', 'province', 'county', 'parent_name',
            'depth', 'status', 'can_receive_tickets', 'description', 'lat', 'lng',
        ])."\n"
            ."وزارت بهداشت > دانشگاه علوم پزشکی\tدانشگاه علوم پزشکی\tدانشگاه علوم پزشکی\t\t\tوزارت بهداشت\t1\tفعال\t0\tتوضیح ایمپورتی\t\t\n";

        $component = Livewire::test('units.import-units.import-units')
            ->set('file', UploadedFile::fake()->createWithContent('units.csv', $csv))
            ->call('importPreview')
            ->assertSet('showPreview', true);

        $child->refresh()->update(['description' => 'ویرایش هم‌زمان']);

        $component->call('confirmImport');

        $status = ImportStatus::read($user->id, $component->instance()->statusToken ?? '');
        $this->assertIsArray($status, 'the job must publish a result');
        $this->assertSame('failed', $status['state'] ?? null);

        $component->call('checkImportStatus');

        $this->assertSame('ویرایش هم‌زمان', $child->fresh()->description);
        $this->assertSame(0, DB::table('import_runs')->count());
        $this->assertToastContains($component, 'تغییر');
    }
}
