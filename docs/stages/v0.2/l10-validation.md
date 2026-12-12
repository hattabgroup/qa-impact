# Stage L10: Validation on public apps

**Status:** Not started  
[← L9](l09-github-actions.md) · [Plan overview](README.md) · [L11 →](l11-docs-release.md)

**Objective.** Measure the Laravel adapter on real public apps before 0.2.0, with the same protocol as the v0.1 validation ([Stage 9](../stage-09-validation.md)).

**Dependencies.** L3–L6, L9. Estimate: 8–12 days.

**Corpus.** Pinned in [eval/laravel/corpus.yml](../../../eval/laravel/corpus.yml): laravel.io (Livewire), BookStack (large, classic structure), Koel (API, jobs, events), pingcrm (Inertia) and filamentphp/demo (Filament). Only manifests, route lists and labels are stored, never the apps' code.

| ID | Task |
|---|---|
| L10.1 | Route recall: `laravel:routes --compare` against each app's baseline. |
| L10.2 | About 15 public pull requests across the categories (routes, middleware, container, events, jobs, views, Livewire, Inertia), labelled before the tool runs. A second labeller is recruited through GitHub Discussions. |
| L10.3 | Cold and warm runs, timed; two runs compared for determinism. |
| L10.4 | Negative check: with the `view_*` edges disabled, the Blade pull requests must fail. |

**Gates for 0.2.0.**

| Measure | Gate |
|---|---|
| Route recall | ≥ 0.95, every miss explained |
| Entry point recall | ≥ 0.80 |
| Silent misses | 0 (hard gate) |
| Warm run | ≤ 2 min |
| Cold run | ≤ 10 min |
| Determinism | Identical output twice |
| Magento parity | Green |

**Done when.** Every gate passes, and the results are recorded here.
