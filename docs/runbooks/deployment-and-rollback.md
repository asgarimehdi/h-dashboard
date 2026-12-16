# Runbook استقرار، rollback و maintenance مایگریشن — h-dashboard

> **نوع سند:** رویهٔ عملیاتی (docs-only). این سند هیچ رفتار، config، workflow یا کدی را تغییر نمی‌دهد. مرجع نصب و راه‌اندازی همان [`install-guid.md`](../../install-guid.md) است و این runbook فقط ترتیب، کنترل‌ها و معیارهای توقف یک release را روی همان نصب تعریف می‌کند.
>
> **دامنه:** یک release روی سرور production/staging با همان معماری `install-guid.md` (Nginx + PHP-FPM روی host؛ Postgres/PostGIS و Redis در Docker).
> **خارج از دامنه:** provisioning اولیه، TLS/گواهی، نسخهٔ off-host پشتیبان و monitoring. این‌ها موضوع و issue جدا هستند و در این سند فقط به‌عنوان پیش‌نیاز یا معیار توقف به آن‌ها ارجاع می‌شود.
>
> **وضعیت CI:** هیچ job استقرار/release در `.github/workflows/` وجود ندارد (فقط `test.yml`، `codeql.yml` و `theme-sweep-35.yml`). استقرار روی سرور یک رویهٔ دستی است؛ پس این سند تنها مرجع ترتیب آن است.

## 0. قواعد ثابت

1. **نسخه‌محور:** هر release با یک tag یا commit SHA مشخص مستقر می‌شود. rollback یعنی بازگشت دقیق به همان SHA ثبت‌شده در شروع کار (بخش 2.1) — نه `git pull` روی شاخهٔ متغیر.
2. **داده از snapshot برمی‌گردد، نه با `migrate:rollback`.** `migrate:rollback` در production یک ابزار معمول نیست؛ سه migration این repo عمداً از rollback امتناع می‌کنند (بخش 5.2).
3. **هیچ migration بدون snapshot کامل اجرا نمی‌شود.** حداقل `pg_dump` بخش 4.2. آرشیو درون‌برنامه‌ای (`/tools/backup`) به‌تنهایی پوشش rollback کامل داده/فایل/نقش‌ها را نمی‌دهد (بخش 4.3 و 7.2).
4. **معیار توقف (بخش 9) بر «شاید خودش درست شود» مقدم است.** اگر یکی از شرایط توقف رخ داد، کار متوقف و rollback طبق بخش‌های 6/7 اجرا می‌شود.
5. **اسرار چاپ نمی‌شوند:** رمزهای `.env`، `POSTGRES_PASSWORD`، `REDIS_PASSWORD` و مقدار `--secret` maintenance نباید در command line، تاریخچهٔ shell، لاگ یا PR بیایند.

## 1. پیش‌نیازها

- دسترسی SSH با کاربر سرویس (در `install-guid.md` §3: کاربر `dashboard`) و دسترسی `docker` برای dump/restore، طبق همان نصب.
- یک حساب با نقش `admin` که به `/tools/backup` دسترسی دارد (مسیرها در `routes/web.php`: `role:admin`؛ صفحهٔ Livewire `backup.index`).
- فضای دیسک کافی: حداقل ۲ برابر حجم فعلی دیتابیس برای dump + آرشیو + log.
- پنجرهٔ اعلام‌شده برای maintenance و یک نفر مسئول تصمیم rollback.
- ابزارهای `git`، `composer`، `npm` و `php` مطابق نسخه‌های `install-guid.md` §1.

> در دستورهای این سند، `<base-url>` را با آدرس عمومی همان deployment جایگزین کنید (مقدار `APP_URL`؛ مثلاً `https://dashboard.example.org` یا `http://<host>` مطابق nginx مستقر — `install-guid.md` §8).

فایل‌ها و مسیرهایی که در این سند مبنای تصمیم‌اند:

