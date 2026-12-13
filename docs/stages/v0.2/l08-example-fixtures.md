# Stage L8: Example, fixtures and repro

**Status:** In progress  
[← L7](l07-filament.md) · [Plan overview](README.md) · [L9 →](l09-github-actions.md)

**Objective.** A small Laravel example anyone can rebuild and run, and fixtures that cover each Laravel capability. Runs alongside L3–L7.

**Dependencies.** L3. Estimate: 4–6 days.

| ID | Task |
|---|---|
| L8.1 | **Done.** `examples/laravel-shop/build.sh` builds deterministic `v1` and `v2` commits of a Laravel 12 shop (no Laravel code, no `vendor/`), with `expected/` and a `qa/catalog.yml`: a `PriceCalculator` bound in `AppServiceProvider` and used by `POST /cart/items` (a controller with a FormRequest that dispatches an event), closure routes, the `ItemAdded` event with a discovered queued listener, a job queued by the scheduled command `shop:reprice`, a Blade layout and anonymous component (`<x-price-tag>`), a Livewire single-file component (`⚡cart-summary`), and an Inertia page (`Products/Index`) importing a Vue component. `v2` changes the calculator's body, the Blade component and the Vue component. The report: 2 scenarios to run (`CART-001` for `POST /cart/items` through the container binding, `CATALOG-001` for `GET /products` through the Inertia page), 8 entry points without a scenario (`GET /`, `GET /price/{sku}`, `GET /cart`, Livewire `cart-summary`, the queued listener, the job, `shop:reprice` and its schedule); `GET /about` and `shop:prune-carts` are not listed. `tests/Integration/Examples/LaravelShopExampleTest.php` mirrors `AcmeShopExampleTest`; `examples/laravel-shop/README.md` explains the report and how to regenerate it. |
| L8.2 | `tests/Support/LaravelSkeleton.php` builds a `modern` (11+) and a `classic` (≤10) skeleton. Per-capability fixtures go in `tests/Fixtures/laravel/<capability>/`. All of it is written for these tests; no code is copied from public apps. |
| L8.3 | `repro:init --framework=laravel`. |

**Done when.** `LaravelShopExampleTest` matches `expected/` on every PHP version, and each capability of L3–L7 has a fixture on both skeletons.
