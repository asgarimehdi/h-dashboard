<?php

namespace Database\Seeders;

use App\Models\Todo;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use RuntimeException;

class TodoSeeder extends Seeder
{
    /**
     * This seeder fabricates demo todos attributed to real staff accounts, so
     * it has no business running in production (#2322).
     *
     * DatabaseSeeder asks this before calling the seeder, so the refusal in
     * run() cannot abort the reference-data batch of a production
     * `php artisan migrate --seed`. The decision intentionally lives here and
     * not at the call site.
     */
    public static function isAllowed(): bool
    {
        return ! app()->isProduction();
    }

    public function run(): void
    {
        if (! self::isAllowed()) {
            throw new RuntimeException(
                'TodoSeeder is disabled in production: it seeds demo todos. '
                .'اجرای TodoSeeder در محیط production مسدود است (#2322).'
            );
        }

        $users = User::with('person')->get();

        if ($users->isEmpty()) {
            return;
        }

        $now = Carbon::now();

        // Spread over the last 60 days instead of the current month. The
        // daily-window specs (tests/e2e/reports/daily-window.spec.ts, issue
        // #736) assert that a day with no rows is present inside the last
        // 7/14/30 days; a month-only spread left no zero day at all from the
        // 14th of the month onward, because the whole window then sat inside
        // the seeded days 1..28 — the spec was red on 2026-11-14 for that
        // reason alone.
        $earliest = $now->copy()->subDays(59)->startOfDay();

        // 50 Persian todo titles
        $titles = [
            'جلسه برنامه‌ریزی هفتگی',
            'بررسی گزارش عملکرد ماهانه',
            'آموزش نیروهای جدید واحد',
            'نشست فنی تیم توسعه',
            'ارائه گزارش پیشرفت پروژه',
            'بازرسی تجهیزات و سخت‌افزارها',
            'به‌روزرسانی مستندات فنی',
            'جلسه هماهنگی بین واحدها',
            'بررسی درخواست‌های جاری کاربران',
            'طراحی فرآیند جدید ثبت‌نام',
            'ارزیابی عملکرد پرسنل',
            'پیگیری مسائل فنی گزارش‌شده',
            'تهیه بودجه پیشنهادی سال آینده',
            'بررسی اسناد مالی و حسابداری',
            'هماهنگی با واحدهای ستادی',
            'شناسایی نیازهای آموزشی پرسنل',
            'تهیه برنامه زمان‌بندی پروژه‌ها',
            'بررسی عملکرد شبکه و سرورها',
            'جلسه شورای فنی هفتگی',
            'انجام تست‌های امنیتی سیستم',
            'بررسی لاگ‌های خطای سرور',
            'به‌روزرسانی پچ‌های امنیتی',
            'بررسی بک‌آپ‌های دیتابیس',
            'تنظیم مجدد فایروال شبکه',
            'نظافت فیزیکی سرورها',
            'چک‌لیست صحت‌وسلامت کاربران',
            'جلسه بازخورد کاربران',
            'بررسی نظرات و پیشنهادات',
            'به‌روزرسانی FAQ سیستم',
            'تهیه گزارش-performance',
            'مطالعه اسناد جدید استانداردها',
            'بررسی مجوزهای دسترسی کاربران',
            'جایگزینی سخت‌افزارهای معیوب',
            'نصب آپدیت‌های نرم‌افزاری',
            'بررسی فضای دیسک سرورها',
            'تنظیم نرخ ذخیره‌سازی لاگ‌ها',
            'بررسی ترافیک غیرعادی شبکه',
            'جلسه آمادگی برای بخش‌نامه',
            'ارائه.demo برای مدیریت',
            'بررسی وضعیت بک‌آپ آفلاین',
            'تنظیم هشدارهای مانیتورینگ',
            'بررسی اعتبار گواهی‌های SSL',
            'بهینه‌سازی کوئری‌های کند',
            'جلسه بررسی باگ‌های گزارش‌شده',
            'تهیه چک‌لیست پیاده‌سازی',
            'بررسی پایگاه داده‌های توزیع‌شده',
            'تنظیم سیاست‌های نگهداری داده',
            'بررسی انسجام داده‌ها',
            'جلسه هماهنگی با تأمین‌کننده‌ها',
            'تهیه گزارش نهایی ماهانه',
        ];

        // Ensure we have exactly 50 todos distributed among users
        $totalTodos = 50;
        $todosCreated = 0;

        while ($todosCreated < $totalTodos) {
            $date = $earliest->copy()->addDays(rand(0, 59));

            // No todos on Fridays (the Persian weekend). The weekly gap is what
            // guarantees a zero day inside ANY window of 7 days or more, so the
            // zero-fill assertions hold on every calendar date instead of only
            // when the random spread happens to leave a hole. Always skippable:
            // 8-9 of the 60 candidate days are Fridays, so the loop terminates.
            if ($date->isFriday()) {
                continue;
            }

            $creator = $users->random();
            $hour = rand(8, 16);
            $minute = rand(0, 1) ? 0 : 30;

            $startAt = $date->copy()->setTime($hour, $minute);
            $endAt = $startAt->copy()->addHours(rand(1, 3));

            $title = $titles[array_rand($titles)];

            // Add variation to title for uniqueness
            $variations = ['', ' - ادامه', ' - جلسه دوم', ' - پیگیری', ' - بررسی نهایی', ' - فوران', ' - اولویت بالا', ' - معمولی'];
            $title .= $variations[array_rand($variations)];

            Todo::create([
                'title' => $title,
                'start_at' => $startAt,
                'end_at' => $endAt,
                'is_completed' => $date->isPast() ? (bool) rand(0, 1) : false,
                'unit_id' => $creator->person?->u_id,
                'user_id' => $creator->id,
            ]);

            $todosCreated++;
        }
    }
}