| مورد | مسیر / مرجع |
|---|---|
| نصب، nginx، systemd و cron | `install-guid.md` §7–§12 |
| workerهای سه‌گانهٔ صف | `install-guid.md` §11 (`redis`، `redis-maintenance`، `redis-reports`) |
| زمان‌بندی (schedule) | `bootstrap/app.php` (`->withSchedule(...)`) |
| health check | `bootstrap/app.php` (`health: '/up'`) — فقط boot check است، نه بررسی DB/Redis/queue |
| آرشیو و retention | `app/Services/Backup/BackupService.php` (`SCHEDULED_RETENTION = 14`) |
| جدول‌های پوشش‌داده‌شده در backup | `app/Support/Backup/TableRegistry.php` |
| restore و محدودیت‌های آن | `app/Services/Backup/RestoreService.php`، `resources/views/livewire/backup/index.blade.php` |
| ساخت backup دستی/زمان‌بندی‌شده | `app/Console/Commands/CreateBackup.php` (`backup:create`) |
| قواعد backup/restore و rollback در تست‌ها | [`docs/agents/features.md`](../agents/features.md)، [`docs/agents/testing.md`](../agents/testing.md) |

## 2. آماده‌سازی (بدون توقف سرویس)

### 2.1 ثبت وضعیت فعلی

در ریشهٔ برنامه (مثلاً `/home/dashboard/h-dashboard`):

```bash
git rev-parse HEAD                      # SHA فعلی = هدف بازگشت کد
git describe --tags --always
git status --porcelain                  # باید خالی باشد مگر package-lock شناخته‌شده
php artisan migrate:status | tail -n 10 # چند migration اجرا شده است
php artisan about --only=environment    # APP_ENV باید production باشد
```

SHA فعلی، تعداد migrationهای اجراشده، زمان و نام اپراتور را در ops log ثبت کنید.

### 2.2 بررسی فضای دیسک و سلامت پایه

```bash
df -h / /home
du -sh storage/app/private/backup storage/logs
curl -fsS <base-url>/up && echo OK
systemctl status nginx php8.5-fpm h-dashboard-queue h-dashboard-queue-maintenance h-dashboard-queue-reports --no-pager
docker ps --filter name=h-dashboard-postgis --filter name=h-dashboard-redis
```

اگر فضای آزاد کم است یا سرویسی پیش از deploy از قبل خراب است، release را شروع نکنید؛ اول وضعیت پایه را سالم کنید.

### 2.3 دریافت نسخهٔ هدف (بدون اعمال)

```bash
git fetch --tags origin
git show --stat <target-tag-or-sha> | head -n 40
git diff --name-only <current-sha> <target-sha> -- database/migrations
```

اگر خروجی `database/migrations` خالی است، release «فقط کد/asset» است و می‌توان maintenance را کوتاه یا حذف کرد (جدول بخش 3). در غیر این صورت، مسیر «همراه با migration» را بروید.

## 3. انتخاب مسیر release

| نوع release | maintenance | توقف workerها | snapshot `pg_dump` | آرشیو `backup:create` |
|---|---|---|---|---|
| فقط کد/asset، بدون migration | اختیاری (برای اطمینان کوتاه) | اختیاری (توقف فیزیکی لازم نیست؛ `queue:restart` کافی است) | توصیه‌شده | توصیه‌شده |
| migration افزایشی (additive) | **بله** | **بله** | **بله** | **بله** |
| migration تغییردهنده/حذف یا بازنویسی داده | **بله** | **بله** | **بله + کپی off-host** | **بله + کپی off-host** |

> در maintenance mode زمان‌بند (schedule) عادی متوقف است؛ اما cron هر دقیقه `schedule:run` را اجرا می‌کند و خودش در حالت down کارها را رد می‌کند. برای اطمینان از نبودن نوشتن هم‌زمان، workerها را هم موقتاً stop کنید.

## 4. انجماد نوشتن و snapshot پیش از migration

### 4.1 ورود به maintenance و توقف workerها

```bash
php artisan down --retry=60 --with-secret
sudo systemctl stop h-dashboard-queue h-dashboard-queue-maintenance h-dashboard-queue-reports
```

- خروجی `--with-secret` یک URL یک‌بارمصرف برای bypass چاپ می‌کند؛ آن را در ops log ننویسید و فقط در همین پنجره استفاده کنید.
- `/up` در maintenance هم 200 برمی‌گرداند (health route از `PreventRequestsDuringMaintenance` مستثنی است)؛ پس 200 بودن `/up` به‌معنای آماده بودن کاربران برای استفاده نیست.

