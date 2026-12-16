# Contract Test Assets

این پوشه دارایی‌های ماشینی مجموعه آزمون انطباق مستقل از زبان را نگهداری می‌کند.

## فایل‌ها

- [Fixture مشترک هسته MVP](fixtures/core-mvp-v1.json): حساب‌ها، واحدها، عضویت‌ها، نقش‌ها، Grantها، رکوردها و Workflow نمونه.
- [سناریوهای ماشینی هسته MVP](scenarios/core-mvp-v1.json): سناریوهای Identity، Organization، IAM، Record، Workflow، Audit و شش آزمون E2E.
- [نمونه نگاشت Endpointها](endpoint-bindings.example.json): الگوی اتصال عملیات نمادین به مسیرهای HTTP هر پیاده‌سازی.\n- [قرارداد Fixture Adapter](fixture-adapter-contract-v1.md): قرارداد ایجاد، ایزوله‌سازی، resolve کردن Alias و پاک‌سازی داده‌های آزمون.
- [نقشه پیاده‌سازی Adapter برای Laravel](laravel-fixture-adapter-implementation-plan-v1.md): طرح امن مبتنی بر محیط testing و فرمان محلی، مطابق ساختار فعلی شاخه beta.
- [قرارداد اعتبارسنجی Fixture و نگاشت Laravel](fixture-validation-and-laravel-mapping-v1.md): قواعد ساختاری/ارجاعی، قابلیت‌های Adapter و محدودیت‌های مدل‌های واقعی Laravel.\n- [Runner HTTP](runner/README.md): راهنمای اجرای Runner اولیه.

## قرارداد اجرا

1. Fixtureها با یک Fixture Adapter مخصوص محیط آزمون ایجاد شوند؛ این Adapter جزو API عمومی محصول نیست.
2. شناسه‌های واقعی در زمان اجرا از روی Aliasها resolve شوند.
3. قبل از اجرای سناریوها، برای تمام عملیات نمادین در فایل binding هر پیاده‌سازی مسیر و متد تأییدشده تعریف شود.
4. مسیرهای نمونه فایل binding صرفاً نمونه‌اند و باید با قرارداد endpoint مصوب تطبیق داده شوند.
5. هر سناریو در محیط ایزوله یا با reset قطعی اجرا شود.
6. Assertionها معنایی‌اند؛ مقایسه byte-for-byte پاسخ JSON مجاز نیست.
7. Clock آزمون برای سناریوهای انقضا و تفویض کنترل شود.
8. گزارش نتیجه باید نسخه قرارداد، نسخه Suite، پیاده‌سازی، شناسه سناریو و نتیجه هر آزمون را ثبت کند؛ نه Secret یا داده حساس.

## وضعیت فعلی

Runner HTTP اولیه در مسیر runner/ اضافه شده و امکان اعتبارسنجی فایل‌ها و اجرای درخواست‌های دارای binding را دارد. با این حال endpoint binding کامل نیست، Fixture Adapter هنوز در Backendها پیاده‌سازی نشده و اجرای زنجیره‌ای E2E و ارزیابی کامل assertionهای معنایی وجود ندارد. هیچ نتیجه اجرای موفقی برای Backendها ثبت نشده است.

## ترتیب بعدی

ساخت Runner HTTP مشترک با پشتیبانی از:
- خواندن JSON Fixture و Scenario؛
- اجرای setup/teardown ایزوله؛
- resolve کردن aliasها؛
- اجرای درخواست با token و headerهای قراردادی؛
- ارزیابی assertionهای معنایی؛
- ثبت گزارش JSON استاندارد.


## Laravel adapter input files

The Laravel-specific synthetic Person/lookup overlay is maintained in the Laravel application repository, separately from the language-independent fixture:

- [Laravel overlay JSON](https://github.com/asgarimehdi/h-dashboard/blob/work/contract-fixture-validator-command/tests/fixtures/adapters/laravel-current-core-v1.json)
- [Overlay format and safety rules](https://github.com/asgarimehdi/h-dashboard/blob/work/contract-fixture-validator-command/tests/fixtures/adapters/README.md)

The Laravel Prepare command requires both files explicitly and validates them before creating a Run. It refuses to create a Run while any fixture capability remains unsupported by the current Laravel adapter.


The Laravel adapter now also requires an explicit capability profile. The initial Identity/Organization profile is maintained beside the Laravel overlay in the application repository:

- [Identity/Organization capability profile](https://github.com/asgarimehdi/h-dashboard/blob/work/contract-fixture-core-builder/tests/fixtures/adapters/laravel-identity-organization-v1.json)
- [Capability projection implementation](https://github.com/asgarimehdi/h-dashboard/blob/work/contract-fixture-core-builder/app/Support/ContractFixtures/FixtureCapabilityProfile.php)

The profile classifies every Account, Unit, and Membership alias as included or excluded and requires reasons for exclusions and deferred capabilities. It is not a substitute for the shared contract fixture and does not change its semantics.
