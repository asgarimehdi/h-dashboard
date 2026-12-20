<div class="space-y-6">
    <div>
        <h4 class="font-bold text-lg mb-3 flex items-center gap-2">
            <x-icon name="o-wrench-screwdriver" class="w-5 h-5 text-primary" />
            ابزارهای مدیریتی
        </h4>
        <p class="text-sm text-base-content/70 leading-relaxed">
            مجموعه ابزارهای مدیریتی برای نگهداری و پاک‌سازی داده‌های قدیمی سیستم. این ابزارها به مدیریت بهینه فضای ذخیره‌سازی و حفظ کارایی کمک می‌کنند.
        </p>
    </div>

    @if(\App\Support\Features::ticketsEnabled())
    <div class="border-t border-base-200 pt-6">
        <h4 class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-archive-box" class="w-5 h-5 text-warning" />
            آرشیو تیکت‌ها
        </h4>
        <ul class="space-y-1 text-sm text-base-content/70">
            <li>• تیکت‌های تکمیل‌شده قدیمی را آرشیو کنید</li>
            <li>• تعداد روزهای آرشیو را خودتان تعیین کنید (حداقل ۷ روز)</li>
            <li>• تیکت‌های آرشیو شده در لیست اصلی نمایش داده نمی‌شوند</li>
        </ul>
    </div>
    @endif

    <div class="border-t border-base-200 pt-6">
        <h4 class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-document-text" class="w-5 h-5 text-info" />
            پاک‌سازی لاگ‌ها
        </h4>
        <ul class="space-y-1 text-sm text-base-content/70">
            <li>• لاگ‌های قدیمی فعالیت سیستم را پاک کنید</li>
            <li>• مدت زمان نگهداری لاگ‌ها را می‌توانید تنظیم کنید (حداقل ۳۰ روز)</li>
        </ul>
    </div>

    <div class="border-t border-base-200 pt-6">
        <h4 class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-bell" class="w-5 h-5 text-primary" />
            پاک‌سازی اعلان‌ها
        </h4>
        <ul class="space-y-1 text-sm text-base-content/70">
            <li>• اعلان‌های قدیمی را پاک کنید</li>
            <li>• مدت زمان نگهداری اعلان‌ها قابل تنظیم است (حداقل ۱ روز)</li>
        </ul>
    </div>

    <div class="border-t border-base-200 pt-6 bg-info/5 p-4 rounded-lg">
        <h4 class="font-bold text-sm mb-2 flex items-center gap-2">
            <x-icon name="o-exclamation-triangle" class="w-4 h-4 text-warning" />
            توجه
        </h4>
        <ul class="space-y-1 text-xs text-base-content/70">
            <li>• عملیات پاک‌سازی قابل بازگشت نیست</li>
            <li>• قبل از پاک‌سازی از صحت تنظیمات اطمینان حاصل کنید</li>
            @if(\App\Support\Features::ticketsEnabled())
            <li>• بهتر است ابتدا تیکت‌های قدیمی را آرشیو کنید، سپس لاگ‌ها را پاک کنید</li>
            @endif
        </ul>
    </div>
</div>