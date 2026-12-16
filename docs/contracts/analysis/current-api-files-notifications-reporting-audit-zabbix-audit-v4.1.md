# ممیزی فایل‌ها، اعلان‌ها، گزارش‌ها، Audit و Zabbix در API فعلی — v4.1

> **جایگاه این سند:** ممیزی وضعیت API فعلی در زمان نگارش؛ نیازمند تطبیق با کد روز. جهت فعلی: Laravel + Livewire. ماتریس وضعیت: `docs/contracts-traceability.md`.

**تاریخ بررسی:** 2026-12-14  
**مخزن:** `asgarimehdi/h-dashboard`، شاخه `beta`  
**مبنای بررسی:** درخت مخزن و کدهای Route، Controller، Model، Service، Job، Command و تست‌های منتخب.

> این ممیزی بررسی ایستا است. تست‌ها در این مرحله اجرا نشده‌اند و وجود تست به معنی عبور آن نیست. همچنین بررسی تمام مسیرهای اجرایی و تمام Migrationها ادعا نمی‌شود.

## 1. جمع‌بندی

| حوزه | وضعیت فعلی | نتیجه برای Backend مستقل |
|---|---|---|
| فایل و پیوست | پیاده‌سازی Ticket محور و ذخیره‌سازی محلی | حفظ قواعد امنیتی، بازطراحی روی File عمومی |
| اعلان | صندوق درون‌برنامه‌ای، cursor و dedupe | بخش قابل‌توجهی قابل حفظ؛ کانال‌های بیرونی هنوز قرارداد اجرایی ندارند |
| گزارش | چند گزارش آماری API و خروجی‌های Excel | حفظ Scope و منطق محاسبه؛ بازطراحی روی قرارداد Reporting |
| Audit عمومی | ActivityLog داخلی و صفحات وب | API عمومی Audit مشاهده نشد؛ نیازمند پیاده‌سازی مستقل |
| Hardware Audit | تاریخچه تخصصی تجهیزات با API | قابل حفظ به‌عنوان رویداد دامنه‌ای/تخصصی |
| Zabbix | Adapter، API خواندن، Job و Cache | جداسازی Adapter قابل حفظ؛ خارج از هسته دامنه سازمانی |

نتیجه اصلی: API فعلی چند قابلیت ارزشمند عملیاتی دارد، اما هنوز مجموعه‌ای یکپارچه از سرویس‌های عمومی قراردادهای ۱.۳ تا ۱.۷ نیست. به‌خصوص Audit عمومی، فایل عمومی و کانال‌های چندگانه اعلان در سطح قرارداد هدف کامل نشده‌اند.

## 2. فایل‌ها و پیوست‌ها

### 2.1 پیاده‌سازی قابل مشاهده

اجزای اصلی:
- `Attachment` مدل پیوست با ارتباط به Ticket، کاربر و Activity.
- `TicketAttachmentController` برای بارگذاری و دریافت پیوست از مسیرهای احراز هویت‌شده و Scope واحد.
- `AttachmentFiles` و `AttachmentPath` برای مدیریت امن مسیر و حذف فایل.
- `AttachmentPolicy` و Resource مربوط به پیوست.
- ذخیره فایل در دیسک خصوصی `local`؛ فایل از طریق مسیر دانلود کنترل‌شده ارائه می‌شود.

قواعد مهم مشاهده‌شده:
- حداکثر ۵ پیوست برای هر Ticket.
- نام فایل نرمال و طول نام محدود است.
- مسیر دانلود مجدداً Scope واحد را کنترل می‌کند؛ مجاز بودن زمان بارگذاری، مجوز دائمی دانلود ایجاد نمی‌کند.
- مسیرهای ناامن دارای `..` رد می‌شوند.
- فایل‌های حذف‌شده پس از Commit حذف فیزیکی می‌شوند تا Rollback باعث از دست رفتن فایل نشود.
- مسیرهای قدیمی مانند `/storage/...` و `public/...` نرمال می‌شوند.
- پاک‌سازی فایل‌های یتیم و انتقال فایل‌های قدیمی نیز Command و تست اختصاصی دارند.

