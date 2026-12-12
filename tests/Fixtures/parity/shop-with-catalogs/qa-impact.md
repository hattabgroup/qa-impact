# QA Impact — e17aa30..98453f0 (explicit)

**Status: COMPLETE** · 4 scenario(s) to run · 3 entry point(s) without a scenario · 6 entry point(s) reached · 1 changed symbol(s) · qa-impact @QA_IMPACT_VERSION@

> Scenario catalog: `qa/greeting.yml` (2), `qa/cart.yml` (3).

## Scenarios to run (4)

Sorted by business priority, then evidence strength.

| Scenario | Business priority | Evidence | Reached via |
|---|---|---|---|
| <a id="scn:CART-ADD-001"></a>CART-ADD-001 Add an item to the cart over REST | critical | inferred | REST `POST /V1/acme/cart/items` (4 hop(s)) |
| <a id="scn:ACME-GREET-001"></a>ACME-GREET-001 Greeting API returns the configured greeting | high | inferred | REST `GET /V1/acme/greeting` (2 hop(s)) |
| <a id="scn:CHECKOUT-CRON-001"></a>CHECKOUT-CRON-001 Checkout reminder | high | inferred | cron `acme_checkout_reminder` (4 hop(s)) |
| <a id="scn:CART-MODULE-001"></a>CART-MODULE-001 Cart smoke test | medium | module | module `Acme_Cart` |

### CART-ADD-001 — Add an item to the cart over REST

Priority **critical** · catalog `qa/cart.yml:3`

