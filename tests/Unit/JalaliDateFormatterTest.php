<?php

namespace Tests\Unit;

use App\Support\JalaliDateFormatter;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DateTime;
use DateTimeImmutable;
use Tests\TestCase;

/**
 * Issue #1840 — the one Jalali *formatting* home.
 *
 * Every display site used to spell `Jalalian::fromCarbon($x)->format('Y/m/d')`
 * inline, with null handling drifting per site. These cases pin the shared
 * helper's contract: the caller keeps its own format string and its own empty
 * value, and a value the Jalali library cannot render degrades to that empty
 * value instead of throwing out of a Blade loop or an export row mapper.
 */
covers(JalaliDateFormatter::class);

class JalaliDateFormatterTest extends TestCase
{
    public function test_null_returns_the_default_dash(): void
    {
        $this->assertSame('—', JalaliDateFormatter::format(null));
    }

    public function test_null_returns_the_callers_empty_value(): void
    {
        $this->assertSame('', JalaliDateFormatter::format(null, 'Y/m/d', ''));
        $this->assertNull(JalaliDateFormatter::format(null, 'Y/m/d', null));
    }

    public function test_a_carbon_date_renders_the_default_jalali_format(): void
    {
        $this->assertSame('1404/11/19', JalaliDateFormatter::format(Carbon::parse('2026-02-08')));
    }

    public function test_a_carbon_immutable_date_renders_identically(): void
    {
        $this->assertSame('1404/11/19', JalaliDateFormatter::format(CarbonImmutable::parse('2026-02-08')));
    }

    public function test_plain_datetime_instances_render_identically(): void
    {
        $this->assertSame('1404/11/19', JalaliDateFormatter::format(new DateTime('2026-02-08')));
        $this->assertSame('1404/11/19', JalaliDateFormatter::format(new DateTimeImmutable('2026-02-08')));
    }

    public function test_the_callers_format_string_is_respected(): void
    {
        $date = Carbon::parse('2026-02-08 13:45:07');

        $this->assertSame('1404/11/19 13:45:07', JalaliDateFormatter::format($date, 'Y/m/d H:i:s'));
        $this->assertSame('1404/11/19 13:45', JalaliDateFormatter::format($date, 'Y/m/d H:i'));
    }

    public function test_the_dashboard_chart_m_d_format_is_preserved(): void
    {
        $this->assertSame('09/04', JalaliDateFormatter::format(Carbon::parse('2026-11-25'), 'm/d'));
    }

    public function test_an_unrenderable_value_degrades_to_the_empty_value(): void
    {
        $this->assertSame('—', JalaliDateFormatter::format(Carbon::create(0, 1, 1)));
        $this->assertNull(JalaliDateFormatter::format(Carbon::create(0, 1, 1), 'Y/m/d', null));
    }
}
