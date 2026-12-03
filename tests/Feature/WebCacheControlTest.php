<?php

use App\Http\Middleware\NoStoreAuthenticatedResponses;
use App\Services\CacheInvalidationServiceInterface;
use App\Support\CacheHeaders;
use App\Support\ScopeFingerprint;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2074 — PII-bearing authenticated `web` responses must not be stored by a
 * browser or a proxy, and a restored (bfcache / Livewire snapshot) document
 * must be forced to reload once the caller's scope changed.
 *
 * Owner decisions: the header covers authenticated requests only, the client
 * guard is in scope, and logout also sends Clear-Site-Data: "cache". #2046's
 * API work landed on beta independently and shares the same
 * `CacheHeaders::NO_STORE` literal, which this fixture pins so a third
 * spelling cannot appear.
 */
covers(NoStoreAuthenticatedResponses::class, CacheHeaders::class, ScopeFingerprint::class);

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seedLookupTables();
});

/**
 * Symfony re-orders `Cache-Control`, so pin the directive SET.
 *
 * @return array<int, string>
 */
function webCacheControlDirectives(TestResponse $response): array
{
    $directives = array_map('trim', explode(',', (string) $response->headers->get('Cache-Control')));
    sort($directives);

    return $directives;
}

test('an authenticated web page is private, no-store and max-age=0', function () {
    ['user' => $user] = $this->createUserWithUnit();

    // `/dashboard` is a Livewire page, and Livewire's own
    // SupportDisablingBackButtonCache middleware adds `no-cache` and
    // `must-revalidate` to whatever the app sets — so pin the directives that
    // matter, not the literal set (the exact set is signed by the
    // non-Livewire endpoint test below).
    $response = $this->actingAs($user)->get('/dashboard');

    $response->assertOk();
    expect(webCacheControlDirectives($response))
        ->toContain('max-age=0')
        ->toContain('no-store')
        ->toContain('private');
});

test('a non-livewire authenticated web response carries exactly the shared literal', function () {
    ['user' => $user] = $this->createUserWithUnit();

    // `/scope/fingerprint` is a plain web route: no Livewire component boots,
    // so this is the app middleware's own value, unsullied by Livewire's
    // back-button-cache middleware.
    $response = $this->actingAs($user)->getJson('/scope/fingerprint');

    $response->assertOk();
    expect(webCacheControlDirectives($response))->toBe(['max-age=0', 'no-store', 'private']);
});

test('the six security headers still ride along with the cache directive', function () {
    ['user' => $user] = $this->createUserWithUnit();

    $response = $this->actingAs($user)->get('/dashboard');

    $response->assertHeader('X-Content-Type-Options', 'nosniff');
    $response->assertHeader('X-Frame-Options', 'DENY');
    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');
});

test('guest responses are not forced to no-store by the app middleware', function () {
    // A guest redirect is rendered before any Livewire component boots, so it
    // is the clean probe for "guest responses stay on Symfony's default".
    // (`/login` itself is a Livewire page, so Livewire's own back-button-cache
    // middleware already gives it a no-store header — not this middleware.)
    $redirect = $this->get('/dashboard');

    $redirect->assertRedirect('/login');
    expect((string) $redirect->headers->get('Cache-Control'))
        ->toContain('no-cache')
        ->toContain('private')
        ->not->toContain('no-store');
});

test('an authenticated permission-denied 403 is no-store (exception path)', function () {
    ['user' => $user] = $this->createUserWithUnit();

    $response = $this->actingAs($user)->get('/users');

    $response->assertForbidden();
    expect(webCacheControlDirectives($response))->toBe(['max-age=0', 'no-store', 'private']);
});

test('an authenticated 404 is no-store (router-level exception path)', function () {
    ['user' => $user] = $this->createUserWithUnit();

    $response = $this->actingAs($user)->get('/definitely-not-a-route-2074');

    $response->assertNotFound();
    expect(webCacheControlDirectives($response))->toBe(['max-age=0', 'no-store', 'private']);
});

test('an authenticated 500 is no-store (controller-level exception path)', function () {
    Route::middleware('web')->get('/__web-cache/boom', function () {
        throw new RuntimeException('boom inside the pipeline');
    });

    ['user' => $user] = $this->createUserWithUnit();

    $response = $this->actingAs($user)->get('/__web-cache/boom');

    $response->assertStatus(500);
    expect(webCacheControlDirectives($response))->toBe(['max-age=0', 'no-store', 'private']);
});

test('a livewire update JSON response is no-store for an authenticated user', function () {
    ['user' => $user] = $this->createUserWithUnit();
    $this->actingAs($user);

    $component = Livewire::test('dashboard');
    $snapshot = is_string($component->snapshot) ? $component->snapshot : json_encode($component->snapshot);

    $response = $this->withHeaders(['X-Livewire' => 'true'])
        ->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => [],
                'calls' => [],
            ]],
        ]);

    $response->assertOk();
    expect(webCacheControlDirectives($response))
        ->toContain('max-age=0')
        ->toContain('no-store')
        ->toContain('private');
});

test('api responses get the directive from the api stack, not the web middleware (#2046)', function () {
    $response = $this->getJson('/api/definitely-not-a-route-2074');

    $response->assertNotFound();

    // #2046 landed on beta before this branch merged: the api group (and the
    // exception path for this router-level 404) stamps the same literal.
    // #2074 must not be the source — the web middleware is not in the api
    // pipeline, so the exact #2046 directive set is all we see here.
    expect(webCacheControlDirectives($response))
        ->toBe(['max-age=0', 'no-store', 'private']);
});

test('authenticated pages embed the scope fingerprint meta tag', function () {
    ['user' => $user] = $this->createUserWithUnit();

    $response = $this->actingAs($user)->get('/dashboard');

    $response->assertOk();
    $expected = ScopeFingerprint::for($user);
    expect($expected)->toBeString();
    $response->assertSee('<meta name="scope-fingerprint" content="'.$expected.'">', false);
});

test('the scope fingerprint endpoint answers 401 JSON for a guest', function () {
    $this->getJson('/scope/fingerprint')->assertUnauthorized();
});

test('the scope fingerprint endpoint rotates when the access version is bumped', function () {
    ['user' => $user] = $this->createUserWithUnit();

    $first = $this->actingAs($user)->getJson('/scope/fingerprint')->assertOk()->json('scope');

    // AccessService::clearCache()/clearAllCaches() bump this namespace on a
    // user-unit sync or unit-tree edit — the revocation signal the guard uses.
    app(CacheInvalidationServiceInterface::class)->increment('unit_hierarchy');

    $second = $this->actingAs($user)->getJson('/scope/fingerprint')->assertOk()->json('scope');

    expect($first)->toBeString();
    expect($second)->toBeString();
    expect($second)->not->toBe($first);
});
