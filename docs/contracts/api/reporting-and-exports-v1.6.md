# Reporting and Export Contract v1.6

> **جایگاه این سند:** قرارداد مرجع رفتار هدف (منتقل‌شده از `h-dashboard/contracts` @ `f4a3254`) — تطبیق آن با پیاده‌سازی فعلی Laravel الزامی است و ادعای وجود قابلیت نیست. جهت فعلی: Laravel + Livewire؛ Rust و Backend مستقل هدف آینده‌اند و اپ Flutter وجود ندارد. ماتریس وضعیت: `docs/contracts-traceability.md`.

**Status:** Initial shared contract  
**Version:** 1.6  
**Scope:** Shared reporting and export capabilities across API clients and business modules.

## 1. Purpose and scope

This contract defines common behavior for:
- interactive analytical and statistical reports;
- official reports whose issued content must remain verifiable;
- raw or structured data exports.

A report is a controlled view of authorized business data. Reporting does not create a new source of truth and must not bypass the access rules of the underlying records.

This contract does not prescribe database tables, a reporting engine, a file-generation library, or a final technology stack.

## 2. Core concepts

| Concept | Meaning |
|---|---|
| Report Definition | A versioned specification of a report, its dataset, fields, filters, calculations and output options. |
| Report Run | One requested execution of a report definition with validated parameters and an evaluated access context. |
| Snapshot | A fixed representation of the data used by an execution or official issue. |
| Dataset | A named, governed set of business data exposed to reporting. |
| Filter / Parameter | A validated input that narrows or configures a report. |
| Template | A versioned presentation layout for a human-readable output. |
| Export Job | An asynchronous or synchronous task that produces a downloadable artifact. |
| Schedule | An optional policy-controlled instruction to execute a report periodically. |

A report run, its snapshot and its export artifact are distinct resources. Creating a new export must not silently alter a previously completed run.

## 3. Report categories

### 3.1 Analytical and statistical reports

- May query current authorized data at execution time.
- Must show the generation time, applied filters and relevant data-time semantics.
- May be refreshed; a later run is a new execution and does not overwrite prior run history.
- Interactive results may support pagination, filtering, grouping and sorting within server-enforced limits.

### 3.2 Official reports

Official reports are issued records, not merely formatted query results.

An official issue must preserve or reference enough immutable information to establish:
- the exact report definition and version;
- the exact template and version;
- the data snapshot or an equivalent reproducible, immutable source version;
- the issuer identity and applicable authority context;
- issue time, report identifier/number and relevant parameters;
- verification metadata needed to detect alteration.

An official report must distinguish draft/preliminary output from a final issued document. Correcting an issued report creates a new issue or revision linked to the prior one; it must not overwrite the original artifact or its audit history. Revocation, where allowed, is an explicit recorded action and does not erase the issued report.

### 3.3 Raw data exports

Raw exports provide authorized structured data rather than an official document. They remain subject to dataset permissions, field-level restrictions, scope, export limits and audit rules. An export must not expose internal fields merely because they exist in the source model.

## 4. Report definitions and versioning

A definition may specify:
- stable identifier, name, description and category;
- dataset and permitted fields;
- allowed filters and parameter schemas;
- aggregations, calculations, grouping and sorting options;
- default values and output formats;
- template references and versions;
- sensitivity classification, owner and required permissions;
- execution and export limits.

Published definition versions are immutable. Any change to a published definition creates a new version. A run always references the exact version it executed.

Definitions must use governed datasets and approved query capabilities. Clients cannot submit arbitrary SQL, expressions, table names or unrestricted field selections.

## 5. Execution lifecycle

Before execution, the API must:
1. resolve the requested definition and version;
2. validate parameters, filters, fields and output options;
3. authenticate the requester and evaluate the required permissions;
4. apply organizational scope and field-level restrictions to the underlying data;
5. enforce limits, quotas and execution policy.

A run records at minimum its identifier, definition version, requester, request time, effective scope context, validated parameters, data-time semantics, status and completion metadata.

Recommended run states:

- `QUEUED`
- `RUNNING`
- `COMPLETED`
- `FAILED`
- `CANCELLED`

A completed run is immutable as an execution record. A failed or cancelled run remains traceable. Error details exposed to clients must not disclose SQL, infrastructure secrets or unauthorized data.

For reports that require consistent results, the execution must use a consistent snapshot or equivalent isolation semantics. The API must identify when a report reflects live/current data rather than a fixed snapshot.

## 6. Authorization and data protection

- Permission to open a report does not grant broader access to its source records.
- Every dataset query, aggregate, filter, drill-down and export must preserve the caller's effective organizational scope.
- Field-level permissions must be applied before values are returned or exported. Sensitive fields must not leak through aggregates, sorting, filters, error messages or metadata.
- Report-definition management, execution, export, official issuance, download and revocation may require separate permissions.
- Background execution must use an explicit service identity and a defined, bounded authority context. It must not inherit an administrator's unrestricted access implicitly.
- Access must be reevaluated when a user requests a new execution or download. Previously generated artifacts remain protected by their own authorization and retention policy.
- Download links must be short-lived and must not act as permanent bearer credentials. Download access must be authenticated or otherwise securely authorized.

## 7. Export behavior

Supported formats may include CSV, XLSX and PDF, subject to server configuration and the report's category. The API must not promise a format that is unavailable for the selected definition.

Export behavior must define:
- encoding, locale, timezone and date/number formatting;
- column labels, ordering and treatment of null values;
- maximum rows, file size and execution duration;
- whether the export is generated synchronously or as a background job;
- artifact retention and download expiry.

