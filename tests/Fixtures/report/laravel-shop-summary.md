## QA Impact — c7a7fdd..01a565d (explicit)

**Status: COMPLETE** · 2 scenario(s) to run · 8 entry point(s) without a scenario · 10 entry point(s) reached · 1 changed symbol(s) · qa-impact 0.2.0-dev

> Scenario catalog: `qa/catalog.yml` (2).

### Scenarios to run (2)

| Scenario | Business priority | Evidence | Reached via |
|---|---|---|---|
| CART-001 A customer adds mugs to the cart | critical | inferred | route `POST /cart/items` (3 hop(s)) |
| CATALOG-001 A customer browses the products | high | proven | route `GET /products` (3 hop(s)) |

### Entry points without a scenario (8)

No catalog scenario names these. For each one: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?**

| Entry point | Evidence | Hops |
|---|---|---|
| route `GET /` | proven | 3 |
| route `GET /cart` | proven | 4 |
| route `GET /price/{sku}` | proven | 3 |
| Livewire component `cart-summary` | proven | 2 |
| command `shop:reprice` | inferred | 4 |
| queued job `App\Jobs\RepriceCatalog` | inferred | 3 |
| queued job `App\Listeners\UpdateCartTotals` | inferred | 3 |
| schedule `command shop:reprice` | inferred | 4 |

The full report, with each scenario's steps and the path from each entry point to the changed code, is in `qa-impact.md`.
