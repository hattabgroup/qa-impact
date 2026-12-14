# Stage L10: Validation on public apps

**Status:** Done (2026-12-14). Every 0.2.0 gate passes: project route recall 1.000 on all five apps; entry point recall 0.880 with 0 silent misses; slowest cold run 67 s, warm 4 s; output identical twice; Magento parity green. The negative check holds. Labels from a second labeller, when they come, are scored the same way.  
[← L9](l09-github-actions.md) · [Plan overview](README.md) · [L11 →](l11-docs-release.md)

**Objective.** Measure the Laravel adapter on real public apps before 0.2.0, with the same protocol as the v0.1 validation ([Stage 9](../stage-09-validation.md)).

**Dependencies.** L3–L6, L9. Estimate: 8–12 days.

**Corpus.** Pinned in [eval/laravel/corpus.yml](../../../eval/laravel/corpus.yml): laravel.io (Livewire), BookStack (large, classic structure), Koel (API, jobs, events), pingcrm (Inertia) and filamentphp/demo (Filament). Only manifests, route lists and labels are stored, never the apps' code.

| ID | Task |
|---|---|
| L10.1 | **Done.** Route recall: `laravel:routes --compare` against each app's baseline. For koel, the route reader now loads files a computed path matches (`routes/*.base.php`), reads routes registered in a `foreach` over a literal array, and ignores `web`, `api`, `pages` and `health` when `withRouting()` has `using`, as Laravel does (see the results). The comparison now also reports **project recall**, the measure for the gate. It leaves out the routes packages register (not read: `package_routes_not_read`, or `route_macro` for a package's macro in the app's route files). It counts a route as found when its action is a page a Filament panel serves, because Filament registers those routes and the tool has an entry point for the page instead (`ep:filament:<panel>:<class>`, L7.2). Such a miss is listed with its panel ("a page of the admin Filament panel"); the JSON has `project_recall`, `project_routes`, `filament_entry_points` and, per miss, `filament_panel`. Results are below. Tests: `LaravelCommandsTest`, `RouteDerivationTest` (a glob loader and a named file, `using` without `then`, loops, path patterns), `LaravelRouteIssuesTest` (`route_file_inferred`, inferred entry points). |
| L10.2 | **Done.** About 15 public pull requests across the categories (routes, middleware, container, events, jobs, views, Livewire, Inertia), labelled before the tool runs. A second labeller is recruited through GitHub Discussions. [eval/laravel/prs.yml](../../../eval/laravel/prs.yml) has 16, chosen by a fixed rule: for each category, the most recent merged pull request before the pinned commit that matches it, changes app code and at most 20 files, from two apps where the history allows. The apps are koel (7), laravel.io (4), BookStack (3) and pingcrm (2, its Inertia pull requests, on Laravel 8). filament-demo has none that changes app code. The 158 expected entry points (2 to 20 per pull request) follow [eval/laravel/LABELLING.md](../../../eval/laravel/LABELLING.md). Agents labelled them reading only the apps' code, with no access to QA Impact's code or output, and every id was checked against the apps' route files and classes. The labels were committed on their own, before the run. [eval/laravel/score.php](../../../eval/laravel/score.php) runs `analyze` on each pull request and scores it; [eval/laravel/misses.yml](../../../eval/laravel/misses.yml) classifies every miss. Results are below: recall 0.848 (0.894 without the 8 labelling errors), and 8 silent misses with 6 causes, to fix before 0.2.0. The first fixes (scopes applied by name, model properties, configuration outside config/) bring recall to 0.861 and leave 4 silent misses. The second part (requests a page sends, callables in configuration, shared rate limiters) brings recall to 0.880 and leaves none. |
| L10.3 | **Done.** Cold and warm runs, timed; two runs compared for determinism. [eval/laravel/timing.php](../../../eval/laravel/timing.php) runs each of the 16 labelled pull requests twice. The cold run has an empty cache. The warm run has the base already indexed, as a CI warm job leaves it. The script checks that the two reports are byte-identical. With vendor installed in the clones, every gate passes by a wide margin (results below). |
| L10.4 | **Done.** Negative check: with the `view_*` edges disabled, the Blade pull requests must fail. [eval/laravel/negative.php](../../../eval/laravel/negative.php) builds a copy of the tool whose trace does not follow the view edges and scores the 4 pull requests that change Blade templates with both builds. `score.php` now exits 1 when a gate fails, so the broken build fails the score (results below). |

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
| koel | 275 | 18 | 257 | 257 | 0 | 0 | 1.000 | 0.935 |

