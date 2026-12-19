<?php

/**
 * Isolated multi-unit E2E fixture for issue #2386.
 *
 * Creates a deterministic, uniquely-named slice of the organization graph
 * (two siblings + an unrelated unit, each with a child and a hardware row)
 * plus one user:
 *   - mode `multi`:      member of units A and B (2 memberships)
 *   - mode `memberless`: no `user_units` rows, but its HR person still points
 *                        at unit A (so the HR `u_id` cannot be mistaken for a
 *                        scope grant)
 *
 * Every created row carries the caller-supplied token so concurrent specs
 * never touch shared fixture data. `revoke` removes one membership row and
 * `delete` cleans up everything this script created.
 *
 * Usage (output is one `FIXTURE_JSON:{...}` line on stdout):
 *   php tests/e2e/context-fixture.php create <multi|memberless> <token> <password>
 *   php tests/e2e/context-fixture.php revoke <userId> <unitId>
 *   php tests/e2e/context-fixture.php delete <token> <nCode>
 */

use App\Models\Hardware;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

require __DIR__.'/../../vendor/autoload.php';
$app = require_once __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function fixtureOut(array $payload): void
{
    echo 'FIXTURE_JSON:'.json_encode($payload, JSON_UNESCAPED_UNICODE).PHP_EOL;
}

function fixtureFail(string $message): void
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}

function fixtureNCode(): string
{
    do {
        $nCode = '8'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
    } while (Person::where('n_code', $nCode)->exists()
        || User::withTrashed()->where('n_code', $nCode)->exists()
        || Hardware::where('n_code', $nCode)->exists());

    return $nCode;
}

$action = $argv[1] ?? null;

if ($action === 'create') {
    $mode = $argv[2] ?? '';
    $token = $argv[3] ?? '';
    $password = $argv[4] ?? '';

    if (! in_array($mode, ['multi', 'memberless'], true)) {
        fixtureFail('Mode must be multi or memberless');
    }
    if (! preg_match('/^[A-Za-z0-9-]{1,60}$/', $token)) {
        fixtureFail('Token must be 1-60 alphanumeric/dash characters');
    }
    if ($password === '') {
        fixtureFail('Password is required');
    }

    DB::beginTransaction();
    try {
        $unitName = static fn (string $suffix): string => "CTX-{$token}-{$suffix}";
        $createUnit = static fn (string $suffix, ?int $parentId = null): Unit => Unit::create([
            'name' => $unitName($suffix),
            'parent_id' => $parentId,
            'is_active' => true,
        ]);

        $unitA = $createUnit('A');
        $unitB = $createUnit('B');
        $unitC = $createUnit('C');

        $childA = $createUnit('A-CHILD', $unitA->id);
        $childB = $createUnit('B-CHILD', $unitB->id);
        $childC = $createUnit('C-CHILD', $unitC->id);

        $makeHardware = static function (Unit $unit, string $suffix) use ($token): string {
            $ownerCode = fixtureNCode();
            Person::create([
                'n_code' => $ownerCode,
                'f_name' => 'E2E',
                'l_name' => "Owner-{$suffix}",
                'u_id' => $unit->id,
                's_id' => 1,
                't_id' => 1,
                'e_id' => 1,
                'r_id' => 1,
            ]);

            $pcName = "CTX-{$token}-PC-{$suffix}";
            Hardware::create([
                'n_code' => $ownerCode,
                'pc_name' => $pcName,
                'type' => 'desktop',
                'os' => 'Windows 11',
                'shutdown' => false,
                'mark' => false,
            ]);

            return $pcName;
        };

        $pcA = $makeHardware($childA, 'A');
        $pcB = $makeHardware($childB, 'B');
        $pcC = $makeHardware($childC, 'C');

        $nCode = fixtureNCode();
        Person::create([
            'n_code' => $nCode,
            'f_name' => 'E2E',
            'l_name' => 'Context',
            'u_id' => $unitA->id,
            's_id' => 1,
            't_id' => 1,
            'e_id' => 1,
            'r_id' => 1,
        ]);

        $user = User::create([
            'n_code' => $nCode,
            'password' => Hash::make($password),
        ]);

        $role = Role::findByName('admin', 'web');
        $user->assignRole($role);

        if ($mode === 'multi') {
            $user->setPrimaryUnit($unitA);
            $user->units()->attach($unitB->id, ['role' => 'staff', 'is_primary' => false]);
        }

        DB::commit();

        fixtureOut([
            'mode' => $mode,
            'token' => $token,
            'nCode' => $nCode,
            'userId' => $user->id,
            'units' => [
                'a' => ['id' => $unitA->id, 'name' => $unitA->name],
                'b' => ['id' => $unitB->id, 'name' => $unitB->name],
                'c' => ['id' => $unitC->id, 'name' => $unitC->name],
            ],
            'children' => [
                'a' => ['id' => $childA->id, 'name' => $childA->name],
                'b' => ['id' => $childB->id, 'name' => $childB->name],
                'c' => ['id' => $childC->id, 'name' => $childC->name],
            ],
            'hardware' => [
                'a' => $pcA,
                'b' => $pcB,
                'c' => $pcC,
            ],
        ]);
    } catch (Throwable $e) {
        DB::rollBack();
        fixtureFail('Create failed: '.$e->getMessage());
    }

    exit(0);
}

