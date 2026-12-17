<?php

use App\Models\Estekhdam;
use App\Traits\ClampsPageSize;
use App\Traits\PersianNormalizer;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Component;
use Livewire\WithPagination;
use Mary\Traits\Toast;

return new class extends Component
{
    use ClampsPageSize;
    use PersianNormalizer;
    use Toast;
    use WithPagination;

    /**
     * Issue #2288 (#2265 audit, finding 1): the route gate
     * (`role_or_permission:kargozini`) does not run on `/livewire/update`, so
     * the list read stayed reachable after a mid-session revoke. `boot()`
     * re-authorizes on mount AND hydrate, before every public method.
     */
    public function boot(): void
    {
        $this->authorize('kargozini');
    }

    public bool $showHelpModal = false;

    public $name;

    public ?int $editingId = null;

    public string $search = '';

    public int $perPage = 20;

    public bool $showForm = false;

    public array $sortBy = ['column' => 'id', 'direction' => 'asc'];

    // #914: `sortBy` is client-settable, so only real columns are sortable.
    private const SORTABLE_COLUMNS = ['id', 'name'];

    /**
     * A filter change starts a new result set (issue #1024's contract).
     */
    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function cancelEdit(): void
    {
        $this->resetValidation();
        $this->reset(['name', 'editingId', 'showForm']);
    }

    public function startCreate(): void
    {
        $this->resetValidation();
        $this->reset(['name', 'editingId']);
        $this->showForm = true;
    }

    public function delete(Estekhdam $estekhdam): void
    {
        // Issue #892/#975: the route gate (`role_or_permission:kargozini`) does
        // not run on `/livewire/update`, so this mutator re-checks it here.
        $this->authorize('kargozini');

        try {
            $estekhdam->delete();
            $this->warning("$estekhdam->name حذف شد ", 'با موفقیت', position: 'toast-bottom');
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            // Issue #892/#975: defence in depth. The `authorize()` above sits
            // OUTSIDE this try, so the 403 never actually reaches here today —
            // this clause exists so that a later edit which moves the check
            // inside the try cannot turn a revoked holder's delete back into a
            // friendly "still used in another table" toast, and so the
            // #892/#975 static scan keeps a handle on the ordering.
            throw $e;
        } catch (\Exception $e) {
            $this->error('امکان حذف وجود ندارد زیرا در جدول دیگری استفاده شده است.', position: 'toast-bottom');
        }
    }

    public function createEstekhdam(): void
    {
        // Issue #892/#975: the route gate (`role_or_permission:kargozini`) does
        // not run on `/livewire/update`, so this mutator re-checks it here.
        $this->authorize('kargozini');

        $this->validate([
            'name' => 'required|string|max:255|unique:estekhdams,name',
        ]);

        Estekhdam::create(['name' => $this->name]);

        $this->success("$this->name ایجاد شد ", 'با موفقیت', position: 'toast-bottom');
        $this->cancelEdit();
    }

    public function editEstekhdam($id): void
    {
        // Issue #892/#975: the route gate (`role_or_permission:kargozini`) does
        // not run on `/livewire/update`, so this mutator re-checks it here.
        $this->authorize('kargozini');

        $this->resetValidation();
        $estekhdam = Estekhdam::findOrFail($id);
        $this->editingId = (int) $id;
        $this->name = $estekhdam->name;
        $this->showForm = false;
    }

    public function updateEstekhdam(): void
    {
        // Issue #892/#975: the route gate (`role_or_permission:kargozini`) does
        // not run on `/livewire/update`, so this mutator re-checks it here.
        $this->authorize('kargozini');

        $this->validate([
            'name' => 'required|string|max:255|unique:estekhdams,name,'.$this->editingId,
        ]);

        try {
            $estekhdam = Estekhdam::findOrFail($this->editingId);
            $estekhdam->update(['name' => $this->name]);

            $this->success("$this->name بروزرسانی شد ", 'با موفقیت', position: 'toast-bottom');
            $this->cancelEdit();
        } catch (\Exception $e) {
            $this->error('خطا در ویرایش', position: 'toast-bottom');
        }
    }

    public function nameError(): ?string
    {
        return $this->getErrorBag()->first('name');
    }

    public function headers(): array
    {
        return [
            ['key' => 'id', 'label' => '#', 'class' => 'w-1 hidden sm:table-cell'],
            ['key' => 'name', 'label' => 'عنوان', 'class' => 'flex-1'],
        ];
    }

    public function estekhdams(): LengthAwarePaginator
    {
        $query = Estekhdam::query();

        if (! empty($this->search)) {
            $query->where('name', 'LIKE', '%'.self::escapeLikeWildcards($this->search).'%');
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
            'estekhdams' => $this->estekhdams(),
            'headers' => $this->headers(),
        ];
    }
}; ?>

