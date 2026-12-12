# Stage L0: Decisions and baselines

**Status:** Done (2026-12-12)  
[Plan overview](README.md) · [L1 →](l01-adapter-api.md)

**Objective.** Record the decisions v0.2 rests on, pin the public Laravel apps used for validation, and capture their route lists, before any code changes.

**Dependencies.** None. Estimate: 2–3 days.

| ID | Task |
|---|---|
| L0.1 | This plan: the [v0.2 index](README.md) and one document per stage. `main` moves to `0.2.0-dev`. |
| L0.2 | Decisions D15–D23 in [Open decisions](../open-decisions.md); ADRs 0002–0005 in [docs/adr](../../adr/). |
| L0.3 | The corpus: [eval/laravel/corpus.yml](../../../eval/laravel/corpus.yml) pins laravel.io, BookStack, Koel, pingcrm and filamentphp/demo by commit, with their licences (MIT) and Laravel versions. Only manifests and route lists are stored, never the apps' code. |
| L0.4 | Route baselines: `php artisan route:list --json` for each app, captured in a throwaway Docker sandbox (SQLite, array cache and session, sync queue, no services), in `eval/laravel/baselines/`. They are the reference for L3's route recall. |
| L0.5 | A check of the current Laravel, Livewire, Filament and Inertia versions against their official docs (see **Versions checked** below). |

**Changes since the plan was first written (at 0.1.0).** 0.1.1–0.1.4 shipped before v0.2 started, and change these points of the plan:
1. **The parity baseline is `v0.1.4`.** 0.1.2 changed the index and the reports (front-end tracing) and 0.1.3 added vendor package diffs, so goldens from `v0.1.0` would no longer match.
2. **More code reads the hard-coded kind labels.** Besides the Markdown renderer and the scenario selectors, `src/Report/Labels.php` is used by the test cases (`src/TestCases/Renderer.php`, `ReportDigest`) and the dashboard. L1.2 moves all of them to the kind registry.
3. **`untraced_view_file` already exists** (0.1.2). L1.8 keeps it for view files the tool can't trace (Blade, Inertia pages, scripts), and adds `untraced_file` only for other files (configuration, migrations, `lang/`).
4. **The test case prompt names Magento.** `resources/prompts/test-cases.md` and `ReportDigest` take the framework from the report in L3.
5. **A maintenance branch.** `0.1.x` carries Magento fixes for 0.1 users while `main` is `0.2.0-dev`.

**Versions checked (2026-12-12, official docs and release pages).**

| Project | Current | What the plan relies on |
|---|---|---|
| Laravel | 13 (released 2026-03-17; PHP 8.3–8.6; security fixes until 2028-03-17). 12 gets security fixes only until 2027-02-24. 11 and 10 are end of life. No 14 is announced; majors ship around Q1. | The 11+ structure: `bootstrap/app.php` with `withRouting`, `withMiddleware`, `withEvents`, `withSchedule`; no app Kernels; the schedule usually in `routes/console.php`. Laravel 13 added the controller attributes `Illuminate\Routing\Attributes\Controllers\{Middleware, Authorize}`. The container attributes `Illuminate\Container\Attributes\{Bind, Singleton, Scoped}` already exist in 12; `BindWhen` is new in 13. |
| Livewire | 4 (3.x still patched) | `make:livewire` makes single-file components (`⚡name.blade.php`; the ⚡ prefix can be turned off). Multi-file and class-based components (`app/Livewire` with `resources/views/livewire`) are supported. Full pages use `Route::livewire()`; `pages::` points to `resources/views/pages/`. |
| Filament | 5 (3.x and 4.x still patched) | Resources in `app/Filament/Resources/<Plural>/{<Name>Resource.php, Pages/, Schemas/, Tables/}`. Panels in `app/Providers/Filament/<Name>PanelProvider.php`, `panel(Panel $panel)`, with `discoverResources`, `discoverPages` and `discoverWidgets` (`in:` and `for:`). |
| Inertia | 3 (inertia-laravel) | `Inertia::render('User/Show')` and `Route::inertia()`. The Vite resolver looks in `./pages` and `./Pages` (docs use `resources/js/Pages`); `createInertiaApp({ pages })` can change it. The docs moved to laravel.com/inertia. |

Because older lines are still patched, lock files on Laravel 12, Livewire 3 and Filament 3/4 stay common, and the adapter reads both.

**Done when.**
- The decisions and ADRs are merged.
- Every corpus app is pinned, and each has a route baseline or a recorded reason why not.
