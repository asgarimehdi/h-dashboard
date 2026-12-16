# ممیزی IAM، نقش‌ها، مجوزها و Abilityهای API فعلی — v3.9

> **جایگاه این سند:** ممیزی وضعیت API فعلی در زمان نگارش؛ نیازمند تطبیق با کد روز. جهت فعلی: Laravel + Livewire. ماتریس وضعیت: `docs/contracts-traceability.md`.

**تاریخ بررسی:** 2026-12-14  
**مخزن:** `asgarimehdi/h-dashboard`، شاخه `beta`  
**Commit درخت بررسی‌شده:** `e29de3c8913a92f37e815855464d05eda00b8bc8`

> این سند نتیجه بررسی ایستای کد و تست‌هاست. هیچ‌یک از تست‌های این مرحله اجرا نشده‌اند؛ تعداد تست‌ها فقط شمارش موارد تعریف‌شده در فایل‌هاست.

## 1. خلاصه مدیریتی

IAM فعلی بر پایه Spatie Permission و Sanctum ساخته شده است:
- Roleها و Permissionها با Guard برابر `web` نگهداری می‌شوند.
- مجوز مؤثر کاربر از ترکیب Roleهای او و Permissionهای مستقیم به دست می‌آید.
- API دو لایه کنترل دارد: Sanctum token ability و مجوز Spatie در Middleware.
- نگاشت Permission به Ability در یک کلاس متمرکز قرار دارد.
- مدیریت Role و Permission از طریق صفحات Livewire وب انجام می‌شود؛ در Routeهای API فعلی عملیات مدیریتی مستقل برای Role، Permission، Grant، Scope یا Delegation دیده نشد.
- واگذاری نقش/مجوز با محدودیت جلوگیری از افزایش اختیار مدیر غیرادمین کنترل شده است.
- تغییرات مهم مجوز می‌توانند توکن‌های API را باطل کنند و تغییر عضویت/مجوز نشست وب را نیز از طریق epoch بی‌اعتبار می‌کند.

**نتیجه:** رفتار امنیتی فعلی از چند کنترل دفاعی مهم برخوردار است، اما مدل آن هنوز با IAM مستقل هدف یکسان نیست؛ به‌ویژه Scope و Delegation عمومی در مدل Spatie فعلی جایگزین کامل ندارند.

## 2. نقشه کد

| حوزه | فایل |
|---|---|
| مدل حساب و Roleها | `app/Models/User.php` |
| نگاشت Permission به API Ability | `app/Support/ApiAbilities.php` |
| کنترل سقف واگذاری اختیار | `app/Support/RoleGuard.php` |
| اعتبارسنجی epoch نشست | `app/Http/Middleware/ValidateSessionEpoch.php` |
| تبدیل metadata دسترسی به OpenAPI | `app/OpenApi/Transformers/ApiAccessMetadataTransformer.php` |
| تعریف Permissionها | `database/seeders/PermissionSeeder.php` |
| تعریف Roleهای پایه | `database/seeders/RoleSeeder.php` |
| صفحه مدیریت Role | `resources/views/livewire/roles/index.blade.php` |
| صفحه مدیریت Permission | `resources/views/livewire/permissions/index.blade.php` |
| Routeهای API و Middlewareهای آن | `routes/api.php` |
| Routeهای وب و مدیریت کاربران | `routes/web.php` |

## 3. مدل Role و Permission

### 3.1 پیاده‌سازی فعلی

- مدل `User` از Trait مربوط به Spatie `HasRoles` استفاده می‌کند.
- Guard مدل `web` است.
- Permissionهای مستقیم و Permissionهای Roleها با `getAllPermissions()` ترکیب می‌شوند.
- Roleهای پایه در Seeder تعریف شده‌اند:
  - `admin`
  - `unit_manager`
  - `expert`
  - `user`
- Permissionها نام‌های دامنه‌ای مانند `manage_hardware`، `create_ticket`، `organization`، `manage_personnel` و `manage_roles` دارند.
- نقش عضویت در `user_units.role` مانند `staff` و `responsible` با Role امنیتی Spatie متفاوت است.

### 3.2 نقش‌های پایه Seed شده

| Role | Permissionهای اصلی |
|---|---|
| admin | تمام Permissionهای موجود در زمان اجرای RoleSeeder |
| unit_manager | تیکت واحد، مشاهده تیکت ارجاعی، ساختار سازمانی و مدیریت پرسنل |
| expert | ایجاد تیکت و مشاهده تیکت ارجاعی |
| user | ایجاد تیکت |

این‌ها نقش‌های اولیه Seeder هستند؛ کاربران مدیریتی می‌توانند Roleهای جدید بسازند و تغییر دهند. بنابراین این جدول فهرست کامل Roleهای ممکن در سامانه نیست.

