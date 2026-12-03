<?php

use App\Http\Middleware\NoStoreApiResponses;
use App\Models\Disease;
use App\Support\CacheHeaders;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Testing\TestResponse;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers([NoStoreApiResponses::class, CacheHeaders::class]);

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class, InteractsWithApiTokens::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seedLookupTables();
});

/**
 * #2046: every `/api/*` response is PII-bearing, so none of them may be
 * stored by a browser or the Flutter client's HTTP cache. Symfony re-orders
 * `Cache-Control`, so pin the directive SET, not the literal order — the same
 * pattern TicketAttachmentDownloadTest uses for the download controllers.
 */
function assertApiResponseIsNoStore(TestResponse $response): void
{
    $directives = array_map('trim', explode(',', (string) $response->headers->get('Cache-Control')));
    sort($directives);

    expect($directives)->toBe(['max-age=0', 'no-store', 'private']);
}

test('a PII API response carries no-store', function () {
    ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
    $token = $this->createApiToken($user, ['persons:read']);

    $response = $this->apiGet('/api/persons', $token);

    $response->assertOk();
    assertApiResponseIsNoStore($response);
});

test('the disease-map GeoJSON carries no-store', function () {
    // Owner decision on #2046: the disease map's GeoJSON is in scope too.
    ['user' => $user] = $this->createUserWithUnit(['map']);
    $token = $this->createApiToken($user, ['gis:read']);
    $disease = Disease::factory()->create();

    $response = $this->apiGet('/api/gis/disease-map?disease='.$disease->id, $token);

    $response->assertOk();
    assertApiResponseIsNoStore($response);
});

test('a controller-rendered 401 envelope carries no-store', function () {
    $response = $this->postJson('/api/login', [
        'n_code' => '0000000000',
        'password' => 'wrong',
    ]);

    $response->assertUnauthorized();
    assertApiResponseIsNoStore($response);
});

test('an exception-rendered 401 carries no-store', function () {
    // No token: `auth:sanctum` rejects this before the api group's middleware
    // after-code can run, so only the exception handler can add the header.
    $response = $this->getJson('/api/persons');

    $response->assertUnauthorized();
    assertApiResponseIsNoStore($response);
});

test('an exception-rendered 403 carries no-store', function () {
    // The token carries the ability, but the user lacks the route's role, so
    // the Authorize middleware throws — again outside the api pipeline.
    ['user' => $user] = $this->createUserWithUnit([]);
    $token = $this->createApiToken($user, ['persons:read']);

    $response = $this->apiGet('/api/persons', $token);

    $response->assertForbidden();
    assertApiResponseIsNoStore($response);
});

test('a validation-error envelope carries no-store', function () {
    // ValidationException is rendered by the exception handler even though the
    // route matched and the api group ran, so this pins the respond() branch
    // for a non-auth 4xx too.
    $response = $this->postJson('/api/login', []);

    $response->assertUnprocessable();
    assertApiResponseIsNoStore($response);
});

test('a router-level 404 carries no-store', function () {
    // No route matches, so the api group never runs — only the exception
    // handler can stamp the header.
    $response = $this->getJson('/api/does-not-exist');

    $response->assertNotFound();
    assertApiResponseIsNoStore($response);
});

test('a router-level 405 carries no-store', function () {
    // /api/login exists but only accepts POST, so the router rejects this
    // before any route middleware sees it.
    $response = $this->getJson('/api/login');

    $response->assertStatus(405);
    assertApiResponseIsNoStore($response);
});

test('a throttled response carries no-store', function () {
    // TestCase swaps ThrottleRequests for a no-op so bursts cannot 429 the
    // suite; restore the real limiter for this test, like ApiRateLimitTest.
    $this->app->forgetInstance(ThrottleRequests::class);

    // The throttle middleware fails before NoStoreApiResponses' after-code
    // runs, so this also exercises the exception-handler branch on a matched
    // api route.
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.77']);

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/login', [
            'n_code' => '0000000000',
            'password' => 'wrong',
        ])->assertUnauthorized();
    }

    $response = $this->postJson('/api/login', [
        'n_code' => '0000000000',
        'password' => 'wrong',
    ]);

    $response->assertStatus(429);
    assertApiResponseIsNoStore($response);
});

test('the api cache directive does not bring the six security headers back', function () {
    $response = $this->postJson('/api/login', [
        'n_code' => '0000000000',
        'password' => 'wrong',
    ]);

    $response->assertUnauthorized();
    $response->assertHeaderMissing('X-Content-Type-Options');
    $response->assertHeaderMissing('X-Frame-Options');
    $response->assertHeaderMissing('Referrer-Policy');
    $response->assertHeaderMissing('Content-Security-Policy');
    $response->assertHeaderMissing('Reporting-Endpoints');
    $response->assertHeaderMissing('Strict-Transport-Security');
});
