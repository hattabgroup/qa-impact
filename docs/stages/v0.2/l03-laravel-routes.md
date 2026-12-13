# Stage L3: Laravel core, detection and routes

**Status:** In progress (L3.1 done)  
[← L2](l02-php-layer.md) · [Plan overview](README.md) · [L4 →](l04-console.md)

**Objective.** The Laravel adapter exists, is detected, and turns routes into entry points: each route reaches its action and its middleware, so a change in either lists the route.

**Dependencies.** L1, L2. Estimate: 11–15 days.

| ID | Task |
|---|---|
| L3.1 | **Done.** `src/Adapter/Laravel/`: `LaravelAdapter` (id `laravel`; detected when the root `composer.json` requires `laravel/framework`; not in `AdapterRegistry` until L3.4, when it has entry points), `LaravelDescriptor` (entry point kinds `route` and `route_group`, component noun `package`, `PhpAnalysisFeatures` closures + container, so the extractor id is `php@3+closures+container`), `LaravelFiles` (indexes `.json`/`.lock`; excludes `storage/`, `bootstrap/cache/`, `node_modules/`, built assets and vendor tests; `.blade.php` is not PHP), `LaravelVersion` (the `laravel/framework` version from `composer.lock`, else the highest major of the constraint; support per D22: 12–13 full, 11 works, ≤10 best effort) and `Extractor/ComposerExtractor` (`laravel-composer@1`: package, require and autoload facts from the root `composer.json` and `composer.lock`). A component pattern is used between `/` delimiters, so Laravel's writes `\/`. Tests: `LaravelAdapterTest` on the `LaravelSkeleton` modern (12) and classic (10) skeletons in `tests/Support/`. |
| L3.2 | Extractors: `ComposerExtractor`; `LaravelPhpExtractor` with visitors for routes, `bootstrap/app.php` (`withRouting`, `withMiddleware`, `withEvents`, `withSchedule`), the Kernels and providers of the ≤10 structure, and class facts. |
| L3.3 | `RouteDerivation` and `MiddlewareResolver`, with the framework's default middleware groups per major in `Data/FrameworkDefaults.php`. Covers groups, prefixes, names, middleware, domains, `controller()`, `resource`/`apiResource`/`singleton`, `view`, `redirect`, `fallback`, `require`d route files, `[C::class, 'm']`, invokable classes, `'C@m'`, closures, and the controller attributes `#[Middleware]` and `#[Authorize]`. FormRequest `rules`/`authorize` and route-model binding become edges. |
| L3.4 | Entry points: `route` (`ep:route:<METHOD>:<uri>`; targets the action and each route middleware's `handle()`; the definition goes in `via`, so a middleware-only change makes the route `changed`) and `route_group` (`ep:route_group:global\|web\|api`, D18). |
| L3.5 | Issues: `route_uri_dynamic`, `route_macro`, `route_action_unresolved`, `route_file_not_loaded`, `package_routes_not_read`. |
| L3.6 | `laravel:routes [--compare=<route-list.json>]`, which compares with a `route:list --json` baseline (D19). |
| L3.7 | The test case prompt and `ReportDigest` take the framework from the report instead of assuming Magento. |

**Tests.** Per-construct fixtures under `tests/Fixtures/laravel/routes/`, on both skeletons (L8); a middleware-only change; a closure route; the issues above; `laravel:routes --compare` on a small baseline.

**Done when.** Static route recall is at least 0.95 against `route:list` on laravel.io and BookStack ([eval/laravel](../../../eval/laravel/)), every miss is explained by an issue, and a middleware-only change reports its routes as `changed`.