No route was read that the baselines lack, and no route had an unreadable URI. Every route left out as a package's is explained:
- **By a `package_routes_not_read` issue for its package:** debugbar, Ignition, Sanctum, Livewire, Flux, Filament's own pages and controllers (login, logout, the default dashboard, tenancy redirects, import and export downloads), Spatie login link, Resend, laravel/boost, and log-viewer.
- **By `route_macro`:** laravel.io's `Route::feeds()` (spatie/laravel-feed) in routes/web.php registers `articles/feed` and `forum/feed`.
- **By the framework itself.** No code in the repository reaches these routes; their code is in vendor/laravel/framework.
  - laravel.io's `storage/{path}` (GET and PUT). Laravel 12+ registers them for a local disk with `serve` on. laravel.io has no config/filesystems.php, so the framework's default local disk applies.
  - koel's `broadcasting/auth`. `withRouting(channels: …)` enables broadcasting, which registers it.

Middleware differences on the matched routes:
- BookStack has 52, from the 10 controllers whose middleware is computed (`Permission::X->middleware()`); each has a `route_middleware_dynamic` issue.
- koel has 9 (below).
- The other apps have none.

**koel.** The first run found 0 of its 257 routes. The fix added two things to the route reader and corrected one bug:
- **Route files loaded through a helper.** `withRouting(using: …)` calls `RouteServiceProvider::loadVersionAwareRoutes('web')` and `('api')`, and that static method loads `base_path(sprintf('routes/%s.base.php', $type))`, a computed path. A computed path that has a literal shape is now read as a glob over the file name, here `routes/*.base.php` (`Values::pathPattern()`, recorded as `path_pattern`). Every file of the snapshot that matches is loaded, except a file another loader names. Those routes are flagged `file_inferred`, their entry points are inferred, and the issue `route_file_inferred` says which files the glob matched. This recovers 206 routes. The helper's second computed path (`routes/<type>.<api version>.php`, from a request header) is a plain variable, so it keeps its `route_file_not_loaded` issue; it names files koel doesn't have, so it loses nothing.
- **Routes registered in a loop.** routes/subsonic.php registers its 51 `rest/…` routes in `foreach ($endpoints as $endpoint => $controller)` over a literal array, with the URI `"{$endpoint}{format?}"`. A route call in a `foreach` over a literal array, or over a variable last assigned one, is now read once per entry, with the loop's key and value put in its arguments. Interpolated strings whose parts are all literal are read as strings. A loop around a group isn't unrolled, and a call gives at most 1000 copies.
- **The reader read too much of `withRouting(using: …)`.** It also read `web`, `api`, `pages` and `health` when `using` was given. Laravel 11.x–13.x ignores them when `using` is given without `then`, so koel has no `up` route; the reader now matches that.

koel's differences are explained:
- 9 `rest/…` routes lack only their feature middleware (`radio.enabled`, `podcasts.enabled`), which comes from `Arr::wrap($featureMiddleware[$endpoint] ?? [])`. The route has a `route_middleware_dynamic` issue.
- The `/` route's action is a closure held in a variable (`route_action_unresolved`).
- The 18 routes left out: log-viewer, boost and Sanctum have `package_routes_not_read` issues. `broadcasting/auth` is the framework's `BroadcastController`, registered because `withRouting(channels: …)` enables broadcasting.

filament-demo's 51 pages: 44 resource pages, the 3 dashboards of the admin panel, its own `Login` page (on both panels), and the tenant panel's `Settings` and `RegisterTeam`. laravel.io's 4 are the list pages of its 4 resources.

### L10.2 Labelled pull requests (2026-12-14)

`php eval/laravel/score.php --apps=<clones> --out=<dir>` (see [eval/laravel/README.md](../../../eval/laravel/README.md)) on the 16 pull requests of [prs.yml](../../../eval/laravel/prs.yml), with a fresh cache per app:

| Pull request | Category | Found | Recall | Reported | Status |
|---|---|---|---|---|---|
| koel #3031 | routes | 3/4 | 0.750 | 3 | complete |
| BookStack #5860 | routes | 4/6 | 0.667 | 6 | complete |
| koel #3011 | middleware | 20/20 | 1.000 | 179 | partial |
| BookStack #5405 | middleware | 5/5 | 1.000 | 33 | partial |
| koel #3009 | container | 0/2 | 0.000 | 0 | partial |
| koel #2935 | container | 18/20 | 0.900 | 191 | partial |
| koel #3079 | events | 2/5 | 0.400 | 2 | partial |
| BookStack #5400 | events | 14/18 | 0.778 | 92 | partial |
| koel #3076 | jobs | 6/6 | 1.000 | 6 | partial |
| laravel.io #1551 | jobs | 17/19 | 0.895 | 45 | partial |
| koel #3023 | views | 1/4 | 0.250 | 1 | partial |
| laravel.io #1549 | views | 5/6 | 0.833 | 39 | partial |
| laravel.io #1386 | Livewire | 11/12 | 0.917 | 18 | partial |
| laravel.io #1345 | Livewire | 11/12 | 0.917 | 11 | partial |
| pingcrm #162 | Inertia | 2/4 | 0.500 | 2 | complete |
| pingcrm #138 | Inertia | 15/15 | 1.000 | 15 | partial |

**Entry point recall: 134/158 = 0.848**, which passes the 0.80 gate. Without the 8 labelling errors it is 135/151 = 0.894: 7 labels are left out, and one whose id was wrong counts as found under its correct id. "Reported" is the number of entry points in the report. The large counts are middleware and model changes that reach most routes.

The 24 misses, each classified in [misses.yml](../../../eval/laravel/misses.yml):
- **8 labelling errors.**
  - laravel.io's `UpdateProfile` (twice) and `DeleteUser` are synchronous (`dispatchSync`), not queued jobs, so they are not entry points. The routes that run them are reported.
  - `UpdateUserIdenticonStatus` did not change; the Livewire component that newly dispatches it is reported.
  - koel #3009's two download routes run the same code: the pull request removed a facade, a provider and a method that nothing used.
  - BookStack #5400's social login route: the event provider change does not touch its listeners.
  - koel #2935's `/play/…` id has a parameter added after the pull request; the route is reported under its id at the head.
- **8 explained by the report.**
  - Front-end scripts: koel #3079's three page routes, through `untraced_view_file`.
  - Unresolved callers: koel #3023's `/` and fallback routes (`unrouted_controller_method` for `IndexController::__invoke()`), BookStack's SAML route (`service_provider`) and its webhook job (`eloquent_accessor`).
  - Configuration and packages: koel's `broadcasting/auth` (`untraced_file` config/reverb.php, `vendor_not_indexed`).
