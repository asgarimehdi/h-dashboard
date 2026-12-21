<?php

use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Services\AccessService;
use App\Support\RoleGuard;
use App\Traits\ClampsPageSize;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;
use Mary\Traits\Toast;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Component
{
    // FQCN keeps the anonymous class on the line the PHPStan baseline pins.
    use \App\Traits\ConfirmsPassword;
    use ClampsPageSize;
    use Toast;
    use WithPagination;

    /**
     * Issue #2288 (#2265 audit, finding 1): `mount()` alone is not enough —
     * it does not run on `/livewire/update`. `boot()` re-authorizes on mount
     * AND hydrate, before every public method and render.
     */
    public function boot(): void
    {
        $this->authorize('manage_users');
    }

    public array $expanded = [];

    public string $search = '';

    public string $filterStatus = 'active';

    public bool $formOpen = false;

    public bool $unitModal = false;

    public int $perPage = 20;

    public array $sortBy = ['column' => 'n_code', 'direction' => 'asc'];

    public bool $showHelpModal = false;

    public $n_code;

    public $password;

    public $person_search = '';

    public $editing_user_id = null;

    public array $allRoles = [];

    public array $role_ids = [];

    public array $allPermissions = [];

    public array $user_permissions = [];

    public array $unit_ids = [];

    public function mount(): void
    {
        $this->authorize('manage_users');

        $this->allRoles = Role::all(['id', 'name', 'label'])->toArray();
        $this->allPermissions = Permission::all(['id', 'name', 'label'])->toArray();

        // Issue #849: the unit picker's WRITE-target rows moved to the
        // `allUnits` / `allUnitsTree` computed properties below — they are
        // render-time data, not snapshot state (#1040). Their scoping contract
        // is unchanged: only units inside the actor's reachable set, and the
        // whereIn is unconditional — an empty scope renders an empty picker
        // (0 = 1), never the whole organization (AGENTS.md fail-closed rule).
    }

    public function clear(): void
    {
        $this->reset(['search', 'filterStatus']);
        $this->filterStatus = 'active';
        $this->resetPage();
        $this->success('فیلترها پاک شدند.', position: 'toast-bottom');
    }

    /**
     * A filter change starts a new result set (issue #1024's contract).
     */
    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'filterStatus'], true)) {
            $this->resetPage();
        }
    }

    /**
     * The scoped unit rows both picker computeds below build from (#1992).
     *
     * View data: it only changes when a Unit/UnitType is written, so it lives
     * in the versioned `unit_hierarchy` cache (the #1715 pattern) and is not
     * re-hydrated on every round-trip. `unit_type_id` must stay in the SELECT:
     * `unitType()` is a belongsTo on that FK, so dropping it nulls the relation
     * for every row (kargozini/person.blade.php:400-403).
     *
     * @var list<array{id: int, name: string, parent_id: int|null, unit_type_name: string|null}>|null
     */
    private ?array $scopedUnitsCache = null;

    /**
     * @return list<array{id: int, name: string, parent_id: int|null, unit_type_name: string|null}>
     */
    private function scopedAccessibleUnits(): array
    {
        if ($this->scopedUnitsCache !== null) {
            return $this->scopedUnitsCache;
        }

        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        /** @var list<array{id: int, name: string, parent_id: int|null, unit_type_name: string|null}> $rows */
        $rows = app(\App\Services\CacheInvalidationServiceInterface::class)->remember(
            'unit_hierarchy',
            \App\Support\ScopeCacheKey::hash($accessibleIds),
            fn (): array => Unit::query()
                ->select(['id', 'name', 'parent_id', 'unit_type_id'])
                ->with('unitType:id,name')
                // #849: this picker is the WRITE target list, so it may only
                // offer units inside the actor's reachable set. The whereIn is
                // unconditional — an empty scope renders an empty picker (0 = 1),
                // never the whole organization (AGENTS.md fail-closed rule).
                ->whereIn('id', $accessibleIds)
                ->where('is_active', true)
                ->orderBy('name')
                ->get()
                ->map(fn (Unit $unit): array => [
                    'id' => (int) $unit->id,
                    'name' => (string) $unit->name,
                    'parent_id' => $unit->parent_id === null ? null : (int) $unit->parent_id,
                    'unit_type_name' => $unit->unitType?->name,
                ])
                ->all(),
            60,
            ['view' => 'users.index.unit-picker', 'active_only' => true],
        );

        return $this->scopedUnitsCache = $rows;
    }

    /**
     * #1040: the flat options the unit picker's chips read — compute key
     * `['id', 'name']`, shape unchanged from the former public array.
     *
     * @return array<int, array{id: int, name: string}>
     */
    #[\Livewire\Attributes\Computed]
    public function allUnits(): array
    {
        $out = [];

        foreach ($this->scopedAccessibleUnits() as $row) {
            $out[] = ['id' => $row['id'], 'name' => $row['name']];
        }

        return $out;
    }

    /**
     * #1040: the tree rows the unit-tree-picker modal reads — keys
     * `['id', 'name', 'parent_id', 'unit_type_name']`, shape unchanged from
     * the former public array. As a computed this never enters the
     * snapshot, so the org tree stops travelling with every roundtrip.
     *
     * @return array<int, array{id: int, name: string, parent_id: int|null, unit_type_name: string|null}>
     */
    #[\Livewire\Attributes\Computed]
    public function allUnitsTree(): array
    {
        return $this->scopedAccessibleUnits();
    }

    /**
     * The acting user, typed as the Eloquent model so static analysis can
     * resolve the permission and role checks below.
     */
    private function actor(): User
    {
        $actor = \Illuminate\Support\Facades\Auth::user();

        if (! $actor instanceof User) {
            abort(403);
        }

        return $actor;
    }

    /**
     * The acting user's id, resolved through the typed actor() so static
     * analysis does not flag it on the auth factory contract.
     */
    private function actorId(): int
    {
        return $this->actor()->id;
    }

    /**
     * Issue #849: EVERY unit id handed to a mutation must sit inside the
     * actor's reachable set. `accessibleUnitIds()` is legitimately `[]`, and
     * `[]` means "in scope of nothing", never "unrestricted" (AGENTS.md) —
     * a plain `in_array` against it therefore fails closed and there is no
     * `when($ids, …)` / `! empty($ids)` guard anywhere in this file.
     *
     * @param  array<int|string>  $unitIds
     */
    private function assertUnitIdsInScope(array $unitIds): void
    {
        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        foreach ($unitIds as $unitId) {
            if (! in_array((int) $unitId, $accessibleIds, true)) {
                abort(403, 'شما مجاز به دسترسی به این واحد سازمانی نیستید.');
            }
        }
    }

    /**
     * Issue #1028/#849: binding an account to a person changes what that
     * account can reach, so the `n_code` rule only accepts a person whose
     * unit lies inside the actor's accessible scope. Scope comes from
     * `user_units` alone — a person's HR `u_id` is never a grant (#1830) —
     * so binding to a foreign-unit person cannot hand over their subtree.
     *
     * The `whereIn('u_id', …)` fails closed when the scope is `[]` (compiles
     * to `0 = 1` — in scope of nothing, AGENTS.md). `persons.u_id` is
     * nullable since migration `2026_09_03_002219`, but that is no escape
     * hatch either: a NULL `u_id` matches no `IN` list in SQL, so a person
     * with no unit is refused too (fail-closed by `IN` semantics, not by
     * NOT NULL).
     *
     * Pattern reference: `hardware/index.blade.php` (HardwareImport-bound
     * form) applies the same exists+scope shape on persons.
     */
    private function personNCodeExistsRule(): \Illuminate\Validation\Rules\Exists
    {
        return \Illuminate\Validation\Rule::exists('persons', 'n_code')->where(
            fn ($q) => $q->whereIn('u_id', app(AccessService::class)->accessibleUnitIds())
        );
    }

    /**
     * Issue #849: a target user is reachable only when its linked person's
     * unit OR one of its `user_units` rows falls inside the actor's scope.
     * The disjunction matters — `whereHas('person', …)` alone would hide
     * accounts with no linked person (admin accounts), which is exactly why
     * `users()` filters on the same two branches.
     *
     * `edit()` uses this so foreign state never lands in the public Livewire
     * properties; the mutating methods re-check it themselves, because
     * `editing_user_id` is public, client-settable state and a check inside
     * `edit()` alone is bypassable.
     */
    private function assertUserInScope(User $user): void
    {
        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        $personUnitId = $user->person?->u_id;
        $inScope = $personUnitId !== null && in_array((int) $personUnitId, $accessibleIds, true);

        if (! $inScope) {
            $inScope = $user->units()->pluck('units.id')
                ->contains(fn ($unitId): bool => in_array((int) $unitId, $accessibleIds, true));
        }

        if (! $inScope) {
            abort(403, 'این کاربر خارج از محدوده واحد سازمانی شماست.');
        }
    }

    public function delete(User $user): void
    {
        $this->authorize('manage_users');

        if ($user->id === $this->actorId()) {
            abort(403, 'شما نمی‌توانید خودتان را غیرفعال کنید.');
        }

        // Issue #849: deactivating a user of another unit is cross-unit.
        // Checked before the admin guard so scope and role stay independent.
        $this->assertUserInScope($user);

        if ($user->hasRole('admin') && ! $this->actor()->hasRole('admin')) {
            abort(403, 'تنها مدیران می‌توانند کاربران مدیر را غیرفعال کنند.');
        }

        // Issue #1663: the count and the write are one transaction, and the
        // count takes FOR UPDATE — otherwise two admins deactivating each
        // other could both see a survivor. The guard is unreachable through
        // today's UI (an admin cannot delete themselves, :251, and only an
        // admin may deactivate an admin, :259) — it keeps the invariant at the
        // write boundary if either check is ever relaxed.
        //
        // Issue #2252: lock the target AND every live admin in one
        // `users.id`-ordered set before the guard or any write. The old
        // other-admins lock here ran before the target write while
        // `updateUser()` locked the target before the admins, so a concurrent
        // edit/deactivation could deadlock (40P01). The guard counts the
        // locked snapshot, and the writes below go through the locked row.
        \Illuminate\Support\Facades\DB::transaction(function () use ($user): void {
            $locked = RoleGuard::lockAdminSurvivorSet($user);
            $lockedUser = $locked->first(
                static fn (User $lockedRow): bool => $lockedRow->is($user)
            ) ?? $user;

            RoleGuard::assertAdminUserSurvives($lockedUser, null, $locked);

            // Issue #2213: deactivation must also end the account's web
            // session. The epoch bump kills the current session on its next
            // request and the cleared remember token stops the recaller
            // cookie from minting a fresh one — both are needed, and both are
            // written BEFORE the soft delete: `runSoftDelete()` stamps
            // `deleted_at` on this instance, so a later save() would be
            // scoped out and silently match zero rows.
            $lockedUser->forceFill([
                'session_epoch' => (int) $lockedUser->session_epoch + 1,
                'remember_token' => null,
            ])->save();

            $lockedUser->delete();

            // Issue #2210: deactivation is the strongest account action an
            // admin can take, so it must kill every API session — exactly like
            // an admin password reset (#1030). Without this, `restore()`
            // silently re-arms every token minted before deactivation. It is
            // inside the same transaction as the soft delete, so a rolled-back
            // deactivation (#1663) never strands a half-revoked account.
            // #2252: the token DELETE runs after the `users` row lock above,
            // so refresh's `users → tokens` order serialises against it.
            $lockedUser->tokens()->delete();
        });
        $this->warning("$user->name غیرفعال شد", 'غیرفعال شد!', position: 'toast-bottom');
    }

    public function restore($userId): void
    {
        $this->authorize('manage_users');
        $user = User::withTrashed()->findOrFail($userId);

        if ($user->id === $this->actorId()) {
            $this->error('شما نمی‌توانید خودتان را فعال کنید.', position: 'toast-bottom');

            return;
        }

        // Issue #849: re-activating a user of another unit is cross-unit.
        $this->assertUserInScope($user);

        if ($user->hasRole('admin') && ! $this->actor()->hasRole('admin')) {
            abort(403, 'تنها مدیران می‌توانند کاربران مدیر را فعال کنند.');
        }

        // Issue #2252: restore is the last line of defence for a token minted
        // by a path that raced deactivation. Lock the target row first
        // (`users → tokens`), drop any surviving token, then restore — a
        // re-activated account never inherits an API session, even one that
        // slipped past `delete()`'s token cleanup.
        \Illuminate\Support\Facades\DB::transaction(function () use ($userId): void {
            $lockedUser = User::withTrashed()->lockForUpdate()->findOrFail($userId);
            $lockedUser->tokens()->delete();
            $lockedUser->restore();
        });

        $this->success("$user->name فعال شد", 'کاربر برگشت!', position: 'toast-bottom');
    }

    public function resetForm(): void
    {
        $this->resetValidation();
        $this->reset(['n_code', 'password', 'person_search', 'editing_user_id', 'role_ids', 'user_permissions', 'unit_ids', 'formOpen', 'unitModal']);
    }

    public function openFormForCreate(): void
    {
        $this->authorize('manage_users');
        $this->resetForm();
        $this->formOpen = true;
    }

    public function edit($userId): void
    {
        $this->authorize('manage_users');
        $this->resetValidation();
        $user = User::withTrashed()->findOrFail($userId);

        // Issue #849: `edit()` fills PUBLIC Livewire state (unit_ids,
        // user_permissions, n_code), so a foreign target is a read leak even
        // before any write. Mutations re-check regardless — see
        // assertUserInScope() and the direct `editing_user_id` path.
        $this->assertUserInScope($user);

        $this->editing_user_id = $user->id;
        $this->n_code = $user->n_code;
        $person = Person::where('n_code', $user->n_code)->first();
        $this->person_search = $person ? "{$person->f_name} {$person->l_name} ({$person->n_code})" : '';
        $this->password = null;
        $this->role_ids = $user->roles->pluck('id')->toArray();
        $this->user_permissions = $user->getDirectPermissions()->pluck('name')->map(fn ($n) => (string) $n)->toArray();
        $this->unit_ids = $user->units()->pluck('units.id')->map(fn ($id) => (int) $id)->toArray();
        $this->formOpen = true;
        $this->unitModal = false;
    }

    public function selectPerson($n_code): void
    {
        $person = Person::where('n_code', $n_code)->first();

        // Issue #849: `n_code` is the account key, and this method resolves
        // an arbitrary one from client state — the dropdown is already
        // scoped by getFilteredPersonsProperty(), so a direct call that lands
        // outside the actor's units is an out-of-scope read, not a lookup.
        if ($person && ! in_array((int) $person->u_id, app(AccessService::class)->accessibleUnitIds(), true)) {
            abort(403, 'این پرسنل خارج از محدوده واحد سازمانی شماست.');
        }

        $this->n_code = $n_code;
        if ($person) {
            $this->person_search = "{$person->f_name} {$person->l_name} ({$person->n_code})";
        }
    }

    public function createUser(): void
    {
        $this->authorize('manage_users');

        // Issue #849: every submitted unit must be inside the actor's own
        // scope — before validation, so the guard is the first thing an
        // out-of-scope write meets.
        $this->assertUnitIdsInScope($this->unit_ids);

        if (! empty($this->role_ids) || ! empty($this->user_permissions)) {
            $this->authorize('manage_roles');

            // Issue #1607: `manage_roles` is a delegation, not a blank cheque —
            // nothing above the actor's own ceiling may be ADDED. A brand-new
            // account has no current set, so every submitted privilege is new.
            RoleGuard::assertCanAssign($this->actor(), null, $this->role_ids, $this->user_permissions);
        }

        $this->validate([
            'n_code' => ['required', $this->personNCodeExistsRule(), 'unique:users,n_code'],
            'password' => 'required|string|min:8',
            // Issue #849: aligned with updateUser() — `nullable|array` let a
            // manage_users-only holder plant a role-less account in any unit;
            // the two paths must not be able to diverge again.
            'role_ids' => 'required|array|min:1',
            'role_ids.*' => 'exists:roles,id',
            'user_permissions' => 'nullable|array',
            'user_permissions.*' => 'exists:permissions,name',
        ], [
            'n_code.unique' => 'این کد ملی قبلاً ثبت شده است.',
            'n_code.required' => 'کد ملی الزامی است.',
            'n_code.exists' => 'این کد ملی در سیستم وجود ندارد یا خارج از محدودهٔ واحدهای مجاز شماست.',
            'password.required' => 'رمز عبور الزامی است.',
            'password.min' => 'رمز عبور باید حداقل ۸ کاراکتر باشد.',
            'role_ids.required' => 'حداقل یک نقش باید انتخاب شود.',
        ]);

        // #2047: creating an account always sets a password and grants at
        // least one role, so it always needs a confirmed session (reused
        // inside auth.password_timeout).
        if (! $this->passwordConfirmedRecently()) {
            if ($this->confirmPassword === '') {
                $this->openPasswordConfirmation();

                return;
            }

            $this->verifyPasswordConfirmation();
        }

        $passwordHash = bcrypt($this->password);

        try {
            // Issue #1277: the user row and its roles/permissions/units are one
            // write. A failure part-way must not leave a live credential with
            // no roles behind. `bcrypt` stays outside so hashing (~100ms) does
            // not extend the transaction.
            $user = \Illuminate\Support\Facades\DB::transaction(function () use ($passwordHash): User {
                // #2327: serialize the assignment with role/permission
                // mutations before writing any pivot, so a concurrent
                // role/permission delete waits for this holder set (or this
                // assignment sees the deletion and fails cleanly below).
                \App\Support\AuthorizationMutationLock::acquire();
                $this->assertAssignedAuthorizationStillExists();

                // #2412: the pre-transaction ceiling/scope checks are fast UX
                // only. Re-take the decision inside the lock with freshly read
                // rows, or a concurrent admin edit could make the submitted
                // set amplify the actor's current privileges.
                $actor = User::query()->findOrFail($this->actorId());
                $this->assertUnitIdsInScope($this->unit_ids);

                if (! empty($this->role_ids) || ! empty($this->user_permissions)) {
                    RoleGuard::assertCanAssign($actor, null, $this->role_ids, $this->user_permissions);
                }

                $user = User::create([
                    'n_code' => $this->n_code,
                    'password' => $passwordHash,
                ]);

                $user->roles()->sync($this->role_ids);
                $user->syncPermissions($this->user_permissions);
                $user->units()->sync($this->unit_ids);

                // #1803: `sync()` writes bare ids, so a fresh user (or one
                // whose primary unit was just removed) would have none. The
                // first submitted unit becomes primary; an empty list leaves
                // the user with no primary — never invent a unit.
                if ($this->unit_ids !== [] && $user->primaryUnit() === null) {
                    $user->setPrimaryUnit((int) array_values($this->unit_ids)[0]);
                }

                return $user;
            });

            // Issue #1277: after commit — the cache store is not transactional,
            // so bumping the version inside the transaction would let a
            // concurrent reader cache pre-commit data under the new version.
            app(AccessService::class)->clearCache($user);

            $this->resetForm();
            $this->success('کاربر با موفقیت ایجاد شد.');
        } catch (ValidationException $e) {
            foreach ($e->validator->errors()->all() as $error) {
                $this->error($error, position: 'toast-bottom');
            }
        }
    }

    public function updateUser(): void
    {
        $this->authorize('manage_users');

        // Issue #849: the scope guard lives HERE, not only in edit() —
        // `editing_user_id` is public, client-settable Livewire state with no
        // #[Locked], so a direct state write reaches this method without the
        // form ever being opened. Both the loaded target and every submitted
        // unit_id are checked (same rule as kargozini.person validates the
        // stored AND the submitted u_id).
        $target = User::withTrashed()->find($this->editing_user_id);
        if ($target instanceof User) {
            $this->assertUserInScope($target);

            // `units()->sync()` below is a full REPLACE, so the target's
            // CURRENT units must be in scope too — otherwise a straddling
            // user could be re-parented out of a unit the actor never had.
            $this->assertUnitIdsInScope($target->units()->pluck('units.id')->all());
        }
        $this->assertUnitIdsInScope($this->unit_ids);

        if (! empty($this->role_ids) || ! empty($this->user_permissions)) {
            $this->authorize('manage_roles');

            // Issue #1607: same ceiling as createUser(), measured as a DELTA
            // against the target's current set — a no-op edit of a user that
            // already sits above the actor's ceiling must still save.
            RoleGuard::assertCanAssign($this->actor(), $target, $this->role_ids, $this->user_permissions);
        }

        $this->validate([
            'n_code' => ['required', $this->personNCodeExistsRule(), 'unique:users,n_code,'.$this->editing_user_id],
            'password' => 'nullable|string|min:8',
            'role_ids' => 'required|array|min:1',
            'role_ids.*' => 'exists:roles,id',
            'user_permissions' => 'nullable|array',
            'user_permissions.*' => 'exists:permissions,name',
        ], [
            'n_code.unique' => 'این کد ملی قبلاً ثبت شده است.',
            'n_code.required' => 'کد ملی الزامی است.',
            'n_code.exists' => 'این کد ملی در سیستم وجود ندارد یا خارج از محدودهٔ واحدهای مجاز شماست.',
            'password.min' => 'رمز عبور باید حداقل ۸ کاراکتر باشد.',
            'role_ids.required' => 'حداقل یک نقش باید انتخاب شود.',
        ]);

        // #2047 / owner decision #2: only a POSITIVE privilege delta (an
        // added role/permission) or a password reset is gated. Removing a
        // role stays ungated, and a name/unit-only edit is session-only.
        if ($this->updateNeedsPasswordConfirmation($target) && ! $this->passwordConfirmedRecently()) {
            if ($this->confirmPassword === '') {
                $this->openPasswordConfirmation();

                return;
            }

            $this->verifyPasswordConfirmation();
        }

        $passwordChanged = (bool) $this->password;
        $passwordHash = $this->password ? bcrypt($this->password) : null;

        try {
            // Issue #1277: the profile update, the #1030 token revocation and
            // the role/permission/unit syncs are one write — a failure after
            // the password change must not leave a new password with live
            // tokens. `$passwordChanged` stays outside for the success message.
            $user = \Illuminate\Support\Facades\DB::transaction(function () use ($passwordChanged, $passwordHash): User {
                // #2327: serialize role/permission assignment with the
                // revocation paths BEFORE any users-row lock. Both sides take
                // this shared advisory lock first, so the global order stays
                // `authorization lock → users → pivot → tokens` and cannot
                // deadlock with `roles/index` / `permissions/index`.
                \App\Support\AuthorizationMutationLock::acquire();
                $this->assertAssignedAuthorizationStillExists();

                // #2052/#2252: lock the target AND every live admin in one
                // `users.id`-ordered set before `units()->sync()` touches the
                // pivot and before the survival guard. The old target-first
                // lock here plus the guard's other-admins lock could deadlock
                // against `delete()`, which took the admins first; both paths
                // now share `lockAdminSurvivorSet()`.
                $user = User::withTrashed()->findOrFail($this->editing_user_id);
                $actor = User::query()->findOrFail($this->actorId());

                // #2412: re-take scope and ceiling inside the lock using fresh
                // actor/target rows. The delta stays relative to the fresh
                // target so an unchanged edit above the ceiling still saves.
                $this->assertUserInScope($user);
                $this->assertUnitIdsInScope($user->units()->pluck('units.id')->all());
                $this->assertUnitIdsInScope($this->unit_ids);

                if (! empty($this->role_ids) || ! empty($this->user_permissions)) {
                    RoleGuard::assertCanAssign($actor, $user, $this->role_ids, $this->user_permissions);
                }

                $lockedUsers = RoleGuard::lockAdminSurvivorSet($user);
                $user = $lockedUsers->first(
                    static fn (User $lockedRow): bool => $lockedRow->is($user)
                ) ?? $user;

                if ($user->hasRole('admin') && ! $actor->hasRole('admin')) {
                    abort(403, 'تنها مدیران می‌توانند کاربران مدیر را ویرایش کنند.');
                }

                // Issue #1663: the sync below must not leave zero active
                // admins. Before any write, inside the same transaction, so a
                // 403 rolls back everything.
                RoleGuard::assertAdminUserSurvives($user, $this->role_ids, $lockedUsers);

                // Issue #2263: re-binding the account to another person is a
                // change of identity, not a profile edit. Compare against the
                // LOCKED row (not `$target`, read before the transaction) so a
                // concurrent write cannot hide the change — same lesson as
                // #2238/#2252.
                $nCodeBefore = (string) $user->n_code;
                $identityChanged = $nCodeBefore !== (string) $this->n_code;

                $data = ['n_code' => $this->n_code];

                if ($passwordHash !== null) {
                    $data['password'] = $passwordHash;
                }

                $user->update($data);

                // Issue #1823: capture the abilities the holder's live tokens
                // were minted from BEFORE the role/permission sync below. A
                // Sanctum token snapshots its abilities at login, so only
                // deleting the token makes a demotion reach the API.
                $abilitiesBefore = $user->getApiTokenAbilities();
                sort($abilitiesBefore);

                // Issue #1030: an admin password reset must revoke the target's
                // Sanctum tokens, exactly like the self-service path
                // (`auth/changepassword`) already does. Guarded on an
                // actually-changed password: a plain profile/role edit must not log
                // the user's devices out. Every token dies (including
                // `map-dashboard`) so both password-change paths stay in lockstep —
                // see `docs/agents/api-auth.md`. A role/permission edit that
                // actually changes the API ability set revokes them too (#1823
                // below); a privilege-neutral edit still keeps them alive.
                if ($passwordChanged) {
                    $user->tokens()->delete();
                }

                $user->roles()->sync($this->role_ids);
                $user->syncPermissions($this->user_permissions);

                // #2112: capture the memberships BEFORE the full-replace sync
                // so a removal can be told apart from an addition.
                $unitsBefore = $user->units()->pluck('units.id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();

                $user->units()->sync($this->unit_ids);

                // #2112: removing a membership ends every existing session of
                // the target on its next request. The durable epoch is read by
                // `ValidateSessionEpoch`; the remember token must go too, or
                // the recaller cookie would mint a fresh session immediately.
                // Adding a unit deliberately does not log the user out.
                //
                // #2263: re-binding the account to another person is the same
                // kind of identity event, so it shares the bump. Both triggers
                // are folded into ONE condition, so an edit that also removes a
                // membership still bumps the epoch exactly once.
                $membershipRemoved = array_diff($unitsBefore, array_map('intval', $this->unit_ids)) !== [];

                if ($membershipRemoved || $identityChanged) {
                    $user->forceFill([
                        'session_epoch' => (int) $user->session_epoch + 1,
                        'remember_token' => null,
                    ])->save();
                }

                // #2263: the previous holder's Sanctum tokens were minted under
                // the old identity, and the new holder must authenticate as the
                // new person. This mirrors the password-reset (#1030) and
                // ability (#1823) revocations. It runs after the pivot sync so
                // every holder-locking path keeps `users → pivot → tokens`.
                if ($identityChanged) {
                    $user->tokens()->delete();
                }

                // Issue #1823: `hasRole('admin')` above already cached `roles`
                // on this instance and `roles()->sync()` does not unset it (nor
                // `getPermissionsViaRoles()`'s `roles.permissions`), so the
                // "after" snapshot would be stale and a role-based demotion
                // would revoke nothing. Any ability-set change — grant or
                // revoke — revokes every token, keeping token abilities equal
                // to the holder's current abilities; a privilege-neutral edit
                // (no-op, unit-only) leaves them alive.
                $user->unsetRelation('roles')->unsetRelation('permissions');

                $abilitiesAfter = $user->getApiTokenAbilities();
                sort($abilitiesAfter);

                if ($abilitiesAfter !== $abilitiesBefore) {
                    $user->tokens()->delete();
                }

                // #1803: `sync()` writes bare ids, so a fresh user (or one
                // whose primary unit was just removed) would have none. The
                // first submitted unit becomes primary; an empty list leaves
                // the user with no primary — never invent a unit.
                if ($this->unit_ids !== [] && $user->primaryUnit() === null) {
                    $user->setPrimaryUnit((int) array_values($this->unit_ids)[0]);
                }

                return $user;
            });

            // Issue #1277: after commit — see createUser().
            app(AccessService::class)->clearCache($user);

            // #2112: the bump above also matches the acting admin's own session
            // when they removed one of their own units. #1979's rule is to keep
            // the session running the edit alive, so carry it over; the admin's
            // other devices (and every victim session) keep the stale epoch.
            if ($user->is(auth()->user()) && session()->isStarted()) {
                session(['session_epoch' => (int) $user->session_epoch]);
            }

            $this->resetForm();
            $this->success($passwordChanged
                ? 'کاربر با موفقیت ویرایش شد. با تغییر رمز، نشست‌های فعال کاربر بسته شد.'
                : 'کاربر با موفقیت ویرایش شد.');
        } catch (ValidationException $e) {
            foreach ($e->validator->errors()->all() as $error) {
                $this->error($error, position: 'toast-bottom');
            }
        }
    }

    /**
     * #2327: the submitted role/permission set was validated before the
     * transaction; a concurrent revocation could have deleted one of them
     * while this assignment waited on `AuthorizationMutationLock`. Re-check
     * under the lock so the assignment fails as a validation error instead of
     * tripping a raw foreign-key exception mid-write.
     */
    private function assertAssignedAuthorizationStillExists(): void
    {
        $roleIds = array_values(array_unique(array_map('intval', (array) $this->role_ids)));

        if ($roleIds === [] || Role::query()->whereIn('id', $roleIds)->count() !== count($roleIds)) {
            throw ValidationException::withMessages([
                'role_ids' => 'نقش انتخاب‌شده دیگر وجود ندارد.',
            ]);
        }

        $permissionNames = array_values(array_unique(array_map('strval', (array) $this->user_permissions)));

        if ($permissionNames !== [] && Permission::query()->whereIn('name', $permissionNames)->count() !== count($permissionNames)) {
            throw ValidationException::withMessages([
                'user_permissions' => 'دسترسی انتخاب‌شده دیگر وجود ندارد.',
            ]);
        }
    }

    /**
     * #2047: the confirmation modal re-runs the save path it interrupted.
     */
    public function confirmUserSave(): void
    {
        if ($this->editing_user_id !== null) {
            $this->updateUser();

            return;
        }

        $this->createUser();
    }

    /**
     * #2047: does this edit ADD privilege or reset the password?
     *
     * Owner decision #2: only a positive delta needs the step-up gate. A
     * removed role stays ungated so an admin can still repair an assignment.
     */
    private function updateNeedsPasswordConfirmation(?User $target): bool
    {
        if ((bool) $this->password) {
            return true;
        }

        if (! $target instanceof User) {
            return $this->role_ids !== [] || ! empty($this->user_permissions);
        }

        // Issue #2263: re-binding the account to another person is at least as
        // sensitive as a password reset — the credentials (password, tokens,
        // sessions) must not silently carry over to the new identity.
        if ((string) $target->n_code !== (string) $this->n_code) {
            return true;
        }

        $currentRoleIds = $target->roles()->pluck('roles.id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        foreach ($this->role_ids as $roleId) {
            if (! in_array((int) $roleId, $currentRoleIds, true)) {
                return true;
            }
        }

        $currentPermissions = $target->getDirectPermissions()->pluck('name')
            ->map(fn ($name): string => (string) $name)
            ->all();

        foreach ($this->user_permissions as $permission) {
            if (! in_array((string) $permission, $currentPermissions, true)) {
                return true;
            }
        }

        return false;
    }

    public function headers(): array
    {
        return [
            ['key' => 'id', 'label' => '#', 'class' => 'w-1 hidden xl:table-cell'],
            ['key' => 'name', 'label' => 'نام', 'class' => 'w-40', 'sortable' => false],
            ['key' => 'n_code', 'label' => 'کد ملی', 'class' => 'w-30 hidden sm:table-cell'],
            ['key' => 'unit_name', 'label' => 'واحد اصلی', 'class' => 'w-40 hidden sm:table-cell'],
            ['key' => 'roles_name', 'label' => 'نقش‌ها', 'class' => 'w-70 hidden sm:table-cell'],
            ['key' => 'status', 'label' => 'وضعیت', 'class' => 'w-20'],
        ];
    }

    public function users(): LengthAwarePaginator
    {
        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        $query = User::query()
            // Issue #1014: eager-load every relation the table/SLOT reads.
            // MaryUI renders the expansion slot for EVERY row (CSS-hidden),
            // and its getAllPermissions() + the unit_name accessor each paid
            // 2 lazy queries per row (~80 queries at perPage=20). The FULL
            // chain matters — `person:id,n_code` would make the accessors
            // lazy-load again. Direct `permissions` is loaded too: Spatie's
            // getAllPermissions() reads it before falling back to roles.
            // The two withAggregate('person', …) calls were redundant: the
            // aliases had zero consumers (grep: person_f_name/person_l_name).
            // Issue #849 scope below is UNTOUCHED.
            ->with([
                'roles.permissions',
                'permissions',
                'person.unit',
            ])
            // Issue #849: scope the directory. A DISJUNCTION, not the
            // activity-log predicate verbatim — `whereHas('person', …)` alone
            // would hide accounts with no linked person or a null u_id (admin
            // accounts). Unconditional whereIn on both branches: an empty
            // scope compiles to 0 = 1 on each side, so [] shows nobody.
            ->where(function (Builder $q) use ($accessibleIds) {
                $q->whereHas('person', function (Builder $personQuery) use ($accessibleIds) {
                    $personQuery->whereIn('u_id', $accessibleIds);
                })->orWhereHas('units', function (Builder $unitQuery) use ($accessibleIds) {
                    $unitQuery->whereIn('units.id', $accessibleIds);
                });
            })
            ->when($this->search, function (Builder $q) {
                // The column side is the stored folded copy (#1482), so the
                // predicate is indexable; only the term is folded here.
                $term = \App\Traits\PersianNormalizer::foldedTerm($this->search);

                $q->whereHas('person', function ($query) use ($term) {
                    $query->where('full_name_folded', 'LIKE', "%{$term}%")
                        ->orWhere('n_code', 'like', "%{$term}%");
                });
            })
            ->whereNot('id', $this->actorId());

        if ($this->filterStatus === 'active') {
            $query->whereNull('deleted_at');
        } elseif ($this->filterStatus === 'inactive') {
            $query->onlyTrashed();
        } else {
            $query->withTrashed();
        }

        // #914: the column is pinned, but `direction` is client-settable and
        // was never validated — an unknown value raised InvalidArgumentException
        // and a missing key raised ErrorException under error_reporting(-1).
        $direction = ($this->sortBy['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

        return $query->orderBy('n_code', $direction)
            ->paginate($this->pageSize());
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function getFilteredPersonsProperty(): array
    {
        // Only search when the form is open AND at least 2 characters typed.
        // Without this guard every Livewire update loaded every Person row
        // into the view, causing slowness, missing renders, and Edit/New
        // failing to open (no errors in console — just silent timeouts).
        if (! $this->formOpen || mb_strlen($this->person_search) < 2) {
            return [];
        }

        $term = \App\Traits\PersianNormalizer::foldedTerm($this->person_search);
        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        return Person::query()
            // Issue #849: the only component-side path that hands a full name
            // + national code of an arbitrary person to a manage_users holder.
            // Same predicate as `->accessible('u_id')`, written out because a
            // local scope call is not resolvable without larastan: an
            // unconditional whereIn, so an empty scope is 0 = 1 (never "no
            // filter"), and it sits in its own AND-group so the LIKE/OR below
            // cannot bypass it.
            ->where(function ($query) use ($accessibleIds) {
                $query->whereIn('u_id', $accessibleIds);
            })
            ->where(function ($query) use ($term) {
                $query->where('full_name_folded', 'LIKE', "%{$term}%")
                    ->orWhere('n_code', 'like', "%{$term}%");
            })
            ->limit(20)
            ->get()
            ->map(fn ($person) => [
                'value' => $person->n_code,
                'label' => "{$person->f_name} {$person->l_name} ({$person->n_code})",
            ])
            ->toArray();
    }

    public function with(): array
    {
        // `$this->allUnits()` is the computed property, not public state — the
        // chips read from the per-request list. With no unit selected the chips
        // are empty by definition, so skip the picker cache read entirely on
        // that hot path (#1992).
        $selectedUnitNames = $this->unit_ids === []
            ? []
            : collect($this->allUnits())
                ->whereIn('id', $this->unit_ids)
                ->pluck('name')
                ->values()
                ->all();

        return [
            'users' => $this->users(),
            'headers' => $this->headers(),
            'persons' => $this->getFilteredPersonsProperty(),
            'selectedUnitNames' => $selectedUnitNames,
        ];
    }
}; ?>

<div>
    <x-header title="کاربران" separator progress-indicator>
        <x-slot:actions>
            <x-help:button section="users" wireModel="showHelpModal" />
            <x-theme-selector/>
        </x-slot:actions>
    </x-header>

    <x-help:modal wireModel="showHelpModal" section="users" />

    <x-card shadow>
        <div class="flex gap-2 items-center mb-4 flex-wrap">
            <x-ui.icon-button name="کاربر جدید" label="کاربر جدید" class="btn-success" wire:click="openFormForCreate" responsive icon="o-plus"/>
            <div class="flex-1 min-w-[12rem]">
                <x-input
                    placeholder="جستجو..."
                    wire:model.live.debounce="search"
                    name="search"
                    autocomplete="off"
                    clearable
                    icon="o-magnifying-glass"
                    class="w-full"
                />
            </div>
            <div>
                <select wire:model.live="filterStatus" class="select select-bordered w-40">
                    <option value="all">همه</option>
                    <option value="active">فعال</option>
                    <option value="inactive">غیرفعال</option>
                </select>
            </div>
        </div>

        @if($formOpen)
            <div class="mb-6 p-4 bg-base-200 rounded-xl border border-base-300">
                <div class="flex items-center justify-between mb-4">
                    <h3 class="font-bold text-sm">
                        {{ $editing_user_id ? 'ویرایش کاربر' : 'ثبت کاربر جدید' }}
                    </h3>
                    <x-ui.icon-button name="پاک کردن فرم" icon="o-x-mark" class="btn-ghost btn-sm" wire:click="resetForm" />
                </div>

                <x-form wire:submit.prevent="{{ $editing_user_id ? 'updateUser' : 'createUser' }}"
                        class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div class="relative">
                        <x-input wire:model.live.debounce.500ms="person_search" type="text" class="input input-bordered w-full" label="کد ملی"
                                 placeholder="جستجوی نام یا کد ملی"/>
                        @error('n_code') <span class="text-error text-sm">{{ $message }}</span> @enderror
                        @if($person_search)
                            <div class="max-h-40 overflow-auto border border-base-300 rounded-lg mt-1 bg-base-100">
                                @forelse($persons as $person)
                                    <div wire:click="selectPerson('{{ $person['value'] }}')"
                                         class="p-2 hover:bg-base-200 cursor-pointer text-sm">
                                        {{ $person['label'] }}
                                    </div>
                                @empty
                                    <div class="p-2 text-sm text-base-content/50">موردی یافت نشد</div>
                                @endforelse
                            </div>
                        @endif
                    </div>
                    <div>
                        <x-input wire:model="password" label="رمز عبور" type="password"
                                 :placeholder="$editing_user_id ? 'در صورت نیاز وارد کنید' : 'رمز عبور'"
                                 :required="!$editing_user_id" rounded/>
                        @error('password') <span class="text-error text-sm">{{ $message }}</span> @enderror
                    </div>
                    <div>
                        <x-choices-offline
                            label="نقش‌ها"
                            wire:model="role_ids"
                            :options="$allRoles"
                            option-label="label"
                            option-value="id"
                            placeholder="انتخاب نقش..."
                            clearable
                            searchable
                        />
                        @error('role_ids') <span class="text-error text-sm">{{ $message }}</span> @enderror
                    </div>
                    <div>
                        <x-choices-offline
                            label="دسترسی‌های مستقیم"
                            wire:model="user_permissions"
                            :options="$allPermissions"
                            option-label="label"
                            option-value="name"
                            placeholder="جستجو در دسترسی‌ها..."
                            clearable
                            searchable
                        />
                        @error('user_permissions') <span class="text-error text-sm">{{ $message }}</span> @enderror
                    </div>

                    <div class="sm:col-span-2">
                        <label class="text-sm font-medium block mb-1">واحدها</label>
                        <div class="flex flex-wrap items-center gap-2">
                            <div class="flex-1 min-w-[12rem] input input-bordered flex flex-wrap items-center gap-1 min-h-[2.75rem] py-1">
                                @forelse($selectedUnitNames as $unitName)
                                    <span class="badge badge-primary">{{ $unitName }}</span>
                                @empty
                                    <span class="text-base-content/40 text-sm">واحدی انتخاب نشده</span>
                                @endforelse
                            </div>
                            <x-button
                                type="button"
                                label="انتخاب واحد"
                                icon="o-building-office-2"
                                class="btn-outline btn-sm"
                                wire:click="$set('unitModal', true)"
                            />
                        </div>
                    </div>

                    <div class="sm:col-span-2 flex justify-end gap-2">
                        <x-button type="submit" label="ذخیره" icon="o-check" class="btn-primary" spinner />
                        <x-button type="button" label="لغو" wire:click="resetForm" icon="o-x-mark" class="btn-ghost" />
                    </div>
                </x-form>
            </div>
        @endif

        <x-table :headers="$headers" :rows="$users" :sort-by="$sortBy" wire:model="expanded" expandable with-pagination per-page="perPage" :per-page-values="[10, 20, 50, 100]">

            @scope('cell_status', $user)
                <x-badge
                    :value="$user->trashed() ? 'غیرفعال' : 'فعال'"
                    :class="$user->trashed() ? 'badge-error' : 'badge-success'"
                    rounded
                />
            @endscope

            @scope('cell_roles_name', $user)
                @forelse($user->roles as $role)
                    <x-badge :value="$role->label ?? $role->name" class="badge-primary" rounded />
                @empty
                    <span class="text-muted text-sm">—</span>
                @endforelse
            @endscope

            @scope('actions', $user)
                <div class="flex w-1/12">
                    <x-ui.icon-button name="ویرایش کاربر" icon="o-pencil"
                              wire:click="edit({{ $user->id }})"
                              class="btn-ghost btn-sm text-primary" />
                    @if($user->trashed())
                        <x-ui.icon-button name="فعال‌سازی کاربر" icon="o-arrow-path"
                                  wire:click="restore({{ $user->id }})"
                                  wire:confirm="آیا مطمئن هستید که می‌خواهید این کاربر را فعال کنید؟"
                                  spinner
                                  class="btn-ghost btn-sm text-success" />
                    @else
                        <x-ui.icon-button name="غیرفعال کردن کاربر" icon="o-trash"
                                  wire:click="delete({{ $user->id }})"
                                  wire:confirm="آیا مطمئن هستید که می‌خواهید این کاربر را غیرفعال کنید؟"
                                  spinner
                                  class="btn-ghost btn-sm text-error" />
                    @endif
                </div>
            @endscope

            @scope('expansion', $user)
                <div class="bg-base-200 p-6">
                    <div class="mb-3">
                        <span class="font-bold">دسترسی‌ها برای</span>
                        <span class="font-medium">{{ $user->name }}</span>
                    </div>
                    @php
                        $permissions = $user->getAllPermissions();
                    @endphp
                    @if($permissions->isEmpty())
                        <div class="text-sm text-muted">هیچ دسترسی ثبت نشده است.</div>
                    @else
                        <div class="flex flex-wrap gap-2">
                            @foreach($permissions as $perm)
                                <x-badge :value="$perm->label ?? $perm->name" class="badge-info" rounded/>
                            @endforeach
                        </div>
                    @endif
                </div>
            @endscope
        </x-table>
    </x-card>

    <x-modal wire:model="unitModal" title="انتخاب واحدها" persistent separator>
        {{-- #1171: render-on-open. The picker builds the whole org tree in PHP
             (≈494 KB of HTML on the dev database) and serialises every unit
             into inline JSON, so rendering it while the modal is closed wastes
             that cost on every keystroke and every page change. Opening the
             modal is already a round trip (`$set('unitModal', true)`), so the
             tree is built exactly when it becomes visible — no extra request.
             The scope contract (#849/#1040) is untouched: `@if` changes WHEN the
             tree renders, not WHICH units it contains. --}}
        @if ($unitModal)
            @include('livewire.partials.unit-tree-picker', [
                'units' => $this->allUnitsTree(),
                'model' => 'unit_ids',
                'multiple' => true,
                'alwaysOpen' => true,
                'label' => 'واحدهای سازمانی',
            ])
        @endif
        <x-slot:actions>
            <x-button label="تأیید" icon="o-check" class="btn-primary" wire:click="$set('unitModal', false)" />
            <x-button label="بستن" icon="o-x-mark" class="btn-ghost" wire:click="$set('unitModal', false)" />
        </x-slot:actions>
    </x-modal>

    {{-- #2047: privilege-granting saves require the acting user's password
         again. The gate itself lives in createUser()/updateUser(), so a
         direct Livewire call cannot skip it. --}}
    <x-modal wire:model="showPasswordConfirmModal" title="تأیید رمز عبور" persistent separator>
        <p class="text-sm opacity-70 mb-3">
            این تغییر رمز عبور یا سطح دسترسی را تغییر می‌دهد. برای ادامه، رمز عبور حساب خود را دوباره وارد کنید.
        </p>

        {{-- #2407: a hidden `type=password` field makes password managers
             treat the listing as a login form and autofill the saved national
             ID into the search box. Render it only while the step-up modal is
             actually open. --}}
        @if($showPasswordConfirmModal)
            <x-input
                label="رمز عبور"
                type="password"
                wire:model="confirmPassword"
                icon="o-key"
                autocomplete="current-password"
            />
        @endif

        @error('confirmPassword') <span class="text-error text-sm">{{ $message }}</span> @enderror

        <x-slot:actions>
            <x-button label="تأیید و ذخیره" icon="o-check" class="btn-primary" wire:click="confirmUserSave" spinner />
            <x-button label="لغو" icon="o-x-mark" class="btn-ghost" wire:click="cancelPasswordConfirmation" />
        </x-slot:actions>
    </x-modal>
</div>