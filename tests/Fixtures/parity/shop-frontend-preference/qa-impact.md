# QA Impact — 97d4a2e..749c88c (explicit)

**Status: COMPLETE** · 0 scenario(s) to run · 1 entry point(s) without a scenario · 1 entry point(s) reached · 1 changed symbol(s) · qa-impact @QA_IMPACT_VERSION@

> No scenario catalog is configured (`scenarios.catalogs`), so every reached entry point is listed under "Entry points without a scenario" with a question for QA.

## Scenarios to run (0)

No catalog scenario matches this change.

## Entry points without a scenario (1)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### HTTP (1)

- <a id="q:ep:http:frontend:acme_cart/index/add"></a>HTTP `frontend acme_cart/index/add` — inferred, 4 hop(s) · [evidence](#ep:http:frontend:acme_cart/index/add)
  `FriendlyGreeter::greet()` changed (body changed, `app/code/Acme/GreetingFriendly/Model/FriendlyGreeter.php:9`) and HTTP `frontend acme_cart/index/add` reaches it in 4 hop(s), inferred evidence, through its handler `Add::execute()`.

## What changed

### Changed symbols (1)

| Change | Symbol | Location |
|---|---|---|
| body changed | <a id="sym:Acme\GreetingFriendly\Model\FriendlyGreeter::greet()"></a>`Acme\GreetingFriendly\Model\FriendlyGreeter::greet()` | `app/code/Acme/GreetingFriendly/Model/FriendlyGreeter.php:9` |

## Evidence: entry points reached (1)

The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.

<details><summary><a id="ep:http:frontend:acme_cart/index/add"></a>HTTP <code>frontend acme_cart/index/add</code> · inferred · 4 hop(s) · Acme_Cart</summary>

1. HTTP → `Add::execute()` — declared [frontend], inferred — `app/code/Acme/Cart/Controller/Index/Add.php:7` (route acme_cart (app/code/Acme/Cart/etc/frontend/routes.xml:4) + controller naming convention)
2. `Add::execute()` → `Adder::add()` — call, inferred — `app/code/Acme/Cart/Controller/Index/Add.php:15` (property $adder)
3. `Adder::add()` → `GreeterInterface::greet()` — call, inferred — `app/code/Acme/Cart/Model/Adder.php:19` (property $greeter)
4. `GreeterInterface::greet()` → `FriendlyGreeter::greet()` — di preference [frontend], inferred — `app/code/Acme/GreetingFriendly/etc/frontend/di.xml:4`

</details>

## May also reach (1)

The trace passed code it could not follow further. Check these by hand:

- <a id="unr:head:app/code/Acme/Cart/Model/Adder.php:17:dynamic_method_name"></a>`Acme\Cart\Model\Adder::add()` `$this->$handler()` — dynamic method name — `app/code/Acme/Cart/Model/Adder.php:17`

## Possible callers the index could not prove (1 method name(s))

Calls with an unknown receiver type to a method of the same name as a traced method. Most specific first:

- `greet`() — 1 site(s), e.g. `$greeter->greet($name)` in `Acme\Cart\Model\Notifier::notify()` `app/code/Acme/Cart/Model/Notifier.php:9`

## Affected modules (3)

- **With a reached entry point (1):** Acme_Cart
- **Changed, no entry point reached (1):** Acme_GreetingFriendly
- **Passed through by a trace only (1):** Acme_Checkout

## Coverage

Changed files 1 (1 php) · seeds 1 · unresolved on traced paths 1 · possible caller sites 1 · vendor: base tracked, head tracked

Catalog scenarios 0 · matched 0 · entry points without a scenario 1 · linked tests 0
