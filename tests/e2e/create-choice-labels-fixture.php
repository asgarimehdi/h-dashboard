<?php

/**
 * Test-only fixture for #2408 — selected role/permission label E2E.
 *
 * Usage:
 *   php tests/e2e/create-choice-labels-fixture.php create <password>
 *   php tests/e2e/create-choice-labels-fixture.php inspect <role_name>
 *
 * `create` builds isolated permissions, a role holding alpha+beta, a target
 * user holding that role plus a direct gamma permission, and an admin account
 * with the admin role. `inspect` returns the role's persisted permissions.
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
        fwrite(STDERR, "Usage: php create-choice-labels-fixture.php inspect <role_name>\n");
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
    fwrite(STDERR, "Usage: php create-choice-labels-fixture.php create <password> | inspect <role_name>\n");
    exit(1);
}

$password = $argv[2] ?? null;
if (! $password) {
    fwrite(STDERR, "Usage: php create-choice-labels-fixture.php create <password>\n");
    exit(1);
}

app()[PermissionRegistrar::class]->forgetCachedPermissions();

$suffix = str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);

$alpha = Permission::firstOrCreate(
    ['name' => 'lblperm_a_'.$suffix],
    ['label' => 'دسترسی آلفا '.$suffix]
);
$beta = Permission::firstOrCreate(
    ['name' => 'lblperm_b_'.$suffix],
    ['label' => 'دسترسی بتا '.$suffix]
);
$gamma = Permission::firstOrCreate(
    ['name' => 'lblperm_c_'.$suffix],
    ['label' => 'دسترسی گاما '.$suffix]
);

$role = Role::create([
    'name' => 'lblrole'.$suffix,
    'label' => 'نقش برچسب '.$suffix,
    'guard_name' => 'web',
]);
$role->syncPermissions([$alpha->name, $beta->name]);

$adminRole = Role::findByName('admin', 'web');

$tId = DB::table('tahsils')->value('id');
$eId = DB::table('estekhdams')->value('id');
$sId = DB::table('semats')->value('id');
$rId = DB::table('radifs')->value('id');

$makeUser = function (string $tag, Role $assignedRole, ?Unit $unit = null) use ($password, $tId, $eId, $sId, $rId): array {
    do {
        $nCode = '9'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
    } while (Person::where('n_code', $nCode)->exists());

    $unit ??= Unit::create(['name' => 'E2E-'.$tag.'-'.$nCode]);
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
// #849 scopes /users to the actor's accessible units. Put the target in the
// admin's unit so the freshly seeded single-unit admin can list it; giving the
// admin a second membership would instead bounce login to /select-context.
$target = $makeUser('TARGET', $role, $admin['unit']);
$target['user']->givePermissionTo($gamma->name);

echo json_encode([
    'roleName' => $role->name,
    'roleLabel' => $role->label,
    'roleId' => $role->id,
    'adminNCode' => $admin['nCode'],
    'nCode' => $target['nCode'],
    'userId' => $target['user']->id,
    'alpha' => ['name' => $alpha->name, 'label' => $alpha->label],
    'beta' => ['name' => $beta->name, 'label' => $beta->label],
    'gamma' => ['name' => $gamma->name, 'label' => $gamma->label],
], JSON_UNESCAPED_UNICODE), PHP_EOL;
