<?php

use App\Exceptions\BackupValidationException;
use App\Exceptions\RestoreInProgressException;
use App\Models\BackupRun;
use App\Models\User;
use App\Services\ActivityLogService;
use App\Services\Backup\BackupService;
use App\Services\Backup\RestoreService;
use App\Support\Backup\RestoreResult;
use App\Support\Backup\TableRegistry;
use App\Support\SignedDownload;
use App\Traits\ConfirmsPassword;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Mary\Traits\Toast;

return new class extends Component
{
    use ConfirmsPassword;
    use Toast;
    use WithFileUploads;

    /**
     * Issue #2288 (#2265 audit, finding 1): the route is `role:admin`, not a
     * permission, and middleware does not run on `/livewire/update`. Without
     * this guard `backupTables()`/`latestBackupRun()`/`scheduledArchiveHealth()`
     * stayed readable after the role was removed mid-session. `boot()` runs on
     * mount AND hydrate, before every public method and render.
     */
    public function boot(): void
    {
        abort_unless($this->isAdmin(), 403, 'شما دسترسی به بک‌آپ ندارید.');
    }

    /**
     * The uploaded backup archive. The restore reads it inside the same
     * request, so it never leaves Livewire's temporary directory.
     */
    public ?TemporaryUploadedFile $backupFile = null;

    /**
     * The table to restore, or `full` for a complete restore.
     */
    public string $restoreTarget = 'full';

    /**
     * The admin has to confirm the `users` warning (owner decision Q2-(a))
     * before a restore that replaces the accounts may run.
     */
    public bool $restoreConfirmed = false;

    /**
     * The help modal open flag. The `<x-help:modal>` entangles it, and
     * without the property the modal renders visible on page load.
     */
    public bool $showHelpModal = false;

    /**
     * Is the acting user an admin? The backup section and every backup
     * action are admin-only.
     */
    public function isAdmin(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->hasRole('admin');
    }

    /**
     * The tables a backup may cover — the 37 registered tables, including
     * the Spatie role/permission tables (issue #2270).
     *
     * @return list<string>
     */
    public function backupTables(): array
    {
        return app(TableRegistry::class)->tables();
    }

    /**
     * The newest scheduled `backup:create` attempt (issue #2056).
     *
     * The page shows its time and outcome so a missed or failed run is visible
     * without reading logs.
     */
    public function latestBackupRun(): ?BackupRun
    {
        return BackupRun::latestRun();
    }

    /**
     * How long a COMPLETE archive must sit on disk before the page calls it a
     * lost run (#2110, owner decision 3).
     *
     * A run in progress writes its archive BEFORE its `backup_runs` row, so a
     * fresh archive with no row yet is normal; fifteen minutes covers that
     * window without hiding a real bookkeeping failure for long.
     */
    private const BOOKKEEPING_GRACE_MINUTES = 15;

    /**
     * The bookkeeping warnings derived from the scheduled backup directory
     * (issue #2110).
     *
     * The signal is a MISMATCH between the disk and `backup_runs`, never an
     * exception or a log line: the scheduled run's output goes to /dev/null,
     * and since #2082 a failed success-row insert or prune only logs and
     * exits 0 — this page is the only place those failures can surface.
     *
     * @return array{
     *     unrecorded: array{name: string, time: string}|null,
     *     unpruned: int,
     *     retention: int
     * }
     */
    public function scheduledArchiveHealth(): array
    {
        $retention = BackupService::SCHEDULED_RETENTION;
        $backups = app(BackupService::class);
        $latest = $backups->latestScheduledArchive();

        if ($latest === null || ! $this->archiveSettled($latest['modified'])) {
            return ['unrecorded' => null, 'unpruned' => 0, 'retention' => $retention];
        }

        $recordedAt = BackupRun::latestRun()?->created_at?->getTimestamp();

        // No row at all is the same event: a run that never recorded itself.
        $unrecorded = $recordedAt === null || $latest['modified'] > $recordedAt
            ? [
                'name' => $latest['name'],
                'time' => Carbon::createFromTimestamp($latest['modified'])->format('Y-m-d H:i'),
            ]
            : null;

        $archives = $backups->scheduledArchiveCount();

        return [
            'unrecorded' => $unrecorded,
            'unpruned' => $archives > $retention ? $archives : 0,
            'retention' => $retention,
        ];
    }

    /**
     * Is the archive old enough that a run in progress no longer explains it?
     */
    private function archiveSettled(int $modified): bool
    {
        return $modified <= now()->subMinutes(self::BOOKKEEPING_GRACE_MINUTES)->getTimestamp();
    }

    /**
     * Does the chosen target replace the `users` table?
     */
    public function touchesUsers(): bool
    {
        return $this->restoreTarget === 'full' || $this->restoreTarget === 'users';
    }

    /**
     * @return array<string, string>
     */
    protected function rules(): array
    {
        return [
            'backupFile' => 'required|file|mimes:zip|max:204800', // max 200MB
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'backupFile.required' => 'لطفاً یک فایل zip انتخاب کنید.',
            'backupFile.mimes' => 'فرمت فایل باید zip باشد.',
            'backupFile.max' => 'حجم فایل نباید بیشتر از ۲۰۰ مگابایت باشد.',
        ];
    }

    /**
     * Restore an uploaded backup archive.
     *
     * The restore is synchronous and atomic: the service validates the whole
     * file first and then replaces the rows inside ONE transaction, so a
     * broken file changes nothing.
     */
    public function restoreBackup(): void
    {
        // The route and the section are admin-only; the ACTION checks the
        // role again, because a Livewire action can be called directly.
        abort_unless($this->isAdmin(), 403, 'شما دسترسی به بک‌آپ ندارید.');

        // #2047 / owner decision #1: a restore replaces data, so it needs a
        // FRESH password confirmation every time — never a session timestamp
        // from an earlier action. The order is deliberate: role check first,
        // then the step-up gate, then file validation/reading.
        if ($this->confirmPassword === '') {
            $this->openPasswordConfirmation();

            return;
        }

        $this->verifyPasswordConfirmation(remember: false);

        $this->validate();

        $full = $this->restoreTarget === 'full';

        if (! $full && ! in_array($this->restoreTarget, $this->backupTables(), true)) {
            $this->error('جدول انتخاب‌شده معتبر نیست.', position: 'toast-bottom');

            return;
        }

        // Owner decision Q2-(a) / #2270: restoring the accounts replaces
        // them. A per-table `users` restoration revokes the old accounts'
        // role/permission grants together with their API tokens and sessions;
        // a full restoration brings the grant tables and attachment files
        // back from the archive, while API tokens and web sessions are still
        // never part of the backup and stay revoked. Either way the admin
        // has to confirm the warning first.
        if ($this->touchesUsers() && ! $this->restoreConfirmed) {
            $this->error('برای بازگردانی جدول کاربران باید هشدار را تأیید کنید.', position: 'toast-bottom');

            return;
        }

        $path = $this->backupFile?->getRealPath();

        if ($path === null) {
            $this->error('فایلی انتخاب نشده است.', position: 'toast-bottom');

            return;
        }

        try {
            $result = app(RestoreService::class)->restoreArchive($path, $full ? null : $this->restoreTarget);
        } catch (BackupValidationException $e) {
            $this->reset('backupFile', 'restoreConfirmed');
            $this->error($e->getMessage(), position: 'toast-bottom');

            return;
        } catch (RestoreInProgressException $e) {
            // #2324: another restore holds the global restore lock. Nothing
            // was changed; keep the file so the admin can retry once the
            // other run finishes.
            $this->error($e->getMessage(), position: 'toast-bottom');

            return;
        }

        $label = $full
            ? 'همهٔ جدول‌ها'
            : $this->restoreTarget;

        // The log is written AFTER the replacement: a full restore replaces
        // the `activity_logs` table itself, so a log written before would be
        // wiped by the restore.
        ActivityLogService::logAs(
            $this->actorAfterRestore($result),
            'restore',
            null,
            "بازگردانی «{$label}» انجام شد: {$result->rowCount} ردیف."
        );

        $this->reset('backupFile', 'restoreConfirmed');

        $this->success(
            "بازگردانی «{$label}» انجام شد: {$result->rowCount} ردیف.",
            position: 'toast-bottom'
        );
    }

    /**
     * The actor of the restore log.
     *
     * The `users` table may have been replaced by the restore, and the
     * acting admin may not be part of the file. Then the account no longer
     * exists, and a log that pointed at it would violate the foreign key of
     * `activity_logs.user_id` (C9) — so the log is written without an actor.
     */
    private function actorAfterRestore(RestoreResult $result): ?int
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return null;
        }

        if (! in_array('users', $result->tables, true)) {
            return $user->id;
        }

        return DB::table('users')->where('id', $user->id)->exists() ? $user->id : null;
    }
}; ?>

