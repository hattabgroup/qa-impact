# QA Impact — 0c8df11..44b6088 (explicit)

**Status: COMPLETE** · 1 scenario(s) to run · 3 entry point(s) without a scenario · 4 entry point(s) reached · 1 changed symbol(s) · qa-impact 0.1.2-dev

> Scenario catalog: `qa/cart.yml` (1).

## Scenarios to run (1)

Sorted by business priority, then evidence strength.

| Scenario | Business priority | Evidence | Reached via |
|---|---|---|---|
| <a id="scn:CART-001"></a>CART-001 A customer adds a product to the cart through the API | critical | inferred | REST `POST /V1/acme/cart/items` (4 hop(s)) |

### CART-001 — A customer adds a product to the cart through the API

Priority **critical** · owner team-cart · catalog `qa/cart.yml:3`

**Steps**

1. Call POST /V1/acme/cart/items with the SKU of a simple product
2. Read the cart

**Expected**

- The cart has the product at its calculated price — source: qa-lead acme-shop example

**Why:** `PriceCalculator::calculate()` changed (body changed, `app/code/Acme/Pricing/Model/PriceCalculator.php:9`) ← `PriceCalculatorInterface::calculate()` (di preference, `app/code/Acme/Pricing/etc/di.xml:3`) ← `CartItemManagement::add()` (call, `app/code/Acme/Cart/Model/CartItemManagement.php:16`) ← `CartItemManagementInterface::add()` (di preference, `app/code/Acme/Cart/etc/di.xml:3`) ← REST `POST /V1/acme/cart/items` (entry point webapi_rest, `app/code/Acme/Cart/etc/webapi.xml:3`) · [evidence](#ep:rest:POST:/V1/acme/cart/items)

## Entry points without a scenario (3)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### SOAP (1)

- <a id="q:ep:soap:Acme\Cart\Api\CartItemManagementInterface::add"></a>SOAP `Acme\Cart\Api\CartItemManagementInterface::add` — inferred, 4 hop(s) · [evidence](#ep:soap:Acme\Cart\Api\CartItemManagementInterface::add)
  `PriceCalculator::calculate()` changed (body changed, `app/code/Acme/Pricing/Model/PriceCalculator.php:9`) and SOAP `Acme\Cart\Api\CartItemManagementInterface::add` reaches it in 4 hop(s), inferred evidence, through its handler `CartItemManagementInterface::add()`.

### HTTP (1)

- <a id="q:ep:http:frontend:acme_cart/index/add"></a>HTTP `frontend acme_cart/index/add` — inferred, 4 hop(s) · [evidence](#ep:http:frontend:acme_cart/index/add)
  `PriceCalculator::calculate()` changed (body changed, `app/code/Acme/Pricing/Model/PriceCalculator.php:9`) and HTTP `frontend acme_cart/index/add` reaches it in 4 hop(s), inferred evidence, through its handler `Add::execute()`.

### cron (1)

- <a id="q:ep:cron:acme_sales_reprice"></a>cron `acme_sales_reprice` — inferred, 3 hop(s) · [evidence](#ep:cron:acme_sales_reprice)
  `PriceCalculator::calculate()` changed (body changed, `app/code/Acme/Pricing/Model/PriceCalculator.php:9`) and cron `acme_sales_reprice` reaches it in 3 hop(s), inferred evidence, through its handler `Reprice::execute()`.

## What changed

### Changed symbols (1)

| Change | Symbol | Location |
|---|---|---|
| body changed | <a id="sym:Acme\Pricing\Model\PriceCalculator::calculate()"></a>`Acme\Pricing\Model\PriceCalculator::calculate()` | `app/code/Acme/Pricing/Model/PriceCalculator.php:9` |

## Evidence: entry points reached (4)

The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.

<details><summary><a id="ep:cron:acme_sales_reprice"></a>cron <code>acme_sales_reprice</code> · inferred · 3 hop(s) · Acme_Sales</summary>

1. cron → `Reprice::execute()` — declared [crontab], proven — `app/code/Acme/Sales/etc/crontab.xml:4`
2. `Reprice::execute()` → `PriceCalculatorInterface::calculate()` — call, inferred — `app/code/Acme/Sales/Cron/Reprice.php:15` (property $calculator)
3. `PriceCalculatorInterface::calculate()` → `PriceCalculator::calculate()` — di preference, inferred — `app/code/Acme/Pricing/etc/di.xml:3`

</details>

<details><summary><a id="ep:http:frontend:acme_cart/index/add"></a>HTTP <code>frontend acme_cart/index/add</code> · inferred · 4 hop(s) · Acme_Cart</summary>

1. HTTP → `Add::execute()` — declared [frontend], inferred — `app/code/Acme/Cart/Controller/Index/Add.php:7` (route acme_cart (app/code/Acme/Cart/etc/frontend/routes.xml:4) + controller naming convention)
2. `Add::execute()` → `CartItemManagement::add()` — call, inferred — `app/code/Acme/Cart/Controller/Index/Add.php:15` (property $items)
3. `CartItemManagement::add()` → `PriceCalculatorInterface::calculate()` — call, inferred — `app/code/Acme/Cart/Model/CartItemManagement.php:16` (property $calculator)
4. `PriceCalculatorInterface::calculate()` → `PriceCalculator::calculate()` — di preference, inferred — `app/code/Acme/Pricing/etc/di.xml:3`

</details>

<details><summary><a id="ep:rest:POST:/V1/acme/cart/items"></a>REST <code>POST /V1/acme/cart/items</code> · inferred · 4 hop(s) · Acme_Cart</summary>

1. REST → `CartItemManagementInterface::add()` — declared [webapi_rest], proven — `app/code/Acme/Cart/etc/webapi.xml:3`
2. `CartItemManagementInterface::add()` → `CartItemManagement::add()` — di preference, inferred — `app/code/Acme/Cart/etc/di.xml:3`
3. `CartItemManagement::add()` → `PriceCalculatorInterface::calculate()` — call, inferred — `app/code/Acme/Cart/Model/CartItemManagement.php:16` (property $calculator)
4. `PriceCalculatorInterface::calculate()` → `PriceCalculator::calculate()` — di preference, inferred — `app/code/Acme/Pricing/etc/di.xml:3`

</details>

<details><summary><a id="ep:soap:Acme\Cart\Api\CartItemManagementInterface::add"></a>SOAP <code>Acme\Cart\Api\CartItemManagementInterface::add</code> · inferred · 4 hop(s) · Acme_Cart</summary>

1. SOAP → `CartItemManagementInterface::add()` — declared [webapi_soap], inferred — `app/code/Acme/Cart/etc/webapi.xml:3` (SOAP exposes the webapi.xml service)
2. `CartItemManagementInterface::add()` → `CartItemManagement::add()` — di preference, inferred — `app/code/Acme/Cart/etc/di.xml:3`
3. `CartItemManagement::add()` → `PriceCalculatorInterface::calculate()` — call, inferred — `app/code/Acme/Cart/Model/CartItemManagement.php:16` (property $calculator)
4. `PriceCalculatorInterface::calculate()` → `PriceCalculator::calculate()` — di preference, inferred — `app/code/Acme/Pricing/etc/di.xml:3`

</details>

## Possible callers the index could not prove (1 method name(s))

Calls with an unknown receiver type to a method of the same name as a traced method. Most specific first:

- `calculate`() — 1 site(s), e.g. `$calculator->calculate($sku, 1)` in `Acme\Cart\Model\Notifier::priceChanged()` `app/code/Acme/Cart/Model/Notifier.php:10`

## Affected modules (3)

- **With a reached entry point (2):** Acme_Cart, Acme_Sales
- **Changed, no entry point reached (1):** Acme_Pricing

## Coverage

Changed files 1 (1 php) · seeds 1 · unresolved on traced paths 0 · possible caller sites 1 · vendor: base tracked, head tracked

Catalog scenarios 1 · matched 1 · entry points without a scenario 3 · linked tests 0
