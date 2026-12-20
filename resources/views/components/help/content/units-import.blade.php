<div class="space-y-6">
    <div>
        <h4 class="font-bold text-lg mb-3 flex items-center gap-2">
            <x-icon name="o-arrow-up-tray" class="w-5 h-5 text-primary" />
            ورود واحدهای سازمانی از اکسل
        </h4>
        <p class="text-sm text-base-content/70 leading-relaxed">
            ایجاد و به‌روزرسانی انبوه واحدها از فایل Excel (.xlsx, .xls) یا CSV. فرآیند دو مرحله‌ای است:
            ابتدا پیش‌نمایش تمام ردیف‌ها (بدون نوشتن) و سپس تأیید و اجرای صف‌شده.
            فایل خروجی اکسل واحدها مستقیماً قابل ورود است؛ عنوان‌های فارسی شناسایی می‌شوند.
        </p>
    </div>

    <div class="border-t border-base-200 pt-6">
        <h4 class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-document-text" class="w-5 h-5 text-info" />
            فرمت فایل و ستون‌ها
        </h4>
        <table class="table table-xs w-full text-sm">
            <thead>
                <tr class="text-base-content/50">
                    <th>ستون</th>
                    <th>الزامی</th>
                    <th>توضیح</th>
                </tr>
            </thead>
            <tbody>
                <tr><td class="font-mono">full_path</td><td><span class="badge badge-error badge-xs">بله</span></td><td>مسیر کامل با جداکننده <code>&gt;</code>؛ کلید تطبیق واحد است</td></tr>
                <tr><td class="font-mono">unit_type</td><td><span class="badge badge-error badge-xs">بله</span></td><td>نام دقیق نوع واحد؛ باید با نوع والد سازگار باشد</td></tr>
                <tr><td class="font-mono">name</td><td>خیر</td><td>نام واحد؛ اگر بیاید باید با آخرین بخش مسیر کامل یکی باشد</td></tr>
                <tr><td class="font-mono">province</td><td>خیر</td><td>نام استان (برای تفکیک شهرستان‌های هم‌نام)</td></tr>
                <tr><td class="font-mono">county</td><td>خیر</td><td>نام شهرستان؛ باید یکتا یا همراه استان باشد</td></tr>
                <tr><td class="font-mono">parent_name</td><td>خیر</td><td>والد مستقیم؛ اگر بیاید باید با مسیر کامل یکی باشد</td></tr>
                <tr><td class="font-mono">depth</td><td>خیر</td><td>سطح؛ اگر بیاید باید با تعداد بخش‌های مسیر یکی باشد</td></tr>
                <tr><td class="font-mono">status</td><td>خیر</td><td>فعال / غیرفعال</td></tr>
                <tr><td class="font-mono">is_active</td><td>خیر</td><td>true/false یا ۱/۰ (بر status اولویت دارد)</td></tr>
                @if(\App\Support\Features::ticketsEnabled())
                <tr><td class="font-mono">can_receive_tickets</td><td>خیر</td><td>true/false — پذیرش تیکت</td></tr>
                @endif
                <tr><td class="font-mono">description</td><td>خیر</td><td>توضیحات (حداکثر ۲۰٬۰۰۰ کاراکتر)</td></tr>
                <tr><td class="font-mono">lat / lng</td><td>خیر</td><td>مختصات جغرافیایی</td></tr>
                <tr><td class="font-mono">id</td><td>خیر</td><td>نادیده گرفته می‌شود؛ شناسه سیستمی از فایل پذیرفته نمی‌شود</td></tr>
            </tbody>
        </table>
    </div>

    <div class="border-t border-base-200 pt-6">
        <h4 class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-shield-check" class="w-5 h-5 text-warning" />
            قواعد ایمنی
        </h4>
        <ul class="text-sm text-base-content/70 space-y-2 list-disc pr-5">
            <li>مسیر تکراری در فایل، والد ناموجود، نوع ناسازگار با والد و شهرستان مبهم در پیش‌نمایش رد می‌شوند و هیچ ردیفی نوشته نمی‌شود.</li>
            <li>والد هر واحد از پیشوند مسیر کامل ساخته می‌شود؛ بنابراین چرخه در ساختار واحد ممکن نیست.</li>
            <li>ایجاد واحد ریشه فقط با نقش مدیر سیستم مجاز است؛ ورود واحدها به سطح وزارت/مدیر محدود است.</li>
            <li>هر ردیف باید داخل دامنه دسترسی شما باشد؛ واحدهای خارج از دامنه به‌روزرسانی نمی‌شوند.</li>
            <li>کل شیت در یک تراکنش اعمال می‌شود؛ خطای میانی هیچ تغییر نیمه‌کاره‌ای باقی نمی‌گذارد.</li>
        </ul>
    </div>
</div>