<div class="max-w-2xl mx-auto p-6" dir="rtl">
    <x-header title="بک‌آپ و بازگردانی جداول" separator progress-indicator>
        <x-slot:actions>
            <x-help:button section="tools" wireModel="showHelpModal" />
        </x-slot:actions>
    </x-header>

    <x-help:modal wireModel="showHelpModal" section="tools" />

    <div class="space-y-4">
        <p class="text-sm opacity-70">
            بک‌آپ یک جدول یا همهٔ ۳۷ جدول (شامل نقش‌ها/مجوزها و فایل‌های پیوست) را در یک فایل zip می‌گیرد.
            دانلود با لینک انجام می‌شود و بازگردانی همیشه در یک تراکنش انجام می‌گیرد:
            اگر فایل ایرادی داشته باشد، هیچ تغییری در داده‌ها داده نمی‌شود.
        </p>

        <h2 class="font-bold mb-2">بک‌آپ خودکار</h2>

        @php($latestBackupRun = $this->latestBackupRun())

        <div @class([
            'alert mb-4',
            'alert-info' => $latestBackupRun === null,
            'alert-success' => $latestBackupRun?->status === 'success',
            'alert-warning' => $latestBackupRun?->status === 'warning',
            'alert-error' => $latestBackupRun?->status === 'failure',
        ]) role="status">
            <div>
                <p class="font-bold">آخرین بک‌آپ خودکار (روزانه ساعت ۰۲:۰۰)</p>

                @if($latestBackupRun === null)
                    <p class="text-sm">هنوز هیچ اجرای خودکاری ثبت نشده است.</p>
                @else
                    <p class="text-sm">
                        زمان: {{ $latestBackupRun->created_at?->format('Y-m-d H:i') }} —
                        نتیجه: {{ $latestBackupRun->status === 'success' ? 'موفق' : ($latestBackupRun->status === 'warning' ? 'هشدار' : 'ناموفق') }}
                    </p>

                    @if(in_array($latestBackupRun->status, ['success', 'warning'], true) && $latestBackupRun->archive)
                        <p class="text-sm font-mono text-xs opacity-70">{{ $latestBackupRun->archive }}</p>
                    @endif

                    @if(in_array($latestBackupRun->status, ['failure', 'warning'], true) && $latestBackupRun->message)
                        <p class="text-sm">{{ $latestBackupRun->status === 'failure' ? 'خطا: ' : 'هشدار: ' }}{{ $latestBackupRun->message }}</p>
                    @endif
                @endif

                <p class="text-xs opacity-70 mt-1">
                    @if(filled(config('backup.offhost.disk')))
                        آرشیوهای خودکار پس از ساخت به‌صورت خودکار روی دیسک off-host
                        «{{ config('backup.offhost.disk') }}» کپی می‌شوند.
                    @else
                        آرشیوهای خودکار فقط روی همین سرور نگه داشته می‌شوند؛
                        برای محافظت در برابر از دست رفتن کامل سرور یا دیسک،
                        دیسک off-host را با BACKUP_OFFHOST_DISK پیکربندی کنید.
                    @endif
                </p>
            </div>
        </div>

        @php($archiveHealth = $this->scheduledArchiveHealth())

        @if($archiveHealth['unrecorded'] !== null)
            <div class="alert alert-warning mb-4" role="status">
                <div>
                    <p class="font-bold">آرشیو ثبت‌نشده</p>
                    <p class="text-sm">
                        آرشیو «{{ $archiveHealth['unrecorded']['name'] }}» ({{ $archiveHealth['unrecorded']['time'] }})
                        روی دیسک هست ولی در سوابق اجرای خودکار ثبت نشده است؛
                        یعنی یک اجرای موفق نتوانسته ردیف خود را در «backup_runs» بنویسد.
                    </p>
                </div>
            </div>
        @endif

        @if($archiveHealth['unpruned'] > 0)
            <div class="alert alert-warning mb-4" role="status">
                <div>
                    <p class="font-bold">پاک‌سازی آرشیوهای قدیمی عقب افتاده است</p>
                    <p class="text-sm">
                        {{ $archiveHealth['unpruned'] }} آرشیو کامل در پوشهٔ بک‌آپ خودکار هست،
                        در حالی که سقف نگهداری {{ $archiveHealth['retention'] }} آرشیو است؛
                        احتمالاً پاک‌سازی پس از آخرین اجرا شکست خورده است.
                    </p>
                </div>
            </div>
        @endif

        <h2 class="font-bold mb-2">بک‌آپ (دانلود)</h2>

        <div class="flex flex-wrap gap-2 mb-4">
            <a href="{{ SignedDownload::url('backup.full') }}" class="btn btn-primary btn-sm">
                <x-icon name="o-arrow-down-tray" />
                بک‌آپ کامل
            </a>
        </div>

        <div class="grid gap-2 md:grid-cols-3 mb-6">
            @foreach($this->backupTables() as $backupTable)
                <a href="{{ SignedDownload::url('backup.table', ['table' => $backupTable]) }}"
                   class="btn btn-outline btn-sm justify-between font-mono text-xs"
                   wire:key="backup-table-{{ $backupTable }}">
                    <span>{{ $backupTable }}</span>
                    <x-icon name="o-arrow-down-tray" />
                </a>
            @endforeach
        </div>

        <h2 class="font-bold mb-2">بازگردانی</h2>

        <div class="space-y-3">
            <div>
                <label class="font-bold text-sm">جدول</label>
                <select class="select select-bordered w-full mt-1" wire:model.live="restoreTarget">
                    <option value="full">بازگردانی کامل (همهٔ جدول‌ها)</option>
                    @foreach($this->backupTables() as $backupTable)
                        <option value="{{ $backupTable }}">{{ $backupTable }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="font-bold text-sm">فایل بک‌آپ (zip)</label>
                <input type="file" accept=".zip" class="file-input file-input-bordered w-full mt-1" wire:model="backupFile" />
            </div>

            @if($this->touchesUsers())
                <div class="alert alert-warning" role="alert">
                    <div>
                        @if($restoreTarget === 'users')
                            <p class="font-bold">هشدار: بازگردانی جدول کاربران</p>
                            <p class="text-sm">
                                بازگردانی جدول «users» حساب‌ها را جایگزین می‌کند؛
                                نقش‌ها و مجوزها، توکن‌ها و نشست‌های وب همهٔ حساب‌های پیش از بازگردانی باطل می‌شوند و بازنمی‌گردند
                                (این فایل فقط جدول users را دارد و جداول نقش/مجوز در آن نیست).
                                کاربران اپ موبایل و مرورگر باید دوباره وارد شوند و نقش‌ها باید دستی تخصیص داده شوند؛
                                فقط نشست همین صفحه که بازگردانی از آن اجرا می‌شود باقی می‌ماند.
                                با درایور فایل یا Redis، همهٔ نشست‌های وب — از جمله نشست‌های مهمان — پاک می‌شوند.
                            </p>
                        @else
                            <p class="font-bold">هشدار: بازگردانی کامل</p>
                            <p class="text-sm">
                                بازگردانی کامل همهٔ حساب‌ها را جایگزین می‌کند. جداول نقش/مجوز (Spatie) و فایل‌های پیوست از همان فایل بک‌آپ بازگردانده می‌شوند؛
                                اما توکن‌های API و نشست‌های وب جزو بک‌آپ نیستند و توکن‌ها و نشست‌های وب همهٔ حساب‌های پیش از بازگردانی باطل می‌شوند و بازنمی‌گردند.
                                کاربران اپ موبایل و مرورگر باید دوباره وارد شوند؛
                                فقط نشست همین صفحه که بازگردانی از آن اجرا می‌شود باقی می‌ماند.
                                با درایور فایل یا Redis، همهٔ نشست‌های وب — از جمله نشست‌های مهمان — پاک می‌شوند.
                            </p>
                        @endif
                        <label class="flex items-center gap-2 mt-2">
                            <input type="checkbox" class="checkbox checkbox-sm" wire:model="restoreConfirmed" />
                            <span class="text-sm">این هشدار را خواندم و می‌دانم.</span>
                        </label>
                    </div>
                </div>
            @endif

            <x-button label="بازگردانی" icon="o-arrow-up-tray" wire:click="restoreBackup" class="btn-warning" spinner />
        </div>
    </div>

    {{-- #2047: a restore requires the acting admin's password again, fresh on
         every attempt (owner decision #1). --}}
    <x-modal wire:model="showPasswordConfirmModal" title="تأیید رمز عبور" persistent separator>
        <p class="text-sm opacity-70 mb-3">
            بازگردانی جدول‌ها داده‌ها را جایگزین می‌کند. برای ادامه، رمز عبور حساب خود را دوباره وارد کنید.
        </p>

        <x-input
            label="رمز عبور"
            type="password"
            wire:model="confirmPassword"
            icon="o-key"
            autocomplete="current-password"
        />

        @error('confirmPassword') <span class="text-error text-sm">{{ $message }}</span> @enderror

        <x-slot:actions>
            <x-button label="تأیید و بازگردانی" icon="o-check" class="btn-warning" wire:click="restoreBackup" spinner />
            <x-button label="لغو" icon="o-x-mark" class="btn-ghost" wire:click="cancelPasswordConfirmation" />
        </x-slot:actions>
    </x-modal>
</div>