### 3.3 محدودیت مدل فعلی

- نقش‌ها به‌صورت عمومی برای User تعریف شده‌اند؛ رابطه Grant به واحد/Scope سازمانی در مدل Spatie به‌تنهایی وجود ندارد.
- عضویت در واحد و Role امنیتی دو مفهوم مجزا هستند، اما Role فعلی ذاتاً به یک Membership مشخص متصل نیست.
- مدل فعلی برای Permissionهای مستقیم و Roleها مناسب است، اما برای تاریخچه اعطای مجوز، محدوده هر Grant، تفویض موقت و منشأ اختیار به مدل مستقل نیاز دارد.

## 4. نگاشت Permission به Ability

کلاس `ApiAbilities` منبع واحد نگاشت است.

### 4.1 قواعد

- تمام توکن‌ها مستقل از Permission کاربر، این Abilityها را دارند: `notifications:read` و `notifications:write`.
- Permissionهای شناخته‌شده به Abilityهای دامنه‌ای تبدیل می‌شوند.
- خروجی deduplicate و با ترتیب canonical ثابت مرتب می‌شود.
- هر Permission تعریف‌شده باید یا در MAP نگاشت داشته باشد یا در EXEMPTIONS با توضیح دلیل قرار گیرد.
- تست `ApiAbilityTest` این طبقه‌بندی را کنترل می‌کند تا Permission تازه بدون تصمیم درباره API وارد سامانه نشود.

### 4.2 نمونه نگاشت

| Permission | Ability |
|---|---|
| organization | units:read, units:write |
| manage_hardware | hardware:read, hardware:write |
| view_assigned_tickets / view_all_tickets | tickets:read |
| create_ticket / manage_unit_tickets | tickets:write |
| kargozini | persons:read |
| manage_personnel | persons:read, persons:write, reports:read |
| calendar | todos:read, todos:write |
| view_hr_dashboard / manage_org_chart | hr:read |
| map / bw | traffic:read, gis:read |

### 4.3 Permissionهای مستثنا از API

این Permissionها عمداً Ability ایجاد نمی‌کنند:
- `manage_users`
- `manage_roles`
- `manage_zabbix`
- `manage_diseases`
- `op-cache`

دلیل ثبت‌شده این است که مدیریت آن‌ها در وب انجام می‌شود یا API مرتبط با داده، Permission/Ability دیگری دارد. این استثناها نشان می‌دهند Permission وب نباید خودکار به مجوز API تبدیل شود.

## 5. کنترل دسترسی Routeهای API

در Routeهای API، الگوی غالب دو لایه است:

1. Sanctum Ability با Middlewareهایی مانند `ability:...` یا `abilities:...`.
2. مجوز Spatie با Middlewareهایی مانند `permission:...` یا `role_or_permission:...`.

نمونه‌ها:
- واحدها: `units:read/write` همراه `organization`.
- تجهیزات: `hardware:read/write` همراه `manage_hardware`.
- تیکت‌ها: Ability خواندن/نوشتن همراه مجوزهای مشاهده/ایجاد/مدیریت تیکت.
- اشخاص: `persons:read/write` همراه `kargozini` یا `manage_personnel`.
- گزارش: `reports:read` همراه `manage_personnel`.
- تقویم: Abilityهای Todo همراه `calendar`.
- GIS و ترافیک: Ability مربوط همراه `map|bw`.
- اعلان: Ability خواندن/نوشتن.

تفاوت مهم Sanctum:
- `ability:x` بررسی می‌کند توکن Ability مشخص را داشته باشد.
- `abilities:x,y` بررسی مجموعه Abilityها طبق رفتار middleware Sanctum (همه موارد لازم).
- این‌ها جایگزین مجوز Spatie نیستند؛ در بسیاری از Routeها هر دو لایه عمداً اعمال شده‌اند.

### یافته مهم

در ۸۶ عملیات OpenAPI بررسی‌شده و Routeهای فعلی، مسیر مستقل API برای مدیریت Role، Permission، اعطای مستقیم مجوز، Scope یا Delegation دیده نشد. مدیریت این موارد در سطح وب قرار دارد.

این نتیجه به معنی نبود هرگونه منطق IAM در برنامه نیست؛ فقط نشان می‌دهد API فعلی سطح مدیریتی مستقل و قابل مصرف برای کلاینت‌های آینده ارائه نمی‌کند.

## 6. کنترل واگذاری اختیار — RoleGuard

`RoleGuard` برای جلوگیری از افزایش اختیار مدیران غیرادمین طراحی شده است.

### قواعد مشاهده‌شده

