# ممیزی پیاده‌سازی Ticket و Task در API فعلی — v4.0

> **جایگاه این سند:** ممیزی وضعیت API فعلی در زمان نگارش؛ نیازمند تطبیق با کد روز. جهت فعلی: Laravel + Livewire. ماتریس وضعیت: `docs/contracts-traceability.md`.

**تاریخ بررسی:** 2026-12-14  
**مخزن:** `asgarimehdi/h-dashboard`، شاخه `beta`  
**Commit درخت بررسی‌شده:** `e29de3c8913a92f37e815855464d05eda00b8bc8`

> این گزارش بر پایه بررسی Route، Controller، Model، Service، Resource، Rule و فایل‌های تست است. تست‌ها در این مرحله اجرا نشده‌اند؛ بنابراین وجود تست به معنی موفقیت اجرای آن نیست.

## 1. خلاصه نتیجه

Ticket در API فعلی یک ماژول نسبتاً کامل است و عملیات چرخه عمر، تخصیص، ارجاع، گفتگو، پیوست، فیلتر و جست‌وجو را پوشش می‌دهد. Task فعلی با مدل ساده `Todo` پیاده‌سازی شده و بیشتر بر برنامه‌ریزی شخصی/واحدی و اتصال به تیکت تکیه دارد؛ هنوز معادل کامل قرارداد ماژول Task نسخه ۲.۳ نیست.

نکات کلیدی:
- Ticket به واحد موضوعی، ثبت‌کننده، مسئول فعلی، اولویت، مهلت و در صورت نیاز Todo متصل است.
- مسئولیت جاری با `current_assignee_id` نگهداری می‌شود و رویدادهای فعالیت جدا ثبت می‌شوند.
- انتقال‌های اصلی Ticket از Service مشترک بین API و Livewire استفاده می‌کنند.
- Scope برای Ticket بر اساس واحد سازمانی است؛ دسترسی خواندن خارج از Scope عموماً با 404 پنهان می‌شود.
- Todo دارای مالک/ایجادکننده و واحد اختیاری است؛ Todo بدون واحد فقط برای ایجادکننده قابل مشاهده است.
- تکمیل خودکار Todo به تکمیل همه Ticketهای باز مرتبط وابسته است و برای رقابت هم‌زمان قفل والد در نظر گرفته شده است.
- وضعیت‌های Ticket محدود و مشخص‌اند، اما مدل Task فعلی فقط `is_completed` دارد و چرخه وضعیت غنی قرارداد هدف را پیاده نمی‌کند.

## 2. نقشه کد

| مسئولیت | فایل |
|---|---|
| عملیات و Queryهای Ticket | `app/Http/Controllers/Api/TicketController.php` |
| گفتگوها و واکنش‌ها | `app/Http/Controllers/Api/TicketCommentController.php` |
| عملیات Todo | `app/Http/Controllers/Api/TodoController.php` |
| منطق انتقال Ticket | `app/Services/TicketTransitionService.php` |
| مدل Ticket | `app/Models/Ticket.php` |
| مدل Todo | `app/Models/Todo.php` |
| مدل فعالیت Ticket | `app/Models/TaskActivity.php` |
| مدل Comment | `app/Models/TicketComment.php` |
| Resource فهرست Ticket | `app/Http/Resources/TicketResource.php` |
| Resource جزئیات Ticket | `app/Http/Resources/TicketDetailResource.php` |
| Resource Todo | `app/Http/Resources/TodoResource.php` |
| اعتبارسنجی مقصد Ticket | `app/Rules/TicketTargetUnit.php` |
| اعتبارسنجی Todo قابل اتصال | `app/Rules/AccessibleTodo.php` |
| Scope و Queryهای Ticket | `app/Traits/TicketsQueryScopes.php` |
| منطق صندوق Ticket در وب | `app/Traits/TicketsInboxFlow.php` |

## 3. API و عملیات موجود

### 3.1 Ticket

Routeهای اصلی ثبت‌شده در `routes/api.php`:

