# نقشه منابع و عملیات API نسخه اول

> **جایگاه این سند:** قرارداد مرجع رفتار هدف (منتقل‌شده از `h-dashboard/contracts` @ `f4a3254`) — تطبیق آن با پیاده‌سازی فعلی Laravel الزامی است و ادعای وجود قابلیت نیست. جهت فعلی: Laravel + Livewire؛ Rust و Backend مستقل هدف آینده‌اند و اپ Flutter وجود ندارد. ماتریس وضعیت: `docs/contracts-traceability.md`.

**نسخه:** ۰.۷  
**وضعیت:** پیش‌نویس محدوده API  
**مبنای طراحی:** نیازمندی API v0.1، تحلیل شکاف v0.2، مدل دامنه v0.4، ماتریس پذیرش v0.5 و قرارداد پایه API v0.6

> این سند نقشه سطح‌بالای منابع و عملیات API را مشخص می‌کند. نام مسیرها و عملیات پیشنهادی‌اند و تا زمان تکمیل OpenAPI قابل اصلاح هستند. هدف، تعیین محدوده نسخه اول است، نه فهرست‌کردن تمام فیلدها و قواعد هر endpoint.

## ۱. اصول تعیین محدوده

- API نسخه اول یک Backend یکپارچه و ماژولار است؛ Microservice از ابتدا هدف نیست.
- تمام کلاینت‌ها از قرارداد API مشترک استفاده می‌کنند.
- منابع هسته‌ای از منابع ماژول‌های کسب‌وکاری جدا هستند.
- عملیات حساس دامنه‌ای مانند تأیید، رد، انتشار و تفویض، فرمان مستقل هستند و با تغییر مستقیم فیلد وضعیت انجام نمی‌شوند.
- دسترسی هر عملیات تابع احراز هویت، مجوز، محدوده سازمانی و قواعد مالکیت/گردش کار است.
- این نقشه شامل سرویس نقشه جغرافیایی و عملیات مکانی تخصصی نیست؛ آن سرویس در محدوده مستقل خود تعریف می‌شود.
- مسیرهای پیشنهادی با پیشوند `/api/v1` ارائه می‌شوند.

## ۲. گروه‌های منابع

| کد | گروه | هدف | اولویت |
|---|---|---|---|
| IDN | هویت و نشست | حساب، ورود، نشست و اطلاعات حساب جاری | P0 |
| ORG | ساختار سازمانی | واحدها، روابط و عضویت‌ها | P0 |
| IAM | کنترل دسترسی | نقش، مجوز، اعطا و تفویض | P0 |
| REF | داده‌های مرجع | انواع و طبقه‌بندی‌های مشترک | P1 |
| REC | هسته رکوردها | فراداده، مالکیت، مسئولیت و نسخه | P0 |
| WFL | گردش کار | تعریف، اجرا، انتقال و تصمیم | P0 |
| AUD | حسابرسی | رویدادهای حسابرسی و تاریخچه حساس | P0 |
| FIL | فایل و پیوست | بارگذاری، دریافت و مدیریت فایل | P1 |
| NOT | اعلان | صندوق اعلان، خواندن و ترجیحات | P1 |
| RPT | گزارش | گزارش آماری و رسمی و خروجی | P1 |
| INT | یکپارچگی | ارتباط با سامانه‌های خارجی | P2 |
| MOD | ماژول‌های تخصصی | اطلاعات پرسنلی، سخت‌افزار، بیماری، تیکت و وظایف | P1 |

اولویت‌ها:
- **P0:** برای شکل‌گیری هسته مستقل و اجرای سناریوهای اصلی ضروری است.
- **P1:** قابلیت‌های کاربردی موردنیاز نسخه اول محصول، پس از تثبیت هسته.
- **P2:** قابل توسعه پس از آماده‌شدن هسته و ماژول‌های اصلی.

## ۳. نقشه منابع و عملیات

### ۳.۱ هویت و نشست‌ها — IDN

| منبع | عملیات پیشنهادی | توضیح |
|---|---|---|
| Session | `POST /auth/login` | ورود |
| Session | `POST /auth/logout` | خروج از نشست جاری |
| Session | `POST /auth/refresh` | تمدید/چرخش اعتبار نشست |
| Session | `GET /auth/sessions` | فهرست نشست‌های حساب جاری |
| Session | `DELETE /auth/sessions/{session_id}` | ابطال نشست مشخص |
| Current Account | `GET /me` | حساب جاری، شخص مرتبط و زمینه‌های مجاز |
| Credential | `POST /auth/password/change` | تغییر گذرواژه |
| Credential | `POST /auth/password/forgot` | آغاز بازیابی گذرواژه |
| Credential | `POST /auth/password/reset` | تکمیل بازیابی با اعتبارنامه موقت |

