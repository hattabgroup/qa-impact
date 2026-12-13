# Stage L8: Example, fixtures and repro

**Status:** Not started  
[← L7](l07-filament.md) · [Plan overview](README.md) · [L9 →](l09-github-actions.md)

**Objective.** A small Laravel example anyone can rebuild and run, and fixtures that cover each Laravel capability. Runs alongside L3–L7.

**Dependencies.** L3. Estimate: 4–6 days.

| ID | Task |
|---|---|
| L8.1 | `examples/laravel-shop/build.sh` builds deterministic `v1` and `v2` commits, with `expected/` and a `qa/catalog.yml`: a bound calculator used by a route with a FormRequest, a closure route, an event with a queued listener, a job, a scheduled command, a Blade layout and component, a Livewire single-file component, and an Inertia page. `tests/Integration/Examples/LaravelShopExampleTest.php` mirrors `AcmeShopExampleTest`. |
| L8.2 | **Done.** `tests/Support/LaravelSkeleton.php` builds a `modern` (11+: `bootstrap/app.php`, `routes/console.php`) and a `classic` (≤10: HTTP and Console Kernels, RouteServiceProvider) skeleton. `tests/Fixtures/laravel/<capability>/` holds one fixture per capability of L3–L7: `routes` (controllers, a closure, a prefixed group, a resource route, a FormRequest, a route binding), `middleware` (a web group middleware and an alias), `console` (commands, scheduled commands and a scheduled job), `container` (a binding, a singleton behind a facade, `app()`), `jobs`, `events` (a discovered or `$listen` listener, a queued one), `models` (an observer, a local scope), `mail` (a mailable's view, a notification), `blade` (a layout, an include, anonymous and class components), `livewire` (a class component embedded and as a full page, a single-file component), `inertia` (an imported Vue component), `filament` (a resource's pages) and `untraced` (config, translations, a migration). Each has `v1/` and `v2/` files, `modern/` and `classic/` files where the structures differ (bootstrap/app.php or the Kernels, routes/console.php or the Console Kernel, the EventServiceProvider), and `expected.txt`: the status and each entry point reached with its strength. `LaravelFixturesTest` runs each on both skeletons; the results are the same on both, and every fixture has entry points that stay out of the result. Hiding the skeleton files makes the console, middleware and classic events cases fail, so they are what the result depends on. `QA_IMPACT_UPDATE_FIXTURES=1` rewrites the expected files. All of it is written for these tests; no code is copied from public apps. |
| L8.3 | `repro:init --framework=laravel`. |

**Done when.** `LaravelShopExampleTest` matches `expected/` on every PHP version, and each capability of L3–L7 has a fixture on both skeletons.
