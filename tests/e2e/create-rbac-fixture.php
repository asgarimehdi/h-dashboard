<?php

/**
 * Test-only fixture for #2388 — role revocation E2E.
 *
 * Usage:
 *   php tests/e2e/create-rbac-fixture.php create <password>
 *   php tests/e2e/create-rbac-fixture.php inspect <role_name>
 *
 * `create` builds an isolated unit/person/user attached to a fresh role that
 * holds only `calendar`. The E2E spec grants `manage_hardware` through the
 * real /roles UI and then revokes it; removing the only permission would hit
 * the form's `permissions required` rule, so `calendar` keeps the role valid.
 *
 * Output is JSON only (no logging).
 */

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
    $roleName = $argv[2] ?? null;
    if (! $roleName) {
        fwrite(STDERR, "Usage: php create-rbac-fixture.php inspect <role_name>\n");
        exit(1);
    }

    $role = Role::findByName($roleName, 'web');
    echo json_encode([
        'role' => $role->name,
        'label' => $role->label,
        'permissions' => $role->permissions()->pluck('name')->sort()->values()->all(),
    ], JSON_UNESCAPED_UNICODE), PHP_EOL;
    exit(0);
}

if ($command !== 'create') {
    fwrite(STDERR, "Usage: php create-rbac-fixture.php create <password> | inspect <role_name>\n");
    exit(1);
}

$password = $argv[2] ?? null;
if (! $password) {
    fwrite(STDERR, "Usage: php create-rbac-fixture.php create <password>\n");
    exit(1);
}

app()[PermissionRegistrar::class]->forgetCachedPermissions();

$calendar = Permission::firstOrCreate(['name' => 'calendar'], ['label' => 'تقویم کارها']);
$manageHardware = Permission::firstOrCreate(['name' => 'manage_hardware'], ['label' => 'شناسنامه سخت افزار']);
if (! $calendar instanceof Permission || ! $manageHardware instanceof Permission) {
    fwrite(STDERR, "Required permissions are missing\n");
    exit(1);
}

// Unique alphanumeric suffix (role names allow alpha_num:ascii only).
$prefix = null;
do {
    $candidate = 'rvk'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
    $prefix = $candidate;
} while (Role::where('name', $prefix)->orWhere('label', 'نقش تست '.$prefix)->exists());

$role = Role::create(['name' => $prefix, 'label' => 'نقش تست '.$prefix, 'guard_name' => 'web']);
$role->syncPermissions([$calendar->name]);

$adminRole = Role::findByName('admin', 'web');

$tId = DB::table('tahsils')->value('id');
$eId = DB::table('estekhdams')->value('id');
$sId = DB::table('semats')->value('id');
$rId = DB::table('radifs')->value('id');

$makeUser = function (string $tag, Role $assignedRole) use ($password, $tId, $eId, $sId, $rId): array {
    do {
        $nCode = '9'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
    } while (Person::where('n_code', $nCode)->exists());

    $unit = Unit::create(['name' => 'E2E-'.$tag.'-'.$nCode]);
    $person = Person::create([
        'n_code' => $nCode,
        'f_name' => 'E2E',
        'l_name' => $tag,
        'u_id' => $unit->id,
        't_id' => $tId,
        'e_id' => $eId,
        's_id' => $sId,
        'r_id' => $rId,
    ]);

    DB::table('users')->insert([
        'n_code' => $nCode,
        'password' => Hash::make($password),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $user = User::where('n_code', $nCode)->firstOrFail();

    DB::table('user_units')->insert([
        'user_id' => $user->id,
        'unit_id' => $unit->id,
        'role' => 'staff',
        'is_primary' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $user->assignRole($assignedRole);

    return ['user' => $user, 'unit' => $unit, 'person' => $person, 'nCode' => $nCode];
};

$admin = $makeUser('ADMIN', $adminRole);
$target = $makeUser('TARGET', $role);

echo json_encode([
    'roleName' => $role->name,
    'roleLabel' => $role->label,
    'roleId' => $role->id,
    'adminNCode' => $admin['nCode'],
    'adminUserId' => $admin['user']->id,
    'adminUnitId' => $admin['unit']->id,
    'nCode' => $target['nCode'],
    'userId' => $target['user']->id,
    'unitId' => $target['unit']->id,
    'personId' => $target['person']->id,
], JSON_UNESCAPED_UNICODE), PHP_EOL;
