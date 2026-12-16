# Laravel Fixture Adapter Implementation Plan v1.0

> **جایگاه این سند:** دارایی طراحی آزمون انطباق؛ در این import مستنداتی هیچ Runner یا ابزار اجرایی وارد نشده (#2261) و هیچ اجرای موفقی ثبت نشده است. بخشی از Adapter فعلی Laravel در شاخه `beta` پیاده‌سازی شده است. ماتریس وضعیت: `docs/contracts-traceability.md`.

## 1. هدف این مرحله

این سند، گام اجرایی بعد از [Fixture Adapter Contract v1.0](fixture-adapter-contract-v1.md) است. هدف، آماده‌سازی یک Adapter مخصوص محیط آزمون برای Backend فعلی Laravel در شاخه `beta` است؛ نه افزودن endpoint مدیریتی به API عمومی و نه تغییر قرارداد محصول.

این سند بر پایه بررسی کد شاخه `beta` ریپوی `asgarimehdi/h-dashboard` تهیه شده است. در زمان تهیه:
- برنامه Laravel 13 و PHP 8.4 را هدف گرفته است.
- احراز هویت API با Sanctum انجام می‌شود.
- دیتابیس آزمون در تنظیمات Pest/PHPUnit روی PostgreSQL قرار دارد.
- مدل `User` به `Person` و `Unit` وابسته است و عضویت واحدها از رابطه `user_units` مدیریت می‌شود.
- توکن‌های Sanctum در این پروژه lineage و فیلدهای چرخش/لغو دارند؛ ساخت توکن یا داده آزمایشی نباید این قواعد را دور بزند.

## 2. تصمیم معماری

**در نسخه اول، Adapter به‌صورت Artisan command و process محلی آزمون اجرا شود، نه HTTP endpoint داخل برنامه.**

دلایل:
- API فعلی هم‌زمان در اختیار کلاینت‌هاست و افزودن route مخصوص Fixture خطر افشای عملیات قدرتمند ایجاد می‌کند.
- محدود کردن route با یک شرط محیطی به‌تنهایی مرز امنیتی کافی نیست؛ route cache و اشتباه در تنظیم APP_ENV می‌توانند خطر ایجاد کنند.
- محیط آزمون فعلی PostgreSQL مستقل و تنظیمات ویژه دارد؛ فرمان محلی می‌تواند قبل از هر تغییری اتصال و محیط را بررسی کند.
- Runner می‌تواند در گام بعد با یک process adapter محلی تعامل کند. اگر اجرای HTTP واقعی برای CI ضروری شد، یک سرویس جانبی جداگانه با شبکه محدود ساخته می‌شود؛ نه route عمومی در برنامه.

این تصمیم، سطح انتقال Fixture Adapter را نسبت به قرارداد عمومی تغییر می‌دهد؛ رفتار و عملیات آن ثابت می‌ماند. نسخه بعد قرارداد باید transport را به‌صورت قابل انتخاب (local process یا isolated HTTP sidecar) تعریف کند.

## 3. ساختار پیشنهادی در ریپوی Laravel

```text
app/
  Console/Commands/ContractFixtures/
    PrepareCommand.php
    CleanupCommand.php
  Support/ContractFixtures/
    FixtureRunManager.php
    FixtureValidator.php
    AliasRegistry.php
    EnvironmentGuard.php
storage/
  framework/testing/contract-runs/
tests/
  Feature/Console/ContractFixtureCommandsTest.php
```

کد Adapter باید از منطق دامنه محصول جدا باشد. کلاس‌های بالا صرفاً اجزای پیشنهادی‌اند؛ نام نهایی تابع ساختار واقعی کد خواهد بود.

## 4. پیش‌شرط‌های امنیتی

فرمان‌های Adapter باید پیش از parse یا اجرای هر عملیات تغییردهنده، همه موارد زیر را بررسی کنند:

1. `app()->environment('testing')` دقیقاً true باشد؛ `local` و `staging` مجاز نیستند.
2. اتصال فعال دیتابیس در فهرست مجاز آزمون باشد و نام دیتابیس با الگوی صریح test پایان یابد؛ صرف APP_ENV کافی نیست.
3. اتصال دیتابیس از config نهایی Laravel خوانده شود، نه صرفاً از فایل env.
4. فرمان فقط با گزینه صریح `--confirm-test-environment` اجرا شود.
5. هر اجرا دارای شناسه تصادفی مستقل باشد و مسیر/شناسه run از ورودی کاربر به‌عنوان مسیر فایل استفاده نشود.
6. هیچ فرمانی مجاز به `migrate:fresh`، حذف جدول، truncate سراسری یا پاک‌سازی داده خارج از run نیست.
7. Secretها، password hash، توکن خام Sanctum و Authorization header وارد log یا خروجی نشوند.

اگر هر guard شکست خورد، فرمان باید پیش از اولین write با exit code غیرصفر متوقف شود.

## 5. بررسی سازگاری Fixture با مدل Laravel

Fixture مشترک فعلی یک مدل مفهومی است و نمی‌توان آن را مستقیماً با `Model::create()` وارد برنامه کرد.

Adapter باید یک مرحله validation و translation داشته باشد:

- `accounts`: نگاشت به `User` به‌همراه داده‌های موردنیاز `Person`؛ شناسه ملی فقط داده ساختگی و مخصوص آزمون باشد.
- `units`: نگاشت به `Unit` و رعایت ترتیب والد/فرزند.
- `memberships`: نگاشت به pivot واقعی `user_units` و حفظ قواعد primary membership.
- `roles` و permissionها: ایجاد/resolve از طریق Spatie Permission با guard صحیح برنامه.
- `grants` و `delegations`: ابتدا schema و مدل واقعی آن‌ها در شاخه beta بررسی شود؛ اگر معادل دامنه‌ای وجود ندارد، Adapter نباید جدول یا رفتار فرضی بسازد.
- `records` و `workflow_definitions`: فقط پس از تطبیق با مدل‌های واقعی و ماژول‌های موجود ساخته شوند.

هر alias باید در registry همان run به شکل `{type, id}` ثبت شود. Aliasهای تکراری، ارجاع شکسته و نوع ناسازگار باید قبل از نوشتن داده رد شوند.

## 6. ترتیب اجرای Prepare

1. بررسی محیط، دیتابیس و گزینه تأیید.
2. اعتبارسنجی schema و ساختار Fixture.
3. تولید `run_id` تصادفی.
4. آغاز transaction یا واحد کاری قابل rollback.
5. ایجاد واحدهای سازمانی به ترتیب والد قبل از فرزند.
6. ایجاد Person/User با داده ساختگی.
7. ایجاد عضویت‌ها از مسیرهای مجاز دامنه و حفظ invariant عضویت اصلی.
8. ایجاد نقش‌ها و permissionها با guard صحیح.
9. ایجاد سایر داده‌ها فقط در صورت تأیید مدل و schema.
10. ثبت Alias Registry و manifest اجرای آزمون.
11. commit و چاپ خلاصه شامل `run_id`، تعداد منابع و مسیر manifest؛ بدون داده حساس.

در صورت شکست هر مرحله، عملیات باید rollback شود و هیچ run آماده‌ای باقی نماند.

## 7. Cleanup و مالکیت داده

- هر run باید فهرست شناسه منابع ساخته‌شده را در manifest خصوصی خود نگهداری کند.
- حذف باید بر اساس شناسه‌های همان manifest و ترتیب وابستگی معکوس باشد.
- حذف کاربر/واحدی که قبل از run وجود داشته ممنوع است.
- اجرای cleanup برای run ناموجود یا قبلاً حذف‌شده باید بی‌خطر باشد.
- اگر حذف بخشی از منابع شکست خورد، run به وضعیت `cleanup_failed` تغییر کند و فهرست باقی‌مانده‌ها گزارش شود.
- هیچ پاک‌سازی کلی بر اساس نام یا prefix جدول مجاز نیست.

## 8. کنترل ساعت

Clock fixture فقط وقتی پذیرفته شود که تمام بخش‌های وابسته به زمان در برنامه از abstraction قابل کنترل استفاده کنند. در غیر این صورت Adapter نباید ادعا کند clock را کنترل کرده است.

در نسخه اول:
- ساعت فقط برای تست‌هایی اعمال شود که با Laravel time travel قابل کنترل‌اند.
- هر تغییر ساعت در تست باید در teardown با `travelBack()` یا سازوکار معادل بازگردانده شود.
- تغییر ساعت سیستم‌عامل، PostgreSQL یا سرویس مشترک ممنوع است.

## 9. آزمون‌های لازم برای خود Adapter

- رد اجرای فرمان در `local`، `staging` و محیط‌های غیر `testing`.
- رد دیتابیس فاقد نام/اتصال مجاز.
- رد Fixture schema ناشناخته و alias تکراری.
- rollback کامل در خطای میانه Prepare.
- ایجاد User و Person با رابطه معتبر.
- ایجاد چند عضویت با دقیقاً یک primary طبق قواعد موجود.
- resolve کردن تمام aliasهای ایجادشده.
- جلوگیری از حذف داده خارج از manifest.
- cleanup تکراری و cleanup ناقص.
- اجرای دو run مستقل و اثبات عدم تداخل.
- عدم چاپ password، hash و token در خروجی.

## 10. اتصال به Runner

پس از آماده‌شدن Adapter، Runner باید یک interface مستقل برای lifecycle داشته باشد:

- `prepare(fixture) -> run_id, aliases`
- `cleanup(run_id) -> cleanup_status`

پیاده‌سازی اول می‌تواند command محلی را اجرا کند و JSON را از stdout دریافت کند. جزئیات اجرای process باید در تنظیمات Runner باشد و برای هر دو Backend قابل تعویض بماند.

در اجرای سناریوها، aliasها باید فقط از registry همان run resolve شوند. Runner نباید خودش از Fixture مقادیر شناسه واقعی بسازد.

## 11. شکاف‌های شناخته‌شده قبل از پیاده‌سازی

- عملیات نمادین Suite با routeهای واقعی API فعلی یکسان فرض نشده‌اند؛ به‌خصوص نام عملیات auth در Fixture/Suite باید با routeهای موجود تطبیق داده شود.
- نمونه binding فعلی صرفاً نمونه است و مسیرهای آن تأیید runtime نشده‌اند.
- ساختار واقعی مدل‌های Grant، Delegation، Record و Workflow باید پیش از پیاده‌سازی نگاشت آن‌ها بررسی شود.
- قرارداد Fixture فعلی شامل داده‌هایی است که لزوماً با schema فعلی Laravel یک‌به‌یک منطبق نیستند.
- هیچ تستی از این Adapter نوشته یا اجرا نشده است؛ این سند برنامه پیاده‌سازی است، نه گزارش موفقیت.

## 12. معیار خروج این مرحله

این مرحله فقط وقتی تمام است که:
1. Adapter امن در محیط testing پیاده‌سازی شده باشد.
2. تست‌های خود Adapter اجرا و نتیجه ثبت شده باشند.
3. آماده‌سازی و پاک‌سازی یک run واقعی روی دیتابیس اختصاصی آزمون تأیید شود.
4. Runner بتواند lifecycle را بدون اتصال مستقیم به DB فراخوانی کند.
5. گزارش اجرای آزمایشی، بدون افشای داده حساس، در CI تولید شود.


## 13. بازبینی اجرایی شاخه beta در 2026-12-14

در بازبینی مجدد کد واقعی شاخه `beta` چند قابلیت زیرساختی مهم پیدا شد که باید در پیاده‌سازی استفاده شوند، نه اینکه دوباره ساخته شوند:

- `App\\Support\\Testing\\TestDatabaseResolver` دیتابیس مؤثر PHPUnit را با رعایت تقدم متغیرهای shell، ورودی‌های `phpunit.xml` و `DB_URL` محاسبه می‌کند. خواندن ساده `config('database...')` یا `.env.testing` به‌تنهایی کافی نیست.
- `App\\Console\\Commands\\VerifyPreflight` و `config/verify.php` از قبل دیتابیس اختصاصی `h_dashboard_test`، PostgreSQL و در دسترس بودن PostGIS را کنترل می‌کنند. Adapter باید این منطق را reuse کند و guard مستقلی با منطق متناقض نسازد.
- تست‌های `TestDatabaseResolver` و `VerifyPreflight` الگوهای موجود برای آزمون precedence و خطاهای محیط هستند.
- `phpunit.xml` مقدار `APP_ENV=testing` را تنظیم می‌کند، اما این مقدار به‌تنهایی اثبات نمی‌کند که دیتابیس مؤثر همان دیتابیس تست است؛ هر دو شرط باید مستقل بررسی شوند.
- `User` دارای SoftDeletes و رابطه `belongsTo(Person::class, 'n_code', 'n_code')` است. کلید خارجی `users.n_code` به `persons.n_code` اشاره می‌کند؛ بنابراین ساخت User بدون Person معتبر ممکن نیست.
- `UserFactory::configure()` در `afterMaking` داده Person و lookupهای موردنیاز را ایجاد می‌کند. این side effect باید پیش از استفاده در Adapter بررسی و کنترل شود؛ نباید فرض کرد factory فقط یک User می‌سازد.
- `User::setPrimaryUnit()` مسیر مورد تأیید برای تغییر عضویت اصلی است و قفل‌گذاری/قواعد unique index را رعایت می‌کند. Adapter نباید pivot مربوط به primary را با insert مستقیم دور بزند.
- تست‌ها در PostgreSQL و با دیتابیس‌های جداگانه برای workerهای موازی اجرا می‌شوند. اجرای Adapter باید از resolver واقعی استفاده کند و نباید فرض کند نام دیتابیس worker همیشه همان نام پایه است.

### تصمیم اجرایی اصلاح‌شده

1. پیش از هر write، `app()->environment('testing')` و نتیجه `TestDatabaseResolver::forCurrentProcess()->resolve()` بررسی شوند.
2. allowlist دیتابیس از تنظیم موجود `verify.test_database` خوانده شود؛ در اجرای parallel، پسوند worker فقط با قاعده صریح و آزموده‌شده پذیرفته شود. هیچ wildcard عمومی برای نام دیتابیس مجاز نیست.
3. از اجرای مجدد probe شبکه‌ای Postgres در هر فرمان اجتناب شود؛ `VerifyPreflight` برای preflight مستقل موجود است. Adapter همچنان باید نام دیتابیس مؤثر را خودش قبل از write کنترل کند.
4. قبل از پیاده‌سازی mapping کامل Fixture، migrationهای `persons`، `units`، `user_units` و lookupهای موردنیاز به‌همراه factoryها باید به‌صورت کامل بررسی شوند. فقط فایل‌های مدل/Factory برای تعیین تمام constraintهای DB کافی نیستند.
5. نخستین برش اجرایی باید فقط روی entityهای تأییدشده Account/Person/Unit/Membership متمرکز باشد؛ aliasهای مربوط به Grant، Delegation، Record و Workflow تا زمان تأیید schema پشتیبانی نشوند.
6. برای جلوگیری از حذف داده خارج از run، manifest باید شناسه دقیق رکوردهای ساخته‌شده را ثبت کند؛ cleanup نباید بر اساس timestamp، prefix یا شرط عمومی query انجام شود.

**وضعیت این بازبینی:** کد و تست‌های زیرساخت موجود بررسی شده‌اند؛ هنوز هیچ فایل اجرایی Adapter در شاخه beta تغییر نکرده و هیچ تستی از Adapter اجرا نشده است. گام پیاده‌سازی باید با بررسی کامل migrationهای وابسته و سپس افزودن guard و تست‌های مستقل شروع شود.


## 14. پیاده‌سازی Environment Guard در شاخه کاری

در 2026-12-14 نخستین بخش اجرایی در ریپوی Laravel ایجاد شد:

- `app/Support/ContractFixtures/EnvironmentGuard.php`
- `tests/Unit/ContractFixtureEnvironmentGuardTest.php`

شاخه کاری: `asgarimehdi/h-dashboard:work/contract-fixture-environment-guard`

این Guard با دریافت environment واقعی برنامه، دیتابیس resolve‌شده و نام دیتابیس مورد انتظار، عملیات را fail-closed متوقف می‌کند مگر اینکه:
- محیط دقیقاً `testing` باشد؛
- گزینه تأیید صریح فعال باشد؛
- driver دقیقاً `pgsql` باشد؛
- نام دیتابیس دقیقاً نام تست باشد یا پسوند عددی مشخص worker موازی PHPUnit را داشته باشد.

نام‌های مشابه، دیتابیس اصلی، backup و پسوندهای دلخواه پذیرفته نمی‌شوند. رمز دیتابیس نیز در پیام خطا چاپ نمی‌شود.

**محدودیت فعلی:** این Guard هنوز به فرمان Artisan متصل نشده است؛ بنابراین در این مرحله هیچ عملیات Fixture اجرا نمی‌شود. تست‌های نوشته‌شده هنوز در محیط واقعی پروژه اجرا نشده‌اند. تغییرات در شاخه کاری جداگانه ثبت شده‌اند، چون شاخه `beta` قوانین محافظت‌شده دارد و commit مستقیم را رد می‌کند. طبق رویکرد فعلی، Pull Request ایجاد نشده است.

Commitهای شاخه:
- `7fb0d75307989c7dcc5a297849fc696c0912fb4b`
- `ce164e0183905c25def7dfdb0c329960020acfc9`


## 15. اتصال Environment Guard به فرمان Artisan محلی

در 2026-12-14 گام بعدی در شاخه کاری مستقل ریپوی Laravel انجام شد:

شاخه: `asgarimehdi/h-dashboard:work/contract-fixture-prepare-command`

فایل‌های اضافه/تغییریافته:
- `app/Console/Commands/PrepareContractFixtures.php`
- `tests/Feature/ContractFixturePrepareCommandTest.php`
- تغییر `bootstrap/app.php` برای ثبت مسیر فرمان‌های برنامه با `withCommands()`.

فرمان جدید:

```bash
php artisan contract-fixtures:prepare --confirm-test-environment
```

رفتار فعلی فرمان:
1. دیتابیس مؤثر را فقط از `TestDatabaseResolver::forCurrentProcess()` resolve می‌کند؛ مقادیر خام `.env` یا config دیتابیس جایگزین آن نمی‌شوند.
2. نام دیتابیس مورد انتظار را از `config('verify.test_database')` می‌گیرد.
3. `EnvironmentGuard` را با environment برنامه، دیتابیس resolve‌شده و گزینه تأیید صریح اجرا می‌کند.
4. در صورت شکست هر شرط با exit code غیرصفر متوقف می‌شود.
5. در صورت موفقیت فقط پیام تأیید و مشخصات غیرحساس مقصد را چاپ می‌کند.

**محدودیت عمدی این مرحله:** فرمان صرفاً read-only است. هیچ اتصال DB باز نمی‌کند، هیچ Fixture نمی‌سازد، هیچ migration یا truncate/delete/insert اجرا نمی‌کند و manifest یا run ایجاد نمی‌کند. این محدودیت تا زمان تکمیل طراحی run registry و cleanup حفظ می‌شود.

تست‌های Feature برای تأیید صریح، APP_ENV نامعتبر، driver غیر PostgreSQL، نام دیتابیس خارج allowlist و عدم فراخوانی عملیات DB اضافه شده‌اند. این تست‌ها نوشته شده‌اند اما هنوز اجرا نشده‌اند؛ بنابراین صحت Runtime و نتیجه تست‌ها تأییدشده محسوب نمی‌شود.

تغییرات در branch مستقل ثبت شده‌اند؛ Pull Request ساخته نشده است. برای اجرای واقعی تست‌ها ابتدا باید محیط توسعه و دیتابیس اختصاصی آزمون در دسترس باشد و سپس خروجی واقعی ثبت شود.


## 16. Run Registry و Alias Registry

در 2026-12-14 پایه محلی مدیریت اجرای Fixture در شاخه کاری Laravel اضافه شد:

شاخه: `asgarimehdi/h-dashboard:work/contract-fixture-run-registry`

فایل‌ها:
- `app/Support/ContractFixtures/RunRegistry.php`
- `app/Support/ContractFixtures/AliasRegistry.php`
- `tests/Unit/ContractFixtureRunRegistryTest.php`

### Run Registry

- برای هر اجرا شناسه تصادفی ۱۲۸ بیتی hex تولید می‌کند.
- برای هر Run پوشه مستقل و Manifest JSON ایجاد می‌کند.
- پوشه Run با مجوز محدود و فایل Manifest با مجوز `0600` ساخته می‌شود.
- نوشتن Manifest با فایل موقت و rename اتمیک انجام می‌شود؛ تغییرات هم‌زمان با lock فایل سریال می‌شوند.
- فقط شناسه دقیق منابعی که سازنده صریحاً گزارش کرده در `resources` ثبت می‌شود؛ registry هیچ query کشف منابع یا حذف عمومی انجام نمی‌دهد.
- شناسه Run قبل از استفاده با الگوی ثابت اعتبارسنجی می‌شود تا ورودی مسیرپیمایی پذیرفته نشود.
- وضعیت‌های پایه: `preparing`، `prepared`، `cleaning`، `cleanup_failed` و `cleaned`.
- ثبت resource و alias فقط در وضعیت `preparing` مجاز است؛ پس از آماده‌شدن Run، Manifest از نظر منابع و aliasها immutable می‌شود.

### Alias Registry

- Aliasها در Manifest همان Run نگهداری می‌شوند و بین Runها قابل مشاهده نیستند.
- Alias باید به resourceای با همان type و ID در همان Manifest اشاره کند.
- Alias تکراری، target خارج از Run و resolve با type ناسازگار رد می‌شود.
- ID منابع در Manifest به شکل رشته ذخیره می‌شود تا تفاوت integer/string باعث تغییر معنای alias نشود.

### مرزهای فعلی

- این اجزا هنوز به فرمان Artisan متصل نشده‌اند.
- هنوز هیچ مدل دامنه یا دیتابیسی برای ساخت Resource فراخوانی نمی‌شود.
- عملیات واقعی cleanup وجود ندارد؛ وضعیت‌های lifecycle فقط قرارداد داخلی ثبت‌شده‌اند.
- مسیر ذخیره‌سازی در زمان اتصال به فرمان باید به‌صورت صریح زیر `storage/framework/testing/contract-runs` تنظیم شود و در محیط غیر testing در دسترس نباشد.
- تست‌های Unit نوشته شده‌اند اما اجرا نشده‌اند؛ بنابراین صحت Runtime، مجوزهای فایل در سیستم‌عامل هدف و رفتار هم‌زمانی هنوز اثبات نشده‌اند.
- این مرحله هیچ اتصال یا mutation دیتابیس انجام نداده است.

**معیار گام بعد:** اتصال امن Run Registry به فرمان prepare در حالت صرفاً local/filesystem، ثبت وضعیت Run و سپس طراحی rollback/cleanup مبتنی بر فهرست IDهای manifest؛ تا پیش از تکمیل mapping و ownership، حذف رکوردهای DB اضافه نشود.


## 17. اتصال Run Registry به فرمان Prepare

در 2026-12-14 فرمان `contract-fixtures:prepare` به Run Registry متصل شد.

شاخه Laravel: `work/contract-fixture-run-registry`

تغییرات:
- تنظیم مسیر خصوصی `verify.contract_fixture_path` در `config/verify.php` با پیش‌فرض `storage/framework/testing/contract-runs`.
- پس از موفقیت Environment Guard، فرمان یک Run مستقل با Manifest محلی ایجاد می‌کند.
- شناسه Run در خروجی فرمان چاپ می‌شود.
- Manifest اولیه با وضعیت `preparing`، آرایه خالی منابع و Aliasها ایجاد می‌شود.
- مسیر ذخیره‌سازی در تست‌ها به دایرکتوری موقت اختصاصی هر تست تغییر داده شده و پس از تست پاک می‌شود.

نمونه اجرا:

```bash
php artisan contract-fixtures:prepare --confirm-test-environment
```

این فرمان اکنون فایل‌سیستم را تغییر می‌دهد، اما همچنان هیچ اتصال DB، insert، update، delete، migration یا truncate ندارد. اگر Guard رد شود، Run ایجاد نمی‌شود.

تست Feature برای ایجاد Manifest، رد شرایط ناامن بدون ایجاد Run و عدم فراخوانی عملیات DB اضافه شده است. تست‌ها هنوز اجرا نشده‌اند و این گزارش صرفاً وضعیت کد ثبت‌شده را بیان می‌کند.

**محدودیت باقی‌مانده:** Run در وضعیت `preparing` باقی می‌ماند؛ فرمان هنوز Fixture واقعی ایجاد نمی‌کند و وضعیت `prepared` را اعلام نمی‌کند. این تصمیم عمدی است تا تا زمان اضافه‌شدن عملیات ساخت و اعتبارسنجی Fixture، Run به‌اشتباه آماده تلقی نشود.


## 18. طراحی Fixture Validator و نگاشت به مدل‌های واقعی Laravel

در 2026-12-14 ساختار Fixture مشترک با مدل‌ها و مرجع Schema فعلی Laravel تطبیق داده شد. سند مستقل طراحی:

`tests/fixture-validation-and-laravel-mapping-v1.md`

### یافته‌های مهم

- `users.n_code` کلید خارجی به `persons.n_code` است؛ بنابراین ساخت User بدون Person معتبر ممکن نیست.
- Person علاوه بر نام و `n_code` به lookupهای تحصیلی، استخدامی، رتبه و سمت وابسته است. `persons.u_id` نیز در Schema جاری وجود دارد.
- عضویت‌ها در `user_units` ذخیره می‌شوند؛ نقش pivot فقط `responsible` یا `staff` است و برای هر کاربر حداکثر یک primary مجاز است.
- `valid_from` و `valid_until` در `user_units` ستون متناظر ندارند.
- `accounts[].state=disabled` را نمی‌توان بدون سیاست زمانی مصوب به Soft Delete تبدیل کرد.
- Role/Permission با Spatie قابل نگاشت است، اما Grant دامنه‌ای و Delegation با این ساختار یکی نیستند و مدل/جدول متناظر تأییدشده‌ای در برش فعلی ندارند.
- Fixture مشترک داده Person را ندارد؛ برای Laravel یک overlay مستقل و مصنوعی پیشنهاد شد تا قرارداد مشترک به Laravel وابسته نشود.
- Factoryهای فعلی User و Person دارای side effectهای ضمنی برای ساخت Unit، Person و lookupها هستند؛ Adapter نباید آن‌ها را مستقیم فراخوانی کند.

### طراحی Validator

اعتبارسنجی در سه سطح ساختاری، ارجاعی/معنایی و قابلیت نگاشت انجام می‌شود. خطاهای نامعتبر بودن Fixture از قابلیت‌های unsupported جدا گزارش می‌شوند. تمام validation باید پیش از اتصال DB انجام شود.

### وضعیت

این گام فقط طراحی و ثبت مستندات است. Validator، فایل overlay، Fixture Builder و cleanup دیتابیس هنوز پیاده‌سازی نشده‌اند. هیچ تستی اجرا نشده و هیچ DB mutation انجام نشده است.


## 19. پیاده‌سازی اولیه Fixture Validator در Laravel

در 2026-12-14 یک Validator مستقل از دیتابیس در شاخه کاری زیر اضافه شد:

`asgarimehdi/h-dashboard:work/contract-fixture-validator`

فایل‌ها:
- `app/Support/ContractFixtures/FixtureValidator.php`
- `tests/Unit/ContractFixtureValidatorTest.php`

### رفتار پیاده‌سازی‌شده

- اعتبارسنجی فیلدهای اصلی Fixture و ساختار collectionها.
- کنترل شکل و یکتایی Aliasها در هر collection.
- کنترل referenceهای Account، Unit، Membership، Role و سایر بخش‌های دارای ارجاع.
- کنترل نوع فیلدها، وضعیت Account، booleanهای Unit/Membership و نسخه Record.
- کنترل حداکثر یک Membership اصلی و یکتایی زوج Account/Unit.
- کنترل وجود parent و چرخه در سلسله‌مراتب Unit.
- کنترل ISO-8601 و ترتیب `valid_from` و `valid_until`.
- کنترل ساختار scope و stateهای انتقال Workflow.
- جداسازی `errors` از `unsupported`؛ از جمله disabled account، validity عضویت، Grant دامنه‌ای، Delegation، Record و Workflow که نگاشت تأییدشده در برش فعلی ندارند.
- خروجی ساختاریافته شامل `valid`, `errors[]` و `unsupported[]` با مسیر دقیق هر مورد.

### محدودیت‌ها

- Validator هنوز به فرمان Artisan متصل نشده و فایل را مستقیماً از مسیر نمی‌خواند؛ ورودی آن آرایه PHP یا متن JSON از طریق `validateJson()` است.
- فایل overlay مخصوص Person و lookupهای Laravel هنوز ساخته نشده است.
- capability profile برای انتخاب اینکه unsupportedها در یک اجرای خاص مانع شوند هنوز پیاده‌سازی نشده است.
- هیچ اتصال یا mutation دیتابیس انجام نمی‌شود.
- تست‌های Unit نوشته شده‌اند اما در این محیط اجرا نشده‌اند؛ بنابراین صحت Runtime هنوز تأیید نشده است.
- این پیاده‌سازی یک برش اولیه است و پیش از اتصال به Builder باید با Fixture کامل مشترک و edge caseهای آن تکمیل شود.


## 20. اتصال Validator و Overlay به فرمان Prepare

در 2026-12-14 مرحله اعتبارسنجی پیش از ساخت Run در شاخه کاری زیر پیاده‌سازی شد:

`asgarimehdi/h-dashboard:work/contract-fixture-validator-command`

### تغییرات

- فرمان `contract-fixtures:prepare` اکنون دو ورودی صریح می‌خواهد:
  - `--fixture=/path/to/core-mvp-v1.json`
  - `--laravel-overlay=/path/to/laravel-current-core-v1.json`
- Fixture مشترک ابتدا با `FixtureValidator` و سپس Overlay با `LaravelOverlayValidator` اعتبارسنجی می‌شود.
- خطاهای ساختاری، ارجاعی و Overlay با مسیر JSON و کد خطا چاپ می‌شوند.
- اگر Fixture قابلیت unsupported داشته باشد، فرمان متوقف می‌شود؛ هیچ Run ساخته نمی‌شود و هیچ بخش پشتیبانی‌نشده نادیده گرفته نمی‌شود.
- Run فقط پس از موفقیت Guard، Fixture Validator و Overlay Validator ساخته می‌شود.
- هیچ اتصال دیتابیس، lookup query، Factory، migration یا mutation انجام نمی‌شود.

### Laravel Overlay

فایل نمونه در مخزن Laravel:

`tests/fixtures/adapters/laravel-current-core-v1.json`

این فایل برای هر Account دقیقاً یک Person profile مصنوعی با `n_code` ده‌رقمی، نام، چهار lookup alias و `person_unit` تعریف می‌کند. چهار lookup لازم عبارت‌اند از `tahsils`, `estekhdams`, `radifs`, `semats`.

ستون `persons.u_id` در migration پایه NOT NULL است؛ بنابراین حتی Account بدون Membership نیز به یک Person Unit صریح در Overlay نیاز دارد. این فیلد به‌خودی‌خود Membership یا Scope دسترسی ایجاد نمی‌کند.

کدهای ملی نمونه محدوده رزروشده Production محسوب نمی‌شوند. Builder آینده باید collision را در DB تست بررسی و در صورت وجود، بدون reuse یا overwrite متوقف شود.

### اصلاحات Validator

- خطاهای parse تاریخ با `Throwable` مدیریت می‌شوند تا ورودی نامعتبر باعث exception کنترل‌نشده نشود.
- سازگاری دوطرفه Account و Membership بررسی می‌شود؛ Account نمی‌تواند Membership متعلق به حساب دیگر را معرفی کند.

### محدودیت و وضعیت

- Fixture کامل `core-mvp-v1.json` در حال حاضر شامل Grant، Delegation، Record، Workflow و validity زمانی Membership است که Adapter Laravel این مرحله هنوز آن‌ها را پشتیبانی نمی‌کند؛ بنابراین فرمان عمداً Run ایجاد نمی‌کند.
- Overlay و Validator هنوز هیچ رکوردی ایجاد نمی‌کنند.
- Builder و cleanup دیتابیس هنوز پیاده‌سازی نشده‌اند.
- تست‌های Unit و Feature نوشته شده‌اند اما اجرا نشده‌اند.


### اصلاح Fixture مرجع

در جریان افزودن کنترل مالکیت Membership، ناسازگاری سه Account در Fixture مرجع شناسایی و اصلاح شد:
- `U_MULTI` اکنون به `M_MULTI_A` و `M_MULTI_B` ارجاع می‌دهد.
- برای `U_DISABLED`، عضویت مستقل `M_DISABLED_A` اضافه شد.
- برای `U_DELEGATE`، عضویت مستقل `M_DELEGATE_A` اضافه شد.

همچنین `M_EXPIRED` به فهرست عضویت‌های `U_A` افزوده شد؛ فهرست Membership در دو جهت کنترل می‌شود و هر Membership باید هم مالک درست داشته باشد و هم در فهرست Account مالک خود آمده باشد. پس از اصلاح، هفت Account و هشت Membership در Fixture وجود دارند و هیچ ارجاع ناقص یا متناقضی باقی نمانده است. این بررسی روی JSON انجام شده است؛ اجرای کلاس PHP و تست‌های آن هنوز انجام نشده است.


## 21. پروفایل قابلیت و Projection برش Identity/Organization

در 2026-12-14 یک پروفایل صریح برای نخستین برش Laravel در شاخه کاری زیر اضافه شد:

`asgarimehdi/h-dashboard:work/contract-fixture-core-builder`

### هدف برش

فقط ساختارهای زیر در دامنه این برش قرار دارند:
- Account/User فعال
- Person مصنوعی متناظر با هر Account انتخاب‌شده
- Unit و سلسله‌مراتب آن
- Membership در `user_units` بدون معنای زمانی

این مرحله هنوز Builder دیتابیسی نیست و هیچ رکوردی ایجاد نمی‌کند.

### پروفایل

فایل:

`tests/fixtures/adapters/laravel-identity-organization-v1.json`

- Accountهای واردشده: `U_A`, `U_B`, `U_MULTI`, `U_NO_SCOPE`, `U_DELEGATE`
- Accountهای کنارگذاشته‌شده:
  - `U_ADMIN`: وابسته به معنای IAM/Grant که در این برش پیاده نشده است.
  - `U_DISABLED`: نگاشت disabled به SoftDeletes یا وضعیت دیگر هنوز تصویب نشده است.
- چهار Unit در برش باقی می‌مانند.
- Membershipهای واردشده: `M_A`, `M_B`, `M_MULTI_A`, `M_MULTI_B`, `M_DELEGATE_A`
- `M_ADMIN_ROOT`, `M_DISABLED_A`, `M_EXPIRED` با دلیل صریح کنار گذاشته می‌شوند.
- Roles، Direct Permissions، Grants، Records، Workflow، Delegations و validity زمانی Membership در این برش پشتیبانی نمی‌شوند و در پروفایل با دلیل ثبت شده‌اند.

### پیاده‌سازی

- `FixtureCapabilityProfile` هر Account، Unit و Membership را ملزم می‌کند دقیقاً در یکی از فهرست include یا exclude باشد.
- alias ناشناخته، alias طبقه‌بندی‌نشده، overlap، دلیل خالی و collection غیرخالیِ بدون exclusion صریح رد می‌شود.
- Projection فقط داده‌های مشخص‌شده را در حافظه نگه می‌دارد؛ فایل Fixture مشترک تغییر نمی‌کند.
- Overlay مربوط به Person نیز به Accountهای انتخاب‌شده محدود می‌شود.
- فرمان Prepare پس از projection، Fixture و Overlay را دوباره اعتبارسنجی می‌کند.
- Run فقط پس از موفقیت همه کنترل‌ها ایجاد می‌شود.

### محدودیت ایمنی

- هیچ DB connection یا query انجام نمی‌شود.
- هیچ Factory، Model save، migration، insert/update/delete یا cleanup وجود ندارد.
- Run ایجادشده هنوز Manifest خالی با وضعیت `preparing` است.
- تست‌های Unit و Feature نوشته شده‌اند اما اجرا نشده‌اند.

### کنترل سازگاری ورودی‌ها

با بررسی JSONهای ثبت‌شده، پوشش aliasها کامل بود:
- ۵ Account واردشده و ۲ Account کنارگذاشته‌شده
- ۴ Unit واردشده
- ۵ Membership واردشده و ۳ Membership کنارگذاشته‌شده
- برای هر ۵ Account انتخاب‌شده، یک Person profile موجود است.
- Membership انتخاب‌شده به Account و Unit انتخاب‌شده ارجاع می‌دهد.

این کنترل روی JSON انجام شده و جایگزین اجرای تست PHP یا بررسی runtime نیست.
