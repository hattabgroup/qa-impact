# QA Impact — 97d4a2e..69a986c (explicit)

**Status: COMPLETE** · 0 scenario(s) to run · 7 entry point(s) without a scenario · 7 entry point(s) reached · 1 changed symbol(s) · qa-impact @QA_IMPACT_VERSION@

> No scenario catalog is configured (`scenarios.catalogs`), so every reached entry point is listed under "Entry points without a scenario" with a question for QA.

## Scenarios to run (0)

No catalog scenario matches this change.

## Entry points without a scenario (7)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### REST (2)

- <a id="q:ep:rest:GET:/V1/acme/greeting"></a>REST `GET /V1/acme/greeting` — proven, 2 hop(s) · [evidence](#ep:rest:GET:/V1/acme/greeting)
  `LoggingPlugin::aroundGreet()` changed (body changed, `app/code/Acme/Greeting/Plugin/LoggingPlugin.php:9`) and REST `GET /V1/acme/greeting` reaches it in 2 hop(s), proven evidence, through its handler `GreeterInterface::greet()`.
- <a id="q:ep:rest:POST:/V1/acme/cart/items"></a>REST `POST /V1/acme/cart/items` — inferred, 4 hop(s) · [evidence](#ep:rest:POST:/V1/acme/cart/items)
  `LoggingPlugin::aroundGreet()` changed (body changed, `app/code/Acme/Greeting/Plugin/LoggingPlugin.php:9`) and REST `POST /V1/acme/cart/items` reaches it in 4 hop(s), inferred evidence, through its handler `CartItemManagementInterface::add()`.

### SOAP (2)

- <a id="q:ep:soap:Acme\Cart\Api\CartItemManagementInterface::add"></a>SOAP `Acme\Cart\Api\CartItemManagementInterface::add` — inferred, 4 hop(s) · [evidence](#ep:soap:Acme\Cart\Api\CartItemManagementInterface::add)
  `LoggingPlugin::aroundGreet()` changed (body changed, `app/code/Acme/Greeting/Plugin/LoggingPlugin.php:9`) and SOAP `Acme\Cart\Api\CartItemManagementInterface::add` reaches it in 4 hop(s), inferred evidence, through its handler `CartItemManagementInterface::add()`.
- <a id="q:ep:soap:Acme\Greeting\Api\GreeterInterface::greet"></a>SOAP `Acme\Greeting\Api\GreeterInterface::greet` — inferred, 2 hop(s) · [evidence](#ep:soap:Acme\Greeting\Api\GreeterInterface::greet)
  `LoggingPlugin::aroundGreet()` changed (body changed, `app/code/Acme/Greeting/Plugin/LoggingPlugin.php:9`) and SOAP `Acme\Greeting\Api\GreeterInterface::greet` reaches it in 2 hop(s), inferred evidence, through its handler `GreeterInterface::greet()`.

### HTTP (1)

- <a id="q:ep:http:frontend:acme_cart/index/add"></a>HTTP `frontend acme_cart/index/add` — inferred, 4 hop(s) · [evidence](#ep:http:frontend:acme_cart/index/add)
  `LoggingPlugin::aroundGreet()` changed (body changed, `app/code/Acme/Greeting/Plugin/LoggingPlugin.php:9`) and HTTP `frontend acme_cart/index/add` reaches it in 4 hop(s), inferred evidence, through its handler `Add::execute()`.

### consumer (1)

- <a id="q:ep:consumer:acme.greeting.send"></a>consumer `acme.greeting.send` — inferred, 4 hop(s) · [evidence](#ep:consumer:acme.greeting.send)
  `LoggingPlugin::aroundGreet()` changed (body changed, `app/code/Acme/Greeting/Plugin/LoggingPlugin.php:9`) and consumer `acme.greeting.send` reaches it in 4 hop(s), inferred evidence, through its handler `SendConsumer::process()`.

### cron (1)

- <a id="q:ep:cron:acme_checkout_reminder"></a>cron `acme_checkout_reminder` — inferred, 4 hop(s) · [evidence](#ep:cron:acme_checkout_reminder)
  `LoggingPlugin::aroundGreet()` changed (body changed, `app/code/Acme/Greeting/Plugin/LoggingPlugin.php:9`) and cron `acme_checkout_reminder` reaches it in 4 hop(s), inferred evidence, through its handler `Reminder::execute()`.

## What changed

### Changed symbols (1)

| Change | Symbol | Location |
|---|---|---|
| body changed | <a id="sym:Acme\Greeting\Plugin\LoggingPlugin::aroundGreet()"></a>`Acme\Greeting\Plugin\LoggingPlugin::aroundGreet()` | `app/code/Acme/Greeting/Plugin/LoggingPlugin.php:9` |

## Evidence: entry points reached (7)

The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.

<details><summary><a id="ep:consumer:acme.greeting.send"></a>consumer <code>acme.greeting.send</code> · inferred · 4 hop(s) · Acme_Greeting</summary>

1. consumer → `SendConsumer::process()` — declared [global], proven — `app/code/Acme/Greeting/etc/queue_consumer.xml:4`
2. `SendConsumer::process()` → `Sender::send()` — call, inferred — `app/code/Acme/Greeting/Model/SendConsumer.php:13` (property $sender)
3. `Sender::send()` → `DefaultGreeter::greet()` — call, inferred — `app/code/Acme/Greeting/Model/Sender.php:13` (factory create() on property $greeterFactory)
4. `DefaultGreeter::greet()` → `LoggingPlugin::aroundGreet()` — plugin [global], inferred — `app/code/Acme/Greeting/etc/di.xml:6` (around plugin acme_logging, sortOrder 10 declared on Acme\Greeting\Api\GreeterInterface)

</details>

<details><summary><a id="ep:cron:acme_checkout_reminder"></a>cron <code>acme_checkout_reminder</code> · inferred · 4 hop(s) · Acme_Checkout</summary>

1. cron → `Reminder::execute()` — declared [crontab], proven — `app/code/Acme/Checkout/etc/crontab.xml:4`
2. `Reminder::execute()` → `Adder::add()` — call, inferred — `app/code/Acme/Checkout/Cron/Reminder.php:15` (property $adder)
3. `Adder::add()` → `GreeterInterface::greet()` — call, inferred — `app/code/Acme/Cart/Model/Adder.php:19` (property $greeter)
4. `GreeterInterface::greet()` → `LoggingPlugin::aroundGreet()` — plugin [crontab], proven — `app/code/Acme/Greeting/etc/di.xml:6` (around plugin acme_logging, sortOrder 10; inherited from global configuration)

</details>

<details><summary><a id="ep:http:frontend:acme_cart/index/add"></a>HTTP <code>frontend acme_cart/index/add</code> · inferred · 4 hop(s) · Acme_Cart</summary>

1. HTTP → `Add::execute()` — declared [frontend], inferred — `app/code/Acme/Cart/Controller/Index/Add.php:7` (route acme_cart (app/code/Acme/Cart/etc/frontend/routes.xml:4) + controller naming convention)
2. `Add::execute()` → `Adder::add()` — call, inferred — `app/code/Acme/Cart/Controller/Index/Add.php:15` (property $adder)
3. `Adder::add()` → `GreeterInterface::greet()` — call, inferred — `app/code/Acme/Cart/Model/Adder.php:19` (property $greeter)
4. `GreeterInterface::greet()` → `LoggingPlugin::aroundGreet()` — plugin [frontend], proven — `app/code/Acme/Greeting/etc/di.xml:6` (around plugin acme_logging, sortOrder 10; inherited from global configuration)

</details>

<details><summary><a id="ep:rest:GET:/V1/acme/greeting"></a>REST <code>GET /V1/acme/greeting</code> · proven · 2 hop(s) · Acme_Greeting</summary>

1. REST → `GreeterInterface::greet()` — declared [webapi_rest], proven — `app/code/Acme/Greeting/etc/webapi.xml:4`
2. `GreeterInterface::greet()` → `LoggingPlugin::aroundGreet()` — plugin [webapi_rest], proven — `app/code/Acme/Greeting/etc/di.xml:6` (around plugin acme_logging, sortOrder 10; inherited from global configuration)

</details>

<details><summary><a id="ep:rest:POST:/V1/acme/cart/items"></a>REST <code>POST /V1/acme/cart/items</code> · inferred · 4 hop(s) · Acme_Cart</summary>

1. REST → `CartItemManagementInterface::add()` — declared [webapi_rest], proven — `app/code/Acme/Cart/etc/webapi.xml:3`
2. `CartItemManagementInterface::add()` → `Adder::add()` — di preference, inferred — `app/code/Acme/Cart/etc/di.xml:3`
3. `Adder::add()` → `GreeterInterface::greet()` — call, inferred — `app/code/Acme/Cart/Model/Adder.php:19` (property $greeter)
4. `GreeterInterface::greet()` → `LoggingPlugin::aroundGreet()` — plugin [webapi_rest], proven — `app/code/Acme/Greeting/etc/di.xml:6` (around plugin acme_logging, sortOrder 10; inherited from global configuration)

</details>

<details><summary><a id="ep:soap:Acme\Cart\Api\CartItemManagementInterface::add"></a>SOAP <code>Acme\Cart\Api\CartItemManagementInterface::add</code> · inferred · 4 hop(s) · Acme_Cart</summary>

1. SOAP → `CartItemManagementInterface::add()` — declared [webapi_soap], inferred — `app/code/Acme/Cart/etc/webapi.xml:3` (SOAP exposes the webapi.xml service)
2. `CartItemManagementInterface::add()` → `Adder::add()` — di preference, inferred — `app/code/Acme/Cart/etc/di.xml:3`
3. `Adder::add()` → `GreeterInterface::greet()` — call, inferred — `app/code/Acme/Cart/Model/Adder.php:19` (property $greeter)
4. `GreeterInterface::greet()` → `LoggingPlugin::aroundGreet()` — plugin [webapi_soap], proven — `app/code/Acme/Greeting/etc/di.xml:6` (around plugin acme_logging, sortOrder 10; inherited from global configuration)

</details>

<details><summary><a id="ep:soap:Acme\Greeting\Api\GreeterInterface::greet"></a>SOAP <code>Acme\Greeting\Api\GreeterInterface::greet</code> · inferred · 2 hop(s) · Acme_Greeting</summary>

1. SOAP → `GreeterInterface::greet()` — declared [webapi_soap], inferred — `app/code/Acme/Greeting/etc/webapi.xml:4` (SOAP exposes the webapi.xml service)
2. `GreeterInterface::greet()` → `LoggingPlugin::aroundGreet()` — plugin [webapi_soap], proven — `app/code/Acme/Greeting/etc/di.xml:6` (around plugin acme_logging, sortOrder 10; inherited from global configuration)

</details>

## May also reach (3)

The trace passed code it could not follow further. Check these by hand:

- <a id="unr:head:app/code/Acme/Cart/Model/Adder.php:17:dynamic_method_name"></a>`Acme\Cart\Model\Adder::add()` `$this->$handler()` — dynamic method name — `app/code/Acme/Cart/Model/Adder.php:17`
- <a id="unr:head:app/code/Acme/Greeting/Model/DefaultGreeter.php:19:dynamic_event_name"></a>`Acme\Greeting\Model\DefaultGreeter::greet()` `$this->eventManager->dispatch($this->eventPrefix . '_after', ['name' => $name])` — dynamic event name — `app/code/Acme/Greeting/Model/DefaultGreeter.php:19`
- <a id="unr:head:app/code/Acme/Greeting/Plugin/LoggingPlugin.php:12:dynamic_function"></a>`Acme\Greeting\Plugin\LoggingPlugin::aroundGreet()` `$proceed($name)` — dynamic function — `app/code/Acme/Greeting/Plugin/LoggingPlugin.php:12`

## Possible callers the index could not prove (1 method name(s))

Calls with an unknown receiver type to a method of the same name as a traced method. Most specific first:

- `greet`() — 1 site(s), e.g. `$greeter->greet($name)` in `Acme\Cart\Model\Notifier::notify()` `app/code/Acme/Cart/Model/Notifier.php:9`

## Affected modules (4)

- **With a reached entry point (3):** Acme_Cart, Acme_Checkout, Acme_Greeting
- **Passed through by a trace only (1):** Acme_GreetingFriendly

## Coverage

Changed files 1 (1 php) · seeds 1 · unresolved on traced paths 3 · possible caller sites 1 · vendor: base tracked, head tracked

Catalog scenarios 0 · matched 0 · entry points without a scenario 7 · linked tests 0
