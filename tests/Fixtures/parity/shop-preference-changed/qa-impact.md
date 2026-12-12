# QA Impact — 97d4a2e..1ef6a0f (explicit)

**Status: COMPLETE** · 0 scenario(s) to run · 2 entry point(s) without a scenario · 2 entry point(s) reached · 0 changed symbol(s) · qa-impact @QA_IMPACT_VERSION@

> No scenario catalog is configured (`scenarios.catalogs`), so every reached entry point is listed under "Entry points without a scenario" with a question for QA.

## Scenarios to run (0)

No catalog scenario matches this change.

## Entry points without a scenario (2)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### REST (1)

- <a id="q:ep:rest:POST:/V1/acme/cart/items"></a>REST `POST /V1/acme/cart/items` — inferred, 2 hop(s) · [evidence](#ep:rest:POST:/V1/acme/cart/items)
  `CartItemManagementInterface` changed (di preference removed, `app/code/Acme/Cart/etc/di.xml:3`) and REST `POST /V1/acme/cart/items` reaches it in 2 hop(s), inferred evidence, through its handler `CartItemManagementInterface::add()`. 1 other change(s) reach it too.

### SOAP (1)

- <a id="q:ep:soap:Acme\Cart\Api\CartItemManagementInterface::add"></a>SOAP `Acme\Cart\Api\CartItemManagementInterface::add` — inferred, 2 hop(s) · [evidence](#ep:soap:Acme\Cart\Api\CartItemManagementInterface::add)
  `CartItemManagementInterface` changed (di preference removed, `app/code/Acme/Cart/etc/di.xml:3`) and SOAP `Acme\Cart\Api\CartItemManagementInterface::add` reaches it in 2 hop(s), inferred evidence, through its handler `CartItemManagementInterface::add()`. 1 other change(s) reach it too.

## What changed

### Changed symbols (0)

No PHP symbol changed.

### Configuration changes (2)

- <a id="cfg:di_preference:Acme\Cart\Api\CartItemManagementInterface→Acme\Cart\Model\Adder@*:removed"></a>removed di preference `Acme\Cart\Api\CartItemManagementInterface` → `Acme\Cart\Model\Adder` [*] — `app/code/Acme/Cart/etc/di.xml:3`
- <a id="cfg:di_preference:Acme\Cart\Api\CartItemManagementInterface→Acme\Cart\Model\Notifier@*:added"></a>added di preference `Acme\Cart\Api\CartItemManagementInterface` → `Acme\Cart\Model\Notifier` [*] — `app/code/Acme/Cart/etc/di.xml:3`

## Evidence: entry points reached (2)

The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.

<details><summary><a id="ep:rest:POST:/V1/acme/cart/items"></a>REST <code>POST /V1/acme/cart/items</code> · inferred · 2 hop(s) · Acme_Cart</summary>

1. REST → `CartItemManagementInterface::add()` — declared [webapi_rest], proven — `app/code/Acme/Cart/etc/webapi.xml:3`
2. `CartItemManagementInterface::add()` → `CartItemManagementInterface` — member, inferred — `app/code/Acme/Cart/Api/CartItemManagementInterface.php:7`

Also reached from 1 other change(s): `CartItemManagementInterface (di preference added)`.

</details>

<details><summary><a id="ep:soap:Acme\Cart\Api\CartItemManagementInterface::add"></a>SOAP <code>Acme\Cart\Api\CartItemManagementInterface::add</code> · inferred · 2 hop(s) · Acme_Cart</summary>

1. SOAP → `CartItemManagementInterface::add()` — declared [webapi_soap], inferred — `app/code/Acme/Cart/etc/webapi.xml:3` (SOAP exposes the webapi.xml service)
2. `CartItemManagementInterface::add()` → `CartItemManagementInterface` — member, inferred — `app/code/Acme/Cart/Api/CartItemManagementInterface.php:7`

Also reached from 1 other change(s): `CartItemManagementInterface (di preference added)`.

</details>

## Affected modules (1)

- **With a reached entry point (1):** Acme_Cart

## Coverage

Changed files 1 (1 configuration) · seeds 2 · unresolved on traced paths 0 · possible caller sites 0 · vendor: base tracked, head tracked

Catalog scenarios 0 · matched 0 · entry points without a scenario 2 · linked tests 0
