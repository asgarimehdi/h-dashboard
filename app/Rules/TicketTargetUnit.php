<?php

namespace App\Rules;

use App\Models\Unit;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;

/**
 * The destination unit of a ticket — for both `tickets.create::saveTicket()`
 * and the two inbox forwarding paths (`forward()` and `submitAction()`).
 *
 * Issue #818: `exists:units,id` was the whole target-side check, so a ticket
 * could be routed to any unit in the system — including one that is
 * `can_receive_tickets = false` or `is_active = false`, and including a unit
 * the caller has no relation to. Forwarding is legitimately cross-unit, so the
 * constraint is *eligibility*, not accessibility.
 *
 * The decision (issue #818, correction 4 — "extract the dropdown's rule" and
 * "require `is_active`" were two different rules and only one was chosen):
 * a destination must be BOTH `can_receive_tickets` AND `is_active`, which is
 * the stricter of the two pickers and the only rule every surface can share.
 * `tickets.create`'s picker already filtered both; the inbox dropdown filtered
 * only `can_receive_tickets`, so it is aligned to this rule.
 */
class TicketTargetUnit implements ValidationRule
{
    /**
     * The one destination predicate (#2139): a unit may receive a ticket when
     * it BOTH accepts tickets and is active.
     *
     * `GET /api/tickets/target-units` builds its picker from this exact query,
     * so the list and the validator cannot drift apart. Do not inline the two
     * flags anywhere else — call this method.
     *
     * @return Builder<Unit>
     */
    public static function eligibleUnits(): Builder
    {
        return Unit::query()
            ->where('can_receive_tickets', true)
            ->where('is_active', true);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Absence is `required`'s job, not ours — do not double-report it.
        if ($value === null || $value === '') {
            return;
        }

        // #2173: the raw client value used to reach `whereKey()` unchecked.
        // PostgreSQL raises `22P02` on `bigint = 'abc'` and an array value
        // raises `Illegal operator and value combination` — both surfaced as a
        // 500. Only canonical decimal integers pass; `is_numeric()` is not
        // enough because it accepts `"12.5"` and `"1e3"`, which fail the same
        // cast on PostgreSQL. Cast before the query so the DB never sees a
        // string (#1777/#1811/#2152 pattern).
        if (filter_var($value, FILTER_VALIDATE_INT) === false) {
            $fail('واحد انتخابی معتبر نیست.');

            return;
        }

        $unitId = (int) $value;
        $unit = Unit::query()->whereKey($unitId)->first();

        if (! $unit) {
            $fail('واحد انتخابی معتبر نیست.');

            return;
        }

        // Re-run the shared predicate (one definition) instead of copying its
        // two flags here; the per-flag messages below keep the 422 contract.
        if (! self::eligibleUnits()->whereKey($unit->getKey())->exists()) {
            if (! $unit->can_receive_tickets) {
                $fail('این واحد امکان دریافت تیکت ندارد.');

                return;
            }

            $fail('این واحد غیرفعال است.');
        }
    }
}
