<div class="space-y-6">
    <div>
        <h4 class="font-bold text-lg mb-3 flex items-center gap-2">
            <x-icon name="o-user-circle" class="w-5 h-5 text-primary" />
            پروفایل کاربری
        </h4>
        <p class="text-sm text-base-content/70 leading-relaxed">
            صفحه پروفایل کاربری اطلاعات شخصی شما را نمایش می‌دهد. در این صفحه می‌توانید @if(\App\Support\Features::ticketsEnabled())تیکت‌ها، @endifوظایف و فعالیت‌های خود را مشاهده کنید.
        </p>
    </div>

    <div class="border-t border-base-200 pt-6">
        <h4 class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-identification" class="w-5 h-5 text-info" />
            اطلاعات کاربری
        </h4>
        <ul class="space-y-1 text-sm text-base-content/70">
            <li>• نام کاربری و کد ملی نمایش داده می‌شود</li>
            <li>• واحد سازمانی و نقش‌ها قابل مشاهده است</li>
            <li>• می‌توانید رمز عبور خود را تغییر دهید</li>
        </ul>
    </div>

    @if(\App\Support\Features::ticketsEnabled())
    <div class="border-t border-base-200 pt-6">
        <h4 class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-ticket" class="w-5 h-5 text-secondary" />
            تیکت‌های من
        </h4>
        <p class="text-sm text-base-content/70">لیست تیکت‌هایی که شما ثبت کرده‌اید همراه با وضعیت و اولویت هرکدام.</p>
    </div>
    @endif

    <div class="border-t border-base-200 pt-6">
        <h4 class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-calendar-days" class="w-5 h-5 text-primary" />
            وظایف من
        </h4>
        <p class="text-sm text-base-content/70">وظایف ثبت‌شده برای شما با وضعیت انجام یا در انتظار.</p>
    </div>

    <div class="border-t border-base-200 pt-6">
        <h4 class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-clock" class="w-5 h-5 text-info" />
            آخرین فعالیت‌ها
        </h4>
        <p class="text-sm text-base-content/70">لاگ فعالیت‌های اخیر شما در سیستم شامل ورود، خروج، ایجاد و ویرایش.</p>
    </div>
</div>