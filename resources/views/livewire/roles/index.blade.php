<?php

use App\Models\User;
use App\Support\RoleGuard;
use App\Traits\ClampsPageSize;
use App\Traits\PersianNormalizer;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Component;
use Livewire\WithPagination;
use Mary\Traits\Toast;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Component
{
    // #2075: the shared step-up gate from #2047 (never a second mechanism).
    use \App\Traits\ConfirmsPassword;
    use ClampsPageSize;
    use PersianNormalizer;
    use Toast;
    use WithPagination;

    /**
     * Issue #2288 (#2265 audit, finding 1): `mount()` alone is not enough —
     * the table rows render from `with()`, and `mount()` does not run on
     * `/livewire/update`. `boot()` re-authorizes on mount AND hydrate.
     */
    public function boot(): void
    {
        $this->authorize('manage_roles');
    }

    // تعریف صریح پروپرتی‌ها با مقدار اولیه
    public string $name = '';

    public string $label = '';

    public ?int $editingId = null;

    public string $search = '';

    public int $perPage = 20;

    public bool $modal = false;

    public array $allPermissions = [];

    public array $permissions = [];

    public array $sortBy = ['column' => 'id', 'direction' => 'asc'];

    // #914: `sortBy` is client-settable, so only real columns are sortable.
    private const SORTABLE_COLUMNS = ['id', 'label', 'name'];

    public bool $showHelpModal = false;

    // تعریف headers به عنوان پروپرتی برای جلوگیری از خطای Method Not Found
    public array $headers = [];

    public function mount(): void
    {
        $this->authorize('manage_roles');

        // اضافه کردن label به فیلدهای انتخابی
        $this->allPermissions = Permission::all(['id', 'name', 'label'])->toArray();

        $this->headers = [
            ['key' => 'id', 'label' => '#', 'class' => 'w-1 hidden sm:table-cell'],
            ['key' => 'label', 'label' => 'عنوان', 'class' => 'flex-1'],
            ['key' => 'name', 'label' => 'نام', 'class' => 'flex-1'],
        ];
    }

    public function clear(): void
    {
        $this->resetValidation();
        // فقط فیلدهای مربوط به فرم را ریست کنید
        $this->reset(['name', 'label', 'permissions', 'editingId', 'modal']);
    }

    /**
     * A filter change starts a new result set (issue #1024's contract).
     */
    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * The acting user, typed as the Eloquent model so static analysis can
     * resolve the role checks in RoleGuard (same shape as users.index).
     */
    private function actor(): User
    {
        $actor = \Illuminate\Support\Facades\Auth::user();

        if (! $actor instanceof User) {
            abort(403);
        }

        return $actor;
    }

    public function delete(Role $role): void
    {
        $this->authorize('manage_roles');

        // Issue #1607: the `admin` role carries `role:admin` route access that
        // no permission represents, so it is admin-only. BEFORE the try block:
        // `abort(403)` is an HttpException and the generic catch below would
        // turn it into a toast (the #892 shape).
        RoleGuard::assertCanDeleteRole($this->actor(), $role);

        // Issue #1663: `role:admin` exists only while this role does — no
        // actor, admin included, may delete it (there is no in-app recovery).
        RoleGuard::assertAdminRoleSurvives($role);

        try {
            // Issue #1823: deleting a role strips its permissions from every
            // holder, so their tokens must die with it; otherwise the
            // invariant "token abilities = the holder's current abilities"
            // breaks on delete.
            //
            // Issue #2327: holders are read INSIDE the transaction after the
            // shared authorization lock is held. Capturing them before the
            // transaction let a concurrent assignment commit in between — the
            // new holder's token kept the deleted role's abilities.
            \Illuminate\Support\Facades\DB::transaction(function () use ($role): void {
                \App\Support\AuthorizationMutationLock::acquire();

                $holderIds = $role->users()->pluck('users.id')->all();

                // #2238: lock the holders FIRST, in id order, before the role
                // delete cascades the pivot rows. Login locks the same users
                // row, so every path now acquires locks in the same
                // `authorization lock → users → pivot → tokens` order and
                // cannot deadlock with `users.index::updateUser`.
                $this->lockHolderIds($holderIds);
                $role->delete();
                $this->revokeTokensForUserIds($holderIds);
            });

            $this->warning("$role->name حذف شد ", 'با موفقیت', position: 'toast-bottom');
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            // Issue #892: the generic `catch (\Exception $e)` swallowed the
            // 403 into a friendly toast, which is what made a revoked
            // holder's delete look like a harmless failure. Re-throw so a
            // 403 stays distinguishable from a foreign-key violation.
            throw $e;
        } catch (\Exception $e) {
            $this->error('امکان حذف وجود ندارد.', position: 'toast-bottom');
        }
    }

    public function createRole(): void
    {
        $this->authorize('manage_roles');

        // Issue #1607: `manage_roles` is a delegation, not a blank cheque —
        // a non-admin may only hand out permissions it already holds, and the
        // `admin` NAME is reserved. Before validation, so a 403 wins.
        RoleGuard::assertCanCreateRole($this->actor(), $this->name, $this->permissions);

        $this->validate([
            'name' => 'required|string|alpha_num:ascii|max:255|unique:roles,name',
            'label' => 'required|string|max:255|unique:roles,label',
            // Issue #1860: syncPermissions() resolves every name through
            // Permission::findByName() and throws PermissionDoesNotExist for a
            // name that is not in `permissions` — AFTER Role::create() has
            // committed, leaving an orphan role and a 500. Reject it here.
            'permissions' => 'required|array',
            'permissions.*' => 'string|exists:permissions,name',
        ]);

        // #2075 (owner decision #3): a new role's current set is ∅, so every
        // permission it carries is a positive delta — creating a role is
        // always gated. After authorization/validation so a 403 or a typo is
        // never masked by the password prompt; before the transaction.
        if (! $this->passwordConfirmedRecently()) {
            if ($this->confirmPassword === '') {
                $this->openPasswordConfirmation();

                return;
            }

            $this->verifyPasswordConfirmation();
        }

        // Issue #1860: create + sync are one unit, exactly like updateRole().
        \Illuminate\Support\Facades\DB::transaction(function (): void {
            $newRole = Role::create(['name' => $this->name, 'label' => $this->label]);
            $newRole->syncPermissions($this->permissions);
        });

        $this->success("$this->label ایجاد شد ", 'با موفقیت', position: 'toast-bottom');
        $this->clear();
    }

    public function editRole($id): void
    {
        $this->authorize('manage_roles');

        $role = Role::with('permissions')->findOrFail($id);
        $this->editingId = $id;
        $this->name = $role->name;
        // `roles.label` is nullable in the schema (rows that predate the
        // column), so a NULL label must not reach this typed string.
        $this->label = (string) $role->label;

        // تبدیل IDها به رشته برای سازگاری با x-choices
        $this->permissions = $role->permissions->pluck('name')->map(fn ($name) => (string) $name)->toArray();

        $this->modal = true;
    }

    public function updateRole(): void
    {
        $this->authorize('manage_roles');

        $this->validate([
            'name' => 'required|string|alpha_num:ascii|max:255|unique:roles,name,'.$this->editingId,
            'label' => 'required|string|max:255|unique:roles,label,'.$this->editingId,
            'permissions' => 'required',
        ]);

        $role = Role::with('permissions')->findOrFail($this->editingId);

        // Issue #1607: same ceiling as createRole(), measured as a DELTA
        // against the role's current set; the `admin` identity and name are
        // admin-only regardless of permissions.
        RoleGuard::assertCanMutateRole($this->actor(), $role, $this->name, $this->permissions);

        // Issue #1663: the route gate follows the NAME, so renaming `admin`
        // locks everyone out exactly like deleting it.
        RoleGuard::assertAdminRoleKeepsItsName($role, $this->name);

        // #2075 (owner decision #3): only a POSITIVE delta is gated — adding a
        // permission to the role. A rename, a label change, or a removal takes
        // nothing new, so it stays ungated.
        if ($this->roleUpdateAddsPermission($role) && ! $this->passwordConfirmedRecently()) {
            if ($this->confirmPassword === '') {
                $this->openPasswordConfirmation();

                return;
            }

            $this->verifyPasswordConfirmation();
        }

        // Issue #1823: a role's permission set is the source of its holders'
        // token abilities. The fan-out must stay scoped to THIS role, never
        // org-wide.
        //
        // Issue #2327: the before-set and holder ids are read INSIDE the
        // transaction after the shared authorization lock is held, so a
        // concurrent assignment or permission change cannot slip between the
        // snapshot and the rewrite.
        $roleId = (int) $role->getKey();

        \Illuminate\Support\Facades\DB::transaction(function () use ($roleId): void {
            \App\Support\AuthorizationMutationLock::acquire();

            // #2412: re-read the actor and role under the lock and re-take the
            // delegation ceiling/name guards before touching any pivot.
            $actor = User::query()->findOrFail($this->actor()->id);
            $role = Role::with('permissions')->findOrFail($roleId);

            RoleGuard::assertCanMutateRole($actor, $role, $this->name, $this->permissions);
            RoleGuard::assertAdminRoleKeepsItsName($role, $this->name);

            $permissionsBefore = $role->permissions()->pluck('name')->sort()->values()->all();
            $holderIds = $role->users()->pluck('users.id')->all();

            // #2238: lock every holder before `syncPermissions()` (and even on
            // a permission-neutral edit), so the lock order is uniformly
            // `authorization lock → users → pivot → tokens`. See `lockHolderIds()`.
            $this->lockHolderIds($holderIds);
            $role->update(['name' => $this->name, 'label' => $this->label]);
            $role->syncPermissions($this->permissions);

            $permissionsAfter = $role->permissions()->pluck('name')->sort()->values()->all();

            // A rename-only or label-only edit leaves the set identical and
            // must not log holders out; any grant or revoke changes it.
            if ($permissionsAfter !== $permissionsBefore) {
                $this->revokeTokensForUserIds($holderIds);
            }
        });

        $this->success("$this->name بروزرسانی شد ", 'با موفقیت', position: 'toast-bottom');
        $this->clear();
    }

    /**
     * #2075: the confirmation modal re-runs the save path it interrupted.
     */
    public function confirmRoleSave(): void
    {
        if ($this->editingId !== null) {
            $this->updateRole();

            return;
        }

        $this->createRole();
    }

    /**
     * #2075 (owner decision #3): does this edit ADD a permission to the role?
     *
     * Removals, renames and label-only edits are ungated — they take nothing
     * new. `$this->permissions` is the submitted name list; the role's current
     * set is already eager-loaded by updateRole().
     */
    private function roleUpdateAddsPermission(Role $role): bool
    {
        $current = $role->permissions->pluck('name')
            ->map(fn ($name): string => (string) $name)
            ->all();

        foreach ($this->permissions as $permission) {
            if (! in_array((string) $permission, $current, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * #2238 — lock the holder rows at the START of a revocation transaction.
     *
     * Login takes the same `users` row lock (#2224/#2238); locking the
     * holders here, in `id` order, before any role/pivot mutation makes the
     * global order `users → pivot → tokens` on every path. Without this a
     * role/permission delete could cascade the pivots first and then wait for
     * a user row, deadlocking against `users.index::updateUser`.
     *
     * @param  array<int, int|string>  $userIds
     */
    private function lockHolderIds(array $userIds): void
    {
        if ($userIds === []) {
            return;
        }

        User::withTrashed()
            ->whereIn('id', $userIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');
    }

    /**
     * Issue #1823 — revoke the Sanctum tokens of the given user ids.
     *
     * Bulk delete (not `each(fn ($u) => $u->tokens()->delete())`) so a role
     * with many holders costs one query. The morph-type filter keeps the
     * delete scoped to User tokens, never another tokenable model.
     *
     * @param  array<int, int|string>  $userIds
     */
    private function revokeTokensForUserIds(array $userIds): void
    {
        if ($userIds === []) {
            return;
        }

        \Laravel\Sanctum\PersonalAccessToken::query()
            ->where('tokenable_type', (new User)->getMorphClass())
            ->whereIn('tokenable_id', $userIds)
            ->delete();
    }

    public function roles(): LengthAwarePaginator
    {
        $query = Role::query();

        if (! empty($this->search)) {
            $query->where('name', 'LIKE', '%'.self::escapeLikeWildcards($this->search).'%')
                ->orWhere('label', 'LIKE', '%'.self::escapeLikeWildcards($this->search).'%');
        }

        $column = in_array($this->sortBy['column'] ?? '', self::SORTABLE_COLUMNS, true)
            ? $this->sortBy['column'] : 'id';
        $direction = ($this->sortBy['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $query->orderBy($column, $direction);

        return $query->paginate($this->pageSize());
    }

    public function with(): array
    {
        return [
            'roles' => $this->roles(),
        ];
    }
}; ?>

<div>
    <x-header title="مدیریت نقش ها" separator progress-indicator>
        <x-slot:middle class="!justify-end"></x-slot:middle>
        <x-slot:actions>
            <x-help:button section="roles" wireModel="showHelpModal" />
            <x-theme-selector/>
        </x-slot:actions>
    </x-header>

    <x-help:modal wireModel="showHelpModal" section="roles" />

    <x-card shadow>
        <div class="breadcrumbs flex gap-2 items-center">
            <x-ui.icon-button name="نقش جدید" label="نقش جدید" class="btn-success" @click="$wire.modal = true" responsive icon="o-plus"/>
            <div class="flex-1">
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
        </div>

        <x-table :headers="$headers" :rows="$roles" :sort-by="$sortBy" with-pagination>
            {{-- بخش Actions به صورت خودکار برای هر ردیف رندر می‌شود --}}
            @scope('actions', $role)
            <div class="flex gap-2">
                <x-ui.icon-button name="ویرایش نقش" icon="o-pencil"
                        wire:click="editRole({{ $role->id }})"
                        class="btn-ghost btn-sm text-primary" />

                <x-ui.icon-button name="حذف نقش" icon="o-trash"
                        wire:click="delete({{ $role->id }})"
                        wire:confirm="آیا مطمئن هستید؟"
                        spinner
                        class="btn-ghost btn-sm text-error" />
            </div>
            @endscope
        </x-table>
    </x-card>

    <x-modal wire:model="modal" :title="$editingId ? 'ویرایش ' : 'جدید'" persistent separator>
        <x-form wire:submit.prevent="{{ $editingId ? 'updateRole' : 'createRole' }}" class="grid gap-4">
            <x-input
                wire:model="name"
                label="نام نقش"
                placeholder="نام انگلیسی نقش"
                required
                icon="o-magnifying-glass"
            />
            <x-input
                wire:model="label"
                label="عنوان فارسی نقش"
                placeholder="عنوان فارسی نقش"
                required
                icon="o-magnifying-glass"
            />
            
            <x-choices-offline
                label="دسترسی ها"
                wire:model="permissions"
                :options="$allPermissions"
                option-label="label"
                option-value="name"
                placeholder="جستجو..."
                clearable
                searchable
            />

            <div class="flex gap-4">
                <x-button type="submit" label="ذخیره" icon="o-check" class="btn-primary pl-6" spinner/>
                <x-button label="بستن" icon="o-x-mark" wire:click="clear" class="btn-default pl-6" spinner/>
            </div>
        </x-form>
    </x-modal>

    {{-- #2075: granting permissions to a role requires the acting user's
         password again. The gate lives in createRole()/updateRole(), so a
         direct Livewire call cannot skip it. --}}
    <x-modal wire:model="showPasswordConfirmModal" title="تأیید رمز عبور" persistent separator>
        <p class="text-sm opacity-70 mb-3">
            این تغییر سطح دسترسی را افزایش می‌دهد. برای ادامه، رمز عبور حساب خود را دوباره وارد کنید.
        </p>

        {{-- #2407: no hidden password input while this modal is closed — see
             users/index for why (password-manager username autofill hits the
             listing search box). --}}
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
            <x-button label="تأیید و ذخیره" icon="o-check" class="btn-primary" wire:click="confirmRoleSave" spinner />
            <x-button label="لغو" icon="o-x-mark" class="btn-ghost" wire:click="cancelPasswordConfirmation" />
        </x-slot:actions>
    </x-modal>
</div>