CSV output must neutralize spreadsheet formula injection for untrusted values. File names and content types must be generated and validated by the server. Export generation must not allow path selection or arbitrary file access.

Large exports should run asynchronously. A client can inspect job status and retrieve the artifact only after successful completion and authorization. Retries must not create duplicate official issues or uncontrolled duplicate export jobs; idempotency should be supported for eligible creation requests.

## 8. Official issuance and verification

An official issue should include, as applicable:
- unique issue identifier and human-readable document number;
- report definition and template versions;
- issuer and authority context;
- issue timestamp and relevant reporting period;
- snapshot reference or immutable data provenance;
- integrity/verification metadata;
- revision, replacement or revocation relationship.

The system must preserve the exact issued artifact and its provenance according to retention policy. Re-rendering an old report with a newer template is not equivalent to the original issue.

The detailed legal meaning, numbering policy, digital signature requirements and retention periods may be configured by the owning business domain or applicable policy. They are not assumed by this generic contract.

## 9. Scheduling

Scheduling is optional and must be enabled per report definition and policy.

A schedule must define its owner, report-definition version policy, parameters, frequency, timezone, next execution, delivery policy and active status. Each scheduled run must execute under an explicit service identity and bounded scope.

Recipients and delivery channels must use the Notifications contract (v1.5); scheduling must not introduce a separate notification mechanism. Permission changes, disabled accounts and changed organizational scope must be considered before each run and delivery. A schedule must be pausable and auditable.

## 10. Audit requirements

The system must record security-relevant events, including:
- report definition creation, modification, publication and retirement;
- sensitive report execution;
- export creation, completion, failure and download;
- official report issuance, revision and revocation;
- schedule creation, modification, pause and deletion;
- denied access to protected report data or artifacts where required by policy.

Audit events must follow the Audit contract (v1.3), include request/correlation identifiers where available, and avoid storing secrets or unnecessary copies of report contents.

## 11. Proposed API resource map

These are logical resource names; exact HTTP methods and schemas may be refined in the endpoint specification.

| Resource | Purpose |
|---|---|
| `/report-definitions` | Discover and manage authorized report definitions and versions. |
| `/reports/{report_id}/run` | Request a report execution. |
| `/report-runs/{run_id}` | Inspect run status and metadata. |
| `/report-runs/{run_id}/export` | Request an export for an eligible run. |
| `/report-exports/{export_id}` | Inspect export status and obtain an authorized download. |
| `/official-reports` | Search and manage official issues, subject to permissions. |
| `/report-schedules` | Manage optional scheduled executions. |

The API must not expose an artifact's storage path or an unrestricted storage URL.

## 12. Errors and operational controls

Implementations should return stable machine-readable error codes for at least:
- unknown or unavailable report definition/version;
- invalid or unsupported parameter/filter/field;
- insufficient permission or out-of-scope data;
- export format not supported;
- execution/export limit exceeded;
- run or export not found, not ready or expired;
- official issue cannot be revised/revoked under current policy;
- idempotency conflict.

Use the common response and Problem Details rules in API Design Contract v0.6. Apply rate limits, concurrency limits, timeouts, quotas and cancellation controls. Operational failures must not produce a partially issued official report.

## 13. Acceptance criteria

1. A user cannot obtain records outside their effective organizational scope through a report, aggregate, filter or export.
2. Field-level restrictions apply consistently to interactive results and every export format.
3. Every run references an immutable report-definition version and records its validated parameters.
4. A report that uses live data clearly identifies its generation time and data-time semantics.
5. A report requiring reproducibility uses a fixed snapshot or equivalent immutable provenance.
6. Re-running a report creates a new run and does not rewrite a previous completed run.
7. A published definition or template is not modified in place; changes create a new version.
8. An official issue preserves its artifact, issuer, timestamp, definition/template versions and data provenance.
9. Correcting or revoking an official issue creates a traceable event and does not erase the original issue.
10. Unauthorized users cannot download an artifact by guessing its identifier or reusing an expired link.
11. CSV exports neutralize formula-injection risks from untrusted cell values.
12. Large exports can be processed asynchronously and expose reliable status transitions.
13. Scheduled runs use an explicit service identity and bounded scope, with permissions reevaluated at execution time.
14. Sensitive executions, exports, downloads and official issuance actions produce the required audit events.
15. PHP and Rust implementations of the same contract produce equivalent authorization outcomes, run semantics and externally observable results.

## 14. Current behavior and target

The current API contains primarily statistical/reporting capabilities. The available analysis does not establish a complete, general-purpose official-report lifecycle with immutable definition/template versions, preserved data snapshots, issuance and verification. Existing report endpoints must be individually verified before claiming full behavioral compatibility.

The target is a shared reporting contract that can support both existing statistical needs and future official outputs without coupling the contract to a specific implementation or business module.

## 15. Deferred decisions

The following are intentionally deferred:
- physical data model and storage strategy for snapshots and artifacts;
- final report engine and rendering libraries;
- exact export formats supported by each report;
- legal numbering, signature and retention policies;
- schedule frequency limits and delivery policies;
- final endpoint methods, request/response schemas and pagination details;
- detailed datasets and report definitions owned by individual modules.

## 16. Next step

Proceed with the shared integration contract (INT): external service registration, credentials, inbound/outbound requests, webhook delivery, retries, idempotency, failure handling and audit. Module-specific datasets and report definitions should be specified separately when their domain contracts are developed.
