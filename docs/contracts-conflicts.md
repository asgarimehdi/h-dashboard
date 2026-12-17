# Contracts conflicts and gaps (#2258)

Recorded from the fixed decisions in issue #2258 only; no new architecture or business decision is made here. This issue changes no code or behavior; any code fix needs a separate issue.

| Item | Status | Note |
|---|---|---|
| Current implementation is Laravel + Livewire, modular monolith | نیازمند تطبیق با کد | Contracts describing another stack do not describe today's implementation. Each imported document carries a placement banner and its status is in `docs/contracts-traceability.md`. |
| Rust rewrite / independent backend / microservices | هدف معماری آینده | Future target only; not the current implementation, no migration in #2258. No Rust code exists in this repository. |
| Flutter / mobile app contracts | هدف معماری آینده | No Flutter app exists today; mobile/API contracts are kept as future documentation. The `flutter-app` token name in the v3.7 audit is historical only. |
| Independent map/GIS service | هدف معماری آینده | Out of scope for #2258. |
| Contracts docs as current truth | نیازمند تطبیق با کد | Each document needs reconciliation with the code (see `docs/contracts-traceability.md`); nothing is automatically current truth. |
| Code or behavior changes implied by contracts | نیازمند تصمیم | Not done in #2258; propose separate issues, do not change behavior here. |
| Executable contract test runner (`tests/runner/run.mjs`) and npm manifest (`tests/package.json`) | نیازمند تصمیم | Removed from this documentation-only import; tracked in #2261 with explicit scope approval required. The design/usage material stays in `docs/contracts/tests/runner/README.md`. |
| Links to `work/contract-fixture-*` branches | منسوخ/جایگزین‌شده | Those branches still exist on upstream as historical branches, but their work is superseded; the Laravel fixture adapter code is merged on `beta` (`app/Support/ContractFixtures/`, `tests/fixtures/adapters/`). Direct links were repointed; narrative branch names remain as history. |
| Overlap between `docs/contracts-inventory.md` (manifest) and `docs/contracts-traceability.md` (matrix) | معتبر برای نسخه فعلی | Inventory lists imported source files; traceability holds source→destination→status→notes. Conflicts live here. |
