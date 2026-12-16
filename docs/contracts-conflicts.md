# Contracts conflicts and gaps (#2258)

Recorded from the fixed decisions in issue #2258 only; no new architecture or business decision is made here. This issue changes no code or behavior; any code fix needs a separate issue.

| Item | Status | Note |
|---|---|---|
| Current implementation is Laravel + Livewire, modular monolith | نیازمند تطبیق با کد | Contracts describing another stack do not describe today's implementation. |
| Rust rewrite / independent backend / microservices | هدف معماری آینده | Future target only; not the current implementation, no migration in #2258. |
| Flutter / mobile app contracts | هدف معماری آینده | No Flutter app exists today; mobile/API contracts are kept as future documentation. |
| Independent map/GIS service | هدف معماری آینده | Out of scope for #2258. |
| Contracts docs as current truth | نیازمند تطبیق با کد | Each document needs reconciliation with the code (see docs/contracts-traceability.md); nothing is automatically current truth. |
| Code or behavior changes implied by contracts | نیازمند تصمیم | Not done in #2258; propose separate issues, do not change behavior here. |
