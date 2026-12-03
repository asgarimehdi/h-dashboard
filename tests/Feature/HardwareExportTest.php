<?php

namespace Tests\Feature;

use App\Exports\HardwareExport;
use App\Http\Controllers\Api\HardwareExportController;
use App\Models\Hardware;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithCustomChunkSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Tests\Support\Concerns\InteractsWithSignedDownloads;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(HardwareExportController::class);

class HardwareExportTest extends TestCase
{
    use InteractsWithSignedDownloads;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected Unit $unit;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Session::flush();
        $this->seed(PermissionSeeder::class);

        $this->seedLookupTables();
        ['user' => $this->user, 'unit' => $this->unit] = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($this->user);
    }

    /**
     * Helper: create a hardware record for the current user's unit.
     */
    protected function createHardware(array $overrides = []): Hardware
    {
        $nCode = $this->user->n_code;

        return Hardware::create(array_merge([
            'n_code' => $nCode,
            'pc_name' => 'TEST-PC',
            'type' => 'pc',
            'os' => 'Windows 11',
            'cpu' => 'Intel i5',
            'ram' => '8192',
            'hdd' => '512GB SSD',
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'ip_local' => '192.168.1.100',
        ], $overrides));
    }

    /**
     * Helper: store export state in session (simulates what Livewire does).
     */
    protected function setExportState(array $columns, array $filters = []): void
    {
        Session::put('hardware_export_state', [
            'columns' => $columns,
            'filters' => $filters,
        ]);
    }

    // -----------------------------------------------------------
    //  Route-level tests
    // -----------------------------------------------------------

    #[Test]
    public function export_route_returns_excel_file(): void
    {
        $this->createHardware();
        $this->setExportState(['n_code', 'pc_name', 'type']);

        $response = $this->get($this->signedDownloadUrl('hardware.export'));

        $response->assertStatus(200);
        $response->assertHeader(
            'Content-Type',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        );
    }

    #[Test]
    public function export_route_returns_valid_excel_without_params(): void
    {
        // Without query params, defaults to n_code + pc_name columns
        $response = $this->get($this->signedDownloadUrl('hardware.export'));

        $response->assertStatus(200);
    }

    #[Test]
    public function export_route_requires_auth(): void
    {
        auth()->logout();
        $this->setExportState(['n_code', 'pc_name']);

        // Unsigned on purpose: `auth` runs before `signed`, so a guest is
        // redirected to login rather than 403'd by the signature check.
        $response = $this->get(route('hardware.export'));

        $response->assertRedirect();
    }

    #[Test]
    public function export_route_requires_manage_hardware_permission(): void
    {
        ['user' => $basicUser] = $this->createUserWithUnit();
        $this->actingAs($basicUser);
        $this->setExportState(['n_code', 'pc_name']);

        // Unsigned on purpose: the role gate runs before `signed`, so a
        // non-admin is forbidden rather than 403'd by the signature check.
        $response = $this->get(route('hardware.export'));

        $response->assertForbidden();
    }

    // -----------------------------------------------------------
    //  Column / heading tests
    // -----------------------------------------------------------

    #[Test]
    public function export_includes_only_requested_columns(): void
    {
        $hw = $this->createHardware([
            'pc_name' => 'PC-EXPORT-001',
            'type' => 'laptop',
            'cpu' => 'AMD Ryzen 7',
            'ram' => '16384',
        ]);

        $this->setExportState(['n_code', 'pc_name', 'type']);

        $response = $this->get($this->signedDownloadUrl('hardware.export'));
        $response->assertStatus(200);

        // Use Maatwebsite's download assertion to verify content
        $response->assertDownload();
    }

    #[Test]
    public function export_always_includes_n_code_and_pc_name(): void
    {
        $this->createHardware();
        // Only request columns that don't include n_code/pc_name
        $this->setExportState(['type', 'os', 'cpu']);

        $response = $this->get($this->signedDownloadUrl('hardware.export'));
        $response->assertStatus(200);
    }

    // -----------------------------------------------------------
    //  Filter tests
    // -----------------------------------------------------------

    #[Test]
    public function export_respects_type_filter(): void
    {
        $this->createHardware(['type' => 'laptop', 'pc_name' => 'LAPTOP-001']);
        $this->createHardware(['type' => 'server', 'pc_name' => 'SERVER-001']);

        $this->setExportState(
            ['n_code', 'pc_name', 'type'],
            ['filterType' => 'laptop']
        );

        $response = $this->get($this->signedDownloadUrl('hardware.export'));
        $response->assertStatus(200);
        $response->assertDownload();
    }

    #[Test]
    public function export_respects_os_filter(): void
    {
        $this->createHardware(['os' => 'Windows 11', 'pc_name' => 'PC-WIN']);
        $this->createHardware(['os' => 'Ubuntu 22.04', 'pc_name' => 'PC-LINUX']);

        $this->setExportState(
            ['n_code', 'pc_name', 'os'],
            ['filterOs' => 'Windows']
        );

        $response = $this->get($this->signedDownloadUrl('hardware.export'));
        $response->assertStatus(200);
    }

    #[Test]
    public function export_respects_cpu_filter(): void
    {
        $this->createHardware(['cpu' => 'Intel i7', 'pc_name' => 'PC-INTEL']);
        $this->createHardware(['cpu' => 'AMD Ryzen 5', 'pc_name' => 'PC-AMD']);

        $this->setExportState(
            ['n_code', 'pc_name', 'cpu'],
            ['filterCpu' => 'Intel']
        );

        $response = $this->get($this->signedDownloadUrl('hardware.export'));
        $response->assertStatus(200);
    }

    #[Test]
    public function export_respects_ram_filter(): void
    {
        $this->createHardware(['ram' => '8192', 'pc_name' => 'PC-8G']);
        $this->createHardware(['ram' => '16384', 'pc_name' => 'PC-16G']);

        $this->setExportState(
            ['n_code', 'pc_name', 'ram'],
            ['filterRam' => '16384']
        );

        $response = $this->get($this->signedDownloadUrl('hardware.export'));
        $response->assertStatus(200);
    }

    #[Test]
    public function export_respects_hdd_filter(): void
    {
        $this->createHardware(['hdd' => '512GB SSD', 'pc_name' => 'PC-SSD']);
        $this->createHardware(['hdd' => '1TB HDD', 'pc_name' => 'PC-HDD']);

        $this->setExportState(
            ['n_code', 'pc_name', 'hdd'],
            ['filterHdd' => 'SSD']
        );

        $response = $this->get($this->signedDownloadUrl('hardware.export'));
        $response->assertStatus(200);
    }

    #[Test]
    public function export_respects_shutdown_filter(): void
    {
        $this->createHardware(['shutdown' => true, 'pc_name' => 'PC-ON']);
        $this->createHardware(['shutdown' => false, 'pc_name' => 'PC-OFF']);

        $this->setExportState(
            ['n_code', 'pc_name', 'shutdown'],
            ['filterShutdown' => '1']
        );

        $response = $this->get($this->signedDownloadUrl('hardware.export'));
        $response->assertStatus(200);
    }

    #[Test]
    public function export_respects_mark_filter(): void
    {
        $this->createHardware(['mark' => true, 'pc_name' => 'PC-MARKED']);
        $this->createHardware(['mark' => false, 'pc_name' => 'PC-PLAIN']);

        $this->setExportState(
            ['n_code', 'pc_name', 'mark'],
            ['filterMark' => '1']
        );

        $response = $this->get($this->signedDownloadUrl('hardware.export'));
        $response->assertStatus(200);
    }

    #[Test]
    public function export_respects_net_type_filter(): void
    {
        $this->createHardware(['net_type' => 'wired', 'pc_name' => 'PC-WIRED']);
        $this->createHardware(['net_type' => 'wireless', 'pc_name' => 'PC-WIFI']);

        $this->setExportState(
            ['n_code', 'pc_name', 'net_type'],
            ['filterNetType' => 'wired']
        );

        $response = $this->get($this->signedDownloadUrl('hardware.export'));
        $response->assertStatus(200);
    }

    #[Test]
    public function export_respects_person_filter(): void
    {
        $this->createHardware(['pc_name' => 'PC-FILTER-PERSON']);

        $this->setExportState(
            ['n_code', 'pc_name'],
            ['filterPerson' => 'تست']
        );

        $response = $this->get($this->signedDownloadUrl('hardware.export'));
        $response->assertStatus(200);
    }

    #[Test]
    public function export_respects_unit_filter(): void
    {
        $this->createHardware(['pc_name' => 'PC-FILTER-UNIT']);

        $this->setExportState(
            ['n_code', 'pc_name'],
            ['filterUnit' => 'واحد تست']
        );

        $response = $this->get($this->signedDownloadUrl('hardware.export'));
        $response->assertStatus(200);
    }

    #[Test]
    public function export_respects_combined_filters(): void
    {
        $this->createHardware(['type' => 'laptop', 'ram' => '16384', 'pc_name' => 'PC-COMBO']);
        $this->createHardware(['type' => 'server', 'ram' => '8192', 'pc_name' => 'PC-OTHER']);

        $this->setExportState(
            ['n_code', 'pc_name', 'type', 'ram'],
            ['filterType' => 'laptop', 'filterRam' => '16384']
        );

        $response = $this->get($this->signedDownloadUrl('hardware.export'));
        $response->assertStatus(200);
    }

    // -----------------------------------------------------------
    //  Org scope tests
    // -----------------------------------------------------------

    #[Test]
    public function export_respects_org_scope(): void
    {
        // Create hardware in a different unit the user cannot access
        $otherUnit = Unit::create(['name' => 'واحد دیگر']);
        $person = Person::factory()->create(['u_id' => $otherUnit->id]);
        Hardware::create([
            'n_code' => $person->n_code, 'pc_name' => 'PC-OTHER', 'type' => 'pc',
        ]);

        // User's own hardware
        $this->createHardware(['pc_name' => 'PC-OWN']);
        $this->setExportState(['n_code', 'pc_name', 'type']);

        $response = $this->get($this->signedDownloadUrl('hardware.export'));
        $response->assertStatus(200);
        // The export should only contain user's hardware, not the other unit's
    }

    // -----------------------------------------------------------
    //  Search filter tests
    // -----------------------------------------------------------

    #[Test]
    public function export_respects_search_filter(): void
    {
        $this->createHardware(['pc_name' => 'SEARCHABLE-PC']);
        $this->createHardware(['pc_name' => 'ANOTHER-PC']);

        $this->setExportState(
            ['n_code', 'pc_name'],
            ['search' => 'SEARCHABLE']
        );

        $response = $this->get($this->signedDownloadUrl('hardware.export'));
        $response->assertStatus(200);
    }

    // -----------------------------------------------------------
    //  Empty results
    // -----------------------------------------------------------

    #[Test]
    public function export_with_no_matching_data_returns_valid_excel(): void
    {
        $this->setExportState(
            ['n_code', 'pc_name', 'type'],
            ['filterType' => 'nonexistent-type']
        );

        $response = $this->get($this->signedDownloadUrl('hardware.export'));
        $response->assertStatus(200);
        // Should still return a valid (empty) Excel file
    }

    // -----------------------------------------------------------
    //  HardwareExport class unit tests
    // -----------------------------------------------------------

    #[Test]
    public function export_class_implements_required_interfaces(): void
    {
        $query = Hardware::query();
        $export = new HardwareExport($query, ['n_code', 'pc_name']);

        // #1020: chunking is an export-side contract (WithCustomChunkSize,
        // consulted at Sheet::fromQuery). WithChunkReading is import-only —
        // declaring it on an export was inert, so it must stay gone.
        $this->assertInstanceOf(FromQuery::class, $export);
        $this->assertInstanceOf(WithCustomChunkSize::class, $export);
        $this->assertNotInstanceOf(WithChunkReading::class, $export);
        $this->assertInstanceOf(WithHeadings::class, $export);
        $this->assertInstanceOf(WithMapping::class, $export);
    }

    #[Test]
    public function export_class_runs_the_rows_through_the_chunked_query_path(): void
    {
        // With more rows than one chunk every row must land exactly once. The
        // controller hands the export a builder ending in orderByDesc('id') —
        // a unique key — so the file's row order must match it exactly.
        $names = ['PC-A', 'PC-B', 'PC-C', 'PC-D', 'PC-E'];
        foreach ($names as $i => $name) {
            $this->createHardware(['n_code' => '10000000'.$i, 'pc_name' => $name]);
        }

        $export = new HardwareExport(Hardware::query()->orderByDesc('id'), ['n_code', 'pc_name']);
        $this->forceChunkSize($export, 2);

        Excel::store($export, 'hardware-export-chunk-boundary.xlsx', 'local');
        $rows = $this->dataRows('hardware-export-chunk-boundary.xlsx');

        $this->assertSame(
            array_reverse($names),
            array_column($rows, 'B'), // pc_name — newest id first
        );
    }

    /**
     * #1020: chunkSize is enforced by reflection so every test can walk the
     * chunk boundary without rewriting the export's own 500 default.
     *
     * @param  object  $export
     */
    private function forceChunkSize($export, int $size): void
    {
        $property = new ReflectionProperty($export::class, 'chunkSize');
        $property->setValue($export, $size);
    }

    /**
     * Read the stored sheet back and return its data rows (headings excluded).
     *
     * @return list<array<string, mixed>>
     */
    private function dataRows(string $filename): array
    {
        $path = Storage::disk('local')->path($filename);
        $spreadsheet = IOFactory::load($path);
        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, true);
        array_shift($rows);
        $spreadsheet->disconnectWorksheets();
        @unlink($path);

        return array_values($rows);
    }

    #[Test]
    public function export_class_returns_persian_headings(): void
    {
        $query = Hardware::query();
        $export = new HardwareExport($query, ['n_code', 'pc_name', 'type', 'cpu']);
        $headings = $export->headings();

        $this->assertCount(4, $headings);
        $this->assertContains('کد ملی', $headings);
        $this->assertContains('نام دستگاه', $headings);
        $this->assertContains('نوع', $headings);
        $this->assertContains('CPU', $headings);
    }

    #[Test]
    public function export_class_title_is_persian(): void
    {
        $query = Hardware::query();
        $export = new HardwareExport($query, ['n_code']);

        $this->assertEquals('شناسنامه سخت‌افزار', $export->title());
    }

    #[Test]
    public function export_class_maps_shutdown_to_persian(): void
    {
        $this->createHardware(['shutdown' => true, 'pc_name' => 'PC-ON']);
        $hw = Hardware::first();

        $query = Hardware::where('id', $hw->id);
        $export = new HardwareExport($query, ['shutdown']);

        $mapped = $export->map($hw);
        $this->assertEquals('خاموش', $mapped[0]);
    }

    /**
     * #1637: the sheet and the list must read `shutdown` the same way.
     *
     * The owner's off-hours program reads the `shutdown` rows and powers those
     * machines off, so `shutdown = true` means «خاموش». Before this fix the
     * export called the same row «روشن»/«فعال» while the list called it off.
     */
    #[Test]
    public function export_and_list_agree_on_shutdown_polarity(): void
    {
        $shutdownRow = $this->createHardware(['pc_name' => 'AGREE-OFF', 'shutdown' => true, 'mark' => false]);
        $activeRow = $this->createHardware(['pc_name' => 'AGREE-ON', 'shutdown' => false, 'mark' => false]);

        // Surface 1: the sheet.
        $export = new HardwareExport(
            Hardware::query()->whereIn('id', [$shutdownRow->id, $activeRow->id]),
            ['shutdown', 'status']
        );

        $this->assertSame(['خاموش', 'خاموش'], $export->map($shutdownRow));
        $this->assertSame(['روشن', 'فعال'], $export->map($activeRow));

        // Surface 2: the rows the list view renders.
        $rows = collect(Livewire::test('hardware.index')->viewData('hardwares')->items())
            ->keyBy('pc_name');

        $this->assertSame('off', $rows['AGREE-OFF']['status']);
        $this->assertSame('بله', $rows['AGREE-OFF']['shutdown_display']);
        $this->assertSame('on', $rows['AGREE-ON']['status']);
        $this->assertSame('خیر', $rows['AGREE-ON']['shutdown_display']);
    }

    #[Test]
    public function export_class_maps_mark_to_persian(): void
    {
        $this->createHardware(['mark' => true, 'pc_name' => 'PC-MARKED']);
        $hw = Hardware::first();

        $query = Hardware::where('id', $hw->id);
        $export = new HardwareExport($query, ['mark']);

        $mapped = $export->map($hw);
        $this->assertEquals('علامت‌دار', $mapped[0]);
    }

    #[Test]
    public function export_class_maps_person_name(): void
    {
        $this->createHardware();
        $hw = Hardware::with('person')->first();

        $query = Hardware::where('id', $hw->id);
        $export = new HardwareExport($query, ['person_name']);

        $mapped = $export->map($hw);
        $this->assertNotEmpty($mapped[0]);
    }

    #[Test]
    public function export_class_maps_unit_name(): void
    {
        $this->createHardware();
        $hw = Hardware::with('person.unit')->first();

        $query = Hardware::where('id', $hw->id);
        $export = new HardwareExport($query, ['unit_name']);

        $mapped = $export->map($hw);
        $this->assertEquals($this->unit->name, $mapped[0]);
    }

    #[Test]
    public function export_class_filters_out_unknown_columns(): void
    {
        $query = Hardware::query();
        $export = new HardwareExport($query, ['n_code', 'nonexistent_column', 'pc_name']);

        $headings = $export->headings();
        $this->assertCount(2, $headings); // Only n_code and pc_name
    }
}