- دارنده Role با نام `admin` از سقف واگذاری عبور می‌کند.
- مدیر غیرادمین نمی‌تواند Role با نام `admin` بسازد، تغییر نام دهد یا تخصیص دهد.
- مدیر غیرادمین فقط می‌تواند مجوزهایی را به کاربر/Role اضافه کند که خودش در اختیار دارد.
- مقایسه بر اساس Delta انجام می‌شود؛ وجود مجوزهای قدیمی و بالاتر از سقف مدیر روی کاربر هدف، به‌تنهایی مانع ذخیره تغییرات کاهشی نمی‌شود.
- حذف مجوز همیشه مجاز نیست: حذف Permission تخصیص‌یافته به Role یا کاربر برای مدیر غیرادمین ممنوع است.
- مدیر غیرادمین فقط Permissionهایی را می‌تواند تغییر دهد که خودش دارد؛ تغییر نام به نامی که خودش ندارد نیز ممنوع است.
- Permission کلیدی `manage_roles` قابل حذف یا تغییر نام نیست.
- Role کلیدی `admin` قابل حذف یا تغییر نام نیست.
- عملیات تغییر Roleها/Permissionها از حذف آخرین دارنده فعال Role مدیر جلوگیری می‌کند.
- کنترل هم‌زمانی حذف Role/Permission با قفل ردیف کاربران برای جلوگیری از deadlock و حذف/ابطال هم‌زمان طراحی شده است.

**تفسیر:** این منطق یک delegation ceiling محدود برای مدیریت وب است؛ با Delegation عمومی زمان‌دار و Scope-aware در قرارداد هدف یکسان نیست.

## 7. ابطال مجوز و نشست

### 7.1 توکن API

- Abilityهای توکن هنگام Login و Refresh از مجوزهای مؤثر فعلی کاربر ساخته می‌شوند.
- تست‌های ابطال Permission و Role نشان می‌دهند تغییرات حساس باید توکن‌های قدیمی را باطل کنند تا snapshot قبلی Ability معتبر نماند.
- فیلد `session_epoch` برای نشست‌ها/توکن‌های قدیمی‌تر نیز به‌عنوان نسل اعتبار نشست استفاده می‌شود؛ جزئیات نقاط تغییر آن باید در ممیزی تکمیلی تمام Mutatorها تطبیق داده شود.

### 7.2 نشست وب و API مبتنی بر Cookie

Middleware `ValidateSessionEpoch` روی گروه web و api ثبت شده است:
- اگر epoch ذخیره‌شده Session با مقدار جاری User متفاوت باشد، Session خاتمه می‌یابد.
- نشست قدیمی فاقد epoch در صورت تغییر epoch و نبود ورود معتبر از remember-me رد می‌شود.
- درخواست Bearer بدون Session از این کنترل عبور می‌کند؛ اعتبار آن از مسیر Token و ابطال توکن کنترل می‌شود.

### 7.3 پنجره Livewire

کد تست‌ها یک ریسک مهم را مستند می‌کند: Middlewareهای Route لزوماً روی هر درخواست `/livewire/update` تکرار نمی‌شوند. به همین دلیل mutatorهای صفحات مدیریت Role/Permission و سایر صفحات حساس باید مجوز را در خود عملیات مجدداً بررسی کنند.

تست‌ها صفحه را با مجوز فعال mount می‌کنند، مجوز را لغو می‌کنند و سپس همان نمونه باز را برای اجرای mutator به کار می‌گیرند. این الگو برای آزمودن لغو دسترسی در طول نشست اهمیت دارد.

## 8. شواهد تست

| فایل تست | تعداد متد/سناریو |
|---|---:|
| ApiAbilityTest | 76 |
| RevokedPermissionMutatorTest | 46 |
| RoleBulkRevocationConcurrencyTest | 2 |
| RolePermissionMutatorAuthorizationTest | 24 |
| PermissionsPageTest | 33 |
| RolesPageTest | 49 |
| UsersManagementTest | 141 |
| **جمع** | **371** |

این عدد شمارش متدها/سناریوهای تست در هفت فایل منتخب است؛ معادل تعداد assertionها، پوشش کامل یا تست اجراشده نیست.

موضوعات برجسته تست:
- نگاشت Ability و طبقه‌بندی تمام Permissionها.
- کنترل دسترسی Routeهای API.
- رفتار خواندن/نوشتن و جداسازی Ability از Permission.
- جلوگیری از privilege escalation.
- جلوگیری از حذف/تغییر Permission یا Role حیاتی.
- لغو مجوز در صفحه Livewire باز.
- حفظ حداقل یک مدیر فعال.
- کنترل رقابت در حذف Role و ابطال گسترده توکن‌ها.

## 9. مقایسه با قرارداد هدف IAM v1.0