قواعد:
- عملیات خودخدمتی فقط روی حساب جاری انجام می‌شود.
- مدیران مسیرهای مدیریتی جداگانه خواهند داشت.
- روش نهایی بازیابی و سیاست نشست در سند امنیتی تکمیل می‌شود.
- 2FA در طراحی هسته پیش‌بینی می‌شود؛ فعال‌سازی آن می‌تواند در مرحله بعد عرضه شود.

### ۳.۲ ساختار سازمانی — ORG

| منبع | عملیات پیشنهادی | توضیح |
|---|---|---|
| Organization Unit | `GET /organization-units` | فهرست واحدهای قابل مشاهده |
| Organization Unit | `POST /organization-units` | ایجاد واحد |
| Organization Unit | `GET /organization-units/{unit_id}` | جزئیات واحد |
| Organization Unit | `PATCH /organization-units/{unit_id}` | تغییر مشخصات مجاز |
| Organization Unit | `GET /organization-units/{unit_id}/relationships` | تاریخچه/روابط ساختاری |
| Unit Relationship | `POST /organization-units/{unit_id}/relationships` | ایجاد رابطه با تاریخ اعتبار |
| Membership | `GET /users/{user_id}/memberships` | عضویت‌های حساب |
| Membership | `POST /users/{user_id}/memberships` | ایجاد عضویت |
| Membership | `PATCH /memberships/{membership_id}` | تغییر عضویت |
| Membership | `POST /memberships/{membership_id}/end` | پایان عضویت |
| Organization Structure | `GET /organization-structure` | ساختار قابل مشاهده در زمان مشخص |

### ۳.۳ کنترل دسترسی — IAM

| منبع | عملیات پیشنهادی | توضیح |
|---|---|---|
| Role | `GET /roles` | فهرست نقش‌ها |
| Role | `POST /roles` | تعریف نقش |
| Role | `PATCH /roles/{role_id}` | تغییر مشخصات نقش |
| Role | `GET /roles/{role_id}/permissions` | مجوزهای نقش |
| Role Permission | `PUT /roles/{role_id}/permissions` | تنظیم مجموعه مجوزهای نقش |
| Permission | `GET /permissions` | فهرست مجوزهای تعریف‌شده |
| Role Assignment | `GET /users/{user_id}/role-assignments` | نقش‌های حساب |
| Role Assignment | `POST /users/{user_id}/role-assignments` | اعطای نقش |
| Role Assignment | `DELETE /role-assignments/{assignment_id}` | لغو نقش |
| Direct Grant | `POST /users/{user_id}/permission-grants` | اعطای مستقیم مجوز |
| Direct Grant | `DELETE /permission-grants/{grant_id}` | لغو مجوز مستقیم |
| Delegation | `GET /delegations` | فهرست تفویض‌های قابل مشاهده |
| Delegation | `POST /delegations` | ایجاد تفویض |
| Delegation | `POST /delegations/{delegation_id}/revoke` | لغو تفویض |
| Access Decision | `GET /access/me` | خلاصه مجوزها و محدوده مؤثر حساب جاری |

نکته: `GET /access/me` برای نمایش و عیب‌یابی مجاز است؛ پاسخ آن جایگزین کنترل دسترسی سمت سرور در عملیات واقعی نیست.

### ۳.۴ داده‌های مرجع — REF

| منبع | عملیات پیشنهادی | توضیح |
|---|---|---|
| Reference Collection | `GET /reference-data/{collection}` | دریافت مقادیر مرجع مجاز |
| Reference Item | `GET /reference-data/{collection}/{item_id}` | دریافت مقدار مرجع |
| Reference Collection | `POST /reference-data/{collection}` | ایجاد مقدار، فقط برای مجموعه‌های قابل مدیریت |
| Reference Item | `PATCH /reference-data/{collection}/{item_id}` | تغییر مقدار مرجع |
| Reference Item | `POST /reference-data/{collection}/{item_id}/deactivate` | غیرفعال‌سازی مقدار |

مجموعه‌های ثابت سیستمی نباید از طریق API عمومی قابل تغییر باشند. فهرست مجموعه‌ها و مالک هرکدام در قرارداد ماژول‌ها تعیین می‌شود.