### 4.2 `pg_dump` — مرجع اصلی rollback داده

```bash
docker exec h-dashboard-postgis sh -c \
  'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Fc -f /tmp/predeploy.dump'
docker cp h-dashboard-postgis:/tmp/predeploy.dump "./predeploy-$(date +%Y%m%d-%H%M).dump"
docker exec h-dashboard-postgis rm -f /tmp/predeploy.dump
ls -lh predeploy-*.dump
sha256sum predeploy-*.dump
```

- `POSTGRES_USER` / `POSTGRES_DB` داخل کانتینر از همان `.env` compose تأمین می‌شوند؛ exec داخل کانتینر از سوکت محلی استفاده می‌کند و رمزی در command line یا تاریخچه نمی‌آید.
- checksum را ثبت کنید؛ در rollback باید تطابق داشته باشد.
- dump شامل کل دیتابیس است: جداول کسب‌وکار، جداول سیستمی/صف و جداول Spatie. (sessionها اینجا در Redis هستند و در dump نیستند.)

### 4.3 آرشیو درون‌برنامه‌ای (برای مسیر restore در UI)

```bash
php artisan backup:create --dry-run
php artisan backup:create
ls -lh storage/app/private/backup/scheduled/
```

- این فرمان آرشیو را در `storage/app/private/backup/scheduled/` می‌نویسد و فقط ۱۴ آرشیو کامل آخر را نگه می‌دارد (`BackupService::SCHEDULED_RETENTION`).
- **local-only:** آرشیو روی همان سرور و دیسک است و با از دست رفتن host/disk از بین می‌رود. برای rollback واقعی، `pg_dump` بخش 4.2 ملاک است.
- پوشش آن ۳۲ جدول کسب‌وکار است؛ جداول سیستمی، جداول Spatie (نقش/مجوز) و ledger مربوط به PostGIS و **بایت‌های فایل‌های پیوست** در آن نیستند (`TableRegistry.php`، `BackupService.php`).
- برای rollback از UI (`/tools/backup`)، آرشیو باید به ماشین اپراتور منتقل شود و دوباره در فرم restore آپلود شود؛ سقف آپلود UI 200MB است (`max:204800`).

### 4.4 کپی off-host (اجباری برای release همراه migration)

آرشیوها و dump را پیش از هر تغییر به مقصد بیرونی سازمان (طبق رویهٔ backup off-host) منتقل و سالم بودن آن را تأیید کنید. تا وقتی نسخهٔ بیرونی و checksum تأیید نشده، migration را اجرا نکنید.

> اگر رویهٔ off-host هنوز برقرار نیست، این release نباید migration داشته باشد؛ این محدودیت در یافتهٔ P0 جدا پیگیری می‌شود.

## 5. استقرار

### 5.1 کد و asset

```bash
git checkout <target-tag-or-sha>
composer install --no-dev --optimize-autoloader
npm ci && npm run build
```

- روی سرور هرگز `git pull` روی `beta` نزنید؛ release باید دقیقاً با tag/SHA باشد.
- `npm run build` الزامی است؛ بدون `public/build/manifest.json` همهٔ صفحات 500 می‌شوند (`install-guid.md` §4).
- اگر `composer install` یا `npm run build` شکست خورد: migration هنوز اجرا نشده؛ Workerها را روشن نکنید و طبق بخش 6 (rollback کد) برگردید، سپس از maintenance خارج شوید.
- اگر release کلید جدیدی در `.env` لازم دارد: ابتدا کلیدهای جدید را از مقایسه با `.env.example.pgsql` به `.env` اضافه کنید (بدون چاپ مقدار secrets)، سپس در ادامه `config:clear` و `optimize` اجرا شود. اگر `.env` تغییر کرد و `config:clear` اجرا نشود، مقدار جدید دیده نمی‌شود (`install-guid.md` §10).

### 5.2 migration

```bash
php artisan migrate:status
php artisan migrate --pretend --force | head -n 80
php artisan migrate --force
php artisan migrate:status
```