**Why:** `DefaultGreeter::greet()` changed (body changed, `app/code/Acme/Greeting/Model/DefaultGreeter.php:16`) ← `GreeterInterface::greet()` (di preference webapi_rest, `app/code/Acme/Greeting/etc/di.xml:4`) ← `Adder::add()` (call, `app/code/Acme/Cart/Model/Adder.php:19`) ← `CartItemManagementInterface::add()` (di preference, `app/code/Acme/Cart/etc/di.xml:3`) ← REST `POST /V1/acme/cart/items` (entry point webapi_rest, `app/code/Acme/Cart/etc/webapi.xml:3`) · [evidence](#ep:rest:POST:/V1/acme/cart/items)

### ACME-GREET-001 — Greeting API returns the configured greeting

Priority **high** · owner team-storefront · catalog `qa/greeting.yml:3`

**Steps**

1. Call GET /V1/acme/greeting as guest

**Expected**

- HTTP 200 with greeting text from config — source: spec SPEC-12

**Linked tests:** [`Acme\Greeting\Test\Unit\Model\DefaultGreeterTest`](#test:phpunit:Acme\Greeting\Test\Unit\Model\DefaultGreeterTest) (declared, not found in the index)

**Why:** `DefaultGreeter::greet()` changed (body changed, `app/code/Acme/Greeting/Model/DefaultGreeter.php:16`) ← `GreeterInterface::greet()` (di preference webapi_rest, `app/code/Acme/Greeting/etc/di.xml:4`) ← REST `GET /V1/acme/greeting` (entry point webapi_rest, `app/code/Acme/Greeting/etc/webapi.xml:4`) · [evidence](#ep:rest:GET:/V1/acme/greeting)

Also matched: `symbol: Acme\Greeting\Api\GreeterInterface::greet` → `GreeterInterface::greet()` (1 hop(s)) (inferred).

### CHECKOUT-CRON-001 — Checkout reminder

Priority **high** · catalog `qa/cart.yml:13`

**Why:** `DefaultGreeter::greet()` changed (body changed, `app/code/Acme/Greeting/Model/DefaultGreeter.php:16`) ← `GreeterInterface::greet()` (di preference crontab, `app/code/Acme/Greeting/etc/di.xml:4`) ← `Adder::add()` (call, `app/code/Acme/Cart/Model/Adder.php:19`) ← `Reminder::execute()` (call, `app/code/Acme/Checkout/Cron/Reminder.php:15`) ← cron `acme_checkout_reminder` (entry point crontab, `app/code/Acme/Checkout/etc/crontab.xml:4`) · [evidence](#ep:cron:acme_checkout_reminder)

### CART-MODULE-001 — Cart smoke test

Priority **medium** · catalog `qa/cart.yml:8`

**Why:** module `Acme_Cart` has a changed file or a reached entry point.

## Entry points without a scenario (3)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### SOAP (2)

- <a id="q:ep:soap:Acme\Cart\Api\CartItemManagementInterface::add"></a>SOAP `Acme\Cart\Api\CartItemManagementInterface::add` — inferred, 4 hop(s) · [evidence](#ep:soap:Acme\Cart\Api\CartItemManagementInterface::add)
  `DefaultGreeter::greet()` changed (body changed, `app/code/Acme/Greeting/Model/DefaultGreeter.php:16`) and SOAP `Acme\Cart\Api\CartItemManagementInterface::add` reaches it in 4 hop(s), inferred evidence, through its handler `CartItemManagementInterface::add()`.
- <a id="q:ep:soap:Acme\Greeting\Api\GreeterInterface::greet"></a>SOAP `Acme\Greeting\Api\GreeterInterface::greet` — inferred, 2 hop(s) · [evidence](#ep:soap:Acme\Greeting\Api\GreeterInterface::greet)
  `DefaultGreeter::greet()` changed (body changed, `app/code/Acme/Greeting/Model/DefaultGreeter.php:16`) and SOAP `Acme\Greeting\Api\GreeterInterface::greet` reaches it in 2 hop(s), inferred evidence, through its handler `GreeterInterface::greet()`.

### consumer (1)

- <a id="q:ep:consumer:acme.greeting.send"></a>consumer `acme.greeting.send` — inferred, 3 hop(s) · [evidence](#ep:consumer:acme.greeting.send)
  `DefaultGreeter::greet()` changed (body changed, `app/code/Acme/Greeting/Model/DefaultGreeter.php:16`) and consumer `acme.greeting.send` reaches it in 3 hop(s), inferred evidence, through its handler `SendConsumer::process()`.

## What changed

### Changed symbols (1)

| Change | Symbol | Location |
|---|---|---|
| body changed | <a id="sym:Acme\Greeting\Model\DefaultGreeter::greet()"></a>`Acme\Greeting\Model\DefaultGreeter::greet()` | `app/code/Acme/Greeting/Model/DefaultGreeter.php:16` |

## Linked automated tests (1)

Tests that statically reference the changed code, and tests a matched scenario declares.

- <a id="test:phpunit:Acme\Greeting\Test\Unit\Model\DefaultGreeterTest"></a>phpunit `Acme\Greeting\Test\Unit\Model\DefaultGreeterTest` — declared in the catalog, **not found in the index** · declared by [ACME-GREET-001](#scn:ACME-GREET-001)

## Evidence: entry points reached (6)

The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.

<details><summary><a id="ep:consumer:acme.greeting.send"></a>consumer <code>acme.greeting.send</code> · inferred · 3 hop(s) · Acme_Greeting</summary>

1. consumer → `SendConsumer::process()` — declared [global], proven — `app/code/Acme/Greeting/etc/queue_consumer.xml:4`
2. `SendConsumer::process()` → `Sender::send()` — call, inferred — `app/code/Acme/Greeting/Model/SendConsumer.php:13` (property $sender)
3. `Sender::send()` → `DefaultGreeter::greet()` — call, inferred — `app/code/Acme/Greeting/Model/Sender.php:13` (factory create() on property $greeterFactory)

</details>

<details><summary><a id="ep:cron:acme_checkout_reminder"></a>cron <code>acme_checkout_reminder</code> · inferred · 4 hop(s) · Acme_Checkout</summary>

1. cron → `Reminder::execute()` — declared [crontab], proven — `app/code/Acme/Checkout/etc/crontab.xml:4`
2. `Reminder::execute()` → `Adder::add()` — call, inferred — `app/code/Acme/Checkout/Cron/Reminder.php:15` (property $adder)
3. `Adder::add()` → `GreeterInterface::greet()` — call, inferred — `app/code/Acme/Cart/Model/Adder.php:19` (property $greeter)
4. `GreeterInterface::greet()` → `DefaultGreeter::greet()` — di preference [crontab], inferred — `app/code/Acme/Greeting/etc/di.xml:4`

</details>

<details><summary><a id="ep:rest:GET:/V1/acme/greeting"></a>REST <code>GET /V1/acme/greeting</code> · inferred · 2 hop(s) · Acme_Greeting</summary>

1. REST → `GreeterInterface::greet()` — declared [webapi_rest], proven — `app/code/Acme/Greeting/etc/webapi.xml:4`
2. `GreeterInterface::greet()` → `DefaultGreeter::greet()` — di preference [webapi_rest], inferred — `app/code/Acme/Greeting/etc/di.xml:4`

</details>

<details><summary><a id="ep:rest:POST:/V1/acme/cart/items"></a>REST <code>POST /V1/acme/cart/items</code> · inferred · 4 hop(s) · Acme_Cart</summary>

1. REST → `CartItemManagementInterface::add()` — declared [webapi_rest], proven — `app/code/Acme/Cart/etc/webapi.xml:3`
2. `CartItemManagementInterface::add()` → `Adder::add()` — di preference, inferred — `app/code/Acme/Cart/etc/di.xml:3`
3. `Adder::add()` → `GreeterInterface::greet()` — call, inferred — `app/code/Acme/Cart/Model/Adder.php:19` (property $greeter)
4. `GreeterInterface::greet()` → `DefaultGreeter::greet()` — di preference [webapi_rest], inferred — `app/code/Acme/Greeting/etc/di.xml:4`

</details>

<details><summary><a id="ep:soap:Acme\Cart\Api\CartItemManagementInterface::add"></a>SOAP <code>Acme\Cart\Api\CartItemManagementInterface::add</code> · inferred · 4 hop(s) · Acme_Cart</summary>

1. SOAP → `CartItemManagementInterface::add()` — declared [webapi_soap], inferred — `app/code/Acme/Cart/etc/webapi.xml:3` (SOAP exposes the webapi.xml service)
2. `CartItemManagementInterface::add()` → `Adder::add()` — di preference, inferred — `app/code/Acme/Cart/etc/di.xml:3`
3. `Adder::add()` → `GreeterInterface::greet()` — call, inferred — `app/code/Acme/Cart/Model/Adder.php:19` (property $greeter)
4. `GreeterInterface::greet()` → `DefaultGreeter::greet()` — di preference [webapi_soap], inferred — `app/code/Acme/Greeting/etc/di.xml:4`

</details>

<details><summary><a id="ep:soap:Acme\Greeting\Api\GreeterInterface::greet"></a>SOAP <code>Acme\Greeting\Api\GreeterInterface::greet</code> · inferred · 2 hop(s) · Acme_Greeting</summary>

1. SOAP → `GreeterInterface::greet()` — declared [webapi_soap], inferred — `app/code/Acme/Greeting/etc/webapi.xml:4` (SOAP exposes the webapi.xml service)
2. `GreeterInterface::greet()` → `DefaultGreeter::greet()` — di preference [webapi_soap], inferred — `app/code/Acme/Greeting/etc/di.xml:4`

</details>

## May also reach (2)

The trace passed code it could not follow further. Check these by hand:

- <a id="unr:head:app/code/Acme/Cart/Model/Adder.php:17:dynamic_method_name"></a>`Acme\Cart\Model\Adder::add()` `$this->$handler()` — dynamic method name — `app/code/Acme/Cart/Model/Adder.php:17`
- <a id="unr:head:app/code/Acme/Greeting/Model/DefaultGreeter.php:19:dynamic_event_name"></a>`Acme\Greeting\Model\DefaultGreeter::greet()` `$this->eventManager->dispatch($this->eventPrefix . '_after', ['name' => $name])` — dynamic event name — `app/code/Acme/Greeting/Model/DefaultGreeter.php:19`

## Possible callers the index could not prove (1 method name(s))

Calls with an unknown receiver type to a method of the same name as a traced method. Most specific first:

- `greet`() — 1 site(s), e.g. `$greeter->greet($name)` in `Acme\Cart\Model\Notifier::notify()` `app/code/Acme/Cart/Model/Notifier.php:9`

## Affected modules (3)

- **With a reached entry point (3):** Acme_Cart, Acme_Checkout, Acme_Greeting

## Coverage

Changed files 1 (1 php) · seeds 1 · unresolved on traced paths 2 · possible caller sites 1 · vendor: base tracked, head tracked

Catalog scenarios 4 · matched 4 · entry points without a scenario 3 · linked tests 1
