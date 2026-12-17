<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Facade;
use RuntimeException;
use Tests\TestCase;

/**
 * Issue #2276 — `/up` is a boot check only. Production orchestrators need a
 * separate readiness probe that proves the dependencies the app actually uses
 * (database, Redis, queue) are reachable, while liveness keeps answering 200
 * when a dependency is down.
 *
 * The probe must never leak connection strings, exception messages, hostnames,
 * credentials or stack traces — not even when APP_DEBUG is on.
 */
class ReadinessEndpointTest extends TestCase
{
    use RefreshDatabase;

    private function swapService(string $accessor, object $fake, callable $callback): mixed
    {
        $original = $this->app->make($accessor);
        $this->app->instance($accessor, $fake);
        Facade::clearResolvedInstance($accessor);

        try {
            return $callback();
        } finally {
            $this->app->instance($accessor, $original);
            Facade::clearResolvedInstance($accessor);
        }
    }

    private function healthyRedis(): object
    {
        return new class
        {
            public function connection(mixed $name = null): object
            {
                return new class
                {
                    public function ping(): bool
                    {
                        return true;
                    }
                };
            }
        };
    }

    private function failingRedis(string $message): object
    {
        return new class($message)
        {
            public function __construct(private string $message) {}

            public function connection(mixed $name = null): object
            {
                $message = $this->message;

                return new class($message)
                {
                    public function __construct(private string $message) {}

                    public function ping(): never
                    {
                        throw new RuntimeException($this->message);
                    }
                };
            }
        };
    }

    private function failingDatabase(string $message): object
    {
        return new class($message)
        {
            public function __construct(private string $message) {}

            public function connection(mixed $name = null): object
            {
                $message = $this->message;

                return new class($message)
                {
                    public function __construct(private string $message) {}

                    public function select(mixed $query = null): never
                    {
                        throw new RuntimeException($this->message);
                    }
                };
            }
        };
    }

    private function failingQueue(string $message): object
    {
        return new class($message)
        {
            public function __construct(private string $message) {}

            public function connection(mixed $name = null): object
            {
                $message = $this->message;

                return new class($message)
                {
                    public function __construct(private string $message) {}

                    public function size(mixed $queue = null): never
                    {
                        throw new RuntimeException($this->message);
                    }
                };
            }
        };
    }

    public function test_ready_returns_200_when_database_redis_and_queue_are_healthy(): void
    {
        $response = $this->swapService('redis', $this->healthyRedis(), fn () => $this->getJson('/ready'));

        $response->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson([
                'status' => 'ok',
                'checks' => [
                    'database' => true,
                    'redis' => true,
                    'queue' => true,
                ],
            ]);
    }

    public function test_ready_returns_503_when_database_is_down(): void
    {
        $response = $this->swapService(
            'db',
            $this->failingDatabase('SQLSTATE[08006] host=db.internal user=secret password=leak-pass'),
            fn () => $this->getJson('/ready')
        );

        $response->assertStatus(503)
            ->assertJson([
                'status' => 'unavailable',
                'checks' => [
                    'database' => false,
                    'redis' => true,
                    'queue' => true,
                ],
            ]);
    }

    public function test_ready_returns_503_when_redis_is_down(): void
    {
        $response = $this->swapService(
            'redis',
            $this->failingRedis('NOAUTH redis://:leak-redis-pass@redis.internal:6379'),
            fn () => $this->getJson('/ready')
        );

        $response->assertStatus(503)
            ->assertJson([
                'status' => 'unavailable',
                'checks' => [
                    'database' => true,
                    'redis' => false,
                    'queue' => true,
                ],
            ]);
    }

    public function test_ready_returns_503_when_queue_is_down(): void
    {
        $response = $this->swapService(
            'queue',
            $this->failingQueue('Redis queue error redis://:leak-queue-pass@queue.internal:6379'),
            fn () => $this->getJson('/ready')
        );

        $response->assertStatus(503)
            ->assertJson([
                'status' => 'unavailable',
                'checks' => [
                    'database' => true,
                    'redis' => true,
                    'queue' => false,
                ],
            ]);
    }

    public function test_failed_readiness_never_leaks_dependency_details_even_in_debug_mode(): void
    {
        config(['app.debug' => true]);

        $response = $this->swapService(
            'redis',
            $this->failingRedis('NOAUTH super-secret-token redis.internal 6379'),
            fn () => $this->getJson('/ready')
        );

        $response->assertStatus(503)
            ->assertJson([
                'status' => 'unavailable',
                'checks' => [
                    'database' => true,
                    'redis' => false,
                    'queue' => true,
                ],
            ]);

        $body = $response->getContent();
        $this->assertIsString($body);

        foreach (['super-secret-token', 'NOAUTH', 'redis.internal', 'RuntimeException', 'trace', '6379'] as $leak) {
            $this->assertStringNotContainsString($leak, $body, "readiness response leaked `{$leak}`");
        }
    }

    public function test_up_stays_a_boot_check_when_readiness_dependencies_are_down(): void
    {
        $response = $this->swapService(
            'db',
            $this->failingDatabase('SQLSTATE[08006] host=db.internal'),
            function () {
                $this->getJson('/up')->assertOk()->assertJson(['status' => 'up']);

                return $this->getJson('/ready');
            }
        );

        $response->assertStatus(503)
            ->assertJson([
                'status' => 'unavailable',
                'checks' => [
                    'database' => false,
                    'redis' => true,
                    'queue' => true,
                ],
            ]);
    }
}
