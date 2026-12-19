<?php

/**
 * Notification ownership/read-state fixtures for E2E issue #2389.
 *
 * Creates notification rows inside a test (never from a fixed seed), marks a
 * user's unit as a ticket destination, or reads the persisted rows back so an
 * E2E spec can assert the database state as well as the next API response.
 *
 * Usage:
 *   php tests/e2e/notification-fixture.php create-notifications <n_code> <count> <title_prefix> [url]
 *   php tests/e2e/notification-fixture.php clear-notifications <n_code> [<n_code> ...]
 *   php tests/e2e/notification-fixture.php enable-ticket-receiving <n_code>
 *   php tests/e2e/notification-fixture.php state <n_code>
 *
 * All modes print JSON to stdout and exit non-zero on bad input.
 */

use App\Models\Notification;
use App\Models\Unit;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require_once __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/**
 * Resolve a user by national code or fail loudly with a stable message.
 */
function fixtureUser(string $nCode): User
{
    $user = User::query()->where('n_code', $nCode)->first();

    if (! $user) {
        fwrite(STDERR, "User with n_code={$nCode} not found\n");
        exit(1);
    }

    return $user;
}

/**
 * Serialize the notification columns the E2E spec asserts on.
 *
 * @return array<string, mixed>
 */
function fixtureNotification(Notification $notification): array
{
    return [
        'id' => $notification->id,
        'user_id' => (int) $notification->user_id,
        'type' => $notification->type,
        'title' => $notification->title,
        'body' => $notification->body,
        'url' => $notification->url,
        'is_read' => (bool) $notification->is_read,
        'read_at' => $notification->read_at?->toISOString(),
        'created_at' => $notification->created_at?->toISOString(),
        'seq' => (int) $notification->seq,
    ];
}

/**
 * @return array{user_id: int, unit_id: int}
 */
function fixtureEnableTicketReceiving(string $nCode): array
{
    $user = fixtureUser($nCode);
    $unitId = $user->person?->u_id ?? $user->units()->value('units.id');

    if (! $unitId) {
        fwrite(STDERR, "User with n_code={$nCode} has no unit\n");
        exit(1);
    }

    Unit::query()->whereKey($unitId)->update([
        'is_active' => true,
        'can_receive_tickets' => true,
    ]);

    return ['user_id' => (int) $user->id, 'unit_id' => (int) $unitId];
}

$command = $argv[1] ?? '';

if ($command === 'create-notifications') {
    $nCode = $argv[2] ?? null;
    $count = (int) ($argv[3] ?? 0);
    $prefix = $argv[4] ?? null;
    $url = isset($argv[5]) && $argv[5] !== '' ? $argv[5] : null;

    if ($nCode === null || $nCode === '' || $count < 1 || $prefix === null || $prefix === '') {
        fwrite(STDERR, "Usage: php tests/e2e/notification-fixture.php create-notifications <n_code> <count> <title_prefix> [url]\n");
        exit(1);
    }

    $user = fixtureUser($nCode);

    // Back-date well outside the 2-second cursor safety window so cursor-mode
    // reads are deterministic without travel helpers or sleeps.
    $base = now()->subMinutes(10)->startOfSecond();
    $rows = [];

    for ($i = 0; $i < $count; $i++) {
        $notification = NotificationService::send(
            (int) $user->id,
            'test',
            $prefix.' '.($i + 1),
            'E2E notification body '.($i + 1),
            'o-bell',
            'text-info',
            $url,
        );

        $notification->forceFill(['created_at' => $base->copy()->addSeconds($i)])->saveQuietly();
        $notification->refresh();

        $rows[] = fixtureNotification($notification);
    }

    echo json_encode([
        'user_id' => (int) $user->id,
        'notifications' => $rows,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit(0);
}

if ($command === 'clear-notifications') {
    $nCodes = array_slice($argv, 2);

    if ($nCodes === []) {
        fwrite(STDERR, "Usage: php tests/e2e/notification-fixture.php clear-notifications <n_code> [<n_code> ...]\n");
        exit(1);
    }

    $deleted = [];

    foreach ($nCodes as $nCode) {
        $user = fixtureUser($nCode);
        $deleted[$nCode] = (int) Notification::query()->where('user_id', $user->id)->delete();
    }

    echo json_encode(['deleted' => $deleted], JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit(0);
}

if ($command === 'enable-ticket-receiving') {
    $nCode = $argv[2] ?? null;

    if ($nCode === null || $nCode === '') {
        fwrite(STDERR, "Usage: php tests/e2e/notification-fixture.php enable-ticket-receiving <n_code>\n");
        exit(1);
    }

    echo json_encode(fixtureEnableTicketReceiving($nCode), JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit(0);
}

if ($command === 'state') {
    $nCode = $argv[2] ?? null;

    if ($nCode === null || $nCode === '') {
        fwrite(STDERR, "Usage: php tests/e2e/notification-fixture.php state <n_code>\n");
        exit(1);
    }

    $user = fixtureUser($nCode);
    $rows = Notification::query()
        ->where('user_id', $user->id)
        ->orderBy('seq')
        ->get()
        ->map(fn (Notification $notification): array => fixtureNotification($notification))
        ->all();

    echo json_encode([
        'user_id' => (int) $user->id,
        'notifications' => $rows,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit(0);
}

fwrite(STDERR, "Usage: php tests/e2e/notification-fixture.php <create-notifications|clear-notifications|enable-ticket-receiving|state> ...\n");
exit(1);