### ۳.۵ هسته رکوردها — REC

این گروه قرارداد عمومی فراداده و چرخه عمر رکوردها را فراهم می‌کند؛ محتوای تخصصی هر نوع رکورد در ماژول مربوط تعریف می‌شود.

| منبع | عملیات پیشنهادی | توضیح |
|---|---|---|
| Record | `GET /records` | فهرست رکوردهای قابل مشاهده |
| Record | `POST /records` | ایجاد رکورد در نوع/ماژول مشخص |
| Record | `GET /records/{record_id}` | دریافت فراداده و محتوای مجاز |
| Record | `PATCH /records/{record_id}` | تغییر محتوای قابل ویرایش |
| Record | `POST /records/{record_id}/archive` | آرشیو در صورت مجاز بودن |
| Record Ownership | `GET /records/{record_id}/ownership` | مشاهده روابط مالکیت و واحدها |
| Record Assignment | `GET /records/{record_id}/assignments` | تاریخچه تخصیص مسئولیت |
| Record Assignment | `POST /records/{record_id}/assignments` | تخصیص یا تغییر مسئول |
| Record Version | `GET /records/{record_id}/versions` | فهرست نسخه‌ها |
| Record Version | `GET /records/{record_id}/versions/{version_id}` | دریافت نسخه مشخص |

قواعد:
- ایجاد و تغییر رکورد تابع schema و قواعد نوع داده است.
- تغییر مالک، واحد ثبت‌کننده یا واحد موضوع داده باید عملیات کنترل‌شده و قابل حسابرسی باشد.
- API عمومی اجازه تغییر مستقیم وضعیت گردش کار را نمی‌دهد.
- هر ماژول می‌تواند عملیات تخصصی خود را علاوه بر این منابع ارائه کند.

### ۳.۶ گردش کار — WFL

| منبع | عملیات پیشنهادی | توضیح |
|---|---|---|
| Workflow Definition | `GET /workflow-definitions` | فهرست تعاریف قابل مشاهده |
| Workflow Definition | `POST /workflow-definitions` | تعریف گردش کار، برای مدیر مجاز |
| Workflow Definition | `GET /workflow-definitions/{definition_id}` | جزئیات و نسخه تعریف |
| Workflow Instance | `GET /workflow-instances` | فهرست گردش‌های قابل مشاهده |
| Workflow Instance | `GET /workflow-instances/{instance_id}` | جزئیات گردش |
| Workflow Instance | `POST /records/{record_id}/workflow/submit` | ارسال رکورد |
| Workflow Instance | `POST /workflow-instances/{instance_id}/approve` | تأیید مرحله |
| Workflow Instance | `POST /workflow-instances/{instance_id}/reject` | رد |
| Workflow Instance | `POST /workflow-instances/{instance_id}/request-changes` | درخواست اصلاح |
| Workflow Instance | `POST /workflow-instances/{instance_id}/reassign` | تغییر مسئول با اختیار لازم |
| Workflow Instance | `GET /workflow-instances/{instance_id}/history` | تاریخچه انتقال‌ها و تصمیم‌ها |
| Publication | `POST /records/{record_id}/publish` | انتشار نسخه واجد شرایط |
| Publication | `POST /records/{record_id}/withdraw-publication` | لغو انتشار |

قواعد:
- عملیات گردش کار فرمان دامنه‌ای است.
- هر فرمان باید وضعیت مورد انتظار و مجوز را بررسی کند.
- تأیید و انتشار دو عملیات مستقل‌اند.
- تعریف گردش کار پس از استفاده باید نسخه‌دار باشد.

### ۳.۷ حسابرسی — AUD

| منبع | عملیات پیشنهادی | توضیح |
|---|---|---|
| Audit Event | `GET /audit-events` | جست‌وجوی رویدادهای مجاز |
| Audit Event | `GET /audit-events/{event_id}` | جزئیات رویداد |
| Resource History | `GET /records/{record_id}/audit-history` | تاریخچه حسابرسی رکورد |
| Account Activity | `GET /users/{user_id}/audit-history` | تاریخچه فعالیت حساب، با مجوز ویژه |

هیچ عملیات عمومی ایجاد، ویرایش یا حذف Audit Event ارائه نمی‌شود. ثبت رویداد از مسیر داخلی و کنترل‌شده انجام می‌گیرد.

### ۳.۸ فایل و پیوست — FIL

