<?php

use App\Models\Unit;
use App\Models\User;
use App\Services\AccessService;
use App\Traits\PersianNormalizer;
use Illuminate\Support\Collection;
use Livewire\Component;
use Mary\Traits\Toast;

return new class extends Component
{
    use PersianNormalizer;
    use Toast;

    public bool $showHelpModal = false;

    public string $search = '';

    public array $expanded = [];

    public $rootUnits;

    public $selectedUnit = null;

    public int $descendantUserCount = 0;

    public int $directUserCount = 0;

    /**
     * سقف matchهای جستجو (قبل از expand). درخت با جستجو فیلتر نمی‌شود —
     * فقط شاخه‌ها باز می‌شوند — پس سقف هیچ matchی را از دید کاربر پنهان نمی‌کند.
     */
    private const SEARCH_MATCH_LIMIT = 50;

    /** سقف roster پنل جزئیات — هم‌تراز چارت سازمانی (#1746/#1753). */
    private const ROSTER_LIMIT = 20;

    /**
     * ردیف‌های سقف‌دار roster برای پنل جزئیات.
     * آرایهٔ ساده (نه مدل) تا در round-tripهای بعدی هیچ کوئری users/person نزند.
     *
     * @var array<int, array{id: int, name: string}>
     */
    public array $assignedUserRows = [];

    // Issue #1632: the route gate (`role_or_permission:organization`) runs only
    // on the full page load, never on `/livewire/update`, so it is re-checked here.
    public function boot(): void
    {
        $this->authorize('organization');
    }

    public function mount(): void
    {
        $this->loadData();

        if (empty($this->expanded)) {
            $this->expanded = $this->expandFirstNLevels($this->rootUnits->all(), 3);
        }
    }

    /**
     * Livewire restores Eloquent models by key only (ModelSynth stores
     * class+key, never attributes/relations), so the childrenRecursive tree
     * from buildTree() does not survive toggle(). loadData() reattaches it —
     * now from the versioned tree cache, so a round-trip costs no unit-table
     * query (#1999).
     */
    public function hydrate(): void
    {
        $this->loadData();
    }

    /**
     * Expand root units and their children up to maxLevel.
     */
    /** @param  Collection<int, Unit>  $nodes  @return  list<string> */
    protected function expandFirstNLevels($nodes, int $maxLevel, int $level = 1): array
    {
        $ids = [];
        foreach ($nodes as $node) {
            if ($level <= $maxLevel) {
                $ids[] = (string) $node->id;
            }
            if ($level < $maxLevel && $node->childrenRecursive->isNotEmpty()) {
                $ids = array_merge($ids, $this->expandFirstNLevels($node->childrenRecursive, $maxLevel, $level + 1));
            }
        }

        return $ids;
    }

    /**
     * Scope-rooted tree. Cheap after the first call: treeForScope() is a
     * versioned cache read keyed by the accessible-id SET (#1999).
     */
    public function loadData(): void
    {
        $this->rootUnits = Unit::treeForScope(
            app(AccessService::class)->accessibleUnitIds()
        );
    }

    public function updatedSearch(): void
    {
        $this->expanded = [];
        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        // Issue #1722: characters, not bytes. The old `strlen() > 2` guard
        // counted bytes, so two Persian letters (4 bytes) passed while the
        // intent is "more than 2 characters" (#1483 fixed the same bug in
        // search/index.blade.php). The scope `whereIn` stays unconditional:
        // [] must compile to 0 = 1, never be skipped.
        $term = trim($this->search);

        if (mb_strlen($term) > 2) {
            // سقف روی matchها + ترتیب قطعی: بدون ORDER BY، limit() در
            // Postgres غیرقطعی است و تست سقف flaky می‌شود.
            $matchingIds = Unit::where('name', 'LIKE', '%'.self::escapeLikeWildcards($term).'%')
                ->whereIn('id', $accessibleIds)
                ->orderBy('id')
                ->limit(self::SEARCH_MATCH_LIMIT)
                ->pluck('id')
                ->all();

            if ($matchingIds !== []) {
                // یک Recursive CTE برای همهٔ matchها، مستقل از تعداد و عمق
                // (قبلاً به‌ازای هر سطحِ هر match یک کوئری جدا زده می‌شد).
                $this->expanded = Unit::ancestorChainIds($matchingIds)
                    ->map(fn (int $id): string => (string) $id)
                    ->all();
            }
        }
    }

    public function toggle($id): void
    {
        if (in_array($id, $this->expanded)) {
            $this->expanded = array_diff($this->expanded, [$id]);
        } else {
            $this->expanded[] = $id;
        }
    }

    public function selectUnit(int $id): void
    {
        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        if (! in_array($id, $accessibleIds)) {
            $this->error('شما مجاز به مشاهده این واحد نیستید.', position: 'toast-bottom');

            return;
        }

        // شمارش با subquery — roster دیگر برای count() بارگذاری نمی‌شود.
        $this->selectedUnit = Unit::with(['parent', 'unitType'])
            ->withCount('assignedUsers')
            ->find($id);

        $descendantIds = Unit::descendantIds($id)->filter(fn ($did) => $did != $id)->values();
        $this->descendantUserCount = User::whereHas('units', fn ($q) => $q->whereIn('unit_id', $descendantIds))->count();

        // سقف در SQL؛ فقط ۲۰ ردیف + personهایشان hydrate می‌شود (۲ کوئری).
        // orderBy('users.id') ترتیب ردیف‌ها را قطعی می‌کند. از User::query()
        // استفاده می‌شود تا نوع Collection<int, User> برای map مشخص باشد.
        $this->assignedUserRows = User::query()
            ->whereHas('units', fn ($q) => $q->where('unit_id', $id))
            ->with('person')
            ->orderBy('users.id')
            ->limit(self::ROSTER_LIMIT)
            ->get()
            ->map(function (User $u): array {
                // Issue #2017: a null `person` is a normal roster state (the
                // pivot has no `whereHas('person')` filter), and blank
                // f_name/l_name must not render an empty row. Same fallback
                // string as User::name, kept inline to stay query-free.
                $person = $u->person;
                $name = $person ? trim($person->f_name.' '.$person->l_name) : '';

                return [
                    'id' => $u->id,
                    'name' => $name ?: 'کاربر بدون پروفایل',
                ];
            })
            ->all();

        $this->directUserCount = (int) $this->selectedUnit->assigned_users_count;
    }
}; ?>

