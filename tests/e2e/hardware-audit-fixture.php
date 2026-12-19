<?php

/**
 * Test-only fixture for #2388 — hardware audit rollback/restore and
 * cross-unit isolation E2E.
 *
 * Usage:
 *   php tests/e2e/hardware-audit-fixture.php create <password>
 *   php tests/e2e/hardware-audit-fixture.php inspect <hardware_id_or_pc_name>
 *
 * `create` builds a scoped user (unit A, `manage_hardware`) plus another unit
 * (B) that owns:
 *   - a live hardware row with an `updated` audit on `cpu`
 *   - a deleted hardware row with a `created` audit
 * Nothing here depends on seeded ids or execution order.
 *
 * `inspect` returns the hardware row (or null) and every audit row in id order
 * so the spec can assert the exact restored value and rollback audit entry.
 *
 * Output is JSON only (no logging).
 */

use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

require __DIR__.'/../../vendor/autoload.php';
$app = require_once __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$command = $argv[1] ?? null;

if ($command === 'inspect') {
    $key = $argv[2] ?? null;
    if ($key === null || $key === '') {
        fwrite(STDERR, "Usage: php hardware-audit-fixture.php inspect <hardware_id_or_pc_name>\n");
        exit(1);
    }

    $hardware = null;
    $hardwareId = null;

    if (ctype_digit($key)) {
        $hardwareId = (int) $key;
        $hardware = Hardware::find($hardwareId);
    } else {
        $hardware = Hardware::where('pc_name', $key)->first();
        $hardwareId = $hardware?->id;
    }

    $audits = $hardwareId !== null
        ? HardwareAudit::where('hardware_id', $hardwareId)->orderBy('id')->get()
        : collect();

    echo json_encode([
        'hardware' => $hardware ? [
            'id' => $hardware->id,
            'n_code' => $hardware->n_code,
            'pc_name' => $hardware->pc_name,
            'type' => $hardware->type,
            'cpu' => $hardware->cpu,
            'os' => $hardware->os,
        ] : null,
        'audits' => $audits->map(fn (HardwareAudit $audit): array => [
            'id' => $audit->id,
            'hardware_id' => $audit->hardware_id,
            'user_id' => $audit->user_id,
            'action' => $audit->action,
            'changes' => $audit->changes,
            'source' => $audit->source,
        ])->all(),
    ], JSON_UNESCAPED_UNICODE), PHP_EOL;
    exit(0);
}

if ($command !== 'create') {
    fwrite(STDERR, "Usage: php hardware-audit-fixture.php create <password> | inspect <key>\n");
    exit(1);
}

$password = $argv[2] ?? null;
if (! $password) {
    fwrite(STDERR, "Usage: php hardware-audit-fixture.php create <password>\n");
    exit(1);
}

app()[PermissionRegistrar::class]->forgetCachedPermissions();

$manageHardware = Permission::firstOrCreate(['name' => 'manage_hardware'], ['label' => 'شناسنامه سخت افزار']);
if (! $manageHardware instanceof Permission) {
    fwrite(STDERR, "manage_hardware permission is missing\n");
    exit(1);
}

do {
    $prefix = 'hwe2e'.str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
} while (Role::where('name', $prefix)->exists());

$role = Role::create(['name' => $prefix, 'label' => 'نقش سخت افزار '.$prefix, 'guard_name' => 'web']);
$role->syncPermissions([$manageHardware->name]);

$tId = DB::table('tahsils')->value('id');
$eId = DB::table('estekhdams')->value('id');
$sId = DB::table('semats')->value('id');
$rId = DB::table('radifs')->value('id');

$newNCode = function (): string {
    do {
        $nCode = '9'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
    } while (Person::where('n_code', $nCode)->exists());

    return $nCode;
};

// Unit A + scoped user (the actor the spec logs in as).
$unitA = Unit::create(['name' => 'E2E-HW-A-'.$prefix]);
$nCodeA = $newNCode();
Person::create([
    'n_code' => $nCodeA,
    'f_name' => 'E2E',
    'l_name' => 'Scoped',
    'u_id' => $unitA->id,
    't_id' => $tId,
    'e_id' => $eId,
    's_id' => $sId,
    'r_id' => $rId,
]);

DB::table('users')->insert([
    'n_code' => $nCodeA,
    'password' => Hash::make($password),
    'created_at' => now(),
    'updated_at' => now(),
]);
$userA = User::where('n_code', $nCodeA)->firstOrFail();

DB::table('user_units')->insert([
    'user_id' => $userA->id,
    'unit_id' => $unitA->id,
    'role' => 'staff',
    'is_primary' => true,
    'created_at' => now(),
    'updated_at' => now(),
]);
$userA->assignRole($role);

// Unit B (out of scope for userA) with its own scoped user and an updated live
// row plus a deleted row.
$unitB = Unit::create(['name' => 'E2E-HW-B-'.$prefix]);
$nCodeB = $newNCode();
Person::create([
    'n_code' => $nCodeB,
    'f_name' => 'E2E',
    'l_name' => 'Foreign',
    'u_id' => $unitB->id,
    't_id' => $tId,
    'e_id' => $eId,
    's_id' => $sId,
    'r_id' => $rId,
]);

DB::table('users')->insert([
    'n_code' => $nCodeB,
    'password' => Hash::make($password),
    'created_at' => now(),
    'updated_at' => now(),
]);
$userB = User::where('n_code', $nCodeB)->firstOrFail();

DB::table('user_units')->insert([
    'user_id' => $userB->id,
    'unit_id' => $unitB->id,
    'role' => 'staff',
    'is_primary' => true,
    'created_at' => now(),
    'updated_at' => now(),
]);
$userB->assignRole($role);

$livePcName = 'E2E-ISOB-LIVE-'.$prefix;
$live = Hardware::create([
    'n_code' => $nCodeB,
    'pc_name' => $livePcName,
    'type' => 'pc',
    'mac' => 'iso-b-live-'.$prefix,
    'cpu' => 'B-ORIG',
    'shutdown' => false,
    'mark' => false,
]);
$live->update(['cpu' => 'B-CHANGED']);
$updatedAudit = HardwareAudit::where('hardware_id', $live->id)
    ->where('action', 'updated')
    ->orderByDesc('id')
    ->firstOrFail();

$deletedPcName = 'E2E-ISOB-DEL-'.$prefix;
$deleted = Hardware::create([
    'n_code' => $nCodeB,
    'pc_name' => $deletedPcName,
    'type' => 'pc',
    'mac' => 'iso-b-del-'.$prefix,
    'cpu' => 'B-DEL',
    'shutdown' => false,
    'mark' => false,
]);
$deletedCreatedAudit = HardwareAudit::where('hardware_id', $deleted->id)
    ->where('action', 'created')
    ->orderByDesc('id')
    ->firstOrFail();
$deletedId = $deleted->id;
$deleted->delete();

echo json_encode([
    'nCode' => $nCodeA,
    'userId' => $userA->id,
    'unitId' => $unitA->id,
    'nCodeB' => $nCodeB,
    'userIdB' => $userB->id,
    'unitIdB' => $unitB->id,
    'roleName' => $role->name,
    'outOfScope' => [
        'unitId' => $unitB->id,
        'personNCode' => $nCodeB,
        'liveHardwareId' => $live->id,
        'livePcName' => $livePcName,
        'updatedAuditId' => $updatedAudit->id,
        'deletedHardwareId' => $deletedId,
        'deletedPcName' => $deletedPcName,
        'deletedCreatedAuditId' => $deletedCreatedAudit->id,
    ],
], JSON_UNESCAPED_UNICODE), PHP_EOL;