### 2.2 شکاف نسبت به قرارداد File v1.4

در کد بررسی‌شده، File مستقل، File Version و Upload Session عمومی به‌صورت مدل دامنه مشترک مشاهده نشد. پیوست هنوز به Ticket/Activity و مسیر فایل متکی است.

موارد نیازمند بازطراحی:
1. تفکیک File از Attachment و قابل اتصال بودن فایل به انواع Subject.
2. نسخه تغییرناپذیر فایل به‌جای overwrite.
3. Upload Session و چرخه بارگذاری قابل بازیابی.
4. قرنطینه/اسکن و تشخیص محتوای واقعی فایل در لایه عمومی.
5. URL موقت کوتاه‌عمر به‌جای وابستگی به مسیر داخلی.
6. سیاست عمومی Retention و حذف فیزیکی پس از بررسی ارجاعات.
7. مجوزهای مستقل metadata/content/version/upload/delete.

**قابل حفظ:** ذخیره‌سازی خصوصی، نرمال‌سازی مسیر، کنترل Scope در زمان دانلود، محدودیت اندازه/تعداد و پاک‌سازی پس از Commit.

## 3. اعلان‌ها و تحویل پیام

### 3.1 API موجود

Routeهای مشاهده‌شده:
- `GET /notifications`
- `GET /notifications/unread-count`
- `POST /notifications/{id}/read`
- `POST /notifications/read-all`

خواندن و نوشتن با Abilityهای جداگانه محافظت می‌شوند. اعلان‌ها متعلق به حساب کاربر هستند و Controller فقط اعلان‌های همان کاربر را برمی‌گرداند.

مدل فعلی شامل:
- UUID برای شناسه
- `user_id`, `type`, `title`, `body`
- `icon`, `color`, `url`, `data`
- `is_read`, `read_at`
- `dedupe_key` و `seq`

### 3.2 قابلیت‌های مهم

- صفحه‌بندی سنتی برای سازگاری کلاینت‌های قدیمی حفظ شده است.
- حالت cursor بر اساس `seq` صعودی کار می‌کند تا چند اعلان هم‌زمان با timestamp یکسان از قلم نیفتند.
- پنجره ایمنی دوثانیه‌ای از عبور cursor از رکوردی که هنوز Commit نشده جلوگیری می‌کند.
- cursor نامعتبر یا قدیمی‌تر از Retention موجب پاسخ resync می‌شود.
- سقف پیش‌فرض ۲۰ و سقف `per_page` برابر ۱۰۰ است.
- اعلان‌های قدیمی پس از ۷ روز پاک می‌شوند؛ کلاینت در صورت قدیمی بودن cursor باید مجدداً همگام شود.
- `NotificationService` با `dedupe_key` از ثبت دوباره یک رویداد برای یک گیرنده جلوگیری می‌کند.
- اعلان گروهی واحد به گیرندگان واجد شرایط می‌رسد و Cache invalidation پس از Commit انجام می‌شود.
- Job ارسال اعلان retry محدود دارد و خطا را ثبت می‌کند.

### 3.3 محدودیت در برابر قرارداد Notifications v1.5

مدل فعلی عمدتاً یک صندوق IN_APP است. موجودیت‌های مستقل Notification Event و Delivery و وضعیت‌های ارسال/تحویل/شکست برای کانال‌های EMAIL/SMS/PUSH در این مسیر عمومی مشاهده نشدند.

در نتیجه:
- `is_read` وضعیت خواندن است، نه وضعیت تحویل.
- Job فعلی به معنی وجود Delivery مستقل و قابل ردیابی برای هر کانال نیست.
- تنظیمات ترجیح کانال/دسته و رسید معتبر تحویل در این ماژول مشاهده نشد.

**قابل حفظ:** صندوق کاربر، UUID، dedupe، cursor، resync، سیاست Retention قابل تنظیم و ارسال پس از Commit.

## 4. گزارش‌ها و خروجی‌ها

### 4.1 API گزارش

Routeهای فعلی:
- `GET /reports/units`
- `GET /reports/todos`
- `GET /reports/tickets`

