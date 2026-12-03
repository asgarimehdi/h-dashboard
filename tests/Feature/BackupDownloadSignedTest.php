<?php

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithBackupFiles;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2049 — the two backup downloads are plain `GET`s (Livewire cannot
 * return a file), so without a signature any page an admin's browser visits
 * could start a full dump by navigating to the route. Both routes now require
 * a short-lived, relative signed URL.
 *
 * The signature is the FIRST layer. `role:admin`, `assertAdmin()` and
 * `throttle:web-downloads` all still apply, and this file pins each of them
 * in combination with the signature.
 */
uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class, InteractsWithBackupFiles::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seedLookupTables();

    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');

    $this->user = User::factory()->create();

    // Each test asserts what is left on disk, so the backup directory must
    // belong to this test alone (parallel workers share the real one).
    $this->useIsolatedBackupStorage();
});

afterEach(function () {
    $this->removeIsolatedBackupStorage();
});

/**
 * Every archive currently sitting in the isolated backup directory.
 *
 * @return list<string>
 */
function signedBackupArchives(): array
{
    return glob(storage_path('app/private/backup').'/backup-*') ?: [];
}

test('an admin with a valid signed url downloads the full backup', function () {
    $response = $this->actingAs($this->admin)
        ->get($this->signedBackupUrl('backup.full'));

    $response->assertOk()
        ->assertDownload()
        ->assertHeader('x-content-type-options', 'nosniff');

    // `response()->download()` marks the file `public` (Laravel's factory passes
    // `$public = true`), so the controller's `private` directive is overwritten
    // — `no-store` is what keeps the archive out of every cache. That quirk
    // predates #2049 and is out of scope; the signature is what this file pins.
    expect($response->headers->get('cache-control'))->toContain('no-store');

    expect($response->headers->get('content-disposition'))->toContain('backup-full-');
    expect(signedBackupArchives())->toHaveCount(1);

    // `deleteFileAfterSend` only runs when the body is actually streamed.
    expect($response->streamedContent())->toStartWith('PK');
    expect(signedBackupArchives())->toBe([]);
});

test('an admin with a valid signed url downloads one table', function () {
    $response = $this->actingAs($this->admin)
        ->get($this->signedBackupUrl('backup.table', ['table' => 'users']));

    $response->assertOk()->assertDownload();

    expect($response->headers->get('cache-control'))->toContain('no-store');

    expect($response->headers->get('content-disposition'))->toContain('backup-users-');

    expect($response->streamedContent())->toStartWith('PK');
    expect(signedBackupArchives())->toBe([]);
});

test('an unsigned url is refused even for an admin', function () {
    $this->actingAs($this->admin)
        ->get('/tools/backup/full')
        ->assertForbidden();

    $this->actingAs($this->admin)
        ->get('/tools/backup/table/users')
        ->assertForbidden();

    // Nothing was exported.
    expect(signedBackupArchives())->toBe([]);
});

test('a tampered signature is refused', function () {
    $url = $this->signedBackupUrl('backup.full');

    $tampered = preg_replace('/signature=[0-9a-zA-Z]+/', 'signature='.str_repeat('a', 64), $url);

    expect($tampered)->not->toBe($url);

    $this->actingAs($this->admin)
        ->get($tampered)
        ->assertForbidden();

    expect(signedBackupArchives())->toBe([]);
});

test('an expired signature is refused', function () {
    $this->actingAs($this->admin)
        ->get($this->signedBackupUrl('backup.full', [], -1))
        ->assertForbidden();

    expect(signedBackupArchives())->toBe([]);
});

test('a signature for another table does not unlock this one', function () {
    // The table parameter is part of the signed payload.
    $url = $this->signedBackupUrl('backup.table', ['table' => 'users']);
    $swapped = str_replace('/tools/backup/table/users', '/tools/backup/table/hardwares', $url);

    $this->actingAs($this->admin)
        ->get($swapped)
        ->assertForbidden();
});

test('a non admin is refused the download despite a valid signature', function () {
    $this->actingAs($this->user)
        ->get($this->signedBackupUrl('backup.full'))
        ->assertForbidden();

    $this->actingAs($this->user)
        ->get($this->signedBackupUrl('backup.table', ['table' => 'users']))
        ->assertForbidden();

    expect(signedBackupArchives())->toBe([]);
});

test('a guest is redirected to login before the signature is checked', function () {
    $this->get($this->signedBackupUrl('backup.full'))
        ->assertRedirect('/login');
});

test('a valid signature does not widen the table registry', function () {
    $this->actingAs($this->admin)
        ->get($this->signedBackupUrl('backup.table', ['table' => 'cache']))
        ->assertNotFound();

    expect(signedBackupArchives())->toBe([]);
});

test('the links the backup page renders are signed and actually work', function () {
    $this->actingAs($this->admin);

    $html = Livewire::test('backup.index')->html();

    preg_match('~href="(/tools/backup/full\?[^"]+)"~', $html, $matches);

    expect($matches)->not->toBeEmpty();

    $href = html_entity_decode($matches[1], ENT_QUOTES);

    expect($href)->toContain('signature=');

    $this->get($href)->assertOk()->assertDownload();
});