| عملیات | مسیر | مجوز اصلی |
|---|---|---|
| فهرست | GET /tickets | tickets:read + view_assigned_tickets یا view_all_tickets |
| جزئیات | GET /tickets/{ticket} | همان مجوز خواندن |
| مقصدهای مجاز | GET /tickets/target-units | tickets:write + create_ticket |
| واژگان وضعیت/اولویت | GET /tickets/meta | tickets:write + create_ticket |
| ایجاد | POST /tickets | tickets:write + create_ticket |
| ویرایش | PUT /tickets/{ticket} | tickets:write + manage_unit_tickets |
| حذف | DELETE /tickets/{ticket} | tickets:write + manage_unit_tickets |
| مسئولان قابل تخصیص | GET /tickets/{ticket}/assignees | tickets:write + manage_unit_tickets |
| تخصیص | POST /tickets/{ticket}/assign | tickets:write + manage_unit_tickets |
| پذیرش | POST /tickets/{ticket}/accept | tickets:write + create_ticket |
| تکمیل | POST /tickets/{ticket}/complete | tickets:write + manage_unit_tickets |
| رد | POST /tickets/{ticket}/reject | tickets:write + manage_unit_tickets |
| ارجاع | POST /tickets/{ticket}/forward | tickets:write + manage_unit_tickets |
| پیوست | POST /tickets/{ticket}/attachments | tickets:write + manage_unit_tickets |

مسیرهای Comment:
- GET فهرست و جزئیات گفتگو و واکنش‌ها
- POST ایجاد Comment و واکنش
- PUT/PATCH و DELETE ویرایش/حذف Comment
- DELETE حذف واکنش

نکته امنیتی: گروه Routeهای نوشتن از گروه خواندن جدا شده‌اند؛ در نتیجه ایجادکننده‌ای که Ability خواندن ندارد، صرفاً به‌خاطر نداشتن tickets:read از ایجاد یا پذیرش محروم نمی‌شود. Controller نیز Scope واحد را دوباره بررسی می‌کند.

### 3.2 Task / Todo

| عملیات | مسیر |
|---|---|
| فهرست | GET /todos |
| جزئیات | GET /todos/{todo} |
| ایجاد | POST /todos |
| ویرایش | PUT /todos/{todo} |
| حذف | DELETE /todos/{todo} |
| تغییر وضعیت تکمیل | POST /todos/{todo}/toggle-complete |

تمام مسیرها به Abilityهای Todo و Permission مربوط به Calendar متصل‌اند؛ عملیات نوشتن زیرمجموعه `todos:write` است.

## 4. مدل Ticket و قواعد دامنه

### 4.1 فیلدهای اصلی

- `ticket_code`: شناسه نمایشی/کسب‌وکاری
- `user_id`: ایجادکننده؛ در Schema می‌تواند null باشد.
- `unit_id`: واحد موضوعی/مقصد جاری Ticket
- `subject` و `content`: عنوان و متن
- `priority`: اولویت
- `status`: وضعیت
- `current_assignee_id`: مسئول فعلی
- `task_id`: ارتباط اختیاری با Todo
- `deadline`: مهلت
- `accepted_at` و `completed_at`: زمان‌های انتقال
- `archived_at`: بایگانی

### 4.2 وضعیت‌ها و اولویت‌ها

وضعیت‌های شناخته‌شده:
- باز: `created`, `forwarded`, `accepted`
- بسته: `completed`, `rejected`
- Ticket بایگانی‌شده نیز مستقل از مقدار status بسته تلقی می‌شود.

اولویت‌های معتبر برنامه:
- `low`
- `normal`
- `urgent`

تعریف‌های canonical و برچسب‌های فارسی در Model متمرکز شده‌اند و API از `GET /tickets/meta` آن‌ها را در اختیار کلاینت قرار می‌دهد.

### 4.3 مالکیت و مسئولیت

در مدل فعلی چند مفهوم مجزا وجود دارد:
- ایجادکننده: `user_id`
- واحد موضوعی/رسیدگی: `unit_id`
- مسئول فعلی: `current_assignee_id`
- فعالیت‌کننده: `TaskActivity.user_id`
- مسئولیت‌های قبلی: از طریق تاریخچه Activity قابل بازسازی نسبی است.

