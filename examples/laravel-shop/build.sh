#!/usr/bin/env bash
# Builds "laravel-shop", a small synthetic Laravel 12 Git repository to try QA Impact on.
# It contains no Laravel code (no vendor/). The commits are deterministic: every build has the same SHAs.
#
#   examples/laravel-shop/build.sh /tmp/shop
#   qa-impact analyze --repo=/tmp/shop --base=v1 --head=v2 --out=/tmp/out
#
# v1 → v2 gives a 10% discount from 10 items (StandardPriceCalculator::total(), bound to the
# PriceCalculator interface) and shows "EUR" on the price tags (a Blade component and a Vue component).
# QA Impact traces it to:
#   POST /cart/items         covered by CART-001: a controller with a FormRequest
#   GET /products            covered by CATALOG-001: its Inertia page imports the Vue price tag
#   GET /, GET /price/{sku}  closure routes whose templates use <x-price-tag>
#   GET /cart, livewire cart-summary   a Livewire single-file component calls the calculator
#   queued listener UpdateCartTotals   listens to the ItemAdded event
#   job RepriceCatalog, command shop:reprice and its schedule
# GET /about and the command shop:prune-carts don't use either and are not listed.
#
# The commit after v2 adds expected/: the report QA Impact produces for v1..v2 (see README.md).
set -euo pipefail

usage="usage: $0 <new directory>"
target=${1:?$usage}
if [ -e "$target" ] && [ -n "$(ls -A "$target" 2>/dev/null)" ]; then
  echo "$target exists and is not empty" >&2
  exit 2
fi
here=$(cd "$(dirname "$0")" && pwd)
mkdir -p "$target"
cd "$target"

export GIT_AUTHOR_NAME="Laravel Shop" GIT_AUTHOR_EMAIL="shop@example.com"
export GIT_COMMITTER_NAME="Laravel Shop" GIT_COMMITTER_EMAIL="shop@example.com"
export GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null
g() { git -c init.defaultBranch=main -c commit.gpgSign=false -c tag.gpgSign=false -c core.autocrlf=false -c core.fileMode=true -c core.precomposeUnicode=true "$@"; }
commit() { # commit <date> <message>
  g add -A
  GIT_AUTHOR_DATE="$1" GIT_COMMITTER_DATE="$1" g commit -q -m "$2"
}
file() { # file <path>, contents from stdin
  mkdir -p "$(dirname "$1")"
  cat > "$1"
  chmod 0644 "$1"
}
php_class() { # php_class <path>: a class body from stdin, after "<?php\n\n"
  { printf '<?php\n\n'; cat; } | file "$1"
}

g init -q

# --- The project ---------------------------------------------------------------------------------
file composer.json <<'JSON'
{
    "name": "acme/laravel-shop",
    "description": "A synthetic Laravel project for trying QA Impact",
    "type": "project",
    "license": "MIT",
    "require": {
        "php": "^8.2",
        "inertiajs/inertia-laravel": "^2.0",
        "laravel/framework": "^12.0",
        "livewire/livewire": "^4.0"
    },
    "autoload": {
        "psr-4": {
            "App\\": "app/"
        }
    }
}
JSON
file composer.lock <<'JSON'
{
    "packages": [
        { "name": "inertiajs/inertia-laravel", "version": "v2.0.0" },
        { "name": "laravel/framework", "version": "v12.3.0" },
        { "name": "livewire/livewire", "version": "v4.0.0" }
    ],
    "packages-dev": []
}
JSON
file package.json <<'JSON'
{
    "private": true,
    "type": "module",
    "scripts": {
        "build": "vite build"
    },
    "devDependencies": {
        "@inertiajs/vue3": "^2.0",
        "vite": "^6.0",
        "vue": "^3.5"
    }
}
JSON
file qa-impact.yml <<'YAML'
scenarios:
  catalogs: [qa/catalog.yml]
YAML
file qa/catalog.yml <<'YAML'
version: 1
scenarios:
  - id: CART-001
    title: A customer adds mugs to the cart
    owner: team-cart
    priority: critical
    entry_points:
      - route: "POST /cart/items"
    steps:
      - "Add 12 mugs to the cart"
      - "Open the cart"
    expected:
      - outcome: "The cart total is the calculated price of 12 mugs"
        source: { type: qa-lead, ref: "laravel-shop example" }
  - id: CATALOG-001
    title: A customer browses the products
    owner: team-catalog
    priority: high
    entry_points:
      - route: "GET /products"
    steps:
      - "Open /products"
    expected:
      - outcome: "Each product shows its price"
        source: { type: qa-lead, ref: "laravel-shop example" }
YAML
file README.md <<'MD'
# laravel-shop

