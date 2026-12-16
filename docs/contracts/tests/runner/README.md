# HTTP Contract Runner

Runner اولیه و بدون وابستگی خارجی برای اجرای درخواست‌های HTTP بر اساس فایل‌های سناریو و نگاشت Endpoint.

## نیازمندی
- Node.js 20.11 یا جدیدتر
- API آزمایشی در دسترس
- نگاشت Endpoint برای عملیات مورد آزمون

## نصب و اعتبارسنجی

از پوشه `tests`:

```bash
npm run contract:validate
```

این فرمان ساختار فایل‌ها، شناسه‌های تکراری و پوشش نگاشت عملیات را بررسی می‌کند. خروجی غیرصفر به معنی ناقص بودن نگاشت است.

## اجرای HTTP

```bash
API_BASE_URL=http://127.0.0.1:8000 \
API_IMPLEMENTATION=php \
API_BINDINGS_FILE=endpoint-bindings.php.json \
npm run contract:run
```

برای Windows PowerShell:

```powershell
$env:API_BASE_URL = "http://127.0.0.1:8000"
$env:API_IMPLEMENTATION = "php"
$env:API_BINDINGS_FILE = "endpoint-bindings.php.json"
npm run contract:run
```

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

Assertionهای پشتیبانی‌شده در این نسخه:
- `json_exists`
- `json_equals`
- `header_exists`

## محدودیت‌های صریح نسخه 1.0

- Fixture Adapter هنوز پیاده‌سازی نشده است؛ Runner حساب، عضویت و رکورد ایجاد نمی‌کند.
- هر سناریو فعلاً به یک درخواست HTTP نگاشت می‌شود؛ سناریوهای چندمرحله‌ای E2E هنوز اجرا نمی‌شوند.
- assertionهای معنایی موجود در فایل سناریو تا زمانی که به Assertionهای قابل اجرا در binding یا مراحل setup/teardown تبدیل نشوند، خودکار ارزیابی نمی‌شوند.
- پاسخ‌های فعلی فقط از نظر HTTP status و assertionهای تعریف‌شده در binding سنجیده می‌شوند.
- Runner هیچ‌گاه سناریوی فاقد binding را موفق گزارش نمی‌کند؛ آن را blocked می‌زند.
- این نسخه را نمی‌توان معیار قبولی MVP دانست تا Fixture Adapter، اجرای زنجیره‌ای E2E، و پوشش کامل assertionها اضافه شوند.

این محدودیت‌ها عمدی‌اند تا گزارش کاذب موفقیت تولید نشود.