| منبع | عملیات پیشنهادی | توضیح |
|---|---|---|
| File Upload | `POST /files/uploads` | آغاز یا انجام بارگذاری |
| File | `GET /files/{file_id}` | فراداده فایل |
| File | `GET /files/{file_id}/content` | دریافت محتوای مجاز |
| Attachment | `POST /records/{record_id}/attachments` | اتصال فایل به رکورد |
| Attachment | `GET /records/{record_id}/attachments` | فهرست پیوست‌ها |
| Attachment | `DELETE /attachments/{attachment_id}` | حذف اتصال/فایل فقط در شرایط مجاز |
| File Version | `GET /files/{file_id}/versions` | تاریخچه نسخه فایل |

قواعد:
- فایل در storage مستقل از پایگاه داده نگهداری می‌شود.
- دسترسی فایل تابع دسترسی به رکورد و سیاست فایل است.
- فایل تا پایان اسکن بدافزار نباید قابل دریافت عمومی باشد.
- حذف فایل و حذف اتصال آن دو مفهوم جدا هستند.

### ۳.۹ اعلان — NOT

| منبع | عملیات پیشنهادی | توضیح |
|---|---|---|
| Notification | `GET /notifications` | صندوق اعلان حساب جاری |
| Notification | `GET /notifications/{notification_id}` | جزئیات اعلان |
| Notification | `POST /notifications/{notification_id}/read` | علامت‌گذاری به‌عنوان خوانده‌شده |
| Notification | `POST /notifications/read-all` | خواندن همه اعلان‌های قابل مدیریت |
| Notification Preference | `GET /notification-preferences` | ترجیحات حساب |
| Notification Preference | `PATCH /notification-preferences` | تغییر ترجیحات مجاز |

اعلان‌های اجباری یا امنیتی تابع سیاست سامانه‌اند و کاربر نمی‌تواند آن‌ها را با ترجیحات شخصی خاموش کند.

### ۳.۱۰ گزارش — RPT

| منبع | عملیات پیشنهادی | توضیح |
|---|---|---|
| Report Definition | `GET /report-definitions` | فهرست گزارش‌های قابل دسترس |
| Report | `POST /reports/query` | اجرای گزارش آماری |
| Report | `GET /reports/{report_id}` | دریافت نتیجه گزارش در صورت غیرهم‌زمان بودن |
| Report Export | `POST /reports/exports` | درخواست خروجی |
| Report Export | `GET /reports/exports/{export_id}` | وضعیت و اطلاعات خروجی |
| Official Report | `POST /official-reports` | ایجاد گزارش رسمی |
| Official Report | `POST /official-reports/{report_id}/submit` | ارسال برای تأیید |
| Official Report | `GET /official-reports/{report_id}/versions` | نسخه‌های گزارش رسمی |

قواعد:
- مجوز مشاهده داده و مجوز خروجی مستقل‌اند.
- گزارش آماری و گزارش رسمی چرخه عمر یکسان ندارند.
- خروجی باید بر اساس داده معتبر و محدوده دسترسی کاربر تولید شود.
- قالب‌های پایه Excel و PDF هستند؛ جزئیات در قرارداد گزارش تعریف می‌شود.

### ۳.۱۱ یکپارچگی — INT

| منبع | عملیات پیشنهادی | توضیح |
|---|---|---|
| Integration | `GET /integrations` | فهرست اتصال‌های قابل مدیریت |
| Integration | `POST /integrations` | تعریف اتصال، با مجوز ویژه |
| Integration | `PATCH /integrations/{integration_id}` | تغییر تنظیمات امن |
| Sync Job | `POST /integrations/{integration_id}/sync` | درخواست همگام‌سازی |
| Sync Job | `GET /sync-jobs/{job_id}` | وضعیت اجرا |
| Integration Event | `GET /integrations/{integration_id}/events` | تاریخچه اجرا و خطا |

اطلاعات محرمانه اتصال فقط از مسیر امن مدیریت می‌شود و در پاسخ عادی API بازگردانده نمی‌شود.

### ۳.۱۲ ماژول‌های تخصصی — MOD

این گروه مجموعه‌ای از منابع مستقل کسب‌وکاری است؛ هسته عمومی نباید schema تخصصی آن‌ها را در خود ادغام کند.

