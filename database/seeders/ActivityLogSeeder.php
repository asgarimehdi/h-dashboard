<?php

namespace Database\Seeders;

use App\Models\ActivityLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use RuntimeException;

class ActivityLogSeeder extends Seeder
{
    /**
     * This seeder fabricates demo activity logs attributed to real staff
     * accounts, so it has no business running in production (#2322).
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
                'ActivityLogSeeder is disabled in production: it seeds demo activity logs. '
                .'اجرای ActivityLogSeeder در محیط production مسدود است (#2322).'
            );
        }

        $users = User::all();

        if ($users->isEmpty()) {
            return;
        }

        $types = ['login', 'logout', 'create', 'update', 'delete', 'view', 'export'];
        $descriptions = [
            'ورود موفق به سیستم',
            'خروج از سیستم',
            'ایجاد رکورد جدید',
            'بروزرسانی اطلاعات',
            'حذف رکورد',
            'مشاهده گزارش',
            'خروجی از داده‌ها',
            'تغییر تنظیمات',
            'تغییر رمز عبور',
            'مشاهده لیست کاربران',
        ];

        $now = Carbon::now();

        foreach (range(1, 50) as $i) {
            $user = $users->random();
            $daysAgo = rand(0, 60);
            $hoursAgo = rand(0, 23);

            ActivityLog::create([
                'user_id' => $user->id,
                'type' => $types[array_rand($types)],
                'description' => $descriptions[array_rand($descriptions)],
                'ip_address' => '127.0.0.1',
                'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
                'created_at' => $now->copy()->subDays($daysAgo)->subHours($hoursAgo),
                'updated_at' => $now->copy()->subDays($daysAgo)->subHours($hoursAgo),
            ]);
        }
    }
}