<div>
    <x-header title="مدیریت وضعیت های استخدامی" separator progress-indicator>
        <x-slot:actions>
            <x-help:button section="personnel" wireModel="showHelpModal" />
            <x-theme-selector/>
        </x-slot:actions>
    </x-header>

    <x-card shadow>
        <div class="flex gap-2 items-center mb-4">
            <x-ui.icon-button name="نوع استخدام جدید" label="نوع استخدام جدید" class="btn-success" wire:click="startCreate" responsive icon="o-plus"/>
            <div class="flex-1">
                <x-input
                    placeholder="جستجو..."
                    wire:model.live.debounce="search"
                    clearable
                    icon="o-magnifying-glass"
                    class="w-full"
                />
            </div>
        </div>

        @if($showForm && ! $editingId)
            <div class="flex flex-col sm:flex-row gap-2 mb-4 p-3 bg-base-200 rounded-lg items-end">
                <div class="flex-1 w-full">
                    <x-input wire:model="name" label="عنوان استخدامی جدید" placeholder="عنوان" required />
                    @error('name') <span class="text-error text-xs">{{ $message }}</span> @enderror
                </div>
                <div class="flex gap-2">
                    <x-button wire:click="createEstekhdam" label="ذخیره" icon="o-check" class="btn-primary" spinner />
                    <x-button wire:click="cancelEdit" label="لغو" icon="o-x-mark" class="btn-ghost" />
                </div>
            </div>
        @endif

        <x-table
            :headers="$headers"
            :rows="$estekhdams"
            :sort-by="$sortBy"
            with-pagination
            per-page="perPage"
            :per-page-values="[10, 20, 50]">
        >
            @scope('cell_name', $estekhdam)
                @if($this->editingId === $estekhdam->id)
                    <div class="flex gap-2 items-center">
                        <input
                            type="text"
                            wire:model="name"
                            wire:keydown.enter="updateEstekhdam"
                            class="input input-bordered input-sm flex-1"
                            autofocus
                        />
                        <x-ui.icon-button name="ذخیره نوع استخدام" icon="o-check" wire:click="updateEstekhdam" class="btn-ghost btn-sm text-success" spinner />
                        <x-ui.icon-button name="انصراف از ویرایش" icon="o-x-mark" wire:click="cancelEdit" class="btn-ghost btn-sm" />
                    </div>
                    @if($this->nameError()) <span class="text-error text-xs">{{ $this->nameError() }}</span> @endif
                @else
                    {{ $estekhdam->name }}
                @endif
            @endscope

            @scope('actions', $estekhdam)
                <div class="flex gap-1">
                    @if($this->editingId !== $estekhdam->id)
                        <x-ui.icon-button name="ویرایش نوع استخدام"
                            icon="o-pencil"
                            wire:click="editEstekhdam({{ $estekhdam->id }})"
                            class="btn-ghost btn-sm text-primary"
                        />
                        <x-ui.icon-button name="حذف نوع استخدام"
                            icon="o-trash"
                            wire:click="delete({{ $estekhdam->id }})"
                            wire:confirm="آیا مطمئن هستید؟"
                            spinner
                            class="btn-ghost btn-sm text-error"
                        />
                    @endif
                </div>
            @endscope
        </x-table>
    </x-card>

    <x-help:modal wireModel="showHelpModal" section="personnel" />
</div>
