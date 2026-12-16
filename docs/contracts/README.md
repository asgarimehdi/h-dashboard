# H-dashboard Contracts

مرجع مشترک نیازمندی‌ها، تصمیمات معماری، مدل دامنه و قراردادهای قابل پیاده‌سازی H-dashboard.

این مخزن مستقل از زبان و فریم‌ورک است. پیاده‌سازی‌های PHP و Rust و کلاینت‌های Web و Mobile باید از قراردادهای این مخزن پیروی کنند؛ هیچ پیاده‌سازی به‌تنهایی مرجع رفتار بیرونی API نیست.

## ساختار اسناد

- `docs/requirements/`: نیازمندی‌های پایه
- `docs/analysis/`: تحلیل شکاف‌ها و ارزیابی پوشش
- `docs/design/`: معماری و مدل مفهومی
- `docs/domain/`: مدل دامنه و واژه‌نامه
- `docs/api/`: قراردادهای هسته و رفتار عمومی API
- `docs/modules/`: قرارداد ماژول‌های تخصصی
- `docs/integrations/`: اتصال به سامانه‌های بیرونی
- `docs/roadmap/`: نقشه راه و مراحل اجرا

## اسناد راهبردی

- [نیازمندی پایه API — v0.1](docs/requirements/api-requirements-v0.1.md)
- [تحلیل شکاف API فعلی — v0.2](docs/analysis/api-gap-analysis-v0.2.md)
- [ارزیابی پوشش و تکمیل قراردادها — v2.9](docs/analysis/api-module-coverage-and-completion-roadmap-v2.9.md)
- [ارزیابی نهایی پوشش قراردادها و نقشه راه PHP/Rust — v3.4](docs/roadmap/final-contract-coverage-and-php-rust-implementation-roadmap-v3.4.md)
- [خط مبنای اولیه پیاده‌سازی API فعلی — v3.5](docs/analysis/current-api-implementation-baseline-v3.5.md)
- [ماتریس موجودی عملیات API و تطبیق اولیه با هسته هدف — v3.6](docs/analysis/api-endpoint-inventory-and-core-mapping-v3.6.md)
- [ممیزی احراز هویت و نشست‌های API فعلی — v3.7](docs/analysis/current-api-identity-and-session-audit-v3.7.md)
- [ممیزی ساختار سازمانی، عضویت و محدوده دسترسی — v3.8](docs/analysis/current-api-organization-membership-scope-audit-v3.8.md)
- [ممیزی IAM، نقش‌ها، مجوزها و Abilityهای API فعلی — v3.9](docs/analysis/current-api-iam-roles-permissions-audit-v3.9.md)
- [ممیزی پیاده‌سازی Ticket و Task در API فعلی — v4.0](docs/analysis/current-api-ticket-task-implementation-audit-v4.0.md)
- [ممیزی فایل‌ها، اعلان‌ها، گزارش‌ها، Audit و Zabbix — v4.1](docs/analysis/current-api-files-notifications-reporting-audit-zabbix-audit-v4.1.md)
- [ماتریس نهایی تصمیم و نقشه اجرای Backend مستقل — v4.2](docs/roadmap/final-api-audit-decision-matrix-and-backend-execution-v4.2.md)
- [مجموعه آزمون انطباق مستقل از زبان — v1.0](docs/testing/language-independent-contract-test-suite-v1.0.md)
- [دارایی‌های ماشینی آزمون انطباق](tests/README.md)
- [Runner اولیه HTTP برای آزمون انطباق](tests/runner/README.md)

## اصول نگهداری

1. تصمیمات پایدار معماری و قواعد کسب‌وکار در این مخزن ثبت می‌شوند.
2. نیازمندی، تحلیل، تصمیم معماری و قرارداد اجرایی از هم تفکیک می‌شوند.
3. تغییرات مهم باید نسخه و تاریخچه روشن داشته باشند.
4. جزئیات مختص یک پیاده‌سازی در مخزن همان پیاده‌سازی می‌ماند؛ اینجا رفتار مشترک ثبت می‌شود.
5. موارد تأییدنشده یا پیش‌فرض‌های فنی باید صریحاً موقت و قابل بازبینی باشند.
6. تغییر رفتار بیرونی API باید با به‌روزرسانی قرارداد و آزمون انطباق همراه باشد.

## وضعیت فعلی

قراردادهای پایه هسته و ماژول‌های اصلی تدوین شده‌اند. مرحله بعد، تطبیق مستندات با وضعیت واقعی API فعلی (OpenAPI، Routeها، کد و تست‌ها) است. پس از تثبیت این خط مبنا، مجموعه آزمون مشترک و پیاده‌سازی مستقل PHP و Rust بر اساس قراردادهای یکسان آغاز می‌شود.

پروژه هنوز Production نشده و اپلیکیشن Flutter فعلاً در محدوده موجود نیست. سرویس مستقل نقشه نیز خارج از محدوده این مخزن است.