| موضوع | وضع فعلی | هدف قرارداد | ارزیابی |
|---|---|---|---|
| Role و Permission | Spatie، additive | مدل مستقل و اتمی | مفهوم قابل حفظ، فناوری قابل تعویض |
| اعطای مستقیم | وجود دارد | Grant مستقل و تاریخچه‌دار | ناقص از نظر مدل |
| Scope | عمدتاً AccessService و عضویت | Scope روی هر Grant | شکاف معماری |
| Global access | نقش admin و برخی مجوزها | اعطای صریح Global | باید صریح‌تر شود |
| Delegation | RoleGuard و سقف واگذاری وب | Delegation موقت، محدود به اختیار و Scope | ناقص |
| Deny | مدل مستقل صریح مشاهده نشد | سیاست تصمیم دسترسی باید صریح باشد | تصمیم قرارداد هدف حفظ شود |
| فیلد-سطح | برخی پاسخ‌ها/Policyها | Field-level permission عمومی | نیازمند بازطراحی |
| API مدیریت IAM | مسیر مستقل مشاهده نشد | endpointهای مدیریتی | غایب در API فعلی |
| تاریخچه Grant | شواهد عمومی کامل مشاهده نشد | تاریخچه و Audit | شکاف |
| ابطال توکن | برای تغییرات حساس وجود دارد | سیاست مرکزی و قابل آزمون | نیازمند یکپارچه‌سازی |
| Audit | شواهد پراکنده | رویداد عمومی IAM | ناقص |

## 10. شکاف‌ها و توصیه برای Backend مستقل

### P0 — مدل تصمیم دسترسی
- محاسبه دسترسی باید مستقل از Spatie و Sanctum باشد.
- تصمیم دسترسی باید Permission، Grant، Scope، Actor و Delegation را در یک مسیر قابل ممیزی ارزیابی کند.
- نبود Scope نباید به معنی دسترسی سراسری باشد.
- دسترسی Global فقط با Grant صریح مجاز باشد.
- Role مدیریتی نباید تنها به دلیل نام ویژه، مسیر پنهان و غیرقابل ممیزی برای دسترسی ایجاد کند؛ هر اختیار باید در مدل مجوز قابل مشاهده باشد.

### P1 — مدیریت IAM
- API مستقل برای Role، Permission، Grant و Scope طراحی شود.
- عملیات تخصیص و لغو مجوز، تغییر Role و Delegation باید Audit داشته باشند.
- کنترل سقف واگذاری باید به Scope و مدت اعتبار نیز محدود شود.
- تاریخچه اعطا، تغییر و لغو مجوز حفظ شود.
- اثر تغییر مجوز بر Session/Token به‌صورت سیاست صریح و قابل آزمون تعریف شود.

### P2 — سازگاری و مهاجرت
- نگاشت فعلی Permissionها و Abilityها به مدل هدف به‌عنوان داده مهاجرت استخراج شود.
- Permissionهای وب-only از مجوزهای API تفکیک شوند.
- تست‌های Contract مشترک PHP و Rust برای تصمیم ALLOW/DENY، Scope خالی، Grant مستقیم، Role و Delegation ساخته شود.

## 11. محدودیت‌های ممیزی

- تست‌ها اجرا نشده‌اند.
- تمام Policyها و تمام call-siteهای `authorize` در کل برنامه ممیزی کامل نشده‌اند.
- تمام مسیرهای تغییر Role/Permission در سرویس‌ها و Seederها به‌صورت runtime بررسی نشده‌اند.
- Schema کامل جدول‌های Spatie و تغییرات migrationها در این مرحله بازسازی نشده‌اند.
- مدل فعلی به علت تکیه بر Role/Permission و AccessService، لزوماً تمام Scopeهای قرارداد هدف را پوشش نمی‌دهد.
- نتیجه نبود IAM API بر اساس Routeهای فعلی و OpenAPI بررسی‌شده است؛ ممکن است endpoint خارج از این مخزن یا در سرویس دیگری وجود داشته باشد.

## 12. نتیجه و گام بعدی

IAM فعلی برای کنترل دسترسی وب و API با ترکیب Permission، Role، Ability، Scope سازمانی و کنترل واگذاری محدود ساخته شده است. این منطق و تست‌های آن منبع ارزشمندی برای استخراج رفتارند؛ اما Backend مستقل باید IAM را به‌عنوان دامنه‌ای مستقل با Grantهای Scope-aware، Delegation تاریخچه‌دار، Audit و API مدیریتی طراحی کند.

**گام بعدی پیشنهادی:** ممیزی هسته Record و Workflow در کد واقعی؛ ابتدا Ticket و Task به‌عنوان دو مصرف‌کننده اصلی مالکیت، مسئولیت، وضعیت و گردش کار، و تطبیق آن‌ها با قراردادهای نسخه ۱.۱ تا ۲.۳.
