<?php

namespace App\Models;

use Database\Factories\PatientFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $kod_melli
 * @property string $first_name
 * @property string $last_name
 * @property Carbon|null $birth_date
 * @property string $gender
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, DiseaseCase> $diseaseCases
 *
 * @method static Builder<static> visibleTo(array<int> $accessibleUnitIds)
 * @method static Builder<static> registryVisibleTo(array<int> $accessibleUnitIds)
 */
class Patient extends Model
{
    /** @use HasFactory<PatientFactory> */
    use HasFactory;

    protected $fillable = [
        'kod_melli',
        'first_name',
        'last_name',
        'birth_date',
        'gender',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'birth_date' => 'date',
    ];

    /** @return HasMany<DiseaseCase, $this> */
    public function diseaseCases(): HasMany
    {
        return $this->hasMany(DiseaseCase::class);
    }

    /** Display name — the identity fields are exactly first + last (#1243). */
    public function fullName(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }

    /** Persian label for the stored English enum (`male`/`female`). */
    public function genderLabel(): string
    {
        return match ($this->gender) {
            'male' => 'مرد',
            'female' => 'زن',
            default => $this->gender,
        };
    }

    /**
     * Patients reachable through a visible case — the strict, case-derived
     * predicate (#1919). Registry reads use `registryVisibleTo()` instead;
     * this one stays the reference predicate for the case path and tests
     * (ADR 0003).
     *
     * @param  Builder<Patient>  $query
     * @param  array<int>  $accessibleUnitIds
     * @return Builder<Patient>
     */
    public function scopeVisibleTo(Builder $query, array $accessibleUnitIds): Builder
    {
        return $query->whereHas('diseaseCases', function (Builder $q) use ($accessibleUnitIds): void {
            DiseaseCase::applyVisibility($q, $accessibleUnitIds);
        });
    }

    /**
     * Patients attributable to the actor's units, plus patients not yet
     * attributable to any unit (no case). An empty scope is fail-closed.
     *
     * ADR 0003: a patient with cases is visible only through a visible case;
     * a caseless patient has no unit to restrict, so it stays readable and
     * the first case can be attached. The explicit `[]` guard is required:
     * `applyVisibility([])` alone is `0 = 1`, but the `whereDoesntHave`
     * branch would reopen the result to every caseless patient.
     *
     * @param  Builder<Patient>  $query
     * @param  array<int>  $accessibleUnitIds
     * @return Builder<Patient>
     */
    public function scopeRegistryVisibleTo(Builder $query, array $accessibleUnitIds): Builder
    {
        if ($accessibleUnitIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $q) use ($accessibleUnitIds): void {
            $q->whereDoesntHave('diseaseCases')
                ->orWhereHas('diseaseCases', function (Builder $c) use ($accessibleUnitIds): void {
                    DiseaseCase::applyVisibility($c, $accessibleUnitIds);
                });
        });
    }
}
