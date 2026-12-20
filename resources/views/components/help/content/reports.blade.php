<div class="space-y-6">
    <div>
        <h4 class="font-bold text-lg mb-3 flex items-center gap-2">
            <x-icon name="o-chart-bar" class="w-5 h-5 text-primary" />
            گزارش‌ها و آنالیتیکس
        </h4>
        <p class="text-sm text-base-content/70 leading-relaxed">
            گزارش‌های آماری و بصری برای نظارت بر عملکرد واحدها، @if(\App\Support\Features::ticketsEnabled())تیکت‌ها، @endifوظایف و پرسنل.
        </p>
    </div>

    <div class="border-t border-base-200 pt-6">
        <h4 class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-building-office-2" class="w-5 h-5 text-info" />
            گزارش واحدها
        </h4>
        <ul class="space-y-1 text-sm text-base-content/70 list-disc list-inside">
            <li>تعداد پرسنل در هر واحد</li>
            <li>توزیع نوع واحدها (بیمارستان، مرکز درمانی، دفاتر، ...)</li>
            <li>نمودار میله‌ای و دایره‌ای تعاملی</li>
            <li>نمایش روی نقشه با مرزها</li>
        </ul>
    </div>

    @if(\App\Support\Features::ticketsEnabled())
    <div class="border-t border-base-200 pt-6">
        <h4 class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-ticket" class="w-5 h-5 text-warning" />
            گزارش تیکت‌ها
        </h4>
        <ul class="space-y-1 text-sm text-base-content/70 list-disc list-inside">
            <li>آمار تیکت‌ها بر اساس وضعیت، اولویت، واحد</li>
            <li>روند زمانی ثبت تیکت‌ها</li>
            <li>میانگین زمان حل، تیکت‌های معوق</li>
            <li>عملکرد واحدها در پذیرش و تکمیل</li>
        </ul>
    </div>
    @endif

    <div class="border-t border-base-200 pt-6">
        <h4 class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-calendar-days" class="w-5 h-5 text-success" />
            گزارش وظایف
        </h4>
        <ul class="space-y-1 text-sm text-base-content/70 list-disc list-inside">
            <li>نرخ تکمیل وظایف در واحدها</li>
            <li>وظایف معوق و در انتظار</li>
            @if(\App\Support\Features::ticketsEnabled())
            <li>ارتباط تیکت-وظیفه</li>
            @endif
        </ul>
    </div>

    <div class="border-t border-base-200 pt-6">
        <h4 class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-user-group" class="w-5 h-5 text-secondary" />
            گزارش پرسنل
        </h4>
        <ul class="space-y-1 text-sm text-base-content/70 list-disc list-inside">
            <li>توزیع پرسنل بر اساس سمت، تحصیلات، نوع استخدام</li>
            <li>تعداد دستگاه‌های سخت‌افزاری در اختیار هر پرسنل</li>
            <li>پرسنل بدون دستگاه اختصاصی</li>
        </ul>
    </div>

    <div class="border-t border-base-200 pt-6">
        <h4 class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-map" class="w-5 h-5 text-primary" />
            گزارش‌های مکانی (GIS)
        </h4>
        <ul class="space-y-1 text-sm text-base-content/70 list-disc list-inside">
            <li>واحدهای بدون مرز جغرافیایی</li>
            <li>تراکم پرسنل و تجهیزات در مناطق مختلف</li>
            <li>پوشش جغرافیایی واحدها</li>
        </ul>
    </div>

    <div class="border-t border-base-200 pt-6 bg-info/5 p-4 rounded-lg">
        <h4 class="font-bold text-sm mb-2 flex items-center gap-2">
            <x-icon name="o-light-bulb" class="w-4 h-4 text-info" />
            نکات مهم
        </h4>
        <ul class="space-y-1 text-xs text-base-content/70">
            <li>• تمام گزارش‌ها در محدوده دسترسی واحد شما فیلتر شده‌اند</li>
            <li>• نمودارها تعاملی هستند (زوم، هاور، فیلتر در نمودار)</li>
            <li>• برای خروجی چاپ، از قابلیت Print مرورگر استفاده کنید</li>
        </ul>
    </div>
</div>