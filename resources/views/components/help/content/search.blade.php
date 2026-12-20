<div class="space-y-6">
    <div>
        <h4 class="font-bold text-lg mb-3 flex items-center gap-2">
            <x-icon name="o-magnifying-glass" class="w-5 h-5 text-primary" />
            جستجوی کلی
        </h4>
        <p class="text-sm text-base-content/70 leading-relaxed">
            در این صفحه می‌توانید در تمام محتوای سیستم جستجو کنید: @if(\App\Support\Features::ticketsEnabled())تیکت‌ها، @endifکاربران، واحدها و وظایف.
        </p>
    </div>

    <div class="border-t border-base-200 pt-6">
        <h4 class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-command-line" class="w-5 h-5 text-info" />
            نحوه جستجو
        </h4>
        <ul class="space-y-1 text-sm text-base-content/70">
            <li>• عبارت خود را در کادر جستجو تایپ کنید (حداقل ۲ کاراکتر)</li>
            <li>• نتایج به صورت خودکار و زنده نمایش داده می‌شوند</li>
            <li>• می‌توانید روی هر نتیجه کلیک کنید تا به صفحه مربوطه بروید</li>
        </ul>
    </div>

    @if(\App\Support\Features::ticketsEnabled())
    <div class="border-t border-base-200 pt-6">
        <h4 class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-ticket" class="w-5 h-5 text-secondary" />
            تیکت‌ها
        </h4>
        <p class="text-sm text-base-content/70">جستجو در عنوان و کد تیکت‌ها. با کلیک به صفحه صندوق ورودی هدایت می‌شوید.</p>
    </div>
    @endif

    <div class="border-t border-base-200 pt-6">
        <h4 class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-user" class="w-5 h-5 text-primary" />
            کاربران
        </h4>
        <p class="text-sm text-base-content/70">جستجو در نام و نام خانوادگی کاربران.</p>
    </div>

    <div class="border-t border-base-200 pt-6">
        <h4 class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-building-library" class="w-5 h-5 text-accent" />
            واحدها
        </h4>
        <p class="text-sm text-base-content/70">جستجو در نام واحدهای سازمانی.</p>
    </div>

    <div class="border-t border-base-200 pt-6">
        <h4 class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-calendar" class="w-5 h-5 text-warning" />
            وظایف
        </h4>
        <p class="text-sm text-base-content/70">جستجو در عنوان وظایف روزانه.</p>
    </div>
</div>