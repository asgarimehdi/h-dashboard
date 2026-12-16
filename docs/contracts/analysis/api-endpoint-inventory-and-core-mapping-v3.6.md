# ماتریس موجودی عملیات API و تطبیق اولیه با هسته هدف — v3.6

> **جایگاه این سند:** تحلیل/مبنای طراحی؛ نیازمند تطبیق با کد و تصمیم #2258. Rust و Backend مستقل هدف آینده‌اند، نه وضعیت موجود؛ اپ Flutter وجود ندارد. ماتریس وضعیت: `docs/contracts-traceability.md`.

**تاریخ:** 2026-12-14  
**مخزن منبع:** `asgarimehdi/h-dashboard`، شاخه `beta`  
**OpenAPI commit/file SHA:** `ed420bccdb7eb5fbdde7615d7a9a36ec93b4b5bd`  
**Route file SHA:** `83721e77d9e96f7054f4e27a2e1b2b3caad008b9`

## 1. هدف و دامنه

این سند موجودی ۸۶ عملیات قابل مشاهده در OpenAPI فعلی را به قراردادهای هدف وصل می‌کند. این یک ماتریس کشف و تطبیق اولیه است، نه تأیید اجرای صحیح endpointها.

وضعیت «مستند در OpenAPI؛ اجرا/رفتار تأیید نشده» عمداً برای همه ردیف‌ها استفاده شده است؛ زیرا صرف وجود مسیر در سند OpenAPI یا Route، اجرای موفق، صحت کنترل دسترسی، صحت داده و پوشش آزمون را اثبات نمی‌کند.

## 2. معیار وضعیت

- **Documented:** عملیات در OpenAPI ثبت شده است.
- **Code-mapped:** Route، کنترلر و زنجیره وابستگی با بررسی کد تطبیق داده شده‌اند.
- **Behavior-tested:** آزمون رفتاری مشخص و قابل اجرا وجود دارد و نتیجه اجرای آن ثبت شده است.
- **Contract-aligned:** رفتار آزموده‌شده با قرارداد هدف سازگار است.
- **Needs redesign / Missing:** رفتار موجود با قرارداد هدف ناسازگار است یا عملیات متناظر پیدا نشده است.

در این نسخه فقط سطح اول برای فهرست زیر قطعی است. سایر وضعیت‌ها تا بررسی کد و آزمون جداگانه باز می‌مانند.

## 3. نگاشت گروه‌های فعلی به حوزه‌های هدف

| گروه فعلی OpenAPI | حوزه هدف | برش پیشنهادی | ملاحظه |
|---|---|---|---|
| Auth | Identity / Session | Core A | نگاشت مفهومی اولیه است؛ مالکیت نهایی باید با قرارداد ماژول سنجیده شود. |
| Unit | Organization | Core A | نگاشت مفهومی اولیه است؛ مالکیت نهایی باید با قرارداد ماژول سنجیده شود. |
| Ticket | Record + Workflow | Core A (domain-specific workflow) | نگاشت مفهومی اولیه است؛ مالکیت نهایی باید با قرارداد ماژول سنجیده شود. |
| TicketComment | Record collaboration | Core B | نگاشت مفهومی اولیه است؛ مالکیت نهایی باید با قرارداد ماژول سنجیده شود. |
| Hardware | Specialized Asset | Module | نگاشت مفهومی اولیه است؛ مالکیت نهایی باید با قرارداد ماژول سنجیده شود. |
| HardwareAudit | Domain history / Audit | Core A dependency; specialized surface | نگاشت مفهومی اولیه است؛ مالکیت نهایی باید با قرارداد ماژول سنجیده شود. |
| Person | Person / Personnel | Core A + Module | نگاشت مفهومی اولیه است؛ مالکیت نهایی باید با قرارداد ماژول سنجیده شود. |
| Todo | Task / Calendar | Module | نگاشت مفهومی اولیه است؛ مالکیت نهایی باید با قرارداد ماژول سنجیده شود. |
| Notification | Notification | Core B | نگاشت مفهومی اولیه است؛ مالکیت نهایی باید با قرارداد ماژول سنجیده شود. |
| Report | Reporting | Core B | نگاشت مفهومی اولیه است؛ مالکیت نهایی باید با قرارداد ماژول سنجیده شود. |
| HrStats | HR reporting | Module | نگاشت مفهومی اولیه است؛ مالکیت نهایی باید با قرارداد ماژول سنجیده شود. |
| HrAnalytics | HR analytics | Module | نگاشت مفهومی اولیه است؛ مالکیت نهایی باید با قرارداد ماژول سنجیده شود. |
| OrgChart | Organization read model | Core A | نگاشت مفهومی اولیه است؛ مالکیت نهایی باید با قرارداد ماژول سنجیده شود. |
| Gis | GIS / Map integration | Out of organizational API core; separate map boundary | نگاشت مفهومی اولیه است؛ مالکیت نهایی باید با قرارداد ماژول سنجیده شود. |
| DiseaseMap | Health / GIS | Module + separate map boundary | نگاشت مفهومی اولیه است؛ مالکیت نهایی باید با قرارداد ماژول سنجیده شود. |
| Traffic | Zabbix integration | Integration | نگاشت مفهومی اولیه است؛ مالکیت نهایی باید با قرارداد ماژول سنجیده شود. |
| MultiLatestValue | Zabbix integration | Integration | نگاشت مفهومی اولیه است؛ مالکیت نهایی باید با قرارداد ماژول سنجیده شود. |
| TicketAttachment | Files | Core B | نگاشت مفهومی اولیه است؛ مالکیت نهایی باید با قرارداد ماژول سنجیده شود. |

