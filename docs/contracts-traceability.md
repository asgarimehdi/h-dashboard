# Contracts traceability matrix

- Source: `h-dashboard/contracts`, branch `main`, commit `f4a3254a3e83e1c7b00a094f7461937478db34d1` (2026-12-14)
- Import: #2259 for #2258 (documentation only; no executable code)
- Mapping rule: source path is the path in the contracts repo (`docs/<rest>` for the `docs/` tree; `README.md` and `tests/<rest>` as-is)

## Status vocabulary

The **Validity status** column uses only the five values required by #2258:

- `معتبر برای نسخه فعلی`
- `نیازمند تطبیق با کد`
- `هدف معماری آینده`
- `منسوخ/جایگزین‌شده`
- `نیازمند تصمیم`

The **Classification** column keeps the finer-grained document type/label for context; it is not a validity status.

## Current implementation vs target architecture

| Topic | Current state (authoritative) | Where the docs sit |
|---|---|---|
| Backend | Laravel 13 + Livewire, the existing app | "current state" — no rewrite |
| API | Existing API; completed incrementally | `analysis/current-api-*` |
| Rust | Future option/target; no Rust implementation exists | "future target architecture" |
| Standalone backend / microservices | Deferred; modular monolith is the near-term target | "future target architecture" |
| Flutter / mobile app | Does not exist | "future target" — must not be read as a shipped capability |
| Independent map/GIS service | Out of scope for #2258 | out of scope |

> No imported document is current truth on its own. Each carries a placement banner and the status below.

## Matrix

