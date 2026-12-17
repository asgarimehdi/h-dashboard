<?php

use Tests\TestCase;

uses(TestCase::class);

/**
 * Issue #2277 — production must not log to one unbounded `single` file at
 * `debug`: it fills the disk and keeps payloads an operator does not need.
 *
 * These tests pin the shipped production profile (`.env.example.pgsql` +
 * install-guid.md) and the `config/logging.php` fallbacks, while proving
 * local development still resolves to the single file at debug.
 */
function loggingEnvTemplateValues(string $template): array
{
    $values = [];

    foreach (file(base_path($template), FILE_IGNORE_NEW_LINES) as $line) {
        $line = trim($line);

        if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
            continue;
        }

        [$key, $value] = explode('=', $line, 2);
        $values[trim($key)] = trim($value, " \t\"'");
    }

    return $values;
}

/**
 * Run a callback with the named env keys set/unset in the superglobals that
 * Laravel's env() adapters read, restoring the previous state afterwards.
 * Re-requiring config/logging.php then evaluates it against that environment.
 */
function loggingConfigWithEnv(array $set, array $unset, Closure $callback): mixed
{
    $touched = array_values(array_unique(array_merge(array_keys($set), $unset)));
    $previous = [];

    foreach ($touched as $key) {
        $previous[$key] = [
            array_key_exists($key, $_ENV) ? $_ENV[$key] : null,
            array_key_exists($key, $_SERVER) ? $_SERVER[$key] : null,
            getenv($key),
        ];

        unset($_ENV[$key], $_SERVER[$key]);
        // env()'s repository also carries a putenv adapter loaded from .env.
        putenv($key);
    }

    foreach ($set as $key => $value) {
        $_ENV[$key] = (string) $value;
        $_SERVER[$key] = (string) $value;
        putenv($key.'='.(string) $value);
    }

    try {
        return $callback();
    } finally {
        foreach ($previous as $key => [$env, $server, $putenv]) {
            if ($env === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $env;
            }

            if ($server === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $server;
            }

            if ($putenv === false) {
                putenv($key);
            } else {
                putenv($key.'='.$putenv);
            }
        }
    }
}

function loggingConfigFromEnv(array $set, array $unset = []): array
{
    return loggingConfigWithEnv($set, $unset, fn () => require config_path('logging.php'));
}

/**
 * Resolve config/logging.php using only the active LOG_* assignments from a
 * shipped env template, under a given APP_ENV. A commented-out key is absent,
 * so the config fallback for that APP_ENV applies (issue #2348).
 */
function loggingResolutionFromTemplate(string $template, string $appEnv): array
{
    $values = loggingEnvTemplateValues($template);
    $keys = ['LOG_CHANNEL', 'LOG_STACK', 'LOG_LEVEL', 'LOG_DAILY_DAYS', 'LOG_DEPRECATIONS_CHANNEL'];
    $env = ['APP_ENV' => $appEnv];

    foreach ($keys as $key) {
        if (isset($values[$key]) && $values[$key] !== '') {
            $env[$key] = $values[$key];
        }
    }

    return loggingConfigFromEnv($env, $keys);
}

test('production resolves to the rotating daily channel at info with bounded retention', function () {
    $logging = loggingConfigFromEnv(
        ['APP_ENV' => 'production'],
        ['LOG_CHANNEL', 'LOG_STACK', 'LOG_LEVEL', 'LOG_DAILY_DAYS'],
    );

    expect($logging['default'])->toBe('stack')
        ->and($logging['channels']['stack']['channels'])->toBe(['daily'])
        ->and($logging['channels']['daily']['driver'])->toBe('daily')
        ->and($logging['channels']['daily']['level'])->toBe('info')
        ->and($logging['channels']['daily']['days'])->toBe(14);
});

test('the production env sample pins daily rotation, info level and bounded retention', function () {
    $sample = loggingEnvTemplateValues('.env.example.pgsql');

    expect($sample['LOG_CHANNEL'] ?? null)->toBe('stack')
        ->and($sample['LOG_STACK'] ?? null)->toBe('daily')
        ->and($sample['LOG_LEVEL'] ?? null)->toBe('info')
        ->and((int) ($sample['LOG_DAILY_DAYS'] ?? 0))->toBeGreaterThan(0)
        ->and((int) ($sample['LOG_DAILY_DAYS'] ?? 0))->toBeLessThanOrEqual(30);

    // The install guide has the operator set APP_ENV=production on top of the
    // template, so evaluate the template's LOG_* values in that environment.
    $logging = loggingConfigFromEnv([
        'APP_ENV' => 'production',
        'LOG_CHANNEL' => $sample['LOG_CHANNEL'],
        'LOG_STACK' => $sample['LOG_STACK'],
        'LOG_LEVEL' => $sample['LOG_LEVEL'],
        'LOG_DAILY_DAYS' => $sample['LOG_DAILY_DAYS'],
    ]);

    expect($logging['channels']['stack']['channels'])->toBe(['daily'])
        ->and($logging['channels']['daily']['driver'])->toBe('daily')
        ->and($logging['channels']['daily']['level'])->toBe('info')
        ->and($logging['channels']['daily']['days'])->toBe((int) $sample['LOG_DAILY_DAYS']);
});

test('daily retention stays bounded even when LOG_DAILY_DAYS is zero', function () {
    // A raw `0` makes Monolog keep every file forever; the config clamps it.
    $logging = loggingConfigFromEnv(
        ['APP_ENV' => 'production', 'LOG_DAILY_DAYS' => '0'],
        ['LOG_CHANNEL', 'LOG_STACK', 'LOG_LEVEL'],
    );

    expect($logging['channels']['daily']['days'])->toBe(1);
});

test('local development keeps single-file debug logging', function () {
    $logging = loggingConfigFromEnv(
        ['APP_ENV' => 'local'],
        ['LOG_CHANNEL', 'LOG_STACK', 'LOG_LEVEL', 'LOG_DAILY_DAYS'],
    );

    expect($logging['channels']['stack']['channels'])->toBe(['single'])
        ->and($logging['channels']['single']['level'])->toBe('debug')
        ->and($logging['channels']['daily']['days'])->toBe(14);
});

test('explicit LOG_STACK and LOG_LEVEL still override the production defaults', function () {
    $logging = loggingConfigFromEnv([
        'APP_ENV' => 'production',
        'LOG_STACK' => 'single',
        'LOG_LEVEL' => 'debug',
    ]);

    expect($logging['channels']['stack']['channels'])->toBe(['single'])
        ->and($logging['channels']['single']['level'])->toBe('debug');
});

test('the generic env template resolves to the production profile when APP_ENV is production', function () {
    // Issue #2348: an active LOG_LEVEL=debug in .env.example used to win over
    // the production fallback when a deployment flipped APP_ENV=production.
    $logging = loggingResolutionFromTemplate('.env.example', 'production');

    expect($logging['channels']['stack']['channels'])->toBe(['daily'])
        ->and($logging['channels']['daily']['driver'])->toBe('daily')
        ->and($logging['channels']['daily']['level'])->toBe('info')
        ->and($logging['channels']['daily']['days'])->toBe(14);
});

test('the development env templates leave logging at single-file debug', function () {
    foreach (['.env.example', '.env-example-github', '.env.testing'] as $template) {
        $logging = loggingResolutionFromTemplate($template, 'local');

        expect($logging['channels']['stack']['channels'])->toBe(['single'], "{$template} must keep dev logging single-file")
            ->and($logging['channels']['single']['level'])->toBe('debug', "{$template} must keep dev logging at debug");
    }
});
