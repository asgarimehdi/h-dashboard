@php($wizard = $this->wizardConfig())

<div class="card w-full bg-base-100 shadow-xl">
    {{-- #1194: while an import is queued, poll for its result. The job runs
         in a worker and publishes its outcome to the cache; the poll reads it
         and refreshes the parent table only once the rows really exist.
         #2063: the timer lives in the `importStatusPoll` Alpine component and
         runs only while the tab is visible — Livewire's built-in poll merely
         throttled in a background tab and never stopped when nothing was
         published. The element is removed when the import ends, which stops
         the timer. --}}
    @if ($importRunning)
        <div
            wire:key="import-status-poll"
            x-data="importStatusPoll"
            data-interval="3000"
            class="hidden"
        ></div>
    @endif

    <div class="card-body">
        @if ($importStatusUnknown)
            {{-- #2063: the poll deadline passed without a published result.
                 `statusToken` is kept, so the result may still arrive. --}}
            <div class="alert alert-warning" role="status">
                <x-icon name="o-exclamation-triangle" class="w-5 h-5" />
                <div class="flex-1 space-y-1">
                    @if ($importClaimHeld)
                        <p>وضعیت ایمپورت نامشخص است: ممکن است کارگر صف هنوز در حال پردازش باشد.</p>
                    @else
                        <p>وضعیت ایمپورت نامشخص است و نشانه‌ای از اجرای آن در صف نیست؛ ممکن است نتیجه از دست رفته باشد.</p>
                    @endif
                    <p class="text-sm">پس از پایان پردازش، «بررسی مجدد» را بزنید یا صفحه را دوباره بارگذاری کنید.</p>
                </div>
                <x-button wire:click="recheckImportStatus" class="btn-sm" spinner="wire:loading">
                    <x-icon name="o-arrow-path" class="w-4 h-4" />
                    بررسی مجدد
                </x-button>
            </div>
        @endif
        <div class="flex items-center justify-between mb-6">
            <h2 class="card-title text-2xl flex items-center gap-3">
                <x-icon name="o-arrow-down-tray" class="w-6 h-6 text-primary" />
                {{ $wizard['title'] }}
            </h2>
            @yield('import-wizard-help-button')
        </div>

        @yield('import-wizard-help-modal')

        @include($wizard['hintView'])

        @if (!$showPreview)
            <!-- File Upload Step -->
            <div class="space-y-6">
                <div class="join join-vertical w-full max-w-xl">
                    <label class="input input-bordered join-item w-full max-w-xl" for="file-upload">
                        <input
                            type="file"
                            id="file-upload"
                            wire:model="file"
                            class="file-input file-input-bordered w-full max-w-xl"
                            accept=".xlsx,.xls,.csv"
                        />
                    </label>
                    @error('file')
                        <div class="alert alert-error join-item w-full max-w-xl">
                            <x-icon name="o-x-circle" class="w-5 h-5" />
                            <span>{{ $message }}</span>
                        </div>
                    @enderror
                </div>

                @if($wizard['showCompareKey'])
                    <div class="flex items-center gap-4">
                        <label class="cursor-pointer label">
                            <input type="radio" name="compareKey" value="pc_name" wire:model="compareKey" class="radio radio-primary" />
                            <span class="label-text">مقایسه بر اساس نام دستگاه (pc_name)</span>
                        </label>
                        <label class="cursor-pointer label">
                            <input type="radio" name="compareKey" value="mac" wire:model="compareKey" class="radio radio-primary" />
                            <span class="label-text">مقایسه بر اساس آدرس MAC</span>
                        </label>
                        <label class="cursor-pointer label">
                            <input type="radio" name="compareKey" value="both" wire:model="compareKey" class="radio radio-primary" />
                            <span class="label-text">هر دو (اول pc_name، سپس mac)</span>
                        </label>
                    </div>
                @endif

                <x-button wire:click="importPreview" class="btn-primary w-full max-w-xl" spinner="wire:loading">
                    <x-icon name="o-magnifying-glass" class="w-5 h-5" />
                    پیش‌نمایش و مقایسه
                </x-button>
            </div>
        @else
            <!-- Preview Step -->
            <div class="space-y-6">
                <div class="flex items-center justify-between flex-wrap gap-4">
                    <h3 class="text-xl font-semibold">پیش‌نمایش تغییرات ({{ $this->previewStats['total'] }} رکورد)</h3>
                    <div class="flex items-center gap-4 text-sm">
                        <span class="badge badge-success gap-1"><x-icon name="o-plus-circle" class="w-4 h-4" /> {{ $this->previewStats['new'] }} جدید</span>
                        <span class="badge badge-warning gap-1"><x-icon name="o-arrow-path" class="w-4 h-4" /> {{ $this->previewStats['updated'] }} بروزرسانی</span>
                        <span class="badge badge-info gap-1"><x-icon name="o-minus-circle" class="w-4 h-4" /> {{ $this->previewStats['unchanged'] }} بدون تغییر</span>
                        @if($this->previewStats['errors'] > 0)
                            <span class="badge badge-error gap-1"><x-icon name="o-x-circle" class="w-4 h-4" /> {{ $this->previewStats['errors'] }} خطا</span>
                        @endif
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-sm text-base-content/60">عملیات گروهی روی ردیف‌های همین صفحه:</span>
                    <x-button wire:click="applyBulkAction('create')" class="btn-sm btn-success" spinner="wire:loading">
                        ایجاد
                    </x-button>
                    <x-button wire:click="applyBulkAction('update')" class="btn-sm btn-warning" spinner="wire:loading">
                        بروزرسانی
                    </x-button>
                    <x-button wire:click="applyBulkAction('skip')" class="btn-sm btn-ghost" spinner="wire:loading">
                        نادیده بگیر
                    </x-button>
                </div>

                <x-table
                    :headers="$this->tableHeaders()"
                    :rows="$this->previewPage"
                    :row-decoration="$this->rowDecorations()"
                    with-pagination
                >
                    @scope('cell_action', $row)
                        <select
                            wire:change="setRowAction({{ $row['_row_number'] }}, $event.target.value)"
                            class="select select-sm w-full max-w-xs"
                            @if(($row['status'] ?? null) === 'error') disabled @endif
                        >
                            <option value="create" @selected($this->rowActionFor($row) === 'create')>ایجاد جدید</option>
                            <option value="update" @selected($this->rowActionFor($row) === 'update')>بروزرسانی</option>
                            <option value="skip" @selected($this->rowActionFor($row) === 'skip')>نادیده بگیر</option>
                        </select>
                    @endscope

                    @include($wizard['cellsView'])

                    @scope('cell_changes', $row)
                        @if(!empty($row['changes']))
                            <div class="space-y-1">
                                @foreach($row['changes'] as $field => $change)
                                    <div class="text-xs">
                                        <span class="badge badge-ghost badge-xs">{{ $field }}</span>
                                        <span class="text-base-content/50">:</span>
                                        <span class="badge badge-error badge-xs">{{ $change['old'] ?? '—' }}</span>
                                        <x-icon name="o-arrow-right" class="w-3 h-3 inline" />
                                        <span class="badge badge-success badge-xs">{{ $change['new'] }}</span>
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <span class="text-base-content/50 text-sm">بدون تغییر</span>
                        @endif
                    @endscope
                </x-table>

                @if($this->previewStats['errors'] > 0)
                    <div class="alert alert-error">
                        {{-- #1209: with a truthful error count this block renders for the
                             first time; `o-alert-triangle` does not exist in the icon set
                             and 500'd the preview page — the shipped name is o-exclamation-triangle. --}}
                        <x-icon name="o-exclamation-triangle" class="w-5 h-5" />
                        <span>{{ $this->previewStats['errors'] }} ردیف با خطای اعتبارسنجی مواجه شده و نادیده گرفته می‌شوند.</span>
                        <details class="mt-2">
                            <summary class="cursor-pointer text-sm underline">مشاهده خطاها</summary>
                            <pre class="mt-2 p-3 bg-base-200 rounded text-xs overflow-auto">{{ json_encode($this->previewErrors, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                        </details>
                    </div>
                @endif

                <div class="flex justify-end gap-3">
                    <x-button wire:click="cancelImport" variant="ghost">
                        <x-icon name="o-x-mark" class="w-5 h-5" />
                        انصراف
                    </x-button>
                    <x-button wire:click="confirmImport" class="btn-primary" spinner="wire:loading">
                        <x-icon name="o-check" class="w-5 h-5" />
                        تایید و انجام ایمپورت
                    </x-button>
                </div>
            </div>
        @endif
    </div>
</div>

@push('scripts')
<script nonce="{{ Vite::cspNonce() }}">
    document.addEventListener('livewire:init', () => {
        Livewire.on('{{ $wizard['importedEvent'] }}', () => {
            // Refresh the parent table once the queued import has published
            // its result — at that point the rows really exist.
            if (window.Livewire) {
                const component = document.querySelector('[wire\\:id]');
                if (component) {
                    Livewire.find(component.getAttribute('wire:id')).dispatch('{{ $wizard['refreshEvent'] }}');
                }
            }
        });
    });
</script>
@endpush
