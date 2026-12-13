# laravel-shop: a synthetic Laravel project to try QA Impact on

`build.sh` creates a small Laravel 12 Git repository with Livewire and Inertia. It has no Laravel code and no `vendor/`. Every build gives the same commits, so your report can be compared with the expected one exactly.

```
examples/laravel-shop/build.sh /tmp/shop
qa-impact analyze --repo=/tmp/shop --base=v1 --head=v2 --out=/tmp/out      # exit code 0
```

The shop has:

- a `PriceCalculator` interface, bound to `StandardPriceCalculator` in `AppServiceProvider`;
- a route `POST /cart/items` whose controller takes a FormRequest, uses the calculator and dispatches the `ItemAdded` event;
- a queued listener for that event, `UpdateCartTotals`, discovered in `app/Listeners`;
- a job, `RepriceCatalog`, queued by the command `shop:reprice`, which `routes/console.php` schedules daily;
- closure routes whose Blade templates extend a layout and use an anonymous component, `<x-price-tag>`;
- a Livewire single-file component, `⚡cart-summary`, embedded in the cart page;
- an Inertia page, `Products/Index`, which imports a Vue component, `PriceTag.vue`.

`v2` gives a 10% discount from 10 items (the body of `StandardPriceCalculator::total()`) and shows prices in EUR (`price-tag.blade.php` and `PriceTag.vue`). The report (see [expected/qa-impact.md](expected/qa-impact.md)) has:

- **2 scenarios to run** from the catalog `qa/catalog.yml`:
  - `CART-001` names `POST /cart/items`, which reaches the calculator through the container binding;
  - `CATALOG-001` names `GET /products`, whose Inertia page imports the changed Vue component.
- **8 entry points without a scenario**, each with a question for QA:
  - the routes `GET /` and `GET /price/{sku}`, whose templates use the changed Blade component;
  - the route `GET /cart` and the Livewire component `cart-summary`, which uses both the Blade component and the calculator;
  - the queued listener `UpdateCartTotals` and the job `RepriceCatalog`;
  - the command `shop:reprice` and its schedule.

`GET /about` and the scheduled command `shop:prune-carts` use neither, so they aren't in the report.

## Checking your result

The `run` and `tool` sections differ between runs and versions. Everything else must match:

```
diff <(jq -S 'del(.run, .tool)' /tmp/out/qa-impact.json) <(jq -S 'del(.run, .tool)' /tmp/shop/expected/qa-impact.json)
```

No output means your result matches. `tests/Integration/Examples/LaravelShopExampleTest.php` runs the same check in the tool's CI.

## Updating the expected report

When a change to QA Impact changes this report on purpose, regenerate it from the repository root and commit it together with the change:

```
rm -rf /tmp/shop && examples/laravel-shop/build.sh /tmp/shop
SOURCE_DATE_EPOCH=1770627600 bin/qa-impact analyze --repo=/tmp/shop --base=v1 --head=v2 --out=examples/laravel-shop/expected
```

`SOURCE_DATE_EPOCH` is the date of `v2`, so the report's date doesn't change.
