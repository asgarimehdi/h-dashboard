<?php

namespace Tests\Feature;

use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Concerns\InteractsWithSignedDownloads;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2076 — the three export downloads are GET routes, so CSRF never applied.
 * `signed:relative` plus a fresh relative link makes the URL the authorisation:
 * an unsigned/tampered/expired request is rejected even for an authorised user,
 * while the auth and role gates stay in front of the signature check.
 */
class ExportDownloadSignedTest extends TestCase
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
    }

    protected function seedUnitTypes(): void
    {
        DB::table('unit_types')->insert([
            ['id' => 1, 'name' => 'وزارت بهداشت', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'دانشگاه علوم پزشکی', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->resyncSequence('unit_types');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function exportRoutes(): array
    {
        return [
            'hardware' => ['hardware.export'],
            'units' => ['units.export'],
            'persons' => ['kargozini.persons.export'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function paramsFor(string $name): array
    {
        return match ($name) {
            'hardware.export' => ['columns' => 'n_code,pc_name'],
            // Persian query term — the signature must cover it without APP_URL.
            'kargozini.persons.export' => ['search' => 'تست'],
            default => [],
        };
    }

    /**
     * @return array{user: User, unit: Unit}
     */
    protected function actorFor(string $name): array
    {
        $permission = match ($name) {
            'hardware.export' => 'manage_hardware',
            'units.export' => 'organization',
            'kargozini.persons.export' => 'kargozini',
        };

        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit([$permission]);

        // The units export joins the unit type; the other two do not need it.
        if ($name === 'units.export') {
            $unit->update(['unit_type_id' => 2, 'is_active' => true]);
        }

        return ['user' => $user, 'unit' => $unit];
    }

    #[DataProvider('exportRoutes')]
    public function test_unsigned_url_is_rejected(string $name): void
    {
        ['user' => $user] = $this->actorFor($name);
        $this->actingAs($user);

        $this->get(route($name, $this->paramsFor($name)))
            ->assertForbidden();
    }

    #[DataProvider('exportRoutes')]
    public function test_tampered_signature_is_rejected(string $name): void
    {
        ['user' => $user] = $this->actorFor($name);
        $this->actingAs($user);

        $url = $this->signedDownloadUrl($name, $this->paramsFor($name));
        $tampered = $url.(str_contains($url, '?') ? '&' : '?').'tampered=1';

        $this->get($tampered)->assertForbidden();
    }

    #[DataProvider('exportRoutes')]
    public function test_expired_signature_is_rejected(string $name): void
    {
        ['user' => $user] = $this->actorFor($name);
        $this->actingAs($user);

        $url = URL::temporarySignedRoute(
            $name,
            now()->subMinute(),
            $this->paramsFor($name),
            absolute: false,
        );

        $this->get($url)->assertForbidden();
    }

    #[DataProvider('exportRoutes')]
    public function test_valid_signature_downloads_a_file(string $name): void
    {
        ['user' => $user] = $this->actorFor($name);
        $this->actingAs($user);

        $this->get($this->signedDownloadUrl($name, $this->paramsFor($name)))
            ->assertOk()
            ->assertDownload();
    }

    #[DataProvider('exportRoutes')]
    public function test_non_admin_with_a_valid_signature_is_forbidden(string $name): void
    {
        // A real user in a real unit, but none of the route's permissions.
        ['user' => $user] = $this->createUserWithUnit();
        $this->actingAs($user);

        $this->get($this->signedDownloadUrl($name, $this->paramsFor($name)))
            ->assertForbidden();
    }

    #[DataProvider('exportRoutes')]
    public function test_guest_with_a_valid_signature_is_redirected_to_login(string $name): void
    {
        $this->get($this->signedDownloadUrl($name, $this->paramsFor($name)))
            ->assertRedirect(route('login'));
    }

    public function test_units_page_renders_a_working_signed_link(): void
    {
        ['user' => $user] = $this->actorFor('units.export');
        $this->actingAs($user);

        $html = (string) $this->get('/units')->assertOk()->getContent();

        $this->get($this->renderedSignedUrl($html, '/units/export'))
            ->assertOk()
            ->assertDownload();
    }

    public function test_persons_page_renders_a_working_signed_link(): void
    {
        ['user' => $user] = $this->actorFor('kargozini.persons.export');
        $this->actingAs($user);

        $html = (string) $this->get('/kargozini/persons')->assertOk()->getContent();

        $this->get($this->renderedSignedUrl($html, '/kargozini/persons/export'))
            ->assertOk()
            ->assertDownload();
    }

    public function test_hardware_export_action_dispatches_a_working_signed_link(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->actorFor('hardware.export');
        $this->actingAs($user);
        Session::put('current_unit_id', $unit->id);

        $url = null;

        Livewire::test('hardware.index')
            ->call('exportExcel')
            ->assertDispatched('download-export', function (string $event, array $params) use (&$url): bool {
                $found = collect($params)
                    ->flatten()
                    ->first(fn ($value) => is_string($value) && str_contains($value, 'hardware/export'));

                if (is_string($found)) {
                    $url = $found;
                }

                return $url !== null;
            });

        $this->assertIsString($url, 'The export action must dispatch a hardware export URL.');
        $this->assertStringContainsString('signature=', $url);

        $this->get($url)->assertOk()->assertDownload();
    }
}
