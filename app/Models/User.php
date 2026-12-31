<?php

namespace App\Models;

use App\Support\ApiAbilities;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property string $n_code
 * @property string $password
 * @property Carbon|null $email_verified_at
 * @property array<string, mixed> $settings
 * @property string|null $remember_token
 * @property int $session_epoch
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read string $name
 * @property-read string $unit_name
 * @property-read Person|null $person
 * @property-read Unit|null $unit
 * @property-read Collection<int, Unit> $units
 *
 * @method static Builder<static> where(string $column, mixed $value)
 */
class User extends Authenticatable
{
    use HasApiTokens,HasFactory, Notifiable,SoftDeletes;

    // The User model requires this trait
    use HasRoles;

    protected $guard_name = 'web';

    protected $fillable = [
        'n_code',
        'password',
        'settings',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'settings' => 'array',
            'deleted_at' => 'datetime',
        ];
    }

    /**
     * دریافت اطلاعات Person مرتبط با این User.
     * چون کلید خارجی (n_code) در جدول users است، از belongsTo استفاده می‌کنیم.
     */
    public function person(): BelongsTo // <--- تغییر به BelongsTo
    {
        // پارامتر دوم: نام کلید خارجی در جدول users (این جدول)
        // پارامتر سوم: نام کلید مالک (کلید اصلی یا unique) در جدول persons
        return $this->belongsTo(Person::class, 'n_code', 'n_code'); // <--- تغییر به belongsTo
    }

    // Accessor ها به درستی از $this->person استفاده می‌کنند و نیازی به تغییر ندارند
    protected function name(): Attribute
    {
        return Attribute::make(
            get: function () {
                // کلید یکتا برای هر کاربر
                $sessionKey = "user_{$this->id}_display_name";

                // اول از session بخوان
                if (($cached = session($sessionKey)) !== null) {
                    return $cached;
                }

                // دیتابیس — فقط اولین بار بعد از لاگین
                $person = $this->relationLoaded('person')
                    ? $this->person
                    : $this->person()->first();

                $name = $person
                    ? ($person->f_name.' '.$person->l_name)
                    : 'کاربر بدون پروفایل';

                // ذخیره در session — تا لاگ‌اوت
                session([$sessionKey => $name]);

                return $name;
            }
        );
    }

    public function getUnitNameAttribute()
    {
        return $this->person?->unit?->name ?? '-'; // استفاده از nullsafe operator
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /**
     * @return BelongsToMany<Unit, $this>
     */
    public function units(): BelongsToMany
    {
        return $this->belongsToMany(Unit::class, 'user_units')
            ->withPivot('role', 'is_primary')
            ->withTimestamps();
    }

    public function primaryUnit(): ?Unit
    {
        return $this->units()->wherePivot('is_primary', true)->first();
    }

    /**
     * Make the given unit the user's one primary unit (#1803).
     *
     * This is the only sanctioned writer of `user_units.is_primary`:
     * the partial unique index `user_units_one_primary_per_user` allows
     * at most one primary row per user, so the old primary MUST be cleared
     * before the new one is set. The existing pivot `role` is preserved and
     * a missing pivot row is attached as `staff`.
     *
     * #2052: the read-then-write is serialized per user, so two concurrent
     * switches (two admins, an import sync, a transfer) cannot both read the
     * same old primary and have the loser's set hit the unique index.
     */
    public function setPrimaryUnit(Unit|int $unit): void
    {
        $unitId = $unit instanceof Unit ? (int) $unit->getKey() : $unit;

        // The bounded retry is a backstop for a writer that does not take the
        // lock and for a concurrent attach of the same brand-new pivot row.
        for ($attempt = 1; ; $attempt++) {
            try {
                DB::transaction(function () use ($unitId): void {
                    // The users-row lock serializes every writer for this user,
                    // including the first switch on a user with no pivot rows.
                    DB::table('users')
                        ->where('id', $this->getKey())
                        ->lockForUpdate()
                        ->value('id');

                    // Deliberately predicate-free: under READ COMMITTED a
                    // `where is_primary = true` re-evaluates against the row
                    // the competing transaction committed and can lock nothing,
                    // which would leave the race intact. Lock in id order.
                    DB::table('user_units')
                        ->where('user_id', $this->getKey())
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->pluck('id');

                    $current = $this->units()->wherePivot('is_primary', true)->pluck('units.id')->all();

                    if ($current !== []) {
                        $this->units()->updateExistingPivot($current, ['is_primary' => false]);
                    }

                    if (! $this->units()->where('units.id', $unitId)->exists()) {
                        $this->units()->attach($unitId, ['role' => 'staff', 'is_primary' => false]);
                    }

                    $this->units()->updateExistingPivot($unitId, ['is_primary' => true]);
                });

                return;
            } catch (UniqueConstraintViolationException $e) {
                // Laravel's `DB::transaction($cb, $attempts)` does not retry a
                // unique violation (it only retries deadlock/lock-timeout), so
                // the second attempt is explicit. A nested transaction rolls
                // back to its savepoint, leaving an outer caller usable.
                if ($attempt >= 2) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Ticket-specific: the permission half of the ticket read gate
     * (`view_assigned_tickets|view_all_tickets`). #2481: shared by every
     * ticket-notification recipient predicate so the definition cannot drift.
     */
    public const TICKET_VIEW_PERMISSIONS = ['view_assigned_tickets', 'view_all_tickets'];

    /**
     * Query half of the ticket view-permission predicate (#2481). Direct and
     * role-granted permissions both match. The OR is inside a grouped closure
     * so a sibling `whereHas('units', …)` stays ANDed; a user with neither
     * permission matches nothing (fail-closed, no `when()`/empty guard).
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeWithTicketViewPermission(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query->whereHas('permissions', fn (Builder $permissions) => $permissions->whereIn('name', self::TICKET_VIEW_PERMISSIONS))
                ->orWhereHas('roles.permissions', fn (Builder $permissions) => $permissions->whereIn('name', self::TICKET_VIEW_PERMISSIONS));
        });
    }

    /**
     * Boolean half of the same ticket view-permission predicate (#2481).
     * Spatie's `hasAnyPermission()` covers direct and role-granted grants.
     */
    public function hasTicketViewPermission(): bool
    {
        return $this->hasAnyPermission(self::TICKET_VIEW_PERMISSIONS);
    }

    protected $hidden = ['password',
        'settings', 'remember_token', 'session_epoch'];

    /**
     * Derive API token abilities from the user's Spatie permissions.
     *
     * The permission → ability contract lives in {@see ApiAbilities}; this
     * method only supplies the holder's effective permissions (direct and
     * inherited through roles, so an admin gets the full set).
     *
     * @return array<int, string>
     */
    public function getApiTokenAbilities(): array
    {
        return ApiAbilities::forPermissions($this->getAllPermissions());
    }

    /**
     * National code with the middle digits masked (first 3 + last 2 visible).
     *
     * Shared by `/api/me` and `/api/user` so the two self-scoped payloads
     * cannot drift into exposing the raw code on one of them.
     */
    public function maskedNCode(): string
    {
        $nCode = (string) $this->n_code;

        return strlen($nCode) <= 5
            ? str_repeat('*', strlen($nCode))
            : substr($nCode, 0, 3).str_repeat('*', strlen($nCode) - 5).substr($nCode, -2);
    }
}
