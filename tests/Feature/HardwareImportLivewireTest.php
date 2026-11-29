<?php

namespace Tests\Feature;

use App\Models\Hardware;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Testing\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

class HardwareImportLivewireTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    // ==================== Smoke tests ====================

    public function test_renders(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($user);

        Livewire::test('hardware.import-hardware.import-hardware')
            ->assertStatus(200)
            ->assertSee('پیش‌نمایش و مقایسه');
    }

    public function test_guest_302(): void
    {
        $this->get('/hardware/import')->assertRedirect('/login');
    }

    public function test_unauthorized_403(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        DB::table('model_has_permissions')
            ->where('permission_id', DB::table('permissions')->where('name', 'manage_hardware')->value('id'))
            ->where('model_id', $user->id)
            ->delete();
        $this->actingAs($user);

        $this->get('/hardware/import')->assertStatus(403);
    }

    // ==================== Validation tests ====================

    public function test_preview_requires_file(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($user);

        Livewire::test('hardware.import-hardware.import-hardware')
            ->call('importPreview')
            ->assertHasErrors(['file']);
    }

    public function test_preview_max_size(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($user);

        // Create a real small file but report oversized via sizeToReport
        // Livewire max is 12288KB, component max is 10240KB
        // File at 10241KB passes Livewire but fails component validation
        $tempPath = tempnam(sys_get_temp_dir(), 'hw_test_');
        file_put_contents($tempPath, 'test');
        $file = new File('test.xlsx', fopen($tempPath, 'r'));
        $file->sizeToReport = 10241 * 1024; // 10241 KB in bytes

        Livewire::test('hardware.import-hardware.import-hardware')
            ->set('file', $file)
            ->call('importPreview')
            ->assertHasErrors(['file']);

        @unlink($tempPath);
    }

    public function test_preview_mime(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($user);

        // .pdf is allowed by the temporary-upload endpoint (#1907) but not by
        // this component's mimes:xlsx,xls,csv rule, so it reaches the component.
        $file = UploadedFile::fake()->createWithContent('test.pdf', 'test data');

        Livewire::test('hardware.import-hardware.import-hardware')
            ->set('file', $file)
            ->call('importPreview')
            ->assertHasErrors(['file']);
    }

    public function test_exception_during_preview_shows_error(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($user);

        // Upload a file that is not valid Excel/CSV to trigger an exception.
        // Livewire 4.4.9+ stores temp uploads as `<hash>.bin`, so the reader
        // must be handed the validated original extension or this parses as
        // CSV and the preview shows instead of erroring.
        $file = UploadedFile::fake()->createWithContent('bad.xlsx', 'not-an-excel-file');

        Livewire::test('hardware.import-hardware.import-hardware')
            ->set('file', $file)
            ->call('importPreview')
            // Should stay on upload form (showPreview stays false after exception)
            ->assertSet('showPreview', false);
    }

    // ==================== Interaction tests ====================

    public function test_compare_key_repreview(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($user);

        $nCode = $user->n_code;
        $csvContent = "n_code\tpc_name\ttype\tos\tcpu\tram\thdd\tmac\n";
        $csvContent .= "{$nCode}\tPC-NEW\tpc\tWindows 11\tIntel i7\t16384\tSSD 512GB\t11:22:33:44:55:66\n";
        $file = UploadedFile::fake()->createWithContent('hardware.csv', $csvContent);

        // Run preview with default compare key (pc_name)
        $component = Livewire::test('hardware.import-hardware.import-hardware')
            ->set('file', $file)
            ->call('importPreview')
            ->assertSet('showPreview', true)
            ->assertSet('compareKey', 'pc_name');

        $this->assertSame(1, $component->instance()->previewStats['total']);

        // Change compare key to 'mac' → re-fires importPreview
        $component->set('compareKey', 'mac')
            ->assertSet('compareKey', 'mac')
            ->assertSet('showPreview', true);

        $this->assertSame(1, $component->instance()->previewStats['total']);
    }

    public function test_confirm_empty_error(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($user);

        Livewire::test('hardware.import-hardware.import-hardware')
            ->call('confirmImport')
            ->assertSet('showPreview', false)
            ->assertSet('importResults', null);
    }

    public function test_cancel_resets(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($user);

        $nCode = $user->n_code;
        $csvContent = "n_code\tpc_name\ttype\tos\tcpu\tram\thdd\tmac\n";
        $csvContent .= "{$nCode}\tPC-NEW\tpc\tWindows 11\tIntel i7\t16384\tSSD 512GB\t11:22:33:44:55:66\n";
        $file = UploadedFile::fake()->createWithContent('hardware.csv', $csvContent);

        // Run preview to populate state, then cancel → all resets
        $component = Livewire::test('hardware.import-hardware.import-hardware')
            ->set('file', $file)
            ->call('importPreview')
            ->assertSet('showPreview', true);

        $this->assertSame(1, $component->instance()->previewStats['total']);

        $component->call('cancelImport')
            ->assertSet('showPreview', false)
            ->assertSet('importResults', null)
            ->assertSet('previewToken', null)
            ->assertSet('file', null);

        $this->assertSame(0, $component->instance()->previewStats['total']);
        $this->assertSame(0, $component->instance()->previewStats['new']);
    }

    public function test_row_override_skip(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($user);

        $nCode = $user->n_code;

        // Create an existing hardware record to match against (will be 'update')
        Hardware::create([
            'n_code' => $nCode, 'pc_name' => 'PC-EXISTING', 'cpu' => 'Old CPU',
            'type' => 'pc', 'os' => 'Windows 10',
        ]);

        // CSV with 2 rows: one update (existing), one create (new)
        $csvContent = "n_code\tpc_name\ttype\tos\tcpu\tram\thdd\tmac\n";
        $csvContent .= "{$nCode}\tPC-EXISTING\tpc\tWindows 11\tNew CPU\t16384\tSSD 512GB\t11:22:33:44:55:66\n";
        $csvContent .= "{$nCode}\tPC-NEW\tpc\tWindows 10\tIntel i3\t8192\tHDD 1TB\tAA:BB:CC:DD:EE:FF\n";
        $file = UploadedFile::fake()->createWithContent('hardware.csv', $csvContent);

        // Preview → override new row to skip → confirm
        Livewire::test('hardware.import-hardware.import-hardware')
            ->set('file', $file)
            ->call('importPreview')
            // Row 0 (PC-EXISTING) → status 'update', Row 1 (PC-NEW) → status 'create'
            // Override row 1 (PC-NEW → Excel row 3) to skip
            ->call('setRowAction', 3, 'skip')
            ->call('confirmImport');

        // PC-EXISTING should have been updated (not skipped)
        $this->assertDatabaseHas('hardwares', ['pc_name' => 'PC-EXISTING', 'cpu' => 'New CPU']);
        // PC-NEW should NOT have been created (skip override)
        $this->assertDatabaseMissing('hardwares', ['pc_name' => 'PC-NEW']);
    }
}