- `--pretend` فقط SQL را چاپ می‌کند؛ migrationهایی که در `up()` داده می‌نویسند یا ستون را تغییر می‌دهند باید دستی بازبینی شوند.
- `--force` در production الزامی است (`install-guid.md` §6).
- اگر migration با خطا متوقف شد: **`migrate:rollback` را به‌عنوان واکنش خودکار اجرا نکنید.** خروجی خطا و `migrate:status` را ثبت کنید؛ بین fix-forward و بازگشت از snapshot (بخش 7) تصمیم بگیرید. در Postgres هر migration در transaction اجرا می‌شود، اما migration بعدی که داده را تغییر می‌دهد ممکن است با schema تغییرکرده ناسازگار باشد؛ بنابراین ابتدا وضعیت واقعی را بخوانید.

### 5.3 پایان استقرار

```bash
php artisan optimize
php artisan queue:restart
sudo systemctl start h-dashboard-queue h-dashboard-queue-maintenance h-dashboard-queue-reports
php artisan up
curl -fsS <base-url>/up && echo OK
```

- `optimize` کش config/route/view/event را می‌سازد و بعد از هر deploy لازم است (`install-guid.md` §10).
- `queue:restart` باعث می‌شود workerها پس از کار جاری با کد جدید بالا بیایند؛ سرویس‌های systemd با `Restart=always` دوباره اجرا می‌شوند (`install-guid.md` §11).
- اگر `.env` عوض شده بود، قبل از `optimize` دستور `php artisan config:clear` را هم اجرا کنید.
- scheduler نیازی به restart ندارد؛ cron هر دقیقه `schedule:run` را با کد جدید اجرا می‌کند.

سپس چک‌لیست بخش 8 را کامل کنید.

## 6. rollback کد

### 6.1 چه زمانی

- `/up` یا `/login` بعد از deploy به‌صورت پایدار 500/503 می‌دهد،
- workerها crash-loop دارند یا `failed_jobs` به‌سرعت بالا می‌رود،
- regression تأییدشده‌ای هست که fix-forward سریع در پنجره ممکن نیست،
- migration شکست خورده و تصمیم به بازگشت به نسخهٔ قبل گرفته شده است.

### 6.2 مراحل

```bash
cd /home/dashboard/h-dashboard
php artisan down --retry=60 --with-secret     # اگر از قبل down نیست
git checkout <previous-sha>                   # همان SHA بخش 2.1
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan optimize
php artisan queue:restart
php artisan up
curl -fsS <base-url>/up && echo OK
```

- workerها در حین نصب dependency باید متوقف باشند یا پس از آن `queue:restart` شوند.
- **سازگاری schema:** اگر release همراه migration بوده و migrationها additive/backward-compatible نبوده‌اند، rollback کد کافی نیست؛ بخش 7 (rollback داده) را هم اجرا کنید. migrationهای این repo باید additive باشند تا کد قبلی روی schema جدید کار کند.
- بعد از rollback کد، چک‌لیست بخش 8 را دوباره کامل کنید.

## 7. rollback داده

### 7.1 از `pg_dump` (مسیر اصلی)

```bash
sudo systemctl stop php8.5-fpm h-dashboard-queue h-dashboard-queue-maintenance h-dashboard-queue-reports
php artisan down --retry=60 --with-secret
docker cp ./predeploy-<timestamp>.dump h-dashboard-postgis:/tmp/predeploy.restore.dump
docker exec h-dashboard-postgis sh -c \
  'pg_restore -U "$POSTGRES_USER" -d "$POSTGRES_DB" --clean --if-exists --no-owner --single-transaction /tmp/predeploy.restore.dump'
docker exec h-dashboard-postgis rm -f /tmp/predeploy.restore.dump
php artisan cache:clear
php artisan optimize
sudo systemctl start php8.5-fpm h-dashboard-queue h-dashboard-queue-maintenance h-dashboard-queue-reports
php artisan migrate:status
curl -fsS <base-url>/up && echo OK
php artisan up
```

