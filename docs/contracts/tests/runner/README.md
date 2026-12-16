# HTTP Contract Runner (Design Only)

> **جایگاه این سند:** دارایی طراحی آزمون انطباق؛ در این import مستنداتی هیچ Runner یا ابزار اجرایی وارد نشده (#2261) و هیچ اجرای موفقی ثبت نشده است. بخشی از Adapter فعلی Laravel در شاخه `beta` پیاده‌سازی شده است. ماتریس وضعیت: `docs/contracts-traceability.md`.

> **وضعیت:** این سند فقط **مشخصات طراحی** Runner است. در این import مستنداتی، هیچ فایل اجرایی (`run.mjs`)، `package.json` یا اسکریپت npm وارد مخزن نشده است. پیاده‌سازی واقعی و تصمیم درباره محل آن در #2261 پیگیری می‌شود.
>
> بنابراین فرمان‌های نمونه در ادامه، قرارداد رابط پیشنهادی‌اند و در این مخزن قابل اجرا نیستند.

Runner پیشنهادی، بدون وابستگی خارجی و برای اجرای درخواست‌های HTTP بر اساس فایل‌های سناریو و نگاشت Endpoint.

## نیازمندی پیشنهادی
- Node.js 20.11 یا جدیدتر
- API آزمایشی در دسترس
- نگاشت Endpoint برای عملیات مورد آزمون

## رابط پیشنهادی

فرمان‌های زیر شکل مورد انتظار رابط هستند و تنها پس از پیاده‌سازی در #2261 معنا پیدا می‌کنند:

```bash
# اعتبارسنجی ساختار فایل‌ها، شناسه‌های تکراری و پوشش نگاشت عملیات
npm run contract:validate

# اجرای HTTP
API_BASE_URL=http://127.0.0.1:8000 \
API_IMPLEMENTATION=php \
API_BINDINGS_FILE=endpoint-bindings.php.json \
npm run contract:run
```

خروجی غیرصفر `contract:validate` به معنی ناقص بودن نگاشت است.

## شکل Binding

هر عملیات نمادین در فایل binding به مسیر و متد واقعی متصل می‌شود:

```json
{
  "schema_version": "1.0.0",
  "implementation": "php",
  "bindings": {
    "auth.me": {
      "method": "GET",
      "path": "/api/v1/me",
      "auth_env": "API_ACCESS_TOKEN",
      "assertions": [
        { "type": "json_exists", "path": "data.account.id" }
      ]
    }
  }
}
```

متغیرهای مسیر و بدنه با `${NAME}` از بخش `variables` جایگزین می‌شوند. برای Bearer Token، نام متغیر محیطی را در `auth_env` قرار دهید. برای درخواست‌های بدون احراز هویت، `auth_env` را حذف کنید.

Assertionهای پیش‌بینی‌شده در طرح اولیه:
- `json_exists`
- `json_equals`
- `header_exists`

## محدودیت‌های صریح نسخه 1.0

- Fixture Adapter در `beta` فرمان `contract-fixtures:prepare`/`cleanup` و کلاس‌های `app/Support/ContractFixtures/` را دارد، اما Runner موجود نیست و به آن متصل نشده است؛ هیچ اجرای زنجیره‌ای واقعی ثبت نشده است.
- هر سناریو فعلاً به یک درخواست HTTP نگاشت می‌شود؛ سناریوهای چندمرحله‌ای E2E هنوز اجرا نمی‌شوند.
- assertionهای معنایی موجود در فایل سناریو تا زمانی که به Assertionهای قابل اجرا در binding یا مراحل setup/teardown تبدیل نشوند، خودکار ارزیابی نمی‌شوند.
- پاسخ‌های فعلی فقط از نظر HTTP status و assertionهای تعریف‌شده در binding سنجیده می‌شوند.
- Runner هیچ‌گاه سناریوی فاقد binding را موفق گزارش نمی‌کند؛ آن را blocked می‌زند.
- این نسخه را نمی‌توان معیار قبولی MVP دانست تا Fixture Adapter، اجرای زنجیره‌ای E2E، و پوشش کامل assertionها اضافه شوند.

این محدودیت‌ها عمدی‌اند تا گزارش کاذب موفقیت تولید نشود.
