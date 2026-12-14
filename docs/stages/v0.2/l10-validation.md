# Stage L10: Validation on public apps

**Status:** In progress (L10.1 done for 4 of the 5 apps; koel is not cloned yet)  
[← L9](l09-github-actions.md) · [Plan overview](README.md) · [L11 →](l11-docs-release.md)

**Objective.** Measure the Laravel adapter on real public apps before 0.2.0, with the same protocol as the v0.1 validation ([Stage 9](../stage-09-validation.md)).

**Dependencies.** L3–L6, L9. Estimate: 8–12 days.

**Corpus.** Pinned in [eval/laravel/corpus.yml](../../../eval/laravel/corpus.yml): laravel.io (Livewire), BookStack (large, classic structure), Koel (API, jobs, events), pingcrm (Inertia) and filamentphp/demo (Filament). Only manifests, route lists and labels are stored, never the apps' code.

| ID | Task |
|---|---|
| L10.1 | **Done for 4 of 5 apps.** Route recall: `laravel:routes --compare` against each app's baseline. The comparison now also reports **project recall**, the measure for the gate. It leaves out the routes packages register (not read: `package_routes_not_read`, or `route_macro` for a package's macro in the app's route files). It counts a route as found when its action is a page a Filament panel serves, because Filament registers those routes and the tool has an entry point for the page instead (`ep:filament:<panel>:<class>`, L7.2). Such a miss is listed with its panel ("a page of the admin Filament panel"); the JSON has `project_recall`, `project_routes`, `filament_entry_points` and, per miss, `filament_panel`. Results are below. Tests: `LaravelCommandsTest`. |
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

## Results

### L10.1 Route recall (2026-12-14)

`laravel:routes --compare` on each app's pinned commit (cache built fresh), against its baseline in [eval/laravel/baselines](../../../eval/laravel/baselines/):

| App | Baseline | Packages' routes | Project's routes | Found as routes | As Filament entry points | Missed | Project recall | Recall over all routes |
|---|---|---|---|---|---|---|---|---|
| BookStack | 350 | 0 | 350 | 350 | 0 | 0 | 1.000 | 1.000 |
| laravel.io | 115 | 38 | 77 | 73 | 4 | 0 | 1.000 | 0.635 |
| pingcrm | 32 | 4 | 28 | 28 | 0 | 0 | 1.000 | 0.875 |
| filament-demo | 82 | 27 | 55 | 4 | 51 | 0 | 1.000 | 0.049 |
| koel | 275 | | | | | | not run | |

No route was read that the baselines lack, and no route had an unreadable URI. Every route left out as a package's is explained:
- **By a `package_routes_not_read` issue for its package:** debugbar, Ignition, Sanctum, Livewire, Flux, Filament's own pages and controllers (login, logout, the default dashboard, tenancy redirects, import and export downloads), Spatie login link, Resend, and laravel/boost.
- **By `route_macro`:** laravel.io's `Route::feeds()` (spatie/laravel-feed) in routes/web.php registers `articles/feed` and `forum/feed`.
- **By the framework itself:** laravel.io's `storage/{path}` (GET and PUT). Laravel 12+ registers them for a local disk with `serve` on; laravel.io has no config/filesystems.php, so the framework's default local disk applies. The closures are in vendor/laravel/framework, and no code in the repository reaches them.

Middleware differences on the matched routes: BookStack's 52, from the 10 controllers whose middleware is computed (`Permission::X->middleware()`); each has a `route_middleware_dynamic` issue. The other apps have none.

filament-demo's 51 pages: 44 resource pages, the 3 dashboards of the admin panel, its own `Login` page (on both panels), and the tenant panel's `Settings` and `RegisterTeam`. laravel.io's 4 are the list pages of its 4 resources.
