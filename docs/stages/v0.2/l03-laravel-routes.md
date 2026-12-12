# Stage L3: Laravel core, detection and routes

**Status:** Not started  
[← L2](l02-php-layer.md) · [Plan overview](README.md) · [L4 →](l04-console.md)

**Objective.** The Laravel adapter exists, is detected, and turns routes into entry points: each route reaches its action and its middleware, so a change in either lists the route.

**Dependencies.** L1, L2. Estimate: 11–15 days.

| ID | Task |
|---|---|
| L3.1 | `src/Adapter/Laravel/`: `LaravelAdapter`, `LaravelDescriptor`, `LaravelFiles`, and `LaravelVersion` from `composer.lock`. Supported versions per D22. |
| L3.2 | Extractors: `ComposerExtractor`; `LaravelPhpExtractor` with visitors for routes, `bootstrap/app.php` (`withRouting`, `withMiddleware`, `withEvents`, `withSchedule`), the Kernels and providers of the ≤10 structure, and class facts. |
| L3.3 | `RouteDerivation` and `MiddlewareResolver`, with the framework's default middleware groups per major in `Data/FrameworkDefaults.php`. Covers groups, prefixes, names, middleware, domains, `controller()`, `resource`/`apiResource`/`singleton`, `view`, `redirect`, `fallback`, `require`d route files, `[C::class, 'm']`, invokable classes, `'C@m'`, closures, and the controller attributes `#[Middleware]` and `#[Authorize]`. FormRequest `rules`/`authorize` and route-model binding become edges. |
| L3.4 | Entry points: `route` (`ep:route:<METHOD>:<uri>`; targets the action and each route middleware's `handle()`; the definition goes in `via`, so a middleware-only change makes the route `changed`) and `route_group` (`ep:route_group:global\|web\|api`, D18). |
| L3.5 | Issues: `route_uri_dynamic`, `route_macro`, `route_action_unresolved`, `route_file_not_loaded`, `package_routes_not_read`. |
| L3.6 | `laravel:routes [--compare=<route-list.json>]`, which compares with a `route:list --json` baseline (D19). |
| L3.7 | The test case prompt and `ReportDigest` take the framework from the report instead of assuming Magento. |

**Tests.** Per-construct fixtures under `tests/Fixtures/laravel/routes/`, on both skeletons (L8); a middleware-only change; a closure route; the issues above; `laravel:routes --compare` on a small baseline.

**Done when.** Static route recall is at least 0.95 against `route:list` on laravel.io and BookStack ([eval/laravel](../../../eval/laravel/)), every miss is explained by an issue, and a middleware-only change reports its routes as `changed`.
