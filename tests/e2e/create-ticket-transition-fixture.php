<?php

/**
 * Deterministic fixtures for the ticket transition / cross-unit authorization
 * E2E spec (#2387, audit #2383 finding F-2).
 *
 * Creates two independent root units (no shared ancestor, so each user's
 * `accessibleUnitIds()` is exactly their own unit) with a dedicated
 * `unit_manager` account on each, a third ticket-receiving destination unit,
 * and tickets in the states the web inbox transitions start from. One ticket
 * carries an in-scope attachment and the unit-B ticket carries a classified
 * attachment used to prove the cross-unit refusal leaks nothing.
 *
 * Usage:
 *   php tests/e2e/create-ticket-transition-fixture.php <suffix> <password>
 *     -> prints JSON describing the created fixture
 *   php tests/e2e/create-ticket-transition-fixture.php --state <id,id,...>
 *     -> prints JSON state for the given ticket ids
 *
 * Direct DB inserts mirror tests/e2e/create-pwd-user.php. No production code
 * is touched; nothing here runs against a real dataset.
 */

use App\Models\Attachment;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

require __DIR__.'/../../vendor/autoload.php';
$app = require_once __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/**
 * @param  array<array-key, mixed>  $data
 */
function fixtureJson(array $data): never
{
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
}

function fixtureFail(string $message): never
{
    fwrite(STDERR, 'ERROR: '.$message.PHP_EOL);
    exit(1);
}

$mode = $argv[1] ?? null;

if ($mode === '--state') {
    $ids = array_values(array_filter(array_map('intval', explode(',', $argv[2] ?? ''))));

    if ($ids === []) {
        fixtureFail('Usage: php create-ticket-transition-fixture.php --state <id,id,...>');
    }

    $state = [];

    foreach ($ids as $id) {
        $ticket = Ticket::query()->find($id);

        if ($ticket === null) {
            $state[(string) $id] = ['exists' => false];

            continue;
        }

        $state[(string) $id] = [
            'exists' => true,
            'status' => $ticket->status,
            'unit_id' => (int) $ticket->unit_id,
            'current_assignee_id' => $ticket->current_assignee_id !== null ? (int) $ticket->current_assignee_id : null,
            'accepted_at' => $ticket->accepted_at !== null,
            'completed_at' => $ticket->completed_at !== null,
            'archived_at' => $ticket->archived_at !== null,
            'actions' => $ticket->activities()->orderBy('id')->pluck('action')->all(),
            'attachment_count' => $ticket->attachments()->count(),
        ];
    }

    fixtureJson($state);
}

$suffix = $mode;
$password = $argv[2] ?? null;

if (! is_string($suffix) || ! preg_match('/^[A-Za-z0-9]{6,40}$/', $suffix)) {
    fixtureFail('suffix must be 6-40 alphanumeric characters');
}

if (! is_string($password) || $password === '') {
    fixtureFail('password argument is required');
}

$managerRole = Role::query()->where('name', 'unit_manager')->where('guard_name', 'web')->first();

if ($managerRole === null) {
    fixtureFail('unit_manager role is missing; run migrate:fresh --seed first');
}

$lookup = [
    't_id' => DB::table('tahsils')->orderBy('id')->value('id'),
    'e_id' => DB::table('estekhdams')->orderBy('id')->value('id'),
    's_id' => DB::table('semats')->orderBy('id')->value('id'),
    'r_id' => DB::table('radifs')->orderBy('id')->value('id'),
];

foreach ($lookup as $column => $value) {
    if ($value === null) {
        fixtureFail("lookup table for {$column} is empty; run migrate:fresh --seed first");
    }
}

$prefix = 'E2E-F2387-'.$suffix;