این مدل تمام مفاهیم قرارداد عمومی Record را ندارد؛ به‌خصوص Owner پایدار، Recording Unit مستقل، Subject Unit مستقل، Collaborator و تاریخچه ساخت‌یافته تخصیص به‌عنوان موجودیت‌های مستقل.

### 4.4 ارجاع و مقصد

قانون مشترک مقصد Ticket در `TicketTargetUnit` پیاده شده است:
- مقصد باید فعال باشد.
- مقصد باید `can_receive_tickets=true` داشته باشد.
- مقصد لازم نیست در Scope واحدهای خود ارجاع‌دهنده باشد؛ ارجاع بین‌واحدی مجاز است.
- فهرست مقصدهای قابل انتخاب و اعتبارسنجی ذخیره‌سازی از یک predicate مشترک استفاده می‌کنند.

### 4.5 تخصیص مسئول

Picker مسئولان و مسیر Assign از دو شرط مستقل استفاده می‌کنند:
1. حداقل یک Membership مسئول در Scope درخواست‌کننده باشد.
2. مسئول منتخب بتواند از طریق Membershipهای خودش روی واحد Ticket اقدام کند.

این دو شرط ممکن است از دو ردیف Membership متفاوت تأمین شوند. این منطق از تخصیص Ticket به فردی که بعداً قادر به مشاهده/پذیرش آن نیست جلوگیری می‌کند.

### 4.6 انتقال وضعیت

`TicketTransitionService` منطق مشترک accept/complete و در فاز بعد reject/forward را برای API و مسیر وب فراهم می‌کند.

- انتقال در Transaction انجام می‌شود.
- ردیف Ticket قفل می‌شود.
- وضعیت خوانده‌شده و وضعیت قفل‌شده تطبیق داده می‌شوند.
- پذیرش فقط از وضعیت‌های مجاز `created/forwarded` انجام می‌شود.
- تکمیل فقط از وضعیت `accepted` انجام می‌شود.
- رد فقط برای وضعیت‌های باز مجاز است.
- ارجاع کنترل بسته‌بودن Ticket را انجام می‌دهد؛ قاعده وضعیت آن با مسیرهای قدیمی وب سازگار نگه داشته شده است.
- Activity در همان عملیات ثبت می‌شود.
- اعلان پس از Commit ارسال می‌شود تا Rollback باعث اعلان کاذب نشود.
- در تکمیل، وضعیت Todo والد فقط وقتی تکمیل می‌شود که همه Ticketهای باز مرتبط بسته شده باشند؛ قفل والد برای جلوگیری از Race در نظر گرفته شده است.

**محدودیت:** توضیح Service می‌گوید Assign و Update هنوز به این Service منتقل نشده‌اند. بنابراین همه عملیات Ticket از یک موتور انتقال واحد استفاده نمی‌کنند.

## 5. Comment، Activity و Audit

این سه مفهوم در پیاده‌سازی فعلی یکی نیستند:
- **Comment:** محتوای گفتگوی کاربر، پاسخ تو‌در‌تو و واکنش.
- **TaskActivity:** رویدادهای دامنه‌ای Ticket مانند ارجاع، پذیرش و تکمیل.
- **ActivityLog:** تاریخچه عمومی‌تر تغییرات که در برخی مسیرها جداگانه ثبت می‌شود.

نکات قابل توجه Comment:
- بدنه متن تا ۱۰٬۰۰۰ کاراکتر محدود است.
- پاسخ‌ها در مدل فعلی قابلیت parent/child دارند.
- فهرست threaded تعداد پاسخ‌های بارگذاری‌شده برای هر والد را محدود می‌کند.
- ویرایش Comment برای نویسنده در پنجره ۱۵ دقیقه‌ای مجاز است.
- حذف Comment و پاسخ‌های زیرمجموعه باید اتمیک انجام شود.
- سقف تعداد mention برای جلوگیری از تکثیر بی‌رویه جست‌وجو و اعلان وجود دارد.
- Commentهای سیستمی از Commentهای کاربر تفکیک می‌شوند.