- **8 silent, from 6 unsupported constructs.** The hard gate requires 0, so each needs a fix, or at least a warning in the report, before 0.2.0:
  1. **A scope applied by name** (BookStack #5860, 2 misses). `Image::query()->scopes(['visible'])` is not read as a call to `visible()`, not even as a possible caller.
  2. **Model properties Eloquent reads** (koel #2935). A change to `Song::$with` reaches nothing, because no code reads the property; Eloquent applies it to every query of the model.
  3. **Configuration outside config/** (BookStack #5400). BookStack's `Application::configPath()` is app/Config, so app/Config/mail.php is neither traced nor reported as an untraced configuration file.
  4. **Requests a front-end page sends** (pingcrm #162, 2 misses). The changed `Users/Create.vue` and `Users/Edit.vue` submit to `route('users.store')` and `route('users.update')`. The report lists the routes that render them, not the routes they post to.
  5. **A package's route that calls app code** (laravel.io #1345). spatie/laravel-feed's `Route::feeds()` serves `/forum/feed` from `config/feed.php`, which names `Thread::getFeedItems()` as a callable. The `route_macro` issue is in the index but not in the report.
  6. **Routes that share runtime state** (koel #3031). `POST /api/me` did not change, but it shares the rate limiter's counters with routes that moved to their own bucket.

One bug, without effect on the score: koel's `/` route had no entry point. Its action is a closure held in a variable, and all its middleware comes from the `web` group, so it had no target. Its issue said "only its middleware is traced", which did not happen.

**Fixes, first part (2026-12-14).** The score after them, with fresh caches: recall 136/158 = **0.861**, 0.907 without labelling errors, **4 silent misses** (causes 4 to 6). Only BookStack #5860's report changed, from 6 to 8 entry points. The other reports list the same entry points; some have more hints.
- **Scopes applied by name (cause 1, fixed).** With the Laravel adapter, the PHP extractor reads `->scopes(['visible', 'ofType' => […]])` and `->scopes('visible')` as a call to each named scope. It also reads `Post::query()` as a query on `Post`, so a scope called on it is `Post`'s. The extractor id is now `php@3+closures+container+scopes` (`PhpAnalysisFeatures::$eloquentScopes`). A scope applied by name on an untyped query is a possible caller. BookStack #5860 is now 6/6.
- **Model properties (cause 2, now noted).** A new hint, `eloquent_property`, applies when a model's `$with`, `$withCount`, `$casts` or `casts()`, `$appends`, `$hidden`, `$visible`, `$fillable`, `$guarded`, `$attributes`, `$table`, `$connection`, `$primaryKey`, `$keyType`, `$incrementing`, `$timestamps`, `$touches`, `$dates`, `$dateFormat` or `$perPage` changes. It says when Eloquent reads the property: "every query of Song eager-loads these relations". A changed property is traced from its class, as before, so the seed now keeps the property (`Seed::$changed`) to note its hint.
- **Configuration outside config/ (cause 3, now noted).** `Extractor/ConfigPathCollector` reads the configuration directory (`laravel_config_path`) from an application class that overrides `configPath()` with the base path and literal segments, or from `->useConfigPath(…)`. The new `config_file` hint marks each PHP file of that directory, and its message names `config('mail.…')`. A file's top-level code (`file_level`) is now traced when an adapter has a hint about the file; it wasn't traced before. BookStack's six changed app/Config files are noted.
- **koel's `/` route (the bug, fixed).** A route whose action is a variable last assigned a closure (`$show = fn () => …; Route::get('/', $show)`) has that closure as its action. A route whose action can't be read and that has no middleware of its own now says it has no entry point.

Tests: `LaravelModelImpactTest` covers a scope applied by name on a typed model, on `Order::query()` and on an untyped query. `LaravelHintImpactTest` covers the property and config file hints, each as an issue and as a note when it changes. `LaravelPhpExtractorTest` covers `configPath()` and `useConfigPath()`, and a closure held in a variable. `LaravelRouteIssuesTest` covers the message. The laravel-shop example's settings hash changed with the extractor id.

**Fixes, second part (2026-12-14).** The score after them, with fresh caches: recall 139/158 = **0.880**, 0.927 without labelling errors, **0 silent misses**. pingcrm #162 and koel #3031 are now 4/4. laravel.io #1345's feed route is still missed but explained: the report notes the configuration callable.
- **Requests a front-end page sends (cause 4, fixed).** `Extractor/PageRequests` reads the routes a page sends a request to that changes something (`laravel_request`): `.post|put|patch|delete(route('name'))` or a literal URL (`axios.post('/users/import')`) in Vue, React and Svelte pages and scripts, `<Link method="delete" :href="route(…)">`, and `<form action="{{ route(…) }}">` in Blade. Each route the page sends a request to targets the page, as inferred. The link is transitive: a change in a layout or shared component reaches the endpoints of the pages that use it.
- **A configuration callable (cause 5, now noted).** `Extractor/ConfigCallableCollector` reads `[Thread::class, 'getFeedItems']` (or `['App\Thread', 'method']`) anywhere in the array a configuration file returns (`laravel_config_callable`). The new `config_callable` hint marks the method: "config('feed.feeds.forum.items') names it: what reads the setting runs it (often a package)". The package's route itself is still not read.
- **Routes that share a rate limiter (cause 6, fixed).** A route's own throttle middleware targets the counters it uses, as Laravel keys them: `rate_limit:throttle` for `throttle:10,1` (per user or IP, without a prefix), `rate_limit:throttle:embeds` for `throttle:60,1,embeds`, and `rate_limit:login` for a named limiter. A new edge kind, `rate_limit`, links the counters to each route and is compared as configuration: a route that joins or leaves a limiter seeds it, which reaches the routes that share it, and `config_changes` lists the move. A throttle from a middleware group (`throttle:api`) is left out, because every route of the group shares it.

Report sizes: seven reports list more entry points, all from the new targets. koel #3031 has 16, up from 3: the routes that shared the moved routes' counters. pingcrm #138 has 27, up from 15: the forms of the pages that use its changed shared components. The laravel.io reports gain the logout, email resend and reply forms of changed layouts (two or three each). No entry point was lost.

Tests: `LaravelInertiaImpactTest` covers a page's `form.put(route(…))`, `axios.post('/…')` and `<Link method="delete">`. `ScriptExtractorTest` and `BladeExtractorTest` cover the request facts. `LaravelRouteImpactTest` covers a route that moves to another rate limiter. `LaravelHintImpactTest` and `LaravelPhpExtractorTest` cover the configuration callable.

### L10.3 Timing and determinism (2026-12-14)

Runs on PHP 8.3 in the `qa-impact-dev` image, on a 12-core machine with 30 GB of memory; the tool is single-threaded. Each clone has its dependencies installed (`composer install --no-scripts`, dev dependencies included) at its pinned commit, so a cold run indexes `vendor/` as a project's first CI run would. [eval/laravel/timing.php](../../../eval/laravel/timing.php):

| Pull request | Cold (s) | Warm (s) | Identical |
|---|---|---|---|
| koel #3031 | 52.5 | 1.2 | yes |
| BookStack #5860 | 7.3 | 0.7 | yes |
| koel #3011 | 54.3 | 1.4 | yes |
| BookStack #5405 | 6.6 | 0.9 | yes |
| koel #3009 | 52.8 | 1.1 | yes |
| koel #2935 | 53.9 | 4.0 | yes |
| koel #3079 | 55.1 | 1.2 | yes |
| BookStack #5400 | 7.4 | 1.2 | yes |
| koel #3076 | 55.9 | 1.8 | yes |
| laravel.io #1551 | 5.0 | 1.1 | yes |
| koel #3023 | 55.3 | 2.3 | yes |
| laravel.io #1549 | 4.8 | 1.0 | yes |
| laravel.io #1386 | 3.9 | 0.9 | yes |
| laravel.io #1345 | 3.9 | 1.0 | yes |
| pingcrm #162 | 0.6 | 0.3 | yes |
| pingcrm #138 | 0.7 | 0.4 | yes |

- **Cold:** median 7.3 s, slowest 55.9 s (gate 10 min).
- **Warm:** median 1.1 s, slowest 4.0 s (gate 2 min). koel #2935, the slowest, reaches 191 entry points.
- **Determinism:** 16 of 16 pairs give byte-identical `qa-impact.json` and `qa-impact.md`, though one run built its index from scratch and the other reused the base's.
- **Memory:** the largest run peaked at 257 MB.

The installed `vendor/` matches each app's lock file at the pinned commit. At a pull request's revisions, every package whose version differs is skipped (`vendor: partial`), and for BookStack and laravel.io that is most of them. Their cold runs above leave out most of the vendor. So each app's last commit (`HEAD~1..HEAD`) was also run cold, where the head's vendor is fully indexed. That is the worst case of a first run:

| App | Files indexed at head | Cold (s) | Rerun on the same cache (s) | Identical |
|---|---|---|---|---|
| koel | 21,339 | 66.5 | 0.8 | yes |
| BookStack | 17,288 | 64.5 | 0.6 | yes |
| laravel.io | 25,068 | 67.4 | 0.8 | yes |
| pingcrm | 8,249 | 17.7 | 0.3 | yes |

**Magento parity: green.** `MagentoParityTest` compares 30 changes to the Magento fixtures with the goldens built from `v0.1.4` (L1.0). The goldens and the acme-shop expected output have not been edited since, and the test passes in `make check-all` on PHP 8.3 to 8.6.

### L10.4 Negative check (2026-12-14)

The check shows the score catches a regression. [eval/laravel/negative.php](../../../eval/laravel/negative.php) copies the tool and, in the copy, adds the five view edge kinds (`view`, `view_layout`, `view_include`, `view_component`, `view_class`) to those `ImpactGraph` does not follow. The index is unchanged; only the trace skips the edges. Removing the kinds from `LaravelDescriptor` would not have worked: the trace follows every edge except the kinds it excludes, declared or not. The first attempt did that, and both builds scored the same.

The script scores the pull requests that change a `.blade.php` file with both builds. `score.php` exits 1 when a gate fails: recall below 0.80, a silent miss, or a miss `misses.yml` doesn't classify, which may be silent until someone classifies it.

| Pull request | Found, normal build | Found, without view edges |
|---|---|---|
| laravel.io #1551 | 17/19 | 14/19 |
| koel #3023 | 1/4 | 0/4 |
| laravel.io #1549 | 5/6 | 4/6 |
| laravel.io #1386 | 11/12 | 1/12 |

- **Normal build:** recall 34/41 = 0.829, no silent or unclassified miss; the score passes.
- **Without view edges:** recall 19/41 = 0.463, with 15 unclassified misses; the score fails.
- **Every Blade pull request loses entry points,** so the check holds.

The broken build's reports also list each changed template as `untraced_view_file` (9 across the 4 pull requests, none in the normal build). So even this broken trace doesn't drop the templates silently.