$createUnit = static function (string $name, bool $canReceive): int {
    return DB::table('units')->insertGetId([
        'name' => $name,
        'parent_id' => null,
        'region_id' => null,
        'unit_type_id' => null,
        'is_active' => true,
        'can_receive_tickets' => $canReceive,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
};

$createManager = static function (string $nCode, string $firstName, int $unitId) use ($password, $lookup): int {
    DB::table('persons')->insert([
        'n_code' => $nCode,
        'f_name' => $firstName,
        'l_name' => 'E2E',
        't_id' => $lookup['t_id'],
        'e_id' => $lookup['e_id'],
        's_id' => $lookup['s_id'],
        'r_id' => $lookup['r_id'],
        'u_id' => $unitId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $userId = DB::table('users')->insertGetId([
        'n_code' => $nCode,
        'password' => Hash::make($password),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('user_units')->insert([
        'user_id' => $userId,
        'unit_id' => $unitId,
        'role' => 'responsible',
        'is_primary' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $user = User::query()->whereKey($userId)->firstOrFail();
    $user->assignRole('unit_manager');

    return $userId;
};

$newNCode = static function (): string {
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $code = '9'.str_pad((string) random_int(0, 999_999_999), 9, '0', STR_PAD_LEFT);

        if (! DB::table('persons')->where('n_code', $code)->exists()
            && ! DB::table('users')->where('n_code', $code)->exists()) {
            return $code;
        }
    }

    fixtureFail('could not allocate a unique n_code');
};

try {
    $created = DB::transaction(function () use ($suffix, $prefix, $createUnit, $createManager, $newNCode): array {
        // Independent roots (parent_id null): neither user's descendant scope
        // can ever include the other's unit.
        $unitAId = $createUnit($prefix.'-A', true);
        $unitBId = $createUnit($prefix.'-B', false);
        $destUnitId = $createUnit($prefix.'-DEST', true);

        $userANCode = $newNCode();
        $userBNCode = $newNCode();

        $userAId = $createManager($userANCode, 'E2E-A', $unitAId);
        $userBId = $createManager($userBNCode, 'E2E-B', $unitBId);

        $unitA = DB::table('units')->where('id', $unitAId)->first();
        $unitB = DB::table('units')->where('id', $unitBId)->first();
        $destUnit = DB::table('units')->where('id', $destUnitId)->first();

        $createTicket = static function (
            string $label,
            int $unitId,
            int $actorId,
            string $status,
            array $extra = [],
        ) use ($prefix): Ticket {
            $code = $prefix.'-'.$label;
            $subject = 'تیکت E2E '.$label.' '.$prefix;

            $ticket = Ticket::create(array_merge([
                'ticket_code' => $code,
                'user_id' => $actorId,
                'unit_id' => $unitId,
                'subject' => $subject,
                'content' => 'محتوای تستی E2E برای انتقال وضعیت تیکت '.$prefix,
                'priority' => 'normal',
                'status' => $status,
                'current_assignee_id' => $actorId,
            ], $extra));

            $ticket->activities()->create([
                'user_id' => $actorId,
                'action' => 'created',
                'description' => 'تیکت ایجاد شد و به واحد '.DB::table('units')->where('id', $unitId)->value('name').' اختصاص یافت.',
                'to_unit_id' => $unitId,
                'is_internal' => false,
            ]);

            if ($status === 'accepted') {
                $ticket->activities()->create([
                    'user_id' => $actorId,
                    'action' => 'accepted',
                    'description' => 'تیکت توسط کارشناس تایید شد و مسئولیت آن پذیرفته شد.',
                    'to_unit_id' => $unitId,
                    'to_user_id' => $actorId,
                    'is_internal' => false,
                ]);
            }

            return $ticket;
        };

        $acceptTicket = $createTicket('ACCEPT', $unitAId, $userAId, 'created');
        $completeTicket = $createTicket('COMPLETE', $unitAId, $userAId, 'accepted', [
            'accepted_at' => now(),
        ]);
        $rejectTicket = $createTicket('REJECT', $unitAId, $userAId, 'created');
        $forwardTicket = $createTicket('FORWARD', $unitAId, $userAId, 'created');

        $attachmentTicket = $createTicket('ATTACH', $unitAId, $userAId, 'created');
        $inScopeMarker = 'F2387-'.$prefix.'-INSCOPE-ATTACHMENT-MARKER';
        $inScopeFileName = $prefix.'-inscope.pdf';
        $inScopePath = 'attachments/'.$inScopeFileName;
        Storage::disk('local')->put($inScopePath, $inScopeMarker);
        $inScopeAttachment = Attachment::query()->create([
            'ticket_id' => $attachmentTicket->id,
            'user_id' => $userAId,
            'activity_id' => null,
            'file_path' => $inScopePath,
            'file_name' => $inScopeFileName,
            'file_size' => strlen($inScopeMarker),
        ]);

        $unitBSubjectMarker = 'CLASSIFIED-SUBJECT-'.$suffix;
        $unitBContentMarker = 'CLASSIFIED-CONTENT-'.$suffix;
        $unitBTicket = $createTicket('UNIT-B', $unitBId, $userBId, 'created', [
            'subject' => $unitBSubjectMarker,
            'content' => $unitBContentMarker,
        ]);
        $unitBAttachmentMarker = 'CLASSIFIED-ATTACHMENT-'.$suffix;
        $unitBAttachmentName = $prefix.'-classified.pdf';
        $unitBAttachmentPath = 'attachments/'.$unitBAttachmentName;
        Storage::disk('local')->put($unitBAttachmentPath, $unitBAttachmentMarker);
        $unitBAttachment = Attachment::query()->create([
            'ticket_id' => $unitBTicket->id,
            'user_id' => $userBId,
            'activity_id' => null,
            'file_path' => $unitBAttachmentPath,
            'file_name' => $unitBAttachmentName,
            'file_size' => strlen($unitBAttachmentMarker),
        ]);

        $summary = static fn (Ticket $ticket): array => [
            'id' => (int) $ticket->id,
            'code' => (string) $ticket->ticket_code,
            'subject' => (string) $ticket->subject,
        ];

        return [
            'suffix' => $suffix,
            'users' => [
                'a' => ['id' => $userAId, 'nCode' => $userANCode],
                'b' => ['id' => $userBId, 'nCode' => $userBNCode],
            ],
            'units' => [
                'a' => ['id' => (int) $unitA->id, 'name' => (string) $unitA->name],
                'b' => ['id' => (int) $unitB->id, 'name' => (string) $unitB->name],
                'dest' => ['id' => (int) $destUnit->id, 'name' => (string) $destUnit->name],
            ],
            'tickets' => [
                'accept' => $summary($acceptTicket),
                'complete' => $summary($completeTicket),
                'reject' => $summary($rejectTicket),
                'forward' => $summary($forwardTicket),
                'attachment' => $summary($attachmentTicket) + [
                    'attachment' => [
                        'id' => (int) $inScopeAttachment->id,
                        'fileName' => $inScopeFileName,
                        'marker' => $inScopeMarker,
                    ],
                ],
                'unitB' => $summary($unitBTicket) + [
                    'subjectMarker' => $unitBSubjectMarker,
                    'contentMarker' => $unitBContentMarker,
                    'attachment' => [
                        'id' => (int) $unitBAttachment->id,
                        'fileName' => $unitBAttachmentName,
                        'marker' => $unitBAttachmentMarker,
                    ],
                ],
            ],
        ];
    });
} catch (Throwable $e) {
    fixtureFail($e->getMessage());
}

fixtureJson($created);