**شکاف قابل توجه:** در ۸۶ عملیات فعلی، سطح API مدیریتی مستقل و آشکاری برای نقش‌ها، مجوزها، اعطای مستقیم، Scope و تفویض امنیتی دیده نمی‌شود. همچنین Audit عمومی به شکل منابع مستقل در این فهرست مشاهده نمی‌شود؛ وجود Hardware Audit جایگزین Audit عمومی نیست.

## 4. فهرست عملیات OpenAPI

| روش | مسیر | Operation ID | گروه | حوزه هدف | Metadata دسترسی مستند | امنیت مستند | وضعیت |
|---|---|---|---|---|---|---|---|
| POST | `/login` | `login` | Auth | Identity / Session | در سند به‌صورت مستقیم درج نشده | عمومی | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/user` | `user` | Auth | Identity / Session | در سند به‌صورت مستقیم درج نشده | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/me` | `me` | Auth | Identity / Session | در سند به‌صورت مستقیم درج نشده | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/logout` | `logout` | Auth | Identity / Session | در سند به‌صورت مستقیم درج نشده | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/token/refresh` | `token.refresh` | Auth | Identity / Session | در سند به‌صورت مستقیم درج نشده | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/gis/diseases` | `gis.diseases` | DiseaseMap | Health / GIS | gis:read, map, bw | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/gis/disease-stats` | `gis.disease-stats` | DiseaseMap | Health / GIS | gis:read, map, bw | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/gis/disease-map` | `gis.disease-map` | DiseaseMap | Health / GIS | gis:read, map, bw | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/gis/units` | `gis.units` | Gis | GIS / Map integration | gis:read, map, bw | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/gis/hardware` | `gis.hardware` | Gis | GIS / Map integration | gis:read, map, bw, manage_hardware | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/gis/tickets` | `gis.tickets` | Gis | GIS / Map integration | gis:read, map, bw, view_assigned_tickets, view_all_tickets | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/gis/stats` | `gis.stats` | Gis | GIS / Map integration | gis:read, map, bw | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/gis/clusters` | `gis.clusters` | Gis | GIS / Map integration | gis:read, map, bw | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/hardware` | `hardware.index` | Hardware | Specialized Asset | hardware:read, manage_hardware | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/hardware` | `hardware.store` | Hardware | Specialized Asset | hardware:read, hardware:write, manage_hardware | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/hardware/stats` | `hardware.stats` | Hardware | Specialized Asset | hardware:read, manage_hardware | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/hardware/{hardware}` | `hardware.show` | Hardware | Specialized Asset | hardware:read, manage_hardware | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| PUT | `/hardware/{hardware}` | `hardware.update` | Hardware | Specialized Asset | hardware:read, hardware:write, manage_hardware | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| PATCH | `/hardware/{hardware}` | `hardware.update.patch` | Hardware | Specialized Asset | hardware:read, hardware:write, manage_hardware | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| DELETE | `/hardware/{hardware}` | `hardware.destroy` | Hardware | Specialized Asset | hardware:read, hardware:write, manage_hardware | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/hardware/bulk-mark` | `hardware.bulkMark` | Hardware | Specialized Asset | hardware:read, hardware:write, manage_hardware | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/hardware/bulk-delete` | `hardware.bulkDelete` | Hardware | Specialized Asset | hardware:read, hardware:write, manage_hardware | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/hardware/{hardware}/audits` | `hardwareAudit.index` | HardwareAudit | Domain history / Audit | hardware:read, manage_hardware | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/hardware/{hardware}/audits/export` | `hardwareAudit.export` | HardwareAudit | Domain history / Audit | hardware:read, manage_hardware | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/hardware/{hardware}/audits/{audit}` | `hardwareAudit.show` | HardwareAudit | Domain history / Audit | hardware:read, manage_hardware | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/hardware/{hardware}/audits/{audit}/rollback` | `hardwareAudit.rollback` | HardwareAudit | Domain history / Audit | hardware:read, hardware:write, manage_hardware | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/hardware/audits/{audit}/restore-record` | `hardwareAudit.restoreRecord` | HardwareAudit | Domain history / Audit | hardware:read, hardware:write, manage_hardware | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/hr/analytics/headcount-trend` | `hrAnalytics.headcountTrend` | HrAnalytics | HR analytics | hr:read, view_hr_dashboard | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/hr/analytics/vacancy-trend` | `hrAnalytics.vacancyTrend` | HrAnalytics | HR analytics | hr:read, view_hr_dashboard | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/hr/analytics/staffing-ratio` | `hrAnalytics.staffingRatio` | HrAnalytics | HR analytics | hr:read, view_hr_dashboard | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/hr/stats` | `hrStats.stats` | HrStats | HR reporting | hr:read, view_hr_dashboard | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/hr/vacancies` | `hrStats.vacancies` | HrStats | HR reporting | hr:read, view_hr_dashboard | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/hr/personnel` | `hrStats.personnel` | HrStats | HR reporting | hr:read, view_hr_dashboard | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/hr/personnel/{n_code}` | `hrStats.personDetail` | HrStats | HR reporting | hr:read, view_hr_dashboard | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/zabbix/multi-latest` | `multiLatestValue.index` | MultiLatestValue | Zabbix integration | traffic:read, map, bw | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/notifications` | `notification.index` | Notification | Notification | notifications:read | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/notifications/unread-count` | `notification.unreadCount` | Notification | Notification | notifications:read | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/notifications/{id}/read` | `notification.markAsRead` | Notification | Notification | notifications:write | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/notifications/read-all` | `notification.markAllRead` | Notification | Notification | notifications:write | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/hr/org-chart` | `orgChart.orgChart` | OrgChart | Organization read model | hr:read, manage_org_chart, view_hr_dashboard | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/hr/org-chart/expandable` | `orgChart.orgChartExpandable` | OrgChart | Organization read model | hr:read, manage_org_chart, view_hr_dashboard | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/hr/org-chart/subtree/{unitId}` | `orgChart.loadSubtree` | OrgChart | Organization read model | hr:read, manage_org_chart, view_hr_dashboard | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/persons` | `person.index` | Person | Person / Personnel | persons:read, kargozini, manage_personnel | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/persons` | `person.store` | Person | Person / Personnel | persons:read, persons:write, kargozini, manage_personnel | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/persons/{person}` | `person.show` | Person | Person / Personnel | persons:read, kargozini, manage_personnel | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| PUT | `/persons/{person}` | `person.update` | Person | Person / Personnel | persons:read, persons:write, kargozini, manage_personnel | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| DELETE | `/persons/{person}` | `person.destroy` | Person | Person / Personnel | persons:read, persons:write, kargozini, manage_personnel | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/reports/units` | `report.units` | Report | Reporting | reports:read, manage_personnel | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/reports/todos` | `report.todos` | Report | Reporting | reports:read, manage_personnel | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/reports/tickets` | `report.tickets` | Report | Reporting | reports:read, manage_personnel | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/tickets/target-units` | `ticket.targetUnits` | Ticket | Record + Workflow | tickets:write, create_ticket | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/tickets/meta` | `ticket.meta` | Ticket | Record + Workflow | tickets:write, create_ticket | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/tickets` | `ticket.store` | Ticket | Record + Workflow | tickets:write, create_ticket | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/tickets` | `ticket.index` | Ticket | Record + Workflow | tickets:read, view_assigned_tickets, view_all_tickets | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| PUT | `/tickets/{ticket}` | `ticket.update` | Ticket | Record + Workflow | tickets:write, manage_unit_tickets | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| DELETE | `/tickets/{ticket}` | `ticket.destroy` | Ticket | Record + Workflow | tickets:write, manage_unit_tickets | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/tickets/{ticket}` | `ticket.show` | Ticket | Record + Workflow | tickets:read, view_assigned_tickets, view_all_tickets | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/tickets/{ticket}/assignees` | `ticket.assignees` | Ticket | Record + Workflow | tickets:write, manage_unit_tickets | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/tickets/{ticket}/assign` | `ticket.assign` | Ticket | Record + Workflow | tickets:write, manage_unit_tickets | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/tickets/{ticket}/accept` | `ticket.accept` | Ticket | Record + Workflow | tickets:write, create_ticket | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/tickets/{ticket}/complete` | `ticket.complete` | Ticket | Record + Workflow | tickets:write, manage_unit_tickets | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/tickets/{ticket}/reject` | `ticket.reject` | Ticket | Record + Workflow | tickets:write, manage_unit_tickets | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/tickets/{ticket}/forward` | `ticket.forward` | Ticket | Record + Workflow | tickets:write, manage_unit_tickets | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/tickets/{ticket}/attachments` | `tickets.attachments.store` | TicketAttachment | Files | tickets:write, manage_unit_tickets | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/tickets/{ticket}/attachments/{attachment}` | `tickets.attachments.download` | TicketAttachment | Files | tickets:read, view_assigned_tickets, view_all_tickets | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/tickets/{ticket}/comments` | `ticketComment.index` | TicketComment | Record collaboration | tickets:read, view_assigned_tickets, view_all_tickets | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/tickets/{ticket}/comments` | `ticketComment.store` | TicketComment | Record collaboration | tickets:write, create_ticket | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/tickets/{ticket}/comments/{comment}` | `ticketComment.show` | TicketComment | Record collaboration | tickets:read, view_assigned_tickets, view_all_tickets | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| PUT | `/tickets/{ticket}/comments/{comment}` | `ticketComment.update` | TicketComment | Record collaboration | tickets:write, manage_unit_tickets | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| PATCH | `/tickets/{ticket}/comments/{comment}` | `ticketComment.update.patch` | TicketComment | Record collaboration | tickets:write, manage_unit_tickets | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| DELETE | `/tickets/{ticket}/comments/{comment}` | `ticketComment.destroy` | TicketComment | Record collaboration | tickets:write, manage_unit_tickets | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/tickets/{ticket}/comments/{comment}/reactions` | `ticketComment.reactions` | TicketComment | Record collaboration | tickets:read, view_assigned_tickets, view_all_tickets | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/tickets/{ticket}/comments/{comment}/react` | `ticketComment.react` | TicketComment | Record collaboration | tickets:write, create_ticket | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| DELETE | `/tickets/{ticket}/comments/{comment}/react` | `ticketComment.unreact` | TicketComment | Record collaboration | tickets:write, create_ticket | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/todos` | `todo.index` | Todo | Task / Calendar | todos:read, todos:write, calendar | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/todos` | `todo.store` | Todo | Task / Calendar | todos:read, todos:write, calendar | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/todos/{todo}` | `todo.show` | Todo | Task / Calendar | todos:read, todos:write, calendar | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| PUT | `/todos/{todo}` | `todo.update` | Todo | Task / Calendar | todos:read, todos:write, calendar | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| DELETE | `/todos/{todo}` | `todo.destroy` | Todo | Task / Calendar | todos:read, todos:write, calendar | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/todos/{todo}/toggle-complete` | `todo.toggleComplete` | Todo | Task / Calendar | todos:read, todos:write, calendar | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/zabbix/traffic` | `traffic.index` | Traffic | Zabbix integration | traffic:read, map, bw | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/units` | `unit.index` | Unit | Organization | units:read, organization | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| POST | `/units` | `unit.store` | Unit | Organization | units:read, units:write, organization | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| GET | `/units/{unit}` | `unit.show` | Unit | Organization | units:read, organization | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| PUT | `/units/{unit}` | `unit.update` | Unit | Organization | units:read, units:write, organization | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |
| DELETE | `/units/{unit}` | `unit.destroy` | Unit | Organization | units:read, units:write, organization | ارث‌بری از امنیت سند | مستند در OpenAPI؛ اجرا/رفتار تأیید نشده |