- پیش از restore، checksum فایل dump را با مقدار ثبت‌شده در 4.2 مقایسه کنید؛ در صورت عدم تطابق توقف کنید.
- توقف `php8.5-fpm` و workerها برای این است که اتصال باز دیگری هنگام `--clean` و drop/recreate وجود نداشته باشد.
- `--single-transaction` باعث می‌شود restore یا کامل اعمال شود یا هیچ اثری نداشته باشد.
- **Redis با Postgres rollback نمی‌شود:** cache، صف و sessionها در Redis هستند. پس از restore، `php artisan cache:clear` و `queue:restart` لازم است؛ jobهای صف که پس از snapshot ساخته شده‌اند ممکن است با schema قدیمی ناسازگار باشند — پیش از فعال‌کردن مصرف صف، صف را بررسی کنید. برای rollback با حساسیت امنیتی، همهٔ کاربران را مجبور به ورود مجدد کنید (پاک‌سازی session store).
- پس از restore، محیط باید با همان نسخهٔ کد سازگار باشد: اگر rollback کد هم لازم است، ابتدا بخش 6.2 را اجرا کنید و سپس این بخش را.

### 7.2 restore درون‌برنامه‌ای (`/tools/backup`)

این مسیر فقط زمانی مناسب است که فایل zip آرشیو در دست باشد (یا برای بازگرداندن یک جدول مشخص):

1. با حساب `admin` وارد `/tools/backup` شوید.
2. فایل zip را انتخاب و جدول هدف یا `full` را مشخص کنید؛ سقف آپلود 200MB است.
3. restore اتمیک در یک transaction انجام می‌شود و پیش از آن اعتبارسنجی می‌شود.
4. در restore کامل یا جدول `users`، هشدارها را جدی بگیرید: نقش‌ها و مجوزها (`model_has_roles` / `model_has_permissions`)، توکن‌ها و sessionهای حساب‌های پیش از restore باطل می‌شوند و **بازگردانی نمی‌شوند**؛ نقش‌ها باید دستی دوباره تخصیص داده شوند (`RestoreService.php`، هشدار صفحهٔ backup).
5. بایت‌های فایل‌های پیوست در backup نیستند و با restore برنمی‌گردند؛ orphanها حذف می‌شوند. برای فایل‌ها باید کپی فایل‌سیستم سرور را جداگانه نگه داشت.

### 7.3 پس از rollback داده

- `php artisan migrate:status` باید با تعداد migrationهای ثبت‌شده در 2.1 بخواند.
- صف را بررسی کنید (`php artisan queue:failed`)، workerها را روشن کنید و `/up` را بسنجید.
- اگر migration باقی‌مانده‌ای روی DB قدیمی وجود دارد، آن را کورکورانه اجرا نکنید؛ ابتدا هماهنگی با توسعه‌دهنده و بررسی migration.
- ops log را با علت rollback، فایل مورد استفاده، checksum و زمان تکمیل کنید.

## 8. چک‌لیست پس از استقرار

| # | بررسی | فرمان / عمل | انتظار |
|---|---|---|---|
| 1 | boot | `curl -fsS <base-url>/up` | 200 (فقط boot check؛ DB/Redis/queue را تضمین نمی‌کند) |
| 2 | صفحهٔ ورود | `curl -sI <base-url>/login` | 200 |
| 3 | ورود واقعی | ورود با یک حساب غیرادمین و یک ادمین | داشبورد بدون 500 |
| 4 | صفحات کلیدی | `/dashboard`، `/hr-dashboard`، `/tickets/inbox`، `/units`، `/map` | 200 و بدون خطای کنسول مرورگر |
| 5 | هدر CSP | `curl -sI <base-url>/login \| grep -i '^content-security-policy'` | مطابق حالت مورد انتظار deployment (enforcing یا report-only؛ `install-guid.md` §13) — بدون تغییر ناخواسته |
| 6 | وضعیت migration | `php artisan migrate:status` | هیچ `Pending` |
| 7 | workerها | `systemctl status h-dashboard-queue h-dashboard-queue-maintenance h-dashboard-queue-reports --no-pager` | همه `active (running)`، بدون restart loop |
| 8 | صف ناموفق | `php artisan queue:failed` | خالی یا فقط موارد قدیمی شناخته‌شده |
| 9 | زمان‌بند | `php artisan schedule:list` | شامل وظایف زمان‌بندی‌شده در `bootstrap/app.php` |
| 10 | لاگ | `tail -n 100 storage/logs/laravel.log` | بدون ERROR تازه و بدون رشد سریع |
| 11 | backup | `/tools/backup` یا آخرین ردیف `backup_runs` | آخرین اجرا موفق؛ آرشیو سالم |
| 12 | ثبت | ops log | SHA مستقر، زمان، اپراتور، نتیجه |

