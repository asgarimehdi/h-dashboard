# Contracts Inventory

فهرست کامل فایل‌های منبع در import مستندات قراردادها.

- منبع: `h-dashboard/contracts`، شاخه `main`
- کامیت مبدأ: `f4a3254a3e83e1c7b00a094f7461937478db34d1` (2026-12-14)
- Import: #2259 برای #2258 (فقط مستنداتی؛ بدون کد اجرایی)

## وضعیت فعلی در برابر معماری هدف

- **راهبرد فعلی:** حفظ Laravel 13 + Livewire و تکمیل تدریجی API موجود. بازنویسی یا مهاجرت به Rust در کار نیست.
- **معماری کوتاه‌مدت:** Modular Monolith؛ Microservices و Backend مستقل به تعویق افتاده‌اند.
- **Rust:** هدف/گزینه آینده؛ هیچ پیاده‌سازی Rust وجود ندارد.
- **Flutter/Mobile:** اپ وجود ندارد؛ قراردادهای موبایل/API آینده فقط مستند می‌مانند.
- **ابزار اجرایی آزمون:** Runner و `package.json` وارد نشدند؛ پیگیری در #2261.

## ماتریس ردیابی

وضعیت هر سند، مقصد، اقدام لازم و اختلاف‌ها در دو فایل زیر نگه‌داری می‌شود:

- [`docs/contracts-traceability.md`](contracts-traceability.md) — منبع، مقصد، وضعیت اعتبار و یادداشت هر سند.
- [`docs/contracts-conflicts.md`](contracts-conflicts.md) — اختلاف‌ها، شکاف‌ها و موارد نیازمند تصمیم.

## فایل‌های واردشده (52)

- `README.md`
- `analysis/api-endpoint-inventory-and-core-mapping-v3.6.md`
- `analysis/api-gap-analysis-v0.2.md`
- `analysis/api-module-coverage-and-completion-roadmap-v2.9.md`
- `analysis/current-api-files-notifications-reporting-audit-zabbix-audit-v4.1.md`
- `analysis/current-api-iam-roles-permissions-audit-v3.9.md`
- `analysis/current-api-identity-and-session-audit-v3.7.md`
- `analysis/current-api-implementation-baseline-v3.5.md`
- `analysis/current-api-organization-membership-scope-audit-v3.8.md`
- `analysis/current-api-ticket-task-implementation-audit-v4.0.md`
- `api/access-control-roles-permissions-and-delegation-v1.0.md`
- `api/api-design-and-response-contract-v0.6.md`
- `api/api-resource-and-operation-map-v0.7.md`
- `api/audit-and-event-history-v1.3.md`
- `api/files-and-attachments-v1.4.md`
- `api/identity-authentication-and-sessions-v0.8.md`
- `api/integrations-and-external-systems-v1.7.md`
- `api/notifications-and-delivery-v1.5.md`
- `api/records-and-data-ownership-v1.1.md`
- `api/reporting-and-exports-v1.6.md`
- `api/users-persons-and-organization-v0.9.md`
- `api/workflow-contract-v1.2.md`
- `design/conceptual-core-v0.3.md`
- `domain/domain-model-and-glossary-v0.4.md`
- `integrations/zabbix-monitoring-integration-v3.3.md`
- `modules/assets-and-equipment-module-v2.5.md`
- `modules/bulk-data-import-module-v3.2.md`
- `modules/calendar-planning-and-events-module-v2.7.md`
- `modules/dashboard-and-operational-reporting-module-v2.8.md`
- `modules/health-cases-and-diseases-module-v2.6.md`
- `modules/periodic-equipment-maintenance-module-v3.1.md`
- `modules/personnel-and-persons-module-v2.4.md`
- `modules/reference-data-and-geographic-divisions-v3.0.md`
- `modules/specialized-module-contract-template-v1.8.md`
- `modules/tasks-module-v2.3.md`
- `modules/ticket-query-comments-and-activities-v2.1.md`
- `modules/ticket-types-dynamic-fields-priority-deadlines-v2.2.md`
- `modules/ticket-workflow-operations-v2.0.md`
- `modules/tickets-and-organizational-requests-v1.9.md`
- `requirements/api-requirements-v0.1.md`
- `roadmap/final-api-audit-decision-matrix-and-backend-execution-v4.2.md`
- `roadmap/final-contract-coverage-and-php-rust-implementation-roadmap-v3.4.md`
- `testing/core-rules-and-acceptance-v0.5.md`
- `testing/language-independent-contract-test-suite-v1.0.md`
- `tests/README.md`
- `tests/endpoint-bindings.example.json`
- `tests/fixture-adapter-contract-v1.md`
- `tests/fixture-validation-and-laravel-mapping-v1.md`
- `tests/fixtures/core-mvp-v1.json`
- `tests/laravel-fixture-adapter-implementation-plan-v1.md`
- `tests/scenarios/core-mvp-v1.json`
- `tests/runner/README.md`

## وارد نشده

- `tests/package.json` — package manifest و اسکریپت‌های اجرایی؛ خارج از محدوده #2258، پیگیری در #2261.
- `tests/runner/run.mjs` — Runner اجرایی Node.js؛ خارج از محدوده #2258، پیگیری در #2261.

نسخه طراحی و شکل Binding این Runner در [`docs/contracts/tests/runner/README.md`](contracts/tests/runner/README.md) باقی مانده است.
