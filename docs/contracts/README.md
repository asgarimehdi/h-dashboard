# H-dashboard Contracts

مرجع مشترک نیازمندی‌ها، تصمیمات معماری، مدل دامنه و قراردادهای قابل پیاده‌سازی H-dashboard.

این اسناد از مخزن عمومی [`h-dashboard/contracts`](https://github.com/h-dashboard/contracts) (شاخه `main`، کامیت `f4a3254`) منتقل شده‌اند. آن‌ها **توصیف قطعی وضعیت فعلی این مخزن نیستند**؛ هر سند بنر جایگاه خود را دارد و ماتریس ردیابی منبع/مقصد/وضعیت در [`docs/contracts-traceability.md`](../contracts-traceability.md) است و اختلاف‌ها در [`docs/contracts-conflicts.md`](../contracts-conflicts.md) ثبت می‌شوند.

## وضعیت فعلی در برابر معماری هدف

- **راهبرد فعلی:** حفظ Laravel 13 + Livewire و تکمیل تدریجی API موجود. بازنویسی یا مهاجرت به Rust انجام نمی‌شود.
- **معماری کوتاه‌مدت:** Modular Monolith. Microservices و Backend مستقل جزو کار جاری نیستند.
- **Rust:** گزینه/هدف آینده؛ هیچ پیاده‌سازی Rust در این مخزن وجود ندارد.
- **Flutter/Mobile:** اپلیکیشن وجود ندارد. قراردادهای موبایل/API آینده مستند می‌مانند، اما نباید قابلیت پیاده‌شده فرض شوند.
- **Production:** نسخه فعلی در آستانه ارائه است؛ هیچ تغییر اجرایی یا refactor پرریسک در #2258 انجام نمی‌شود.
- **نقشه/GIS:** سرویس مستقل نقشه خارج از محدوده این اسناد است.
- **ابزار اجرایی آزمون:** هیچ Runner یا `package.json` در این import نیست؛ #2261.

## ساختار اسناد

- `docs/contracts/requirements/`: نیازمندی‌های پایه
- `docs/contracts/analysis/`: تحلیل شکاف‌ها و ارزیابی پوشش
- `docs/contracts/design/`: معماری و مدل مفهومی
- `docs/contracts/domain/`: مدل دامنه و واژه‌نامه
- `docs/contracts/api/`: قراردادهای هسته و رفتار عمومی API
- `docs/contracts/modules/`: قرارداد ماژول‌های تخصصی
- `docs/contracts/integrations/`: اتصال به سامانه‌های بیرونی
- `docs/contracts/roadmap/`: نقشه راه و مراحل اجرا
- `docs/contracts/testing/`: قواعد و مجموعه آزمون انطباق

## اسناد راهبردی

- [نیازمندی پایه API — v0.1](requirements/api-requirements-v0.1.md) — هدف معماری آینده
- [تحلیل شکاف API فعلی — v0.2](analysis/api-gap-analysis-v0.2.md) — نیازمند تطبیق با کد
- [ارزیابی پوشش و تکمیل قراردادها — v2.9](analysis/api-module-coverage-and-completion-roadmap-v2.9.md) — نیازمند تطبیق با کد
- [ارزیابی نهایی پوشش قراردادها و نقشه راه PHP/Rust — v3.4](roadmap/final-contract-coverage-and-php-rust-implementation-roadmap-v3.4.md) — هدف معماری آینده
- [خط مبنای اولیه پیاده‌سازی API فعلی — v3.5](analysis/current-api-implementation-baseline-v3.5.md) — نیازمند تطبیق با کد
- [ماتریس موجودی عملیات API و تطبیق اولیه با هسته هدف — v3.6](analysis/api-endpoint-inventory-and-core-mapping-v3.6.md) — نیازمند تطبیق با کد
- [ممیزی احراز هویت و نشست‌های API فعلی — v3.7](analysis/current-api-identity-and-session-audit-v3.7.md) — نیازمند تطبیق با کد
- [ممیزی ساختار سازمانی، عضویت و محدوده دسترسی — v3.8](analysis/current-api-organization-membership-scope-audit-v3.8.md) — نیازمند تطبیق با کد
- [ممیزی IAM، نقش‌ها، مجوزها و Abilityهای API فعلی — v3.9](analysis/current-api-iam-roles-permissions-audit-v3.9.md) — نیازمند تطبیق با کد
- [ممیزی پیاده‌سازی Ticket و Task در API فعلی — v4.0](analysis/current-api-ticket-task-implementation-audit-v4.0.md) — نیازمند تطبیق با کد
- [ممیزی فایل‌ها، اعلان‌ها، گزارش‌ها، Audit و Zabbix — v4.1](analysis/current-api-files-notifications-reporting-audit-zabbix-audit-v4.1.md) — نیازمند تطبیق با کد
- [ماتریس نهایی تصمیم و نقشه اجرای Backend مستقل — v4.2](roadmap/final-api-audit-decision-matrix-and-backend-execution-v4.2.md) — هدف معماری آینده
- [مجموعه آزمون انطباق مستقل از زبان — v1.0](testing/language-independent-contract-test-suite-v1.0.md) — هدف معماری آینده
- [دارایی‌های ماشینی آزمون انطباق](tests/README.md) — نیازمند تطبیق با کد
- [Runner اولیه HTTP — طراحی](tests/runner/README.md) — نیازمند تصمیم (#2261)

## اصول نگهداری

1. تصمیمات پایدار معماری و قواعد کسب‌وکار در این مخزن ثبت می‌شوند.
2. نیازمندی، تحلیل، تصمیم معماری و قرارداد اجرایی از هم تفکیک می‌شوند.
3. تغییرات مهم باید نسخه و تاریخچه روشن داشته باشند.
4. جزئیات مختص یک پیاده‌سازی در مخزن همان پیاده‌سازی می‌ماند؛ اینجا رفتار مشترک ثبت می‌شود.
5. موارد تأییدنشده یا پیش‌فرض‌های فنی باید صریحاً موقت و قابل بازبینی باشند.
6. تغییر رفتار بیرونی API باید با به‌روزرسانی قرارداد و آزمون انطباق همراه باشد.
7. هر سند منتقل‌شده باید در [`docs/contracts-traceability.md`](../contracts-traceability.md) وضعیت و مقصد داشته باشد.

## منابع و نسخه

- منبع: `h-dashboard/contracts`، شاخه `main`
- کامیت مبدأ: `f4a3254a3e83e1c7b00a094f7461937478db34d1` (2026-12-14)
- import: #2259 برای #2258