این مسیرها به Ability گزارش و Permission مدیریتی متصل‌اند و از `UnitScopedRequest` استفاده می‌کنند.

رفتارهای مهم:
- Scope واحدها پیش از محاسبه اعمال می‌شود.
- Cache key با Hash محدوده دسترسی تفکیک می‌شود.
- گزارش Todo به دلیل وجود Todo بدون واحد، علاوه بر Scope به شناسه کاربر وابسته است.
- گزارش Ticket بر اساس واحدهای قابل دسترس فیلتر می‌شود.
- سری زمانی و تجمیع‌ها در Controller انجام می‌شوند.
- تعداد روزهای گزارش اعتبارسنجی و محدود می‌شود.

### 4.2 خروجی‌های فایل

در API فعلی Exportهای Excel برای Hardware، Persons، Units و Hardware Audits وجود دارند. برخی Exportها Query را به‌صورت chunked اجرا می‌کنند تا کل داده در حافظه بارگذاری نشود. Scope واحدی در Export اشخاص/تجهیزات/واحدها اعمال می‌شود.

### 4.3 شکاف نسبت به Reporting v1.6

شواهد بررسی‌شده بیشتر با گزارش‌های عملیاتی و خروجی‌های مستقیم همخوان است، نه موتور عمومی گزارش:
- تعریف گزارش نسخه‌دار عمومی مشاهده نشد.
- Snapshot رسمی و قابلیت بازتولید تاریخی به‌صورت قرارداد مشترک مشاهده نشد.
- Job عمومی اجرای گزارش و وضعیت Export مستقل مشاهده نشد.
- زمان‌بندی و مدیریت درخواست‌های خروجی عمومی مشاهده نشد.
- تفکیک رسمی/تحلیلی/خام باید در Backend جدید صریح شود.

**قابل حفظ:** Scope قبل از Aggregate، cache isolation بر اساس Scope، اعتبارسنجی بازه، Queryهای chunked و اشتراک منطق فیلتر با UI.

## 5. ActivityLog و Audit

### 5.1 ActivityLog

مدل `ActivityLog` یک رکورد عمومی‌تر داخلی با این داده‌هاست:
- Actor از طریق `user_id`
- نوع عملیات
- Subject polymorphic
- توضیح
- `old_values` و `new_values`
- IP و User-Agent

`ActivityLogService` ثبت رویدادهای ایجاد، تغییر، حذف، ورود و خروج را متمرکز می‌کند. ورودی تغییرات باید Delta صریح باشد؛ استفاده مستقیم از آرایه خام مدل توصیه نشده است. کلیدهای حساس مانند password، token، کد ملی، تلفن، ایمیل و تاریخ‌های شناسایی‌کننده در تمام عمق آرایه حذف می‌شوند.

IP و User-Agent از Serialization عمومی مدل پنهان شده‌اند. در توضیح مدل نیز تصریح شده که API فعلی این مدل را serialize نمی‌کند و مصرف آن در صفحات وب مدیریتی است.

### 5.2 HardwareAudit

HardwareAudit یک تاریخچه تخصصی برای تجهیزات است:
- hardware_id، actor، action، changes، source، IP و User-Agent
- فهرست، جزئیات و Export
- Rollback یک تغییر و بازیابی رکورد حذف‌شده
- کنترل Scope واحد در خواندن و نوشتن
- کنترل تعلق Audit به Hardware موردنظر
- ثبت تغییرات از Observer و مسیرهای عملیاتی
- تست‌های مستقل برای Scope، Migration، rollback، observer و عملیات گروهی

این قابلیت Audit عمومی نیست؛ موضوع آن Hardware است و امکان Rollback نیز به ساختار تغییرات همین ماژول وابسته است.

### 5.3 نتیجه نسبت به Audit v1.3

API عمومی برای فهرست/جزئیات رویدادهای Audit بین همه انواع Subject در Routeهای بررسی‌شده مشاهده نشد. ActivityLog و HardwareAudit دو سازوکار جدا هستند و هیچ‌یک به‌تنهایی تمام قرارداد عمومی Audit را پیاده نمی‌کنند.

