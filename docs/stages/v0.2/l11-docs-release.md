# Stage L11: Docs and release

**Status:** In progress (L11.1 and L11.2 done)  
[← L10](l10-validation.md) · [Plan overview](README.md)

**Objective.** Document the stable adapter contract and the Laravel support, and release 0.2.0.

**Dependencies.** L1–L10. Estimate: 3–5 days.

| ID | Task |
|---|---|
| L11.1 | **Done.** `docs/adapter-api.md`: the stable contract ([ADR 0002](../../adr/0002-adapter-api-v1.md)). [docs/adapter-api.md](../../adapter-api.md) is written for contributors adding a framework adapter. It covers the ground rules (static, nothing dropped silently, deterministic, other adapters unchanged), how an adapter takes part, `FrameworkAdapter`, the descriptor (entry point kinds, selector syntaxes, edge kinds and what the tracer does with each role), `AdapterFiles`, extractors and PHP-layer features, `derive()` with `SnapshotView` and `DerivedFacts`, issues and hints, versions and the cache, and the steps to add an adapter, with `FakeAdapter::reference()` as the example. CONTRIBUTING.md and ADR 0002 link to it, and the ADR notes that the file rules moved to `AdapterFiles`. |
| L11.2 | **Done.** A Laravel section in the [support matrix](../../support-matrix.md), with **Resolved**, **Partial**, **Detected** and **Not supported** per feature (Filament: **Detected**, L7); `docs/laravel.md`; Laravel selectors in `docs/scenarios.md`; README and `docs/install.md`.<br><br>The support matrix now has "Target Laravel versions" (13 and 12 validated, 11 validated on pingcrm, 10 and older best effort) and "Laravel adapter (v0.2)", with 26 features, each with its status and how it is reported. The shared impact analysis and scenario rows name Laravel's configuration changes, views and selectors. [docs/laravel.md](../../laravel.md) is written for Laravel teams: trying it, the entry point kinds and what reaches them, the hint notes, partial reports, a scenario catalog (checked with `scenarios:validate`), the `laravel:*` commands and the main limits. `docs/scenarios.md` lists the `route`, `route_group`, `livewire`, `filament`, `command`, `job` and `schedule` selectors. README and `docs/install.md` cover Laravel and the laravel-shop example.<br><br>Writing the matrix found a gap the validation corpus didn't cover. Laravel calls some methods itself on objects the app hands it: an API resource's `toArray()`, a validation rule's `validate()`, a custom cast's `get()`/`set()`. A change inside one reaches no entry point, and the report is `complete` with no warning. This was checked on a repository from `repro:init --framework=laravel`. The matrix lists it as **Not supported**, and it should be fixed or at least reported before 0.2.0. |
| L11.3 | The CHANGELOG lists every change: `adapters: auto`, the new commands, result schema 1.2, the action, GitHub merge attribution. |
| L11.4 | `0.2.0-beta.1` after L1–L6, L8 and L9. |
| L11.5 | `0.2.0` after the L10 gates, one outside Laravel project running the action, and two weeks with no blocking issue. Adapter API v1 is then declared stable. |

**Done when.** `0.2.0` is tagged, the image is published, and the docs describe what each Laravel feature supports.
