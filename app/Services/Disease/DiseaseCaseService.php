<?php

namespace App\Services\Disease;

use App\Models\Disease;
use App\Models\DiseaseCase;
use App\Models\Patient;
use App\Services\ActivityLogService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Create/update/delete disease cases (spec §3.4, §4).
 *
 * No `auth()` / `session()` here: the recorder unit and the accessible unit
 * ids are arguments, so the same service is usable from a queue worker
 * (#836's warning). Every write is audited with non-clinical metadata only —
 * never `fields`, the patient's name or the national code.
 */
final class DiseaseCaseService
{
    public function __construct(private readonly DiseaseFieldValidator $fieldValidator) {}

    /**
     * @param  array{patient_id?: int, disease_id?: int, subject_unit_id?: int, diagnosed_at?: string, recorded_at?: string|null, fields?: mixed}  $data
     * @param  array<int>  $accessibleUnitIds
     */
    public function create(array $data, int $recorderUnitId, array $accessibleUnitIds): DiseaseCase
    {
        try {
            return DB::transaction(function () use ($data, $recorderUnitId, $accessibleUnitIds): DiseaseCase {
                $subjectUnitId = $this->accessibleSubjectUnit($data['subject_unit_id'] ?? null, $accessibleUnitIds);

                // Lock order: patient, then disease. The patient row serializes
                // concurrent writers for the same patient, so the registry
                // visibility check below runs against the latest committed row
                // (ADR 0003). The disease row serializes against disease/field
                // definition edits.
                $patientId = $this->existingPatientId($data['patient_id'] ?? null, $accessibleUnitIds);
                $disease = $this->activeDisease($data['disease_id'] ?? null);

                $diagnosedAt = $this->dateValue($data['diagnosed_at'] ?? null, 'diagnosed_at', true);
                $recordedAt = $this->dateValue($data['recorded_at'] ?? null, 'recorded_at', false)
                    ?? now()->format('Y-m-d');

                $this->assertRecordedOnOrAfterDiagnosed($diagnosedAt, $recordedAt);

                $fields = $this->validatedFields($disease, $data['fields'] ?? []);

                $case = new DiseaseCase;
                $case->fill([
                    'patient_id' => $patientId,
                    'disease_id' => $disease->id,
                    'unit_id' => $recorderUnitId,
                    'subject_unit_id' => $subjectUnitId,
                    'diagnosed_at' => $diagnosedAt,
                    'recorded_at' => $recordedAt,
                    'fields' => $fields,
                ]);

                $payload = [
                    'patient_id' => $patientId,
                    'disease_id' => $disease->id,
                    'unit_id' => $recorderUnitId,
                    'subject_unit_id' => $subjectUnitId,
                    'diagnosed_at' => $diagnosedAt,
                    'recorded_at' => $recordedAt,
                ];

                $case->save();
                ActivityLogService::log('created', $case, 'ثبت کیس بیماری', null, $payload);

                return $case;
            });
        } catch (QueryException $e) {
            $this->translateDuplicate($e);
        }
    }

    /**
     * Only `disease_id` is optional: when the key is absent the case keeps its
     * stored disease (#1299). Every other clinical key is required — an absent
     * `fields` still replaces the stored fields with an empty set, and
     * `recorded_at` keeps its stored value.
     *
     * @param  array{patient_id?: int, disease_id?: int, subject_unit_id?: int, diagnosed_at?: string, recorded_at?: string|null, fields?: mixed}  $data
     * @param  array<int>  $accessibleUnitIds
     */
    public function update(int $caseId, array $data, array $accessibleUnitIds): DiseaseCase
    {
        try {
            return DB::transaction(function () use ($caseId, $data, $accessibleUnitIds): DiseaseCase {
                // Lock the case first; the visibility predicate is re-evaluated
                // on the locked row, so a concurrent delete or a move out of
                // scope leaves no row and fails with ModelNotFoundException.
                $case = DiseaseCase::visibleTo($accessibleUnitIds)
                    ->whereKey($caseId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $oldPatientId = (int) $case->patient_id;
                $submittedPatientId = $this->numericId($data['patient_id'] ?? null);
                $this->lockPatientRows([$oldPatientId, $submittedPatientId]);
                $patientId = $this->existingPatientId($data['patient_id'] ?? null, $accessibleUnitIds);

                $oldDiseaseId = (int) $case->disease_id;
                $newDiseaseId = $this->submittedDiseaseId($data, $case);
                $this->lockDiseaseRows([$oldDiseaseId, $newDiseaseId]);
                $diseaseIsChanging = $newDiseaseId !== $oldDiseaseId;
                $disease = $this->activeDisease($newDiseaseId, $diseaseIsChanging);

                $subjectUnitId = $this->accessibleSubjectUnit($data['subject_unit_id'] ?? null, $accessibleUnitIds);

                $diagnosedAt = $this->dateValue($data['diagnosed_at'] ?? null, 'diagnosed_at', true);
                $recordedAt = $this->dateValue($data['recorded_at'] ?? null, 'recorded_at', false)
                    ?? $case->recorded_at->format('Y-m-d');

                $this->assertRecordedOnOrAfterDiagnosed($diagnosedAt, $recordedAt);

                $validatedFields = $this->validatedFields($disease, $data['fields'] ?? []);

                // #1242/#2329: stored keys with no active definition are
                // historical read-only values. Derive them from the LOCKED row
                // and fold the merge into this same transaction/write so a
                // second save cannot fail after the edit already committed.
                $storedFields = $case->fields ?? [];
                $activeKeys = $disease->fieldDefs->pluck('field_key')->all();
                $orphanFields = array_diff_key($storedFields, array_flip($activeKeys));
                $fields = $orphanFields + $validatedFields;

                $oldPayload = $this->auditPayload($case);

                // `unit_id` (the recorder) is deliberately not filled: it is server state.
                $case->fill([
                    'patient_id' => $patientId,
                    'disease_id' => $disease->id,
                    'subject_unit_id' => $subjectUnitId,
                    'diagnosed_at' => $diagnosedAt,
                    'recorded_at' => $recordedAt,
                    'fields' => $fields,
                ]);

                $newPayload = $this->auditPayload($case);

                $case->save();
                ActivityLogService::log('updated', $case, 'ویرایش کیس بیماری', $oldPayload, $newPayload);

                return $case;
            });
        } catch (QueryException $e) {
            $this->translateDuplicate($e);
        }
    }

    /** @param array<int> $accessibleUnitIds */
    public function delete(int $caseId, array $accessibleUnitIds): void
    {
        DB::transaction(function () use ($caseId, $accessibleUnitIds): void {
            $case = DiseaseCase::visibleTo($accessibleUnitIds)
                ->whereKey($caseId)
                ->lockForUpdate()
                ->firstOrFail();

            $payload = $this->auditPayload($case);

            $case->delete();
            ActivityLogService::log('deleted', $case, 'حذف کیس بیماری', $payload, null);
        });
    }

    /**
     * @param  array<int>  $accessibleUnitIds
     */
    private function accessibleSubjectUnit(mixed $unitId, array $accessibleUnitIds): int
    {
        $subjectUnitId = is_numeric($unitId) ? (int) $unitId : 0;
        $accessible = array_map(intval(...), $accessibleUnitIds);

        if (! in_array($subjectUnitId, $accessible, true)) {
            throw ValidationException::withMessages([
                'subject_unit_id' => 'واحد بیمار باید در محدودهٔ دسترسی شما باشد.',
            ]);
        }

        return $subjectUnitId;
    }

    /**
     * ADR 0003 / B1: the patient must be in the registry scope (visible case,
     * or no case yet). A patient whose cases are all outside the actor's
     * units is rejected exactly like a missing one — no existence oracle, and
     * no promotion of a patient into a unit that cannot see them.
     *
     * The patient row is locked FOR UPDATE before the scope check: every case
     * writer serializes on it, so a caseless patient cannot receive two first
     * cases from units whose scopes do not overlap.
     *
     * @param  array<int>  $accessibleUnitIds
     */
    private function existingPatientId(mixed $patientId, array $accessibleUnitIds): int
    {
        $id = $this->numericId($patientId);

        if ($id === 0) {
            throw ValidationException::withMessages([
                'patient_id' => 'بیمار انتخاب‌شده یافت نشد.',
            ]);
        }

        $patient = Patient::query()->whereKey($id)->lockForUpdate()->first();

        if (! $patient instanceof Patient
            || ! Patient::registryVisibleTo($accessibleUnitIds)->whereKey($id)->exists()) {
            throw ValidationException::withMessages([
                'patient_id' => 'بیمار انتخاب‌شده یافت نشد.',
            ]);
        }

        return $id;
    }

    private function numericId(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * Acquire patient row locks in ascending id order so concurrent writers
     * touching the same pair can never deadlock.
     *
     * @param  array<int>  $ids
     */
    private function lockPatientRows(array $ids): void
    {
        $this->lockRows(Patient::query(), $ids);
    }

    /**
     * @param  array<int>  $ids
     */
    private function lockDiseaseRows(array $ids): void
    {
        $this->lockRows(Disease::query(), $ids);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<int>  $ids
     */
    private function lockRows(Builder $query, array $ids): void
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return;
        }

        sort($ids);

        $query->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');
    }

    /**
     * An absent `disease_id` keeps the stored disease; a present one must be a
     * positive integer id. Everything else (null, 0, negative, '', 'abc',
     * 12.9, '1e3') resolves to 0 and is rejected by activeDisease() with the
     * same `disease_id` error — never a silent fallback (#1299).
     *
     * @param  array<string, mixed>  $data
     */
    private function submittedDiseaseId(array $data, DiseaseCase $case): int
    {
        if (! array_key_exists('disease_id', $data)) {
            return (int) $case->disease_id;
        }

        $value = $data['disease_id'];

        if (is_string($value) && ctype_digit(trim($value))) {
            $value = (int) trim($value);
        }

        return is_int($value) && $value > 0 ? $value : 0;
    }

    private function activeDisease(mixed $diseaseId, bool $mustBeActive = true): Disease
    {
        $id = $this->numericId($diseaseId);
        // Only active definitions are part of the write contract: the form never
        // renders an inactive one (BuildsDiseaseCaseForm::fieldDefsFor()), so
        // validating against it would make the disease unwritable (#1852). Stored
        // values of inactive keys are history, carried forward by the edit screen
        // (disease/index.blade.php:298-301), never re-validated here.
        //
        // The disease row is locked FOR UPDATE before its field defs are read:
        // definition edits lock the same row, so the defs cannot change between
        // this validation and the case insert/update.
        $disease = $id > 0
            ? Disease::query()->whereKey($id)->lockForUpdate()->first()
            : null;

        if (! $disease instanceof Disease) {
            throw ValidationException::withMessages([
                'disease_id' => 'بیماری انتخاب‌شده یافت نشد.',
            ]);
        }

        if ($mustBeActive && ! $disease->is_active) {
            throw ValidationException::withMessages([
                'disease_id' => 'ثبت کیس جدید برای بیماری غیرفعال مجاز نیست.',
            ]);
        }

        $disease->setRelation(
            'fieldDefs',
            $disease->fieldDefs()->where('is_active', true)->get(),
        );

        return $disease;
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedFields(Disease $disease, mixed $fields): array
    {
        if (! is_array($fields)) {
            throw ValidationException::withMessages([
                'fields' => 'ساختار فیلدهای کیس معتبر نیست.',
            ]);
        }

        return $this->fieldValidator->validate($disease->fieldDefs, $fields);
    }

    private function dateValue(mixed $value, string $key, bool $required): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            $value = $value->format('Y-m-d');
        }

        if ($value === null || (is_string($value) && trim($value) === '')) {
            if ($required) {
                throw ValidationException::withMessages([$key => 'تاریخ الزامی است.']);
            }

            return null;
        }

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            throw ValidationException::withMessages([$key => 'تاریخ واردشده معتبر نیست.']);
        }

        $date = null;

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value);
        } catch (Throwable) {
            // Falls through to the shared error below.
        }

        if (! $date instanceof Carbon || $date->format('Y-m-d') !== $value) {
            throw ValidationException::withMessages([$key => 'تاریخ واردشده معتبر نیست.']);
        }

        if ($value > now()->toDateString()) {
            throw ValidationException::withMessages([$key => 'تاریخ نمی‌تواند در آینده باشد.']);
        }

        return $value;
    }

    /**
     * Diagnosis can never post-date recording. Both values are canonical
     * `Y-m-d` strings, so the comparison is chronological.
     *
     * The null guard is unreachable at both call sites (`diagnosed_at` is
     * required; `recorded_at` is defaulted/stored) and exists only to narrow
     * the `?string` return of dateValue() for PHPStan.
     */
    private function assertRecordedOnOrAfterDiagnosed(?string $diagnosedAt, ?string $recordedAt): void
    {
        if ($diagnosedAt === null || $recordedAt === null) {
            return;
        }

        if ($diagnosedAt > $recordedAt) {
            throw ValidationException::withMessages([
                'recorded_at' => 'تاریخ ثبت نمی‌تواند قبل از تاریخ تشخیص باشد.',
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function auditPayload(DiseaseCase $case): array
    {
        return [
            'patient_id' => (int) $case->patient_id,
            'disease_id' => (int) $case->disease_id,
            'unit_id' => (int) $case->unit_id,
            'subject_unit_id' => (int) $case->subject_unit_id,
            'diagnosed_at' => $case->diagnosed_at->format('Y-m-d'),
            'recorded_at' => $case->recorded_at->format('Y-m-d'),
        ];
    }

    private function translateDuplicate(QueryException $e): never
    {
        if (($e->errorInfo[0] ?? null) === '23505') {
            throw ValidationException::withMessages([
                'duplicate' => 'برای این بیمار در این بیماری و تاریخ تشخیص قبلاً کیس ثبت شده است.',
            ]);
        }

        throw $e;
    }
}