A small synthetic Laravel project for trying [QA Impact](https://github.com/hattabgroup/qa-impact). It contains no Laravel code.

```
qa-impact analyze --repo=. --base=v1 --head=v2
```

`expected/` holds the report for `v1..v2`.
MD
php_class artisan <<'PHP'
// The console application of this example shop (no vendor/ here).
PHP
file bootstrap/app.php <<'PHP'
<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
PHP

# --- Pricing: the calculator changes in v2 --------------------------------------------------------
php_class app/Contracts/PriceCalculator.php <<'PHP'
namespace App\Contracts;

interface PriceCalculator
{
    /** The price of a quantity of a product, in cents. */
    public function total(string $sku, int $quantity): int;
}
PHP
php_class app/Services/StandardPriceCalculator.php <<'PHP'
namespace App\Services;

use App\Contracts\PriceCalculator;

class StandardPriceCalculator implements PriceCalculator
{
    public function total(string $sku, int $quantity): int
    {
        return 1000 * $quantity;
    }
}
PHP
php_class app/Providers/AppServiceProvider.php <<'PHP'
namespace App\Providers;

use App\Contracts\PriceCalculator;
use App\Services\StandardPriceCalculator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PriceCalculator::class, StandardPriceCalculator::class);
    }
}
PHP

# --- HTTP: routes, a controller with a FormRequest, an Inertia page --------------------------------
file routes/web.php <<'PHP'
<?php

use App\Contracts\PriceCalculator;
use App\Http\Controllers\CartController;
use App\Http\Controllers\ProductController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('home');
});

Route::get('/price/{sku}', function (string $sku, PriceCalculator $calculator) {
    return view('price', ['sku' => $sku, 'total' => $calculator->total($sku, 1)]);
});

Route::get('/products', [ProductController::class, 'index']);
Route::get('/cart', function () {
    return view('cart');
});
Route::post('/cart/items', [CartController::class, 'store']);
Route::view('/about', 'about');
PHP
php_class app/Http/Controllers/Controller.php <<'PHP'
namespace App\Http\Controllers;

abstract class Controller
{
}
PHP
php_class app/Http/Requests/AddItemRequest.php <<'PHP'
namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AddItemRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'sku' => ['required', 'string'],
            'quantity' => ['required', 'integer', 'min:1'],
        ];
    }
}
PHP
php_class app/Http/Controllers/CartController.php <<'PHP'
namespace App\Http\Controllers;

use App\Contracts\PriceCalculator;
use App\Events\ItemAdded;
use App\Http\Requests\AddItemRequest;
use Illuminate\Http\RedirectResponse;

class CartController extends Controller
{
    public function store(AddItemRequest $request, PriceCalculator $calculator): RedirectResponse
    {
        $sku = $request->validated('sku');
        $quantity = (int) $request->validated('quantity');
        $total = $calculator->total($sku, $quantity);
        ItemAdded::dispatch($sku, $quantity);

        return redirect('/cart')->with('total', $total);
    }
}
PHP
php_class app/Http/Controllers/ProductController.php <<'PHP'
namespace App\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

class ProductController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Products/Index', [
            'products' => [
                ['sku' => 'mug', 'name' => 'Mug', 'cents' => 1000],
                ['sku' => 'plate', 'name' => 'Plate', 'cents' => 1500],
            ],
        ]);
    }
}
PHP

# --- Events, a queued listener, a job and scheduled commands --------------------------------------
php_class app/Events/ItemAdded.php <<'PHP'
namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class ItemAdded
{
    use Dispatchable;

    public function __construct(public string $sku, public int $quantity)
    {
    }
}
PHP
php_class app/Listeners/UpdateCartTotals.php <<'PHP'
namespace App\Listeners;

use App\Contracts\PriceCalculator;
use App\Events\ItemAdded;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;

class UpdateCartTotals implements ShouldQueue
{
    public function __construct(private PriceCalculator $calculator)
    {
    }

    public function handle(ItemAdded $event): void
    {
        Cache::put('cart.total', $this->calculator->total($event->sku, $event->quantity));
    }
}
PHP
php_class app/Jobs/RepriceCatalog.php <<'PHP'
namespace App\Jobs;

use App\Contracts\PriceCalculator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class RepriceCatalog implements ShouldQueue
{
    use Queueable;

    public function handle(PriceCalculator $calculator): void
    {
        foreach (['mug', 'plate'] as $sku) {
            Cache::put("price.{$sku}", $calculator->total($sku, 1));
        }
    }
}
PHP
php_class app/Console/Commands/RepriceCatalogCommand.php <<'PHP'
namespace App\Console\Commands;

use App\Jobs\RepriceCatalog;
use Illuminate\Console\Command;

class RepriceCatalogCommand extends Command
{
    protected $signature = 'shop:reprice';

    protected $description = 'Queue a job that recalculates every catalog price';