Activity دامنه‌ای جایگزین Audit عمومی نیست؛ برای قرارداد هدف باید رویدادهای امنیتی/تغییرات حساس به Audit مستقل متصل شوند.

## 6. مدل Task فعلی و تفاوت با قرارداد v2.3

Todo فعلی دارای این فیلدهاست:
- `title`
- `start_at`
- `end_at`
- `is_completed`
- `unit_id` اختیاری
- `user_id` اختیاری/مالک ایجادکننده

روابط:
- Todo به Unit و User متصل می‌شود.
- Todo می‌تواند چند Ticket مرتبط داشته باشد.

قواعد دسترسی:
- Todo دارای Unit در Scope واحدهای کاربر قابل مشاهده است.
- Todo بدون Unit فقط متعلق به ایجادکننده است.
- predicate محدوده خالی را fail-closed نگه می‌دارد.
- هنگام اتصال Todo به Ticket، Todo باید برای ایجادکننده قابل دسترس و هنوز تکمیل‌نشده باشد.
- انتخاب Todo به Scope ایجادکننده مربوط است، نه واحد مقصد Ticket.

تفاوت با قرارداد Task v2.3:
- وضعیت‌های OPEN/IN_PROGRESS/BLOCKED/COMPLETED/CANCELLED وجود ندارند؛ فقط Boolean تکمیل وجود دارد.
- Owner، Assignee، Collaborator و Creator به‌صورت مستقل مدل نشده‌اند.
- Priority و Deadline مستقل برای Task دیده نمی‌شود.
- Checklist و زیرکار عمومی دیده نمی‌شود.
- Activity مستقل Task محدود است.
- تفویض و مشارکت‌کنندگان مستقل وجود ندارند.
- Todo فعلی بیشتر یک رویداد/وظیفه زمان‌دار ساده است تا Task Management کامل.

بنابراین نباید Todo فعلی را بدون تغییر، پیاده‌سازی کامل قرارداد Task تلقی کرد.

## 7. تست‌های منتخب و شواهد

| فایل تست | تعداد سناریو/متد |
|---|---:|
| TicketApiTest | 99 |
| TicketStatusTransitionTest | 4 |
| TicketWorkflowTest | 10 |
| TicketTransitionParityTest | 18 |
| TicketTaskCompletionConcurrencyTest | 2 |
| TicketCommentApiComprehensiveTest | 40 |
| TodoApiTest | 67 |
| TodoModelTest | 10 |
| TicketsMonitoringUnitScopeTest | 10 |
| **جمع** | **260** |

موضوعات پوشش‌داده‌شده در فایل‌های منتخب:
- احراز هویت و Permissionهای API Ticket
- Scope واحد، پنهان‌سازی Ticket خارج از Scope و فیلترها
- ایجاد/ویرایش/حذف، ارجاع، تخصیص، پذیرش، رد و تکمیل
- کنترل وضعیت و Timestampهای انتقال
- برابری رفتار مسیر وب و API برای انتقال‌های مشترک
- جلوگیری از تکمیل زودهنگام Todo والد و Race در تکمیل هم‌زمان Ticketها
- Comment، پاسخ، واکنش، mention و کنترل مجوز
- Scope و مالکیت Todo بدون واحد
- اعتبارسنجی فیلترهای تاریخ و جلوگیری از ورودی نامعتبر

این عدد، شمارش فایل‌های منتخب است و پوشش کامل کل ماژول‌ها را نشان نمی‌دهد. تست‌ها اجرا نشده‌اند.

## 8. تطبیق با قراردادهای هدف