| Source path | New location | Validity status | Classification | Note / action |
|---|---|---|---|---|
| `README.md` | `docs/contracts/README.md` | منسوخ/جایگزین‌شده | جایگزین‌شده (index محلی) | به‌عنوان index محلی بازنویسی شد؛ بخش وضعیت فعلی/هدف آینده اضافه شد. |
| `analysis/api-endpoint-inventory-and-core-mapping-v3.6.md` | `docs/contracts/analysis/api-endpoint-inventory-and-core-mapping-v3.6.md` | نیازمند تطبیق با کد | تحلیل/مبنای طراحی | شمارش endpointها باید با `docs/api/openapi.json` روز بازبینی شود. |
| `analysis/api-gap-analysis-v0.2.md` | `docs/contracts/analysis/api-gap-analysis-v0.2.md` | نیازمند تطبیق با کد | تحلیل/مبنای طراحی | مبنای شکاف‌ها؛ پیش‌فرض «API مستقل» با تصمیم #2258 هم‌راستا شود. |
| `analysis/api-module-coverage-and-completion-roadmap-v2.9.md` | `docs/contracts/analysis/api-module-coverage-and-completion-roadmap-v2.9.md` | نیازمند تطبیق با کد | تحلیل/مبنای طراحی | پوشش ماژول‌ها؛ ارجاع Flutter هدف آینده است، نه وضعیت موجود. |
| `analysis/current-api-files-notifications-reporting-audit-zabbix-audit-v4.1.md` | `docs/contracts/analysis/current-api-files-notifications-reporting-audit-zabbix-audit-v4.1.md` | نیازمند تطبیق با کد | ممیزی وضعیت API فعلی | ممیزی زمان نگارش؛ رفتار Zabbix/گزارش‌ها با کد روز تطبیق داده شود. |
| `analysis/current-api-iam-roles-permissions-audit-v3.9.md` | `docs/contracts/analysis/current-api-iam-roles-permissions-audit-v3.9.md` | نیازمند تطبیق با کد | ممیزی وضعیت API فعلی | با `docs/agents/access-control.md` مقایسه و اختلاف‌ها ثبت شود. |
| `analysis/current-api-identity-and-session-audit-v3.7.md` | `docs/contracts/analysis/current-api-identity-and-session-audit-v3.7.md` | نیازمند تطبیق با کد | ممیزی وضعیت API فعلی | نام توکن `flutter-app` تاریخی است؛ کلاینت Flutter وجود ندارد. |
| `analysis/current-api-implementation-baseline-v3.5.md` | `docs/contracts/analysis/current-api-implementation-baseline-v3.5.md` | نیازمند تطبیق با کد | ممیزی وضعیت API فعلی | خط مبنا؛ نیازمند بازبینی با کد فعلی beta. |
| `analysis/current-api-organization-membership-scope-audit-v3.8.md` | `docs/contracts/analysis/current-api-organization-membership-scope-audit-v3.8.md` | نیازمند تطبیق با کد | ممیزی وضعیت API فعلی | قواعد scope با `docs/agents/access-control.md` تطبیق داده شود. |
| `analysis/current-api-ticket-task-implementation-audit-v4.0.md` | `docs/contracts/analysis/current-api-ticket-task-implementation-audit-v4.0.md` | نیازمند تطبیق با کد | ممیزی وضعیت API فعلی | تعریف «open ticket» با `Ticket::open()` تطبیق داده شود. |
| `api/access-control-roles-permissions-and-delegation-v1.0.md` | `docs/contracts/api/access-control-roles-permissions-and-delegation-v1.0.md` | هدف معماری آینده | قرارداد هدف | تطبیق با پیاده‌سازی فعلی Spatie ثبت شود. |
| `api/api-design-and-response-contract-v0.6.md` | `docs/contracts/api/api-design-and-response-contract-v0.6.md` | هدف معماری آینده | قرارداد هدف | مستقل از فریم‌ورک؛ تطبیق پاسخ‌ها با OpenAPI فعلی. |
| `api/api-resource-and-operation-map-v0.7.md` | `docs/contracts/api/api-resource-and-operation-map-v0.7.md` | هدف معماری آینده | قرارداد هدف | نقشه منابع؛ اختلاف با routeهای فعلی ثبت شود. |
| `api/audit-and-event-history-v1.3.md` | `docs/contracts/api/audit-and-event-history-v1.3.md` | هدف معماری آینده | قرارداد هدف | تطبیق با Audit فعلی. |
| `api/files-and-attachments-v1.4.md` | `docs/contracts/api/files-and-attachments-v1.4.md` | هدف معماری آینده | قرارداد هدف | تطبیق با پیاده‌سازی فعلی فایل‌ها. |
| `api/identity-authentication-and-sessions-v0.8.md` | `docs/contracts/api/identity-authentication-and-sessions-v0.8.md` | هدف معماری آینده | قرارداد هدف | تطبیق با Sanctum + refresh token family فعلی. |
| `api/integrations-and-external-systems-v1.7.md` | `docs/contracts/api/integrations-and-external-systems-v1.7.md` | هدف معماری آینده | قرارداد هدف | تطبیق با `ZabbixClient` فعلی. |
| `api/notifications-and-delivery-v1.5.md` | `docs/contracts/api/notifications-and-delivery-v1.5.md` | هدف معماری آینده | قرارداد هدف | تطبیق با `NotificationService` فعلی. |
| `api/records-and-data-ownership-v1.1.md` | `docs/contracts/api/records-and-data-ownership-v1.1.md` | هدف معماری آینده | قرارداد هدف | تطبیق با مدل Ticket/Unit فعلی. |
| `api/reporting-and-exports-v1.6.md` | `docs/contracts/api/reporting-and-exports-v1.6.md` | هدف معماری آینده | قرارداد هدف | تطبیق با exportهای فعلی. |
| `api/users-persons-and-organization-v0.9.md` | `docs/contracts/api/users-persons-and-organization-v0.9.md` | هدف معماری آینده | قرارداد هدف | تطبیق با Person/User/Unit فعلی. |
| `api/workflow-contract-v1.2.md` | `docs/contracts/api/workflow-contract-v1.2.md` | هدف معماری آینده | قرارداد هدف | تطبیق با workflow تیکت فعلی. |
| `design/conceptual-core-v0.3.md` | `docs/contracts/design/conceptual-core-v0.3.md` | نیازمند تطبیق با کد | معتبر مفهومی | بدون ادعای پیاده‌سازی؛ تطبیق با مفاهیم پیاده‌سازی فعلی پیش از استناد الزامی است. |
| `domain/domain-model-and-glossary-v0.4.md` | `docs/contracts/domain/domain-model-and-glossary-v0.4.md` | نیازمند تطبیق با کد | معتبر مفهومی | با واژه‌نامه AGENTS.md تطبیق داده شود. |
| `integrations/zabbix-monitoring-integration-v3.3.md` | `docs/contracts/integrations/zabbix-monitoring-integration-v3.3.md` | نیازمند تطبیق با کد | یکپارچه‌سازی | با `docs/agents/zabbix.md` تطبیق داده شود. |
| `modules/assets-and-equipment-module-v2.5.md` | `docs/contracts/modules/assets-and-equipment-module-v2.5.md` | هدف معماری آینده | قرارداد هدف | نیازمند تطبیق با پیاده‌سازی فعلی. |
| `modules/bulk-data-import-module-v3.2.md` | `docs/contracts/modules/bulk-data-import-module-v3.2.md` | هدف معماری آینده | قرارداد هدف | نیازمند تطبیق با import فعلی. |
| `modules/calendar-planning-and-events-module-v2.7.md` | `docs/contracts/modules/calendar-planning-and-events-module-v2.7.md` | هدف معماری آینده | قرارداد هدف | نیازمند تطبیق. |
| `modules/dashboard-and-operational-reporting-module-v2.8.md` | `docs/contracts/modules/dashboard-and-operational-reporting-module-v2.8.md` | هدف معماری آینده | قرارداد هدف | نیازمند تطبیق. |
| `modules/health-cases-and-diseases-module-v2.6.md` | `docs/contracts/modules/health-cases-and-diseases-module-v2.6.md` | هدف معماری آینده | قرارداد هدف | با قواعد PII/GIS فعلی تطبیق داده شود. |
| `modules/periodic-equipment-maintenance-module-v3.1.md` | `docs/contracts/modules/periodic-equipment-maintenance-module-v3.1.md` | هدف معماری آینده | قرارداد هدف | نیازمند تطبیق. |
| `modules/personnel-and-persons-module-v2.4.md` | `docs/contracts/modules/personnel-and-persons-module-v2.4.md` | هدف معماری آینده | قرارداد هدف | نیازمند تطبیق. |
| `modules/reference-data-and-geographic-divisions-v3.0.md` | `docs/contracts/modules/reference-data-and-geographic-divisions-v3.0.md` | هدف معماری آینده | قرارداد هدف | نیازمند تطبیق. |
| `modules/specialized-module-contract-template-v1.8.md` | `docs/contracts/modules/specialized-module-contract-template-v1.8.md` | معتبر برای نسخه فعلی | معتبر مفهومی (الگوی قرارداد) | الگوی نگارش قرارداد ماژول. |
| `modules/tasks-module-v2.3.md` | `docs/contracts/modules/tasks-module-v2.3.md` | هدف معماری آینده | قرارداد هدف | نیازمند تطبیق. |
| `modules/ticket-query-comments-and-activities-v2.1.md` | `docs/contracts/modules/ticket-query-comments-and-activities-v2.1.md` | هدف معماری آینده | قرارداد هدف | نیازمند تطبیق. |
| `modules/ticket-types-dynamic-fields-priority-deadlines-v2.2.md` | `docs/contracts/modules/ticket-types-dynamic-fields-priority-deadlines-v2.2.md` | هدف معماری آینده | قرارداد هدف | نیازمند تطبیق. |
| `modules/ticket-workflow-operations-v2.0.md` | `docs/contracts/modules/ticket-workflow-operations-v2.0.md` | هدف معماری آینده | قرارداد هدف | نیازمند تطبیق. |
| `modules/tickets-and-organizational-requests-v1.9.md` | `docs/contracts/modules/tickets-and-organizational-requests-v1.9.md` | هدف معماری آینده | قرارداد هدف | نیازمند تطبیق. |
| `requirements/api-requirements-v0.1.md` | `docs/contracts/requirements/api-requirements-v0.1.md` | هدف معماری آینده | نیازمندی/هدف آینده | فرض «API مستقل» است؛ با تصمیم #2258 (Laravel + Livewire) نیازمند بازنگری. |
| `roadmap/final-api-audit-decision-matrix-and-backend-execution-v4.2.md` | `docs/contracts/roadmap/final-api-audit-decision-matrix-and-backend-execution-v4.2.md` | هدف معماری آینده | نقشه راه آینده | تعهد اجرایی نیست؛ تصمیم «Backend مستقل» به تعویق افتاده است. |
| `roadmap/final-contract-coverage-and-php-rust-implementation-roadmap-v3.4.md` | `docs/contracts/roadmap/final-contract-coverage-and-php-rust-implementation-roadmap-v3.4.md` | هدف معماری آینده | نقشه راه آینده | Rust پیاده‌سازی موجود نیست؛ PHP همان برنامه Laravel است. |
| `testing/core-rules-and-acceptance-v0.5.md` | `docs/contracts/testing/core-rules-and-acceptance-v0.5.md` | هدف معماری آینده | قرارداد هدف (آزمون) | معیارهای پذیرش مشترک؛ نیازمند تطبیق. |
| `testing/language-independent-contract-test-suite-v1.0.md` | `docs/contracts/testing/language-independent-contract-test-suite-v1.0.md` | هدف معماری آینده | قرارداد هدف (آزمون) | مقایسه PHP/Rust آینده است؛ Runner اجرا نشده است. |
| `tests/README.md` | `docs/contracts/tests/README.md` | نیازمند تطبیق با کد | دارایی طراحی آزمون | بخش وضعیت اجرا بازنویسی شد؛ لینک‌های شاخه‌های `work/*` (حذف‌شده) به مسیرهای فعلی `beta` اصلاح شد. |
| `tests/endpoint-bindings.example.json` | `docs/contracts/tests/endpoint-bindings.example.json` | نیازمند تطبیق با کد | دارایی طراحی آزمون | نمونه است؛ مسیرها باید با قرارداد endpoint مصوب تطبیق یابد. |
| `tests/fixture-adapter-contract-v1.md` | `docs/contracts/tests/fixture-adapter-contract-v1.md` | نیازمند تطبیق با کد | دارایی طراحی آزمون | بخشی از Adapter (prepare/cleanup) در `beta` وجود دارد. |
| `tests/fixture-validation-and-laravel-mapping-v1.md` | `docs/contracts/tests/fixture-validation-and-laravel-mapping-v1.md` | نیازمند تطبیق با کد | دارایی طراحی آزمون | با `app/Support/ContractFixtures/` روز تطبیق داده شود. |
| `tests/fixtures/core-mvp-v1.json` | `docs/contracts/tests/fixtures/core-mvp-v1.json` | نیازمند تطبیق با کد | دارایی طراحی آزمون | Fixture مشترک؛ اجرای واقعی ثبت نشده است. |
| `tests/laravel-fixture-adapter-implementation-plan-v1.md` | `docs/contracts/tests/laravel-fixture-adapter-implementation-plan-v1.md` | نیازمند تطبیق با کد | دارایی طراحی آزمون | ارجاع شاخه‌های `work/*` تاریخی است؛ کد در `beta` ادغام شده. |
| `tests/scenarios/core-mvp-v1.json` | `docs/contracts/tests/scenarios/core-mvp-v1.json` | نیازمند تطبیق با کد | دارایی طراحی آزمون | سناریوها بدون Runner/Adapter اجرا نشده‌اند. |
| `tests/runner/README.md` | `docs/contracts/tests/runner/README.md` | نیازمند تصمیم | دارایی طراحی آزمون (Design Only) | به «Design Only» تبدیل شد؛ فرمان‌های npm در این مخزن قابل اجرا نیستند و ابزار اجرایی در #2261 نیازمند تصمیم/تأیید محدوده است. |
| `tests/package.json` | — (وارد نشد) | نیازمند تصمیم | خارج از محدوده این PR | package manifest و اسکریپت‌های اجرایی حذف شد؛ پیگیری در #2261 با تأیید صریح محدوده. |
| `tests/runner/run.mjs` | — (وارد نشد) | نیازمند تصمیم | خارج از محدوده این PR | Runner اجرایی حذف شد؛ پیگیری در #2261 با تأیید صریح محدوده. |

## Conflicts and open decisions

See [`docs/contracts-conflicts.md`](contracts-conflicts.md).
