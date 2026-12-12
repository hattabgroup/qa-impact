# Stage L8: Example, fixtures and repro

**Status:** Not started  
[← L7](l07-filament.md) · [Plan overview](README.md) · [L9 →](l09-github-actions.md)

**Objective.** A small Laravel example anyone can rebuild and run, and fixtures that cover each Laravel capability. Runs alongside L3–L7.

**Dependencies.** L3. Estimate: 4–6 days.

| ID | Task |
|---|---|
| L8.1 | `examples/laravel-shop/build.sh` builds deterministic `v1` and `v2` commits, with `expected/` and a `qa/catalog.yml`: a bound calculator used by a route with a FormRequest, a closure route, an event with a queued listener, a job, a scheduled command, a Blade layout and component, a Livewire single-file component, and an Inertia page. `tests/Integration/Examples/LaravelShopExampleTest.php` mirrors `AcmeShopExampleTest`. |
| L8.2 | `tests/Support/LaravelSkeleton.php` builds a `modern` (11+) and a `classic` (≤10) skeleton. Per-capability fixtures go in `tests/Fixtures/laravel/<capability>/`. All of it is written for these tests; no code is copied from public apps. |
| L8.3 | `repro:init --framework=laravel`. |

**Done when.** `LaravelShopExampleTest` matches `expected/` on every PHP version, and each capability of L3–L7 has a fixture on both skeletons.
