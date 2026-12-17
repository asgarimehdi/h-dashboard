# HTTP Contract Runner (Implemented)

> **جایگاه این سند:** ابزار اجرایی آزمون انطباق در این مخزن پیاده‌سازی شد (#2261). Runner در `tests/contracts/run.mjs` قرار دارد و تست‌های آن در `tests/js/contract-runner.test.js` داخل گیت موجود Vitest اجرا می‌شوند. بخشی از Adapter فعلی Laravel در شاخه `beta` پیاده‌سازی شده است. ماتریس وضعیت: `docs/contracts-traceability.md`.

Runner یک کلاینت HTTP بدون وابستگی خارجی (فقط `fetch` و ماژول‌های داخلی Node) است و فایل fixture/scenario/binding را می‌خواند و درخواست‌ها را طبق binding اجرا می‌کند. Runner نسخه 1 خودش هیچ Fixture یا داده‌ای نمی‌سازد و هیچ HTTP endpoint جدیدی در برنامه ایجاد نشده است.

## نیازمندی

- Node.js **20.11 یا جدیدتر** (برای `import.meta.dirname` و `fetch`/`AbortSignal.timeout`؛ در ریشه `package.json` فیلد `engines` اضافه نشده است)
- API آزمایشی در دسترس روی `API_BASE_URL`
- نگاشت Endpoint برای عملیات مورد آزمون (`API_BINDINGS_FILE` یا آرگومان `--bindings`)

## رابط خط فرمان

دو اسکریپت ریشه در `package.json` وجود دارد:

```bash
# اعتبارسنجی ساختار فایل‌ها، شناسه‌های تکراری و پوشش نگاشت عملیات
npm run contract:validate

# اجرای HTTP
API_BASE_URL=http://127.0.0.1:8000 \
API_IMPLEMENTATION=php \
API_BINDINGS_FILE=endpoint-bindings.php.json \
npm run contract:run
```

خروجی `contract:validate` یک JSON خلاصه است و در صورت ناقص بودن نگاشت (`missing_operations`) با کد غیرصفر (`2`) خارج می‌شود. خروجی `contract:run` گزارش JSON است؛ هر `failed`، هر `blocked` (از جمله سناریوی بدون binding) یا هر alias مستثنای capability profile باعث خروج غیرصفر (`1`) می‌شود. حالت بدون آرگومان فقط راهنمای استفاده را چاپ می‌کند.

### مسیر فایل‌ها و override

به‌صورت پیش‌فرض فایل‌ها نسبت به `docs/contracts/tests/` حل می‌شوند:

| داده | پیش‌فرض (نسبت به `docs/contracts/tests/`) | متغیر محیطی | آرگومان CLI |
|---|---|---|---|
| Fixture | `fixtures/core-mvp-v1.json` | `CONTRACT_FIXTURE_FILE` | `--fixture <path>` یا `--fixture=<path>` |
| Scenario | `scenarios/core-mvp-v1.json` | `CONTRACT_SCENARIOS_FILE` | `--scenarios <path>` یا `--scenarios=<path>` |
| Binding | `endpoint-bindings.example.json` | `API_BINDINGS_FILE` یا `CONTRACT_BINDINGS_FILE` | `--bindings <path>` یا `--bindings=<path>` |
| Capability profile | `tests/fixtures/adapters/laravel-identity-organization-v1.json` (نسبت به ریشه مخزن) | `CONTRACT_CAPABILITY_PROFILE` | `--capability-profile <path>` |

مسیر پایه `docs/contracts/tests/` با `CONTRACT_TESTS_DIR` قابل override است. مسیر مساویِ مطلق همان‌طور استفاده می‌شود؛ مسیر نسبیِ fixture/scenario/binding نسبت به مسیر پایه و مسیر نسبیِ capability-profile نسبت به دایرکتوری جاری حل می‌شود. متغیرهای اجرای درخواست:

- `API_BASE_URL` (برای `--run` الزامی)
- `API_IMPLEMENTATION` (پیش‌فرض `unconfigured`)
- `API_TIMEOUT_MS` (پیش‌فرض `10000`)
- متغیر محیطی نام‌برده‌شده در `auth_env` هر binding (مقدار آن هرگز در گزارش چاپ نمی‌شود)

## توالی صریح آماده‌سازی و پاک‌سازی Fixture

Runner نسخه 1 فقط کلاینت HTTP است و خودش fixture نمی‌سازد. آماده‌سازی و پاک‌سازی باید **بیرون از Runner** و فقط با فرمان‌های فعلی Artisan انجام شود؛ environment guard و بررسی‌های fail-closed آن‌ها بدون تغییر باقی مانده‌اند:

```bash
# 1) آماده‌سازی Fixture در محیط testing (خروجی Run ID را نگه دارید)
php artisan contract-fixtures:prepare \
  --fixture=docs/contracts/tests/fixtures/core-mvp-v1.json \
  --laravel-overlay=tests/fixtures/adapters/laravel-current-core-v1.json \
  --capability-profile=tests/fixtures/adapters/laravel-identity-organization-v1.json \
  --confirm-test-environment

# 2) اجرای Runner علیه API آزمایشی
API_BASE_URL=http://127.0.0.1:8000 \
API_IMPLEMENTATION=php \
API_BINDINGS_FILE=endpoint-bindings.php.json \
npm run contract:run

# 3) پاک‌سازی همان Run (حتی اگر Runner شکست خورده باشد)
php artisan contract-fixtures:cleanup <RUN_ID> \
  --confirm-test-environment --confirm-cleanup
```

`FIXTURE_ADAPTER_URL` و `FIXTURE_ADAPTER_TOKEN` در نسخه 1 **پشتیبانی نمی‌شوند** و هیچ سطح HTTP آزمایشی جدیدی اضافه نشده است. اگر سناریو یا binding به این متغیرها/قابلیت Adapter HTTP نیاز داشته باشد، نتیجه `blocked` با دلیل صریح گزارش می‌شود؛ نه موفقیت و نه skip خاموش.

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

متغیرهای مسیر، query و بدنه با `${NAME}` از بخش `variables` (سطح فایل و سطح binding) جایگزین می‌شوند. برای Bearer Token نام متغیر محیطی را در `auth_env` قرار دهید؛ برای درخواست بدون احراز هویت `auth_env` را حذف کنید. متغیر گمشده یا binding ناقص باعث `blocked` با دلیل می‌شود.

## Assertionهای معنایی

فقط سه نوع assertion معنایی پشتیبانی می‌شوند:

- `json_exists` (مسیر JSON در بدنه پاسخ موجود باشد)
- `json_equals` (مقدار مسیر JSON با مقدار مورد انتظار برابر باشد)
- `header_exists` (هدر پاسخ موجود باشد)

مقایسه byte-for-byte مجاز نیست و هر نوع assertion ناشناخته به‌عنوان failure گزارش می‌شود. گزارش فقط شناسه سناریو، وضعیت، کد HTTP، `request_id` و دلایل شکست/blocked را ثبت می‌کند و هیچ Token، Secret، هدر Authorization یا داده حساسی چاپ نمی‌کند.

## دامنه پوشش و رفتار Fail-Closed

- دامنه پوشش فعلی فقط برش **Identity/Organization** آداپتور Laravel است.
- Aliasهای مستثنای capability profile (`U_ADMIN`، `U_DISABLED`، `M_ADMIN_ROOT`، `M_DISABLED_A`، `M_EXPIRED` و مجموعه‌های deferred مانند roles/grants/records/workflow/delegations) در گزارش به‌صورت `blocked` با دلیل صریح می‌آیند و خروج `--run` را غیرصفر می‌کنند؛ سناریویی که به آن‌ها ارجاع دهد نیز `blocked` می‌شود.
- سناریوی بدون binding یا با binding ناقص هرگز موفق شمرده نمی‌شود و `blocked` می‌گیرد.
- هر `blocked` باید دلیل مشخص داشته باشد.
- Runner هیچ Fixtureای نمی‌سازد و تنها از `API_BASE_URL` و binding‌های تأییدشده استفاده می‌کند.

## محدودیت‌های صریح نسخه 1.0

- آماده‌سازی/پاک‌سازی Fixture خارج از Runner و با فرمان‌های Artisan انجام می‌شود؛ اتصال HTTP به Fixture Adapter (`FIXTURE_ADAPTER_URL`/`FIXTURE_ADAPTER_TOKEN`) پیاده نشده است.
- هر سناریو فعلاً به یک درخواست HTTP نگاشت می‌شود؛ سناریوهای چندمرحله‌ای E2E و کنترل ساعت هنوز اجرا نمی‌شوند.
- Assertionهای متنی سناریو تا زمانی که به assertionهای ساخت‌یافته در binding تبدیل نشوند خودکار ارزیابی نمی‌شوند.
- گسترش Adapter برای پوشش کامل Fixture خارج از محدوده #2261 است. در #2341 گیت blocking برای `contract:validate` در job موجود `js-lint` اضافه شد (با baseline پین‌شده در `tests/contracts/validate-baseline.json`)؛ `contract:run` عمداً سیم‌کشی نشده است چون Fixture Adapter HTTP وجود ندارد و capability profile هنوز ۱۹ alias را مستثنی می‌کند. تست‌های Runner در همان گیت Vitest موجود (`tests/js/`) اجرا می‌شوند.

این محدودیت‌ها عمدی‌اند تا گزارش کاذب موفقیت تولید نشود.
