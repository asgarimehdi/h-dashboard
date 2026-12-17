<?php

namespace App\Http\Requests;

use App\Rules\PerPage;
use App\Rules\StrictInteger;
use Carbon\Carbon;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Validation\Validator;

/**
 * Validation for `GET /api/todos` (issue #2146).
 *
 * The list filter used to expose only the Gregorian `date` and `month`+`year`
 * pair, so a Persian-calendar client had to issue two Gregorian month requests
 * and merge/filter them client-side. `from`/`to` add an inclusive Gregorian
 * `Y-m-d` window on `start_at`; `date`/`month`/`year` stay untouched.
 *
 * The new parameters are deliberately strict:
 * - both bounds or neither (a lone bound is a 422, unlike a lone `month`/`year`
 *   which stays the documented 200 no-op);
 * - `Y-m-d` only, so a Jalali `1405/08/02` or a timestamp is a 422 instead of
 *   the silent 200-with-0-rows the legacy `date` filter produces;
 * - `to >= from`, and at most 62 calendar days including both ends;
 * - never combined with `date`/`month`/`year`: two start-date windows in one
 *   request have no obvious meaning, so the ambiguity is refused.
 */
#[QueryParameter('per_page', type: 'integer', description: 'Number of results per page (1-100). Defaults to 15.', default: 15, infer: false)]
class TodoIndexRequest extends UnitScopedRequest
{
    /**
     * Inclusive calendar-day cap, both ends counted.
     */
    public const MAX_RANGE_DAYS = 62;

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'date' => ['sometimes', 'nullable', 'date'],
            'month' => ['sometimes', 'nullable', 'numeric', 'between:1,12', 'digits_between:1,2'],
            'year' => ['sometimes', 'nullable', 'numeric', 'between:1,9999'],
            'from' => ['sometimes', 'nullable', 'date', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date', 'date_format:Y-m-d'],
            'per_page' => ['sometimes', new StrictInteger, new PerPage(100)],
        ];
    }

    /**
     * Ordering, the inclusive cap and the conflict with the legacy filters,
     * after the shape rules have run.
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

                $from = $this->boundInput('from');
                $to = $this->boundInput('to');

                if ($from === null && $to === null) {
                    return;
                }

                // Both bounds or neither. An empty `?from=` is the same no-op as
                // an empty `?date=`; a lone real bound is a mistake, not a
                // half-window silently widened to infinity.
                if ($from === null || $to === null) {
                    $missing = $from === null ? 'from' : 'to';
                    $validator->errors()->add(
                        $missing,
                        'The from and to parameters must be supplied together.',
                    );

                    return;
                }

                if ($this->filled('date') || $this->filled('month') || $this->filled('year')) {
                    $validator->errors()->add(
                        'from',
                        'The from/to range cannot be combined with the date, month or year filters.',
                    );

                    return;
                }

                $fromDate = Carbon::createFromFormat('!Y-m-d', $from);
                $toDate = Carbon::createFromFormat('!Y-m-d', $to);

                if ($toDate->lt($fromDate)) {
                    $validator->errors()->add('to', 'The to date must be after or equal to the from date.');

                    return;
                }

                // Both ends count: from=day 1, to=day 62 is exactly the cap.
                if ((int) $fromDate->diffInDays($toDate) + 1 > self::MAX_RANGE_DAYS) {
                    $validator->errors()->add(
                        'to',
                        'The from/to range may not be greater than '.self::MAX_RANGE_DAYS.' days.',
                    );
                }
            },
        ];
    }

    /**
     * The validated inclusive day bounds, or null when the pair was omitted.
     *
     * @return array{from: Carbon, to: Carbon}|null
     */
    public function rangeBounds(): ?array
    {
        $from = $this->boundInput('from');
        $to = $this->boundInput('to');

        if ($from === null || $to === null) {
            return null;
        }

        return [
            'from' => Carbon::createFromFormat('!Y-m-d', $from)->startOfDay(),
            'to' => Carbon::createFromFormat('!Y-m-d', $to)->endOfDay(),
        ];
    }

    /**
     * A validated bound, or null when the caller omitted it.
     */
    private function boundInput(string $field): ?string
    {
        $value = $this->input($field);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
