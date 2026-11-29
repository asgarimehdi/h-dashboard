<?php

namespace App\Support;

use Carbon\Carbon;
use Morilog\Jalali\Jalalian;
use Throwable;

/**
 * The one Jalali *formatting* home (#1840).
 *
 * `JalaliDateRange` owns parsing; this owns rendering. Every display site that
 * used to call `Jalalian::fromCarbon(...)` and then `format('Y/m/d')` inline
 * calls `format()` instead, passing its own format string and its own empty
 * value — the per-site contract (a dash in Blade, `null` in the API, `''` in a
 * CSV, a raw fallback in the disease form) stays with the caller and is never
 * normalised here.
 *
 * `Jalalian::fromCarbon()` is typed against a concrete `Carbon\Carbon`, so an
 * immutable cast or a plain `DateTimeInterface` is materialised through
 * `Carbon::instance()` first — the materialisation
 * `FormatsJalaliDates::formatJalaliOrDash()` has always done.
 *
 * The method is total: a value the Jalali library cannot render (a year outside
 * its range) yields `$empty` instead of throwing out of a Blade loop or an
 * export row mapper.
 */
final class JalaliDateFormatter
{
    /**
     * @param  string|null  $empty  returned for `null` and for values the
     *                              Jalali library cannot render; `null` keeps
     *                              an API resource's JSON shape
     */
    public static function format(
        ?\DateTimeInterface $date,
        string $format = 'Y/m/d',
        ?string $empty = '—',
    ): ?string {
        if ($date === null) {
            return $empty;
        }

        if (! $date instanceof Carbon) {
            $date = Carbon::instance($date);
        }

        try {
            return Jalalian::fromCarbon($date)->format($format);
        } catch (Throwable) {
            return $empty;
        }
    }
}