    public function handle(): void
    {
        RepriceCatalog::dispatch();
    }
}
PHP
php_class app/Console/Commands/PruneCarts.php <<'PHP'
namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class PruneCarts extends Command
{
    protected $signature = 'shop:prune-carts';

    protected $description = 'Forget abandoned cart totals';

    public function handle(): void
    {
        Cache::forget('cart.total');
    }
}
PHP
file routes/console.php <<'PHP'
<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('shop:reprice')->dailyAt('02:00');
Schedule::command('shop:prune-carts')->hourly();
PHP

# --- Views: a Blade layout and component, a Livewire single-file component, the Inertia front end --
file resources/views/layouts/shop.blade.php <<'BLADE'
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Laravel Shop</title>
</head>
<body>
    <main>
        @yield('content')
    </main>
</body>
</html>
BLADE
file resources/views/components/price-tag.blade.php <<'BLADE'
@props(['cents'])
<span class="price">{{ number_format($cents / 100, 2) }}</span>
BLADE
file resources/views/home.blade.php <<'BLADE'
@extends('layouts.shop')

@section('content')
    <h1>Mugs and plates</h1>
    <p>A mug costs <x-price-tag :cents="1000" />.</p>
@endsection
BLADE
file resources/views/price.blade.php <<'BLADE'
@extends('layouts.shop')

@section('content')
    <p>{{ $sku }}: <x-price-tag :cents="$total" /></p>
@endsection
BLADE
file resources/views/cart.blade.php <<'BLADE'
@extends('layouts.shop')

@section('content')
    <h1>Your cart</h1>
    <livewire:cart-summary />
@endsection
BLADE
file resources/views/about.blade.php <<'BLADE'
@extends('layouts.shop')

@section('content')
    <p>An example shop.</p>
@endsection
BLADE
file "resources/views/components/⚡cart-summary.blade.php" <<'BLADE'
<?php

use App\Contracts\PriceCalculator;
use Livewire\Component;

new class extends Component
{
    public int $quantity = 1;

    public function total(): int
    {
        return app(PriceCalculator::class)->total('mug', $this->quantity);
    }
};
?>

<div>
    <input type="number" min="1" wire:model.live="quantity">
    <x-price-tag :cents="$this->total()" />
</div>
BLADE
file resources/views/app.blade.php <<'BLADE'
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    @vite('resources/js/app.js')
    @inertiaHead
</head>
<body>
    @inertia
</body>
</html>
BLADE
file resources/js/app.js <<'JS'
import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';

createInertiaApp({
    resolve: (name) => {
        const pages = import.meta.glob('./Pages/**/*.vue', { eager: true });
        return pages[`./Pages/${name}.vue`];
    },
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) }).use(plugin).mount(el);
    },
});
JS
file resources/js/Pages/Products/Index.vue <<'VUE'
<script setup>
import PriceTag from '../../Components/PriceTag.vue';

defineProps({ products: Array });
</script>

<template>
    <ul>
        <li v-for="product in products" :key="product.sku">
            {{ product.name }} <PriceTag :cents="product.cents" />
        </li>
    </ul>
</template>
VUE
file resources/js/Components/PriceTag.vue <<'VUE'
<script setup>
defineProps({ cents: Number });
</script>

<template>
    <span class="price">{{ (cents / 100).toFixed(2) }}</span>
</template>
VUE

commit "2026-02-02T09:00:00Z" "v1: a shop with a cart, products, a queued listener and scheduled commands"
g tag v1

# --- v2: a 10% discount from 10 items, and prices in EUR -------------------------------------------
php_class app/Services/StandardPriceCalculator.php <<'PHP'
namespace App\Services;

use App\Contracts\PriceCalculator;

class StandardPriceCalculator implements PriceCalculator
{
    public function total(string $sku, int $quantity): int
    {
        $total = 1000 * $quantity;

        return $quantity >= 10 ? intdiv($total * 90, 100) : $total;
    }
}
PHP
file resources/views/components/price-tag.blade.php <<'BLADE'
@props(['cents'])
<span class="price">{{ number_format($cents / 100, 2) }} EUR</span>
BLADE
file resources/js/Components/PriceTag.vue <<'VUE'
<script setup>
defineProps({ cents: Number });
</script>

<template>
    <span class="price">{{ (cents / 100).toFixed(2) }} EUR</span>
</template>
VUE
commit "2026-02-09T09:00:00Z" "v2: 10% discount from 10 items, and prices in EUR"
g tag v2

# --- The expected report for v1..v2 ---------------------------------------------------------------
if [ -d "$here/expected" ]; then
  mkdir -p expected
  for f in "$here"/expected/*; do file "expected/$(basename "$f")" < "$f"; done
  commit "2026-02-09T09:30:00Z" "The expected QA Impact report for v1..v2"
fi

echo "Built $(pwd): v1 $(g rev-parse --short v1), v2 $(g rev-parse --short v2)"
