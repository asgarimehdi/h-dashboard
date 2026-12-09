<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #1820 — /api/login mints a fresh token on every call and never revokes the
 * previous one. Since #2138 login/refresh also write `expires_at`
 * (`created_at + expiration`), but the guard still ANDs the `created_at`
 * window, so a future `expires_at` cannot rescue an old row. The daily
 * `sanctum:prune-expired` is what stops `personal_access_tokens` growing
 * forever; these tests pin the shapes production actually writes, including
 * Sanctum's default 24-hour grace.
 *
 * No `covers()` here: the command under test is Sanctum's vendor class, which
 * PHPUnit reports as "not a valid target for code coverage" (a warning fails
 * the CI suite). The command's behaviour is pinned by the assertions instead.
 */
uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

test('a production-shape token past expiration plus grace is pruned and a live token survives', function () {
    $this->freezeTime();
    ['user' => $user] = $this->createUserWithUnit();

    // #2138 production shape: expires_at is written as created_at +
    // expiration. Both prune branches then fire at the same 48-hour mark.
    $stale = $user->createToken('flutter-app', ['hardware:read'], now()->addMinutes(1440))->accessToken;
    DB::table('personal_access_tokens')->where('id', $stale->getKey())->update([
        'created_at' => now()->subHours(49),
        'expires_at' => now()->subHours(25),
    ]);

    $live = $user->createToken('flutter-app', ['hardware:read'], now()->addMinutes(1440))->accessToken;

    $this->artisan('sanctum:prune-expired')->assertExitCode(0);

    expect(DB::table('personal_access_tokens')->where('id', $stale->getKey())->exists())->toBeFalse();
    expect(DB::table('personal_access_tokens')->where('id', $live->getKey())->exists())->toBeTrue();
});

test('a future expires_at does not rescue a row past the created_at window', function () {
    $this->freezeTime();
    ['user' => $user] = $this->createUserWithUnit();

    // The guard ANDs created_at, so the column alone must not extend the row.
    $stale = $user->createToken('flutter-app', ['*'], now()->addMinutes(1440))->accessToken;
    DB::table('personal_access_tokens')->where('id', $stale->getKey())->update([
        'created_at' => now()->subHours(49),
        'expires_at' => now()->addMinutes(1440),
    ]);

    $this->artisan('sanctum:prune-expired')->assertExitCode(0);

    expect(DB::table('personal_access_tokens')->where('id', $stale->getKey())->exists())->toBeFalse();
});

test('a token exactly on the 48-hour cutoff is kept', function () {
    $this->freezeTime();
    ['user' => $user] = $this->createUserWithUnit();

    $boundary = $user->createToken('flutter-app', ['*'])->accessToken;
    DB::table('personal_access_tokens')->where('id', $boundary->getKey())
        ->update(['created_at' => now()->subHours(47), 'expires_at' => null]);

    $this->artisan('sanctum:prune-expired')->assertExitCode(0);

    expect(DB::table('personal_access_tokens')->where('id', $boundary->getKey())->exists())->toBeTrue();
});

test('the default 24-hour grace keeps a just-expired token', function () {
    $this->freezeTime();
    ['user' => $user] = $this->createUserWithUnit();

    $recent = $user->createToken('flutter-app', ['*'])->accessToken;
    DB::table('personal_access_tokens')->where('id', $recent->getKey())
        ->update(['expires_at' => now()->subHour()]);

    $this->artisan('sanctum:prune-expired')->assertExitCode(0);

    expect(DB::table('personal_access_tokens')->where('id', $recent->getKey())->exists())->toBeTrue();
});

test('a soft-revoked rotated row is still pruned by the standard command after the grace', function () {
    $this->freezeTime();
    ['user' => $user] = $this->createUserWithUnit();

    // #2176 keeps rotated rows for reuse detection, but they are ordinary
    // rows for Sanctum's prune: no custom retention, no separate table.
    $rotated = $user->createToken('flutter-app', ['*'], now()->addMinutes(1440))->accessToken;
    DB::table('personal_access_tokens')->where('id', $rotated->getKey())->update([
        'created_at' => now()->subHours(49),
        'expires_at' => now()->subHours(25),
        'rotated_at' => now()->subHours(25),
        'revoked_at' => now()->subHours(25),
    ]);

    $this->artisan('sanctum:prune-expired')->assertExitCode(0);

    expect(DB::table('personal_access_tokens')->where('id', $rotated->getKey())->exists())->toBeFalse();
});

test('a recently rotated row is retained for reuse detection', function () {
    $this->freezeTime();
    ['user' => $user] = $this->createUserWithUnit();

    $rotated = $user->createToken('flutter-app', ['*'], now()->addMinutes(1440))->accessToken;
    DB::table('personal_access_tokens')->where('id', $rotated->getKey())->update([
        'rotated_at' => now(),
        'revoked_at' => now(),
    ]);

    $this->artisan('sanctum:prune-expired')->assertExitCode(0);

    expect(DB::table('personal_access_tokens')->where('id', $rotated->getKey())->exists())->toBeTrue();
});

test('a token with expires_at older than the grace is pruned', function () {
    $this->freezeTime();
    ['user' => $user] = $this->createUserWithUnit();

    $expired = $user->createToken('flutter-app', ['*'])->accessToken;
    DB::table('personal_access_tokens')->where('id', $expired->getKey())
        ->update(['expires_at' => now()->subHours(25)]);

    $this->artisan('sanctum:prune-expired')->assertExitCode(0);

    expect(DB::table('personal_access_tokens')->where('id', $expired->getKey())->exists())->toBeFalse();
});