if ($action === 'revoke') {
    $userId = (int) ($argv[2] ?? 0);
    $unitId = (int) ($argv[3] ?? 0);
    if ($userId <= 0 || $unitId <= 0) {
        fixtureFail('Usage: revoke <userId> <unitId>');
    }

    $removed = DB::table('user_units')
        ->where('user_id', $userId)
        ->where('unit_id', $unitId)
        ->delete();

    fixtureOut(['removed' => $removed]);
    exit(0);
}

if ($action === 'delete') {
    $token = $argv[2] ?? '';
    $nCode = $argv[3] ?? '';
    if (! preg_match('/^[A-Za-z0-9-]{1,60}$/', $token) || $nCode === '') {
        fixtureFail('Usage: delete <token> <nCode>');
    }

    DB::beginTransaction();
    try {
        $units = Unit::query()->where('name', 'like', "CTX-{$token}-%")->get();
        $unitIds = $units->pluck('id')->all();

        $persons = Person::query()
            ->where('n_code', $nCode)
            ->when($unitIds !== [], fn ($query) => $query->orWhereIn('u_id', $unitIds))
            ->get();
        $personCodes = $persons->pluck('n_code')->all();

        Hardware::query()
            ->where('pc_name', 'like', "CTX-{$token}-PC-%")
            ->when($personCodes !== [], fn ($query) => $query->orWhereIn('n_code', $personCodes))
            ->get()
            ->each(fn (Hardware $hardware) => $hardware->delete());

        $user = User::withTrashed()->where('n_code', $nCode)->first();
        if ($user) {
            DB::table('user_units')->where('user_id', $user->id)->delete();
            DB::table('model_has_roles')
                ->where('model_id', $user->id)
                ->where('model_type', $user->getMorphClass())
                ->delete();
            DB::table('model_has_permissions')
                ->where('model_id', $user->id)
                ->where('model_type', $user->getMorphClass())
                ->delete();
            $user->forceDelete();
        }

        if ($personCodes !== []) {
            Person::query()->whereIn('n_code', $personCodes)->delete();
        }

        if ($unitIds !== []) {
            Unit::query()->whereIn('id', $unitIds)->whereNotNull('parent_id')->delete();
            Unit::query()->whereIn('id', $unitIds)->delete();
        }

        DB::commit();
        fixtureOut(['deleted' => true]);
    } catch (Throwable $e) {
        DB::rollBack();
        fixtureFail('Delete failed: '.$e->getMessage());
    }

    exit(0);
}

fixtureFail('Unknown action');
