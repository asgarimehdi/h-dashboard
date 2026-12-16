# Fixture Validation و نگاشت Laravel — v1.0

> **جایگاه این سند:** دارایی طراحی آزمون انطباق؛ در این import مستنداتی هیچ Runner یا ابزار اجرایی وارد نشده (#2261) و هیچ اجرای موفقی ثبت نشده است. بخشی از Adapter فعلی Laravel در شاخه `beta` پیاده‌سازی شده است. ماتریس وضعیت: `docs/contracts-traceability.md`.

**وضعیت:** طراحی تأییدشده برای مرحله اول Adapter؛ هنوز پیاده‌سازی نشده است.  
**تاریخ:** 2026-12-14  
**مبنای بررسی:** شاخه `work/contract-fixture-run-registry` از مخزن `asgarimehdi/h-dashboard` و مرجع Schema آن مخزن که در 2026-12-12 از PostgreSQL مهاجرت‌یافته استخراج شده است.

## 1. هدف و مرز

Validator باید پیش از هرگونه اتصال یا mutation دیتابیس، Fixture را در سه سطح بررسی کند:

1. **ساختاری:** JSON معتبر، نسخه و بخش‌های مورد انتظار، نوع داده‌ها و شکل فیلدها.
2. **ارجاعی/معنایی:** یکتایی Aliasها، معتبر بودن referenceها، نبود چرخه در سلسله‌مراتب Unit و رعایت قواعد داخلی Fixture.
3. **قابلیت نگاشت به Adapter:** مشخص کند کدام بخش‌ها با مدل و schema فعلی Laravel قابل ساخت‌اند، کدام نیاز به داده تکمیلی دارند و کدام فعلاً پشتیبانی نمی‌شوند.

اعتبار ساختاری به‌تنهایی مجوز اجرای Fixture نیست. خروجی Validator باید بدون باز کردن اتصال DB تولید شود و هر مورد پشتیبانی‌نشده را صریح گزارش کند. هیچ fallback خاموش، حذف فیلد یا تبدیل حدسی مجاز نیست.

این سند فقط برش اولیه Account/Person/Unit/Membership و دسترسی‌های Spatie را بررسی می‌کند؛ قرارداد مشترک Fixture نباید به جزئیات Laravel وابسته شود.

## 2. منابع مدل و Schema تأییدشده

- `User`: جدول `users`، ورود با `n_code`، رابطه به Person از طریق `users.n_code -> persons.n_code` و SoftDeletes.
- `Person`: جدول `persons`؛ فیلدهای اجباری اصلی شامل `n_code`, `f_name`, `l_name`, `t_id`, `e_id`, `s_id`, `r_id` و `u_id` (در Schema جاری `u_id` nullable است).
- `Unit`: جدول `units`؛ رابطه والد با `parent_id` و وضعیت فعال با `is_active`.
- عضویت کاربر در واحد: جدول Pivot به نام `user_units` با `user_id`, `unit_id`, `role`, `is_primary`. زوج user/unit یکتا است و ایندکس جزئی `user_units_one_primary_per_user` حداکثر یک عضویت اصلی برای هر کاربر را enforce می‌کند.
- نقش و مجوز: Spatie Permission و جداول `roles`, `permissions`, `role_has_permissions`, `model_has_roles`, `model_has_permissions`. `guard_name` باید با guard مورد استفاده برنامه، فعلاً `web`، سازگار باشد.

**هشدار Factory:** `UserFactory::configure()` در `afterMaking` ممکن است Unit، Person و lookupهای Tahsil/Estekhdam/Radif/Semat را با query و insert ایجاد کند. `PersonFactory` نیز در زمان تولید definition به دیتابیس مراجعه کرده و lookup یا Unit می‌سازد. این Factoryها برای Adapter امن قابل استفاده مستقیم نیستند؛ چون side effectهای ضمنی دارند و IDهای تولیدشده لزوماً به صورت کنترل‌شده در Run Manifest ثبت نمی‌شوند.

## 3. ماتریس نگاشت Fixture مشترک

| بخش Fixture | مقصد Laravel فعلی | وضعیت Adapter v1 | قاعده |
|---|---|---|---|
| `accounts[].alias` | Alias به `users.id` | پشتیبانی | Alias در Registry همان Run ثبت شود. |
| `accounts[].state=active` | `users.deleted_at = null` | پشتیبانی | وضعیت active با User فعال متناظر است. |
| `accounts[].state=disabled` | احتمالاً Soft Delete در `users.deleted_at` | نیازمند تصمیم | Fixture فقط state دارد و زمان غیرفعال‌سازی ندارد؛ زمان‌بندی را حدس نزن. تا تعیین سیاست، Validator آن را unsupported اعلام کند. |
| داده هویتی Person | `persons` و FK از `users.n_code` | نیازمند overlay | Fixture مشترک نام، کد ملی و lookupهای HR را تعریف نمی‌کند؛ باید فایل مکمل Adapter این داده‌های مصنوعی را صریحاً فراهم کند. |
| `units[].alias` | Alias به `units.id` | پشتیبانی | نام مصنوعی و یکتا از overlay؛ شناسه واقعی از نتیجه insert ثبت شود. |
| `units[].parent` | `units.parent_id` | پشتیبانی | parent باید به Unit موجود در همان Run resolve شود؛ چرخه ممنوع. |
| `units[].active` | `units.is_active` | پشتیبانی | Boolean مستقیم؛ مقدار پیش‌فرض پنهان اعمال نشود. |
| `memberships[].account` | `user_units.user_id` | پشتیبانی | باید به Account همان Fixture اشاره کند. |
| `memberships[].unit` | `user_units.unit_id` | پشتیبانی | باید به Unit همان Fixture اشاره کند. |
| `memberships[].primary` | `user_units.is_primary` | پشتیبانی | حداکثر یک primary برای هر Account؛ index دیتابیس نیز این قاعده را enforce می‌کند. |
| `memberships[].valid_from/valid_until` | ستون متناظر ندارد | پشتیبانی‌نشده | این فیلدها نباید دور ریخته یا به timestampهای دیگر تعبیر شوند. |
| `memberships[].role` (اگر افزوده شود) | `user_units.role` | محدود | فقط `responsible` و `staff` مجازند؛ نقش Spatie نیستند. |
| `roles[].alias/permissions[]` | Spatie Role و Permission | پشتیبانی مشروط | نام نقش و مجوزها باید به guard مشخص نگاشت شوند؛ نقش/مجوز از قبل موجود با همان guard باید با سیاست idempotent بررسی شود. |
| `accounts[].roles[]` | `model_has_roles` | پشتیبانی مشروط | هر Alias نقش باید در همین Fixture تعریف شده باشد یا از catalog مجاز Adapter بیاید. |
| `accounts[].direct_permissions[]` | `model_has_permissions` | پشتیبانی مشروط | مجوز باید تعریف/resolve شده باشد؛ grant مستقیم با Grant دامنه‌ای یکسان نیست. |
| `grants[]` | مدل معادل تأییدشده ندارد | پشتیبانی‌نشده | Spatie permission assignment، scope نوع global یا unit-and-descendants را مدل نمی‌کند. |
| `delegations[]` | مدل/جدول تأییدشده ندارد | پشتیبانی‌نشده | زمان اعتبار و منع redelegation در schema فعلی مقصد مشخصی ندارند. |
| `records[]` | خارج از برش اولیه | فعلاً خارج محدوده | بعد از تکمیل mapping مستقل Record بررسی شود. |
| `workflow_definitions[]` | خارج از برش اولیه | فعلاً خارج محدوده | مدل و persistence آن نباید از روی Fixture حدس زده شود. |
| `clock` | Clock abstraction قابل کنترل هنوز اثبات نشده | نیازمند تصمیم/پیاده‌سازی | صرف وجود timestamp در Fixture به معنی امکان کنترل زمان Eloquent یا DB نیست. |

## 4. داده مکمل Laravel

Fixture مشترک `core-mvp-v1.json` باید مستقل از Laravel باقی بماند. برای رفع نیازهای اجباری `Person`، Adapter از یک فایل مکمل مختص Laravel استفاده می‌کند؛ پیشنهاد مسیر:

`tests/fixtures/adapters/laravel-current-core-v1.json`

این فایل فقط داده مصنوعی و ارجاع به Aliasهای Fixture مشترک را نگه می‌دارد؛ حداقل برای هر Account:

- Alias حساب متناظر؛
- `n_code` مصنوعی و یکتا با طول مورد قبول schema؛
- `f_name` و `l_name`؛
- Alias یا کلید lookup برای `tahsils`, `estekhdams`, `radifs`, `semats`؛
- واحد HR متناظر برای `persons.u_id`، با قاعده صریح هم‌ترازی با primary membership.

Lookupها باید در فایل مکمل به‌صورت داده‌های صریح و پایدار تعریف شوند. Adapter مجاز نیست با `first()`، `value('id')` یا «اگر نبود بساز» از داده موجود محیط استفاده کند. اگر lookup seed لازم وجود نداشته باشد، ساخت آن باید یک عملیات صریح و قابل ثبت در Manifest باشد یا validation پیش از mutation شکست بخورد.

برای Accountهای چندعضوی، `persons.u_id` با واحد primary هم‌تراز می‌شود؛ این یک invariant برنامه است، نه قید FK/unique دیتابیس. پس از ساخت عضویت‌ها باید این برابری به‌صورت معنایی کنترل شود.

## 5. قواعد Validator

Validator مستقل از DB و بدون Eloquent است و دو خروجی جدا دارد:

- `errors[]`: مواردی که Fixture را از نظر ساختار یا معنا نامعتبر می‌کنند.
- `unsupported[]`: مواردی که ساختار Fixture معتبر است اما Adapter هدف هنوز قادر به پیاده‌سازی آن نیست.

حداقل کنترل‌ها:

1. وجود `schema_version`, `suite`, `fixture_set`, `clock` و `aliases` با نوع صحیح.
2. اعتبار شکل آرایه‌های accounts/units/memberships/roles/grants/records/workflow/delegations.
3. یکتایی Alias در محدوده نوع خودش؛ Alias تکراری در یک نوع رد شود.
4. تمام referenceها به Alias تعریف‌شده و از نوع درست اشاره کنند.
5. هر Account در هر زوج account/unit حداکثر یک Membership داشته باشد.
6. برای هر Account حداکثر یک Membership با `primary=true` وجود داشته باشد.
7. والد Unit وجود داشته باشد؛ چرخه و self-parent ممنوع باشد.
8. تاریخ‌ها ISO-8601 معتبر باشند و اگر هر دو موجودند `valid_until` زودتر از `valid_from` نباشد.
9. Role/Permission و Account assignmentها به Alias معتبر اشاره کنند.
10. پروفایل Adapter قبل از ساخت Run، تمام `unsupported[]`های مرتبط با اجرای درخواستی را به خطای قابل‌مشاهده تبدیل کند؛ هیچ بخش unsupported بی‌صدا نادیده گرفته نشود.
11. اعتبارسنجی فایل مکمل Laravel: تمام Accountهای موردنیاز دقیقاً یک Person profile داشته باشند؛ کدها یکتا و lookup referenceها تعریف‌شده باشند.
12. گزارش خطا شامل JSON Pointer یا مسیر دقیق مانند `/aliases/memberships/4/primary` باشد؛ هیچ داده حساس یا password در گزارش قرار نگیرد.

## 6. ترتیب اجرای مورد توافق

1. خواندن فایل‌های JSON و اعتبارسنجی ساختاری/ارجاعی؛ بدون DB.
2. اعتبارسنجی فایل مکمل Adapter و capability profile؛ بدون DB.
3. اگر خطا یا قابلیت پشتیبانی‌نشده وجود دارد، توقف پیش از ساخت Run یا هرگونه DB operation.
4. فقط پس از موفقیت validation، ساخت Run و سپس آغاز عملیات ساخت Fixture.
5. هر insert باید ID واقعی را بلافاصله در Manifest همان Run ثبت کند؛ در صورت شکست ثبت Manifest، عملیات ساخت باید rollback شود.
6. Alias فقط پس از ثبت resource واقعی به همان resource متصل شود.
7. وضعیت Run تا پایان ساخت و کنترل invariantها `preparing` باقی بماند؛ فقط پس از موفقیت کامل به `prepared` تغییر کند.

## 7. خارج از محدوده و ممنوعیت‌ها

- این مرحله هیچ رکوردی نمی‌سازد و هیچ migration، truncate، reset یا cleanup دیتابیس انجام نمی‌دهد.
- استفاده مستقیم از Factoryهای فعلی تا زمان حذف/کنترل side effectها ممنوع است.
- استفاده از داده‌های موجود DB به عنوان fallback برای lookup یا Unit ممنوع است.
- ترجمه `disabled` به Soft Delete، `valid_from/valid_until` به ستون نامرتبط، یا `grants/delegations` به Spatie permissions بدون قرارداد صریح ممنوع است.
- پشتیبانی از Grant، Delegation، Record و Workflow در Adapter Laravel v1 ادعا نمی‌شود.

## 8. معیار پذیرش طراحی

- Validator بتواند Fixture مشترک را بدون اتصال DB بخواند.
- خطاهای ساختاری و ارجاعی را از قابلیت‌های unsupported جدا کند.
- گزارش دقیق و قابل‌ماشین‌خواندن تولید شود.
- Fixture مشترک بدون وابستگی Laravel باقی بماند.
- فایل مکمل Laravel داده‌های لازم برای Person و lookupها را صریح و مصنوعی تعریف کند.
- هیچ‌گونه DB mutation در مرحله validation رخ ندهد.

**وضعیت:** این سند طراحی نگاشت و Validator است؛ هنوز Validator یا فایل مکمل Laravel پیاده‌سازی نشده و هیچ تستی اجرا نشده است.