<div>
    <x-header title="ساختار درختی واحدها" separator progress-indicator>
        <x-slot:actions>
            <x-help:button section="units" wireModel="showHelpModal" />
            <x-theme-selector/>
        </x-slot:actions>
    </x-header>

    <div class="grid grid-cols-1 lg:grid-cols-4 gap-6" dir="rtl">
        <div class="lg:col-span-3">
            <x-card shadow>
                <x-input
                    placeholder="جستجو در واحدها..."
                    wire:model.live.debounce.500ms="search"
                    icon="o-magnifying-glass"
                    clearable
                    class="w-full mb-4" />
                <div class="tree-container text-right" dir="rtl">
                    @forelse($rootUnits as $unit)
                        @include('livewire.units.tree-item', ['unit' => $unit, 'level' => 0, 'isLast' => $loop->last])
                    @empty
                        <div class="text-center p-10 text-gray-400">موردی یافت نشد.</div>
                    @endforelse
                </div>
            </x-card>
        </div>

        {{-- جزئیات واحد انتخاب شده --}}
        <div class="lg:col-span-1 sticky top-4">
            @if($selectedUnit)
            <x-card shadow>
                <h3 class="font-bold mb-3">{{ $selectedUnit->name }}</h3>
                <div class="space-y-2 text-sm">
                    <div><span class="font-bold">نوع:</span> {{ $selectedUnit->unitType?->name ?? '---' }}</div>
                    <div><span class="font-bold">والد:</span> {{ $selectedUnit->parent?->name ?? '---' }}</div>
                    <div><span class="font-bold">کاربران:</span> {{ $directUserCount }} نفر <span class="text-xs opacity-60">(زیرمجموعه: {{ $descendantUserCount }} نفر)</span></div>
                </div>
                <div class="mt-4">
                    <h4 class="font-bold text-xs mb-2">کاربران این واحد:</h4>
                    @forelse($assignedUserRows as $row)
                    <div class="flex items-center gap-2 p-2 bg-base-200/50 rounded mb-1">
                        <x-icon name="o-user" class="w-4 h-4" />
                        <span class="text-xs">{{ $row['name'] }}</span>
                    </div>
                    @empty
                    <p class="text-xs opacity-50">کاربری ندارد</p>
                    @endforelse
                    @if($directUserCount > count($assignedUserRows))
                    <p class="text-xs opacity-60 mt-1">و {{ $directUserCount - count($assignedUserRows) }} کاربر دیگر در این واحد</p>
                    @endif
                </div>
            </x-card>
            @else
            <x-card shadow>
                <p class="text-sm opacity-50 text-center py-8">یک واحد را انتخاب کنید</p>
            </x-card>
            @endif
        </div>
    </div>

    <style nonce="{{ Vite::cspNonce() }}">
        .tree-line-branch {
            position: absolute;
            right: -20px;
            top: 0;
            bottom: 0;
            width: 2px;
            background-color: #040505;
        }
        .tree-line-leaf {
            position: absolute;
            right: -20px;
            top: 24px;
            width: 20px;
            height: 2px;
            background-color: #040505;
        }
        .tree-node-dot {
            width: 8px;
            height: 8px;
            background-color: #040505;
            border-radius: 50%;
            position: absolute;
            right: -23px;
            top: 21px;
        }
        /* Issue #1352: half-height branch for the last child, and the
           per-level indent widths (capped at 12 levels) — formerly `style=`
           attributes in tree-node/tree-item. */
        .tree-line-branch-half {
            bottom: auto;
            height: 25px;
        }
        .tree-indent-1 { width: 28px; }
        .tree-indent-2 { width: 56px; }
        .tree-indent-3 { width: 84px; }
        .tree-indent-4 { width: 112px; }
        .tree-indent-5 { width: 140px; }
        .tree-indent-6 { width: 168px; }
        .tree-indent-7 { width: 196px; }
        .tree-indent-8 { width: 224px; }
        .tree-indent-9 { width: 252px; }
        .tree-indent-10 { width: 280px; }
        .tree-indent-11 { width: 308px; }
        .tree-indent-12 { width: 336px; }
    </style>

    <x-help:modal wireModel="showHelpModal" section="units" />
</div>