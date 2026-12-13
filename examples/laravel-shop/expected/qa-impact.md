# QA Impact — c7a7fdd..01a565d (explicit)

**Status: COMPLETE** · 2 scenario(s) to run · 8 entry point(s) without a scenario · 10 entry point(s) reached · 1 changed symbol(s) · qa-impact 0.2.0-dev

> Scenario catalog: `qa/catalog.yml` (2).

## Scenarios to run (2)

Sorted by business priority, then evidence strength.

| Scenario | Business priority | Evidence | Reached via |
|---|---|---|---|
| <a id="scn:CART-001"></a>CART-001 A customer adds mugs to the cart | critical | inferred | route `POST /cart/items` (3 hop(s)) |
| <a id="scn:CATALOG-001"></a>CATALOG-001 A customer browses the products | high | proven | route `GET /products` (3 hop(s)) |

### CART-001 — A customer adds mugs to the cart

Priority **critical** · owner team-cart · catalog `qa/catalog.yml:3`

**Steps**

1. Add 12 mugs to the cart
2. Open the cart

**Expected**

- The cart total is the calculated price of 12 mugs — source: qa-lead laravel-shop example

**Why:** `StandardPriceCalculator::total()` changed (body changed, `app/Services/StandardPriceCalculator.php:9`) ← `PriceCalculator::total()` (container binding, `app/Providers/AppServiceProvider.php:13`) ← `CartController::store()` (call, `app/Http/Controllers/CartController.php:16`) ← route `POST /cart/items` (entry point, `routes/web.php:20`) · [evidence](#ep:route:POST:/cart/items)

### CATALOG-001 — A customer browses the products

Priority **high** · owner team-catalog · catalog `qa/catalog.yml:15`

**Steps**

1. Open /products

**Expected**

- Each product shows its price — source: qa-lead laravel-shop example

**Why:** `resources/js/Components/PriceTag.vue` changed (file changed, `resources/js/Components/PriceTag.vue:6`) ← `resources/js/Pages/Products/Index.vue` (script import, `resources/js/Pages/Products/Index.vue:2`) ← `ProductController::index()` (inertia page, `app/Http/Controllers/ProductController.php:12`) ← route `GET /products` (entry point, `routes/web.php:16`) · [evidence](#ep:route:GET:/products)

## Entry points without a scenario (8)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### route (3)

- <a id="q:ep:route:GET:/"></a>route `GET /` — proven, 3 hop(s) · [evidence](#ep:route:GET:/)
  `resources/views/components/price-tag.blade.php` changed (file changed, `resources/views/components/price-tag.blade.php:2`) and route `GET /` reaches it in 3 hop(s), proven evidence.
- <a id="q:ep:route:GET:/cart"></a>route `GET /cart` — proven, 4 hop(s) · [evidence](#ep:route:GET:/cart)
  `resources/views/components/price-tag.blade.php` changed (file changed, `resources/views/components/price-tag.blade.php:2`) and route `GET /cart` reaches it in 4 hop(s), proven evidence. 1 other change(s) reach it too.
- <a id="q:ep:route:GET:/price/{sku}"></a>route `GET /price/{sku}` — proven, 3 hop(s) · [evidence](#ep:route:GET:/price/{sku})
  `resources/views/components/price-tag.blade.php` changed (file changed, `resources/views/components/price-tag.blade.php:2`) and route `GET /price/{sku}` reaches it in 3 hop(s), proven evidence. 1 other change(s) reach it too.

### Livewire component (1)

- <a id="q:ep:livewire:cart-summary"></a>Livewire component `cart-summary` — proven, 2 hop(s) · [evidence](#ep:livewire:cart-summary)
  `resources/views/components/price-tag.blade.php` changed (file changed, `resources/views/components/price-tag.blade.php:2`) and Livewire component `cart-summary` reaches it in 2 hop(s), proven evidence. 1 other change(s) reach it too.

### command (1)

- <a id="q:ep:command:shop:reprice"></a>command `shop:reprice` — inferred, 4 hop(s) · [evidence](#ep:command:shop:reprice)
  `StandardPriceCalculator::total()` changed (body changed, `app/Services/StandardPriceCalculator.php:9`) and command `shop:reprice` reaches it in 4 hop(s), inferred evidence, through its handler `RepriceCatalogCommand::handle()`.

### queued job (2)

- <a id="q:ep:job:App\Jobs\RepriceCatalog"></a>queued job `App\Jobs\RepriceCatalog` — inferred, 3 hop(s) · [evidence](#ep:job:App\Jobs\RepriceCatalog)
  `StandardPriceCalculator::total()` changed (body changed, `app/Services/StandardPriceCalculator.php:9`) and queued job `App\Jobs\RepriceCatalog` reaches it in 3 hop(s), inferred evidence, through its handler `RepriceCatalog::handle()`.
- <a id="q:ep:job:App\Listeners\UpdateCartTotals"></a>queued job `App\Listeners\UpdateCartTotals` — inferred, 3 hop(s) · [evidence](#ep:job:App\Listeners\UpdateCartTotals)
  `StandardPriceCalculator::total()` changed (body changed, `app/Services/StandardPriceCalculator.php:9`) and queued job `App\Listeners\UpdateCartTotals` reaches it in 3 hop(s), inferred evidence, through its handler `UpdateCartTotals::handle()`.

### schedule (1)

- <a id="q:ep:schedule:command:shop:reprice"></a>schedule `command shop:reprice` — inferred, 4 hop(s) · [evidence](#ep:schedule:command:shop:reprice)
  `StandardPriceCalculator::total()` changed (body changed, `app/Services/StandardPriceCalculator.php:9`) and schedule `command shop:reprice` reaches it in 4 hop(s), inferred evidence, through its handler `RepriceCatalogCommand::handle()`.

## What changed

### Changed symbols (1)

| Change | Symbol | Location |
|---|---|---|
| body changed | <a id="sym:App\Services\StandardPriceCalculator::total()"></a>`App\Services\StandardPriceCalculator::total()` | `app/Services/StandardPriceCalculator.php:9` |

## Evidence: entry points reached (10)

The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.

<details><summary><a id="ep:command:shop:reprice"></a>command <code>shop:reprice</code> · inferred · 4 hop(s) · </summary>

1. command → `RepriceCatalogCommand::handle()` — declared, proven — `app/Console/Commands/RepriceCatalogCommand.php:10` (signature shop:reprice)
2. `RepriceCatalogCommand::handle()` → `RepriceCatalog::handle()` — job dispatch, proven — `app/Console/Commands/RepriceCatalogCommand.php:16` (App\Jobs\RepriceCatalog::dispatch())
3. `RepriceCatalog::handle()` → `PriceCalculator::total()` — call, inferred — `app/Jobs/RepriceCatalog.php:17` (variable $calculator)
4. `PriceCalculator::total()` → `StandardPriceCalculator::total()` — container binding, inferred — `app/Providers/AppServiceProvider.php:13` (container binding App\Contracts\PriceCalculator → App\Services\StandardPriceCalculator)

</details>

<details><summary><a id="ep:job:App\Jobs\RepriceCatalog"></a>queued job <code>App\Jobs\RepriceCatalog</code> · inferred · 3 hop(s) · </summary>

1. queued job → `RepriceCatalog::handle()` — declared, proven — `app/Jobs/RepriceCatalog.php:10` (queued)
2. `RepriceCatalog::handle()` → `PriceCalculator::total()` — call, inferred — `app/Jobs/RepriceCatalog.php:17` (variable $calculator)
3. `PriceCalculator::total()` → `StandardPriceCalculator::total()` — container binding, inferred — `app/Providers/AppServiceProvider.php:13` (container binding App\Contracts\PriceCalculator → App\Services\StandardPriceCalculator)

</details>

<details><summary><a id="ep:job:App\Listeners\UpdateCartTotals"></a>queued job <code>App\Listeners\UpdateCartTotals</code> · inferred · 3 hop(s) · </summary>

1. queued job → `UpdateCartTotals::handle()` — declared, proven — `app/Listeners/UpdateCartTotals.php:10` (queued)
2. `UpdateCartTotals::handle()` → `PriceCalculator::total()` — call, inferred — `app/Listeners/UpdateCartTotals.php:18` (property $calculator)
3. `PriceCalculator::total()` → `StandardPriceCalculator::total()` — container binding, inferred — `app/Providers/AppServiceProvider.php:13` (container binding App\Contracts\PriceCalculator → App\Services\StandardPriceCalculator)

</details>

<details><summary><a id="ep:livewire:cart-summary"></a>Livewire component <code>cart-summary</code> · proven · 2 hop(s) · </summary>

1. Livewire component → `resources/views/components/⚡cart-summary.blade.php` — declared, proven — `resources/views/components/⚡cart-summary.blade.php:6` (Livewire component cart-summary)
2. `resources/views/components/⚡cart-summary.blade.php` → `resources/views/components/price-tag.blade.php` — view component, proven — `resources/views/components/⚡cart-summary.blade.php:19` (&lt;x-price-tag>)

Also reached from 1 other change(s): `StandardPriceCalculator::total() (body changed)`.

</details>

<details><summary><a id="ep:route:GET:/"></a>route <code>GET /</code> · proven · 3 hop(s) · </summary>

1. route → `closure:routes/web.php@get('/')` — declared, proven — `routes/web.php:8` (methods GET|HEAD; middleware web)
2. `closure:routes/web.php@get('/')` → `resources/views/home.blade.php` — view, proven — `routes/web.php:9` (view('home'))
3. `resources/views/home.blade.php` → `resources/views/components/price-tag.blade.php` — view component, proven — `resources/views/home.blade.php:5` (&lt;x-price-tag>)

</details>

<details><summary><a id="ep:route:GET:/cart"></a>route <code>GET /cart</code> · proven · 4 hop(s) · </summary>

1. route → `closure:routes/web.php@get('/cart')` — declared, proven — `routes/web.php:17` (methods GET|HEAD; middleware web)
2. `closure:routes/web.php@get('/cart')` → `resources/views/cart.blade.php` — view, proven — `routes/web.php:18` (view('cart'))
3. `resources/views/cart.blade.php` → `resources/views/components/⚡cart-summary.blade.php` — livewire component, proven — `resources/views/cart.blade.php:5` (&lt;livewire:cart-summary>)
4. `resources/views/components/⚡cart-summary.blade.php` → `resources/views/components/price-tag.blade.php` — view component, proven — `resources/views/components/⚡cart-summary.blade.php:19` (&lt;x-price-tag>)

Also reached from 1 other change(s): `StandardPriceCalculator::total() (body changed)`.

</details>

<details><summary><a id="ep:route:GET:/price/{sku}"></a>route <code>GET /price/{sku}</code> · proven · 3 hop(s) · </summary>

1. route → `closure:routes/web.php@get('/price/{sku}')` — declared, proven — `routes/web.php:12` (methods GET|HEAD; middleware web)
2. `closure:routes/web.php@get('/price/{sku}')` → `resources/views/price.blade.php` — view, proven — `routes/web.php:13` (view('price'))
3. `resources/views/price.blade.php` → `resources/views/components/price-tag.blade.php` — view component, proven — `resources/views/price.blade.php:4` (&lt;x-price-tag>)

Also reached from 1 other change(s): `StandardPriceCalculator::total() (body changed)`.

</details>

<details><summary><a id="ep:route:GET:/products"></a>route <code>GET /products</code> · proven · 3 hop(s) · </summary>

1. route → `ProductController::index()` — declared, proven — `routes/web.php:16` (methods GET|HEAD; middleware web)
2. `ProductController::index()` → `resources/js/Pages/Products/Index.vue` — inertia page, proven — `app/Http/Controllers/ProductController.php:12` (Inertia::render('Products/Index'))
3. `resources/js/Pages/Products/Index.vue` → `resources/js/Components/PriceTag.vue` — script import, proven — `resources/js/Pages/Products/Index.vue:2` (import '../../Components/PriceTag.vue')

</details>

<details><summary><a id="ep:route:POST:/cart/items"></a>route <code>POST /cart/items</code> · inferred · 3 hop(s) · </summary>

1. route → `CartController::store()` — declared, proven — `routes/web.php:20` (methods POST; middleware web)
2. `CartController::store()` → `PriceCalculator::total()` — call, inferred — `app/Http/Controllers/CartController.php:16` (variable $calculator)
3. `PriceCalculator::total()` → `StandardPriceCalculator::total()` — container binding, inferred — `app/Providers/AppServiceProvider.php:13` (container binding App\Contracts\PriceCalculator → App\Services\StandardPriceCalculator)

</details>

<details><summary><a id="ep:schedule:command:shop:reprice"></a>schedule <code>command shop:reprice</code> · inferred · 4 hop(s) · </summary>

1. schedule → `RepriceCatalogCommand::handle()` — declared, proven — `routes/console.php:5` (dailyAt('02:00'))
2. `RepriceCatalogCommand::handle()` → `RepriceCatalog::handle()` — job dispatch, proven — `app/Console/Commands/RepriceCatalogCommand.php:16` (App\Jobs\RepriceCatalog::dispatch())
3. `RepriceCatalog::handle()` → `PriceCalculator::total()` — call, inferred — `app/Jobs/RepriceCatalog.php:17` (variable $calculator)
4. `PriceCalculator::total()` → `StandardPriceCalculator::total()` — container binding, inferred — `app/Providers/AppServiceProvider.php:13` (container binding App\Contracts\PriceCalculator → App\Services\StandardPriceCalculator)

</details>

## Affected modules (0)


## Coverage

Changed files 3 (1 php, 2 view) · seeds 3 · unresolved on traced paths 0 · possible caller sites 0 · vendor: base none, head none

Catalog scenarios 2 · matched 2 · entry points without a scenario 8 · linked tests 0