| موضوع | وضع فعلی | قرارداد هدف | ارزیابی |
|---|---|---|---|
| Ticket entity | موجود | ماژول Ticket | پایه قابل حفظ |
| Creator | user_id | Creator مستقل از Owner | بخشی موجود |
| Owner | معادل مستقل مشاهده نشد | مالک پایدار Record | شکاف |
| Recording/Subject Unit | عمدتاً unit_id | دو مفهوم مستقل | شکاف مدل |
| Assignee | current_assignee_id | Assignment تاریخچه‌دار | ناقص |
| Workflow | status ثابت و Service | Workflow عمومی نسخه‌دار | نیازمند بازطراحی |
| Transition | عملیات اختصاصی | تعریف Transition قابل پیکربندی | ناقص |
| Deadline | فیلد deadline | سیاست مهلت و تقویم کاری | محدود |
| Priority | سه مقدار canonical | سیاست اولویت ماژول | قابل حفظ/توسعه |
| Activity | TaskActivity | Activity دامنه‌ای | قابل حفظ با جداسازی Audit |
| Comment | مدل مستقل | گفتگو/تعامل | قابل حفظ |
| Attachments | رابطه Ticket/Activity | Files عمومی | نیازمند مهاجرت به قرارداد File |
| Todo | مدل ساده | Task مستقل و غنی | شکاف عمده |
| Audit | ترکیبی و پراکنده | Audit عمومی append-only | ناقص |
| Scope | واحدمحور | Grant/Scope مرکزی | وابسته به IAM هدف |
| Idempotency | شواهد سراسری یکپارچه کافی نیست | عملیات حساس idempotent | نیازمند بررسی/طراحی |
| Version concurrency | کنترل وضعیت/قفل در انتقال | version/ETag عمومی | ناقص |

## 9. تصمیمات پیشنهادی برای استخراج به Backend مستقل

### حفظ رفتارهای ارزشمند
1. جداسازی Creator، واحد موضوعی و مسئول فعلی.
2. ارجاع بین‌واحدی بر اساس واجدشرایط بودن مقصد، نه الزاماً Scope شخصی ارجاع‌دهنده.
3. انتخاب مسئول فقط وقتی که او واقعاً بتواند روی واحد Ticket اقدام کند.
4. قفل و Transaction در انتقال‌های حساس.
5. ارسال اعلان پس از Commit.
6. پنهان‌سازی منابع خارج از Scope در عملیات خواندن.
7. Todo بدون واحد فقط برای ایجادکننده.
8. تفکیک Comment، Activity دامنه‌ای و Audit عمومی.

### بازطراحی لازم
1. نگاشت Ticket به Record عمومی و Owner/Recording Unit/Subject Unit.
2. تبدیل status ثابت Ticket به Workflow عمومی و نسخه‌دار.
3. مدل Assignment و تاریخچه مسئولیت.
4. تعیین تکلیف reject reason، completion note، reopen و multi-assignee.
5. تبدیل Todo به Task مستقل یا تعریف روشن اینکه Todo فعلی فقط تقویم/وظیفه ساده است.
6. اتصال فایل‌ها به File/Attachment عمومی.
7. یکپارچه‌سازی Audit و Notification با هسته مشترک.
8. افزودن Idempotency و concurrency contract برای عملیات حساس.

## 10. موارد باز و محدودیت ممیزی

- تست‌ها اجرا نشده‌اند.
- همه عملیات Ticket در Controller به‌صورت خط‌به‌خط ممیزی نشده‌اند؛ این سند بر مدل، Service انتقال و مسیرهای اصلی متمرکز است.
- رفتارهای دقیق حذف/بایگانی، تغییر فیلدهای حساس و قواعد هر مجوز در تمام مسیرها نیازمند ممیزی تکمیلی است.
- تمام جزئیات Schema و قیود Migrationها در این مرحله بررسی نشده‌اند.
- سیاست SLA، تقویم کاری، چند مسئول هم‌زمان و reopen در قراردادهای تخصصی هنوز تصمیم نهایی ندارند.
- وجود تست یا endpoint در این سند به معنی صحت Runtime نیست.

## 11. گام بعدی

گام بعدی ممیزی **ماژول‌های باقی‌مانده و مرزهای سرویس فعلی** است: فایل‌ها و پیوست‌ها، اعلان‌ها، گزارش‌ها، Activity/Audit و یکپارچگی Zabbix؛ با هدف تهیه ماتریس نهایی «قابل حفظ، نیازمند بازطراحی، خارج از محدوده API سازمانی» پیش از طراحی معماری فیزیکی Backend مستقل.