| ماژول | منابع نمونه | عملیات اصلی |
|---|---|---|
| اشخاص و پرسنل | Person, Personnel Profile | فهرست، مشاهده، ایجاد، اصلاح، انتقال سازمانی |
| سخت‌افزار | Hardware, Hardware Audit | فهرست، تخصیص، تغییر وضعیت، تاریخچه |
| پرونده بیماری | Health Case | ثبت، مشاهده، ارسال، اصلاح، تأیید و گزارش |
| تیکت | Ticket, Ticket Activity | ثبت، ارجاع، پذیرش، تکمیل و تاریخچه |
| وظایف | Task | ایجاد، تخصیص، تغییر، تکمیل و مشاهده |
| تقویم کاری | Calendar Item | فهرست، ایجاد، تغییر و مدیریت رویداد |

مسیرهای دقیق هر ماژول پس از استخراج رفتار و قواعد داده موجود، در سند جداگانه مشخص می‌شوند. نام‌های بالا صرفاً دسته‌بندی دامنه‌اند.

## ۴. ارتباط منابع با موجودیت‌های دامنه

| موجودیت دامنه | گروه API |
|---|---|
| Person, User Account, Credential, Session | IDN |
| Organization Unit, Unit Relationship, Membership | ORG |
| Role, Permission, Role Assignment, Direct Grant, Delegation | IAM |
| Data Record, Ownership, Assignment, Data Version | REC |
| Workflow Definition, Workflow Instance, Transition, Decision | WFL |
| Publication | WFL / REC |
| Audit Event | AUD |
| File, Attachment, File Version | FIL |
| Notification | NOT |
| Report | RPT |
| Integration, Sync Job | INT |
| موجودیت‌های تخصصی کسب‌وکار | MOD |

## ۵. عملیات خارج از محدوده نقشه فعلی

موارد زیر فعلاً در این نقشه endpoint مستقل ندارند:

- عملیات مستقیم پایگاه داده یا دسترسی کلاینت به DB
- عملیات مدیریتی زیرساخت و سرور
- عملیات تخصصی نقشه، tile، geocoding و routing
- تغییر مستقیم و آزادانه وضعیت گردش کار
- حذف فیزیکی سوابق تأییدشده و Audit
- API عمومی برای مشاهده یا تغییر secretها
- مأموریت‌سازی و تخصیص مأموریت مکانی
- مدیریت دستگاه‌های موبایل در سطح MDM

## ۶. برش پیشنهادی برای نسخه اول قابل پیاده‌سازی

برای جلوگیری از شروع هم‌زمان همه ماژول‌ها، ترتیب پیشنهادی:

### برش A — هسته قابل اجرا
1. ورود، خروج، نشست و `/me`
2. حساب و ارتباط اختیاری با Person
3. واحد سازمانی و عضویت تاریخچه‌دار
4. Role، Permission، محدوده و تصمیم دسترسی
5. Audit Event
6. Record پایه و مالکیت/مسئولیت
7. Workflow پایه و نسخه‌بندی

### برش B — قابلیت‌های عملیاتی مشترک
1. فایل و پیوست
2. اعلان
3. گزارش و خروجی
4. تفویض و تصعید کامل
5. داده‌های مرجع قابل مدیریت

### برش C — ماژول‌های کسب‌وکاری
1. اشخاص و پرسنل
2. سخت‌افزار
3. تیکت و وظایف
4. پرونده بیماری
5. تقویم کاری
6. یکپارچگی‌های خارجی

این ترتیب، اولویت معماری و وابستگی‌ها را نشان می‌دهد؛ زمان‌بندی یا تعهد انتشار نیست.

## ۷. تصمیم‌های باز برای مرحله قرارداد دقیق

- نهایی‌سازی نام و مرز منابع عمومی در برابر منابع تخصصی
- تعیین اینکه Record API عمومی واقعاً برای کدام عملیات استفاده شود و کدام ماژول‌ها endpoint مستقل داشته باشند
- تعیین عملیات مدیریتی و نقش‌های مجاز
- تعیین مدل درخواست/پاسخ هر عملیات
- تعیین صفحه‌بندی، فیلتر و مرتب‌سازی هر منبع
- تعیین عملیات هم‌زمان و idempotent
- تعیین قرارداد احراز هویت و نشست
- تعیین کدهای HTTP و خطا برای هر عملیات
- تکمیل OpenAPI و آزمون انطباق

## ۸. گام بعدی

گام بعدی، تدوین **قرارداد دقیق هویت، احراز هویت و مدیریت نشست‌ها** است. این حوزه نقطه شروع مناسب برای اولین مجموعه endpointهای قابل آزمون است و می‌توان رفتار موجود ورود، refresh، ابطال نشست و اطلاعات حساب جاری را به قرارداد مستقل از Sanctum تبدیل کرد.