شکاف‌های اصلی:
1. مدل Event عمومی با Actor Type و Authority Context.
2. ثبت request/correlation id و نتیجه عملیات به شکل استاندارد.
3. رویدادهای append-only و اصلاح فقط با رویداد جدید.
4. سیاست retention و کنترل دسترسی مستقل به Audit.
5. API جست‌وجو، فیلتر و Export عمومی Audit.
6. جداسازی رویدادهای دامنه‌ای قابل نمایش از رویدادهای امنیتی/حسابرسی.

**قابل حفظ:** ثبت Delta صریح، حذف کلیدهای حساس، ارتباط polymorphic با Subject و ثبت تاریخچه تخصصی Hardware به‌عنوان رویداد دامنه‌ای.

## 6. یکپارچگی Zabbix

### 6.1 API و اجزای فعلی

Routeهای فعلی:
- `GET /zabbix/traffic`
- `GET /zabbix/multi-latest`

هر دو زیر Ability مربوط به Traffic و Permissionهای map/bw قرار دارند.

اجزای پیاده‌سازی:
- `ZabbixClient` مرز Transport با سه عملیات traffic، latestValues و testConnection.
- `ServiceZabbixClient` خطاهای سرویس قدیمی را به Result تایپ‌شده تبدیل می‌کند.
- `ZabbixService` ارتباط JSON-RPC با Zabbix را انجام می‌دهد.
- `ZabbixDevice` شناسه‌های مجاز Item را ثبت می‌کند.
- `TrafficController` ورودی Item ID را فقط از دستگاه‌های ثبت‌شده می‌پذیرد.
- `SyncZabbixJob` و Command دستی داده‌های ترافیک را دریافت و Cache می‌کنند.
- `ZabbixSyncLog` موفقیت و شکست Sync را ثبت می‌کند.

### 6.2 قواعد تاب‌آوری و امنیت

- Item ID باید عددی، کوتاه و ثبت‌شده/فعال باشد؛ Registry خالی fail-closed است.
- بازه زمانی بین ۶۰ تا ۸۶۴۰۰ ثانیه اعتبارسنجی می‌شود.
- Cache درخواست با شناسه دو Item و Duration کلیدگذاری می‌شود.
- پنجره Fresh برابر ۲۴۰ ثانیه و TTL برابر ۳۰۰ ثانیه است.
- هنگام Refresh هم‌زمان، داده stale سرو می‌شود تا درخواست‌ها بی‌جهت 503 نشوند.
- خطای upstream Cache موفق جدید تولید نمی‌کند.
- خطاها به دسته‌های timeout، connection، invalid_response و error نگاشت می‌شوند.
- Job زمان اجرا و تعداد تلاش محدود دارد و شکست Sync ثبت می‌شود.

### 6.3 مرز معماری

Zabbix باید یک Integration Adapter باقی بماند، نه بخشی از هسته Ticket/Task/Identity. داده‌های موردنیاز سازمانی می‌توانند از Adapter دریافت شوند؛ ارتباط Asset به Host و Metric باید با قرارداد یکپارچگی و مدل تخصصی انجام شود.

**قابل حفظ:** Interface مستقل Transport، Result تایپ‌شده، اعتبارسنجی Registry، Cache محدود، stale-on-refresh، ثبت خطا و جداسازی Job از Controller.

**نیازمند بازطراحی:** Credential management، گردش چرخش Token، مالکیت تنظیمات اتصال، نگاشت Asset/Host، تاریخچه Metric، Health/Problem و کنترل دسترسی مدیریتی API.

## 7. تست‌های منتخب موجود

درخت مخزن فایل‌های تست مرتبط زیر را نشان می‌دهد؛ هیچ‌کدام در این مرحله اجرا نشده‌اند:

| حوزه | فایل‌های منتخب |
|---|---|
| فایل | AttachmentResourceTest، TicketAttachmentUploadTest، TicketAttachmentDownloadTest، TicketAttachmentCleanupTest، MoveAttachmentsToLocalCommandTest، PruneOrphanAttachmentsCommandTest |
| اعلان | NotificationApiTest، NotificationModelTest، NotificationResourceTest، NotificationServiceTest، NotificationServiceConcurrencyTest، SendNotificationJobTest |
| گزارش | ReportApiTest، ReportsApiTest، ReportsEmptyScopeTest، ReportsPaginationTest، ReportsPayloadCacheTest، ReportsDailyWindowTest، ReportsChartPayloadTest |
| Activity/Audit | ActivityLogServiceTest، ActivityLogModelTest، ActivityLogDetailScopeTest، HardwareAuditControllerTest، HardwareAuditScopeTest، HardwareAuditRollbackAllowlistTest، HardwareBulkAuditAtomicityTest |
| Zabbix | ZabbixAdapterTest، ZabbixServiceTest، SyncZabbixCommandTest، SyncZabbixObservabilityTest، ItMonitoringTest |

این فهرست صرفاً وجود تست‌های منتخب را اثبات می‌کند؛ پوشش کامل یا موفقیت اجرای آن‌ها را نه.

## 8. ماتریس نهایی تصمیم

| قابلیت | تصمیم | اقدام در Backend مستقل |
|---|---|---|
| ذخیره‌سازی خصوصی فایل | حفظ اصل | پیاده‌سازی در File Storage abstraction |
| پیوست Ticket | بازطراحی | Attachment عمومی روی Subject |
| نسخه فایل و Upload Session | جدید | پیاده‌سازی مطابق File v1.4 |
| صندوق IN_APP | حفظ و توسعه | بخشی از Notification عمومی |
| Cursor و dedupe اعلان | حفظ | قرارداد مشترک و آزمون Race |
| EMAIL/SMS/PUSH Delivery | جدید | Delivery مستقل و قابل retry |
| گزارش آماری فعلی | حفظ منطق، بازطراحی API | Query/Metricهای نسخه‌دار |
| Export مستقیم Excel | بازطراحی | Export Job و Artifact |
| ActivityLog | حفظ داده‌های مفید، مهاجرت | تبدیل/نگاشت به Audit Event |
| HardwareAudit | حفظ به‌عنوان دامنه تخصصی | ثبت رویداد در Audit عمومی |
| API عمومی Audit | جدید | پیاده‌سازی کامل مطابق v1.3 |
| Zabbix Adapter | حفظ مرز Transport | انتقال به Integration Layer |
| Zabbix sync/cache | بازطراحی کنترل‌شده | Job، Metric store و observability مستقل |
| نقشه، Tile، Geocoding و Routing | خارج از محدوده | سرویس مستقل نقشه |

## 9. شکاف‌های باقی‌مانده و اولویت

### P0 — پیش از پیاده‌سازی هسته Backend
1. تعریف و پیاده‌سازی Audit Event عمومی.
2. تعریف File و Attachment عمومی.
3. تثبیت قرارداد تحویل اعلان در حد IN_APP و مرز Delivery برای کانال‌های بعدی.
4. تعیین سیاست مشترک Scope برای Export و گزارش.

### P1 — قابلیت‌های عملیاتی
1. Job و وضعیت Export عمومی.
2. Delivery چندکاناله و ترجیحات کاربر.
3. نگاشت HardwareAudit و ActivityLog به Audit عمومی.
4. Integration Credential و نگاشت Asset/Host در Zabbix.

### P2 — توسعه بعدی
1. Snapshot و بازتولید گزارش رسمی.
2. نگهداری و تحلیل تاریخچه Metric.
3. جست‌وجو و Export حجیم Audit.

## 10. نتیجه و گام بعدی

ممیزی دامنه‌های باقی‌مانده API فعلی در سطح ساختار کد انجام شد. اکنون برای شروع پیاده‌سازی PHP/Rust هنوز یک مرحله لازم است: **جمع‌بندی نهایی همه ممیزی‌ها در یک ماتریس تصمیم واحد** که هر قابلیت را به یکی از سه وضعیت «قابل حفظ»، «نیازمند بازطراحی» یا «خارج از محدوده» نگاشت کند و وابستگی‌ها و ترتیب اجرای حداقلی را مشخص سازد.

این مرحله باید قبل از طراحی فیزیکی دیتابیس و انتخاب جزئیات Framework انجام شود.
