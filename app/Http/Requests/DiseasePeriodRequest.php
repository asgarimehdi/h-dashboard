<?php

namespace App\Http\Requests;

use App\Models\Unit;
use App\Rules\StrictInteger;
use App\Support\JalaliDateRange;
use Carbon\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use InvalidArgumentException;
use Morilog\Jalali\Jalalian;

/**
 * Shared validation for the two aggregate disease endpoints (issue #1245).
 *
 * `disease` is required but "active" is not a read condition: the catalogue
 * endpoint hides inactive rows, while `stats`/`map` must still show the
 * historical cases of a disease that was switched off (decision 16/§3.2).
 *
 * `from`/`to` are Jalali `Y/m/d` only (decision د) and parsed strictly, so an
 * impossible date is a 422 instead of a silent normalisation. The requested
 * window is evaluated at Jalali-month granularity (#2430).
 */
class DiseasePeriodRequest extends UnitScopedRequest
{
    /**
     * Maximum inclusive Jalali months in one requested period (#2485).
     */
    public const MAX_PERIOD_MONTHS = 60;

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'disease' => ['required', 'bail', new StrictInteger, Rule::exists('diseases', 'id')],
            'from' => ['nullable', 'string', 'regex:/^\d{4}\/\d{2}\/\d{2}$/'],
            'to' => ['nullable', 'string', 'regex:/^\d{4}\/\d{2}\/\d{2}$/'],
            'unit_id' => ['nullable', 'bail', new StrictInteger, Rule::exists('units', 'id')],
        ];
    }

    /**
     * The optional organizational sub-scope root (#2432), or null for the
     * caller's whole accessible scope.
     */
    public function unitId(): ?int
    {
        $value = $this->input('unit_id');

        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * The unit ids an aggregate query may read: the caller's accessible scope,
     * narrowed to the requested unit's subtree when `unit_id` is present.
     *
     * The requested unit itself must be accessible — an out-of-scope id fails
     * closed to an empty set even when some descendant happens to be in scope.
     * The subtree is always intersected with `accessibleIds()`, so the filter
     * can only narrow the caller's visibility and never widen it.
     *
     * @return array<int, int>
     */
    public function scopedAccessibleIds(): array
    {
        $accessible = array_map('intval', $this->accessibleIds());
        $unitId = $this->unitId();

        if ($unitId === null) {
            return $accessible;
        }

        if (! in_array($unitId, $accessible, true)) {
            return [];
        }

        $subtree = Unit::descendantIds([$unitId])
            ->map(fn ($id): int => (int) $id)
            ->all();

        return array_values(array_intersect($subtree, $accessible));
    }

    /**
     * Strict Jalali parsing and the `from <= to` ordering, after the shape
     * rules have run.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                foreach (['from', 'to'] as $field) {
                    $value = $this->boundInput($field);

                    if ($value !== null && JalaliDateRange::parseStrict($value) === null) {
                        $validator->errors()->add($field, 'تاریخ وارد شده معتبر نیست.');
                    }
                }

                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $from = JalaliDateRange::parseStrict($this->boundInput('from'));
                $to = JalaliDateRange::parseStrict($this->boundInput('to'));

                if ($from !== null && $to !== null && $from->gt($to)) {
                    $validator->errors()->add('to', 'تاریخ پایان نباید قبل از تاریخ شروع باشد.');

                    return;
                }

                $bounds = $this->periodBounds();

                if ($bounds['from']->gt($bounds['to'])) {
                    $validator->errors()->add(
                        $this->periodErrorField(),
                        'بازه‌ی زمانی نباید وارونه باشد.'
                    );

                    return;
                }

                $fromMonth = Jalalian::fromCarbon($bounds['from']);
                $toMonth = Jalalian::fromCarbon($bounds['to']);
                $months = ($toMonth->getYear() * 12 + $toMonth->getMonth())
                    - ($fromMonth->getYear() * 12 + $fromMonth->getMonth()) + 1;

                if ($months > self::MAX_PERIOD_MONTHS) {
                    $validator->errors()->add(
                        $this->periodErrorField(),
                        sprintf('بازه‌ی زمانی نباید بیشتر از %d ماه باشد.', self::MAX_PERIOD_MONTHS)
                    );
                }
            },
        ];
    }

    /**
     * The supplied bound a period error is attached to: `from` only when it is
     * the sole supplied bound, otherwise `to`; never an absent field.
     */
    private function periodErrorField(): string
    {
        return $this->boundInput('from') !== null && $this->boundInput('to') === null
            ? 'from'
            : 'to';
    }

    /**
     * The inclusive day bounds of the request, snapped to Jalali months.
     *
     * Defaults to the current Persian year — computed, never hard-coded — and
     * Esfand's length comes from the calendar, so 29/30 is right in both leap
     * and non-leap years. Every supplied bound is then widened to its full
     * Jalali month (#2430): `from` becomes the first day of its month and `to`
     * the last day of its month, so a one-day window returns the same payload
     * as the whole month and cannot be used for temporal differencing.
     *
     * @return array{from: Carbon, to: Carbon}
     */
    public function periodBounds(): array
    {
        $year = Jalalian::fromCarbon(Carbon::now())->getYear();

        $from = JalaliDateRange::parseStrict(
            $this->boundInput('from') ?? sprintf('%04d/01/01', $year)
        );
        $to = JalaliDateRange::parseStrict(
            $this->boundInput('to') ?? sprintf('%04d/12/%02d', $year, $this->esfandLength($year))
        );

        if ($from === null || $to === null) {
            throw new InvalidArgumentException('The disease period is not a valid Jalali range.');
        }

        return [
            'from' => $this->snapToMonth($from, false),
            'to' => $this->snapToMonth($to, true),
        ];
    }

    /**
     * Snap one bound to the first or last day of its Jalali month.
     */
    private function snapToMonth(Carbon $date, bool $endOfMonth): Carbon
    {
        $jalali = Jalalian::fromCarbon($date);
        $year = $jalali->getYear();
        $month = $jalali->getMonth();
        $day = $endOfMonth ? (new Jalalian($year, $month, 1))->getMonthDays() : 1;

        return (new Jalalian($year, $month, $day))->toCarbon();
    }

    /**
     * A validated bound, or null when the caller omitted it.
     */
    private function boundInput(string $field): ?string
    {
        $value = $this->input($field);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Days in Esfand of the given year (29 or 30).
     */
    private function esfandLength(int $year): int
    {
        return (new Jalalian($year, 12, 1))->getMonthDays();
    }
}