> `/up` فقط boot check است (`docs/agents/features.md`)؛ برای readiness واقعی باید workerها، صف، لاگ و صفحات بخش بالا را هم دید.

## 9. معیارهای توقف (Stop criteria)

در هر یک از موارد زیر ادامه ندهید؛ وضعیت را در ops log ثبت کنید و طبق بخش 6 یا 7 عمل کنید:

| نشانه | اقدام |
|---|---|
| `/up` بعد از deploy غیر 200 است یا `/login` خطای 500 پایدار می‌دهد | توقف؛ بررسی لاگ کوتاه (کمتر از چند دقیقه)؛ در غیر این صورت rollback کد (بخش 6) |
| migration با خطا متوقف شد یا `migrate:status` ناسازگار نشان می‌دهد | توقف؛ خروجی خطا و SQL `--pretend` را ثبت کنید؛ fix-forward فقط اگر امن و مشخص باشد، وگرنه snapshot restore (بخش 7) |
| workerها restart loop دارند یا `failed_jobs` به‌سرعت بالا می‌رود | توقف؛ rollback کد |
| خطای 419/403 سراسری برای کاربران یا از دست رفتن نشست‌ها بعد از release | توقف؛ بررسی `.env`/config cache؛ در صورت نیاز rollback کد |
| خطای CSP در کنسول یا منبع first-party مسدود می‌شود | توقف؛ rollback به مقدار قبلی CSP با `config:clear && optimize` و ثبت دلیل (طبق `install-guid.md` §13) |
| فضای دیسک کمتر از 10٪ یا رشد غیرعادی `laravel.log` / حجم آرشیوها | توقف؛ پاک‌سازی مجاز و بررسی ریشهٔ رشد پیش از ادامه |
| dump/restore ناموفق، فایل ناقص یا عدم تطابق checksum | توقف کامل؛ تا سالم‌شدن نسخهٔ پشتیبان هیچ کار دیگری روی DB انجام نشود |
| تفاوت شمارش جداول کلیدی (مثلاً `tickets`، `persons`، `users`) با قبل از release | توقف؛ rollback داده از snapshot (بخش 7) |
| هر نشانهٔ نشت اطلاعات (PII در لاگ/پاسخ، هدر امنیتی ناخواسته، خطای دسترسی) | توقف فوری؛ rollback، اطلاع به مسئول امنیت و ثبت رخداد |

همچنین این کارها در production ممنوع است: `migrate:fresh`، `migrate:refresh`، `db:wipe`، `migrate:reset`، `git reset --hard` بدون بررسی، حذف دستی آرشیوها یا dumpها، و تغییر `.env` بدون `config:clear`.

## 10. قالب ثبت عملیات (ops log)

```text
Release:
  target SHA/tag:        ...
  previous SHA:          ...
  operator:              ...
  window (start/end):    ...
Snapshot:
  pg_dump file + sha256: ...
  backup:create archive: ...
  off-host copy OK:      yes/no (اگر migration دارد باید yes)
  migrations before:     N
Deploy:
  migrations applied:    N
  optimize + queue:restart: done
Post-deploy checklist:  items 1..12 = pass/fail (توضیح fail)
Rollback (اگر):
  reason:                ...
  code rolled back to:   ...
  data restored from:    ... + checksum
  verify after rollback: pass/fail
Notes:
```

## 11. مراجع

- [`install-guid.md`](../../install-guid.md) — نصب، Nginx، permissionها، workerها، زمان‌بند، go-live و CSP.
- [`docs/agents/features.md`](../agents/features.md) — قرارداد backup/restore، زمان‌بندی، رفتار `/up` و retention.
- [`docs/agents/testing.md`](../agents/testing.md) — ردیف `migrate:rollback` و سه migration دارای گارد rollback (#1525).
- [`docs/README.md`](../README.md) — فهرست اسناد.