## 5. نکات مهم در تفسیر Metadata دسترسی

1. Metadataهای `x-required-abilities` و `x-required-permissions` از Middlewareهای Route استخراج می‌شوند؛ این اطلاعات تمام منطق مجوز در سطح Service، Policy، Query و فیلد را نشان نمی‌دهند.
2. در Sanctum، Middleware با پیشوند `ability:` و `abilities:` معناهای متفاوت ANY/ALL دارند. فهرست فوق فقط مقادیر مستندشده را نشان می‌دهد و جایگزین تحلیل دقیق Middleware نیست.
3. برخی عملیات احراز هویت self-scoped هستند و ممکن است در OpenAPI امنیت سراسری سند را به ارث ببرند؛ برای تصمیم قطعی باید Route و رفتار واقعی هر عملیات جداگانه بررسی شود.
4. مجوز دسترسی به مسیر با مجوز دسترسی به رکورد یا فیلد یکسان نیست؛ آزمون Scope باید در سطح داده انجام شود.

## 6. شکاف‌های هسته‌ای قابل پیگیری

| حوزه قرارداد هدف | شواهد اولیه در API فعلی | ارزیابی فعلی | بررسی لازم |
|---|---|---|---|
| Identity / Sessions | `/login`, `/user`, `/me`, `/logout`, `/token/refresh` | مسیرهای اصلی موجود | تطبیق چرخه نشست، rotation، reuse، سقف نشست و ابطال با قرارداد v0.8 |
| Organization | CRUD واحدها، نمودار سازمانی و GIS واحدها | پوشش خواندن/نوشتن پایه موجود | تطبیق تاریخچه ساختار، عضویت چندگانه، primary membership و valid-time |
| IAM | Middlewareهای Ability و Role/Permission | کنترل دسترسی فعلی وجود دارد؛ API مستقل در فهرست مشهود نیست | استخراج مدیریت نقش/مجوز از وب فعلی و طراحی سطح API مستقل |
| Records / Ownership | تیکت، شخص، تجهیزات و Todo | مدل‌های تخصصی موجود | بررسی Owner، Creator، Recording Unit، Subject Unit و Scope هر منبع |
| Workflow | عملیات assign/accept/complete/reject/forward تیکت | Workflow تخصصی تیکت موجود | تطبیق با Workflow عمومی، نسخه تعریف، تصمیم و مهلت |
| Audit | Hardware audits و تاریخچه‌های دامنه‌ای | Audit عمومی در این موجودی دیده نمی‌شود | استخراج رخدادهای حساس و طراحی منبع عمومی Audit |
| Files | پیوست تیکت | سطح پیوست محدود در API فعلی | تطبیق File، File Version، Upload Session و Attachment مستقل |
| Notifications | صندوق و خوانده‌شدن اعلان | عملیات پایه موجود | بررسی کانال‌ها، Delivery، ترجیحات، retry و deduplication |
| Reporting | گزارش واحد، Todo، تیکت و HR | خروجی‌های آماری موجود | تفکیک گزارش عملیاتی، رسمی و خروجی خام |
| Integrations | Zabbix traffic و multi-latest | اتصال خواندنی موجود | تطبیق هویت سرویس، credential، retry، audit و مرز Adapter |

## 7. اولویت بررسی دقیق بعدی

برای جلوگیری از بررسی پراکنده، ترتیب پیشنهادی:

1. **Identity:** پنج عملیات ورود، اطلاعات حساب، خروج و Refresh؛ تطبیق Route، closure، مدل توکن، transaction، lock و تست‌های concurrency.
2. **Organization:** پنج عملیات واحد و مسیرهای نمودار سازمانی؛ بررسی عضویت‌ها، تاریخچه، Scope و حذف/انتقال.
3. **IAM:** استخراج مسیرهای وب و سرویس‌های مدیریت نقش/مجوز؛ مشخص کردن اینکه چه رفتارهایی API ندارند.
4. **Ticket + Workflow:** عملیات چرخه عمر تیکت، تخصیص، ارجاع، تصمیم، Comment و Attachment.
5. **Audit:** مقایسه Hardware Audit با نیاز Audit عمومی.

## 8. محدودیت‌ها و اقدام بعدی

- این فهرست از OpenAPI استخراج شده و ممکن است Routeهای خارج از محدوده سند یا endpointهای داخلی/غیرفعال را نشان ندهد.
- هیچ endpoint در این نسخه به‌عنوان Behavior-tested یا Contract-aligned تأیید نشده است.
- برای هر عملیات باید Route و Middleware، Controller، FormRequest، Resource، Service/Policy، Model، Migration و تست متناظر ثبت شود.
- تست‌های موجود باید از نظر Assertions و سناریوهای منفی بررسی شوند؛ صرف وجود فایل تست کافی نیست.

**گام بعدی:** ممیزی عمیق پنج عملیات Identity و ساخت ماتریس شواهد کد و تست برای هرکدام؛ سپس ادامه با Organization.