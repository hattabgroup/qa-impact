# QA Impact — 97d4a2e..9bed9dd (explicit)

**Status: COMPLETE** · 0 scenario(s) to run · 1 entry point(s) without a scenario · 1 entry point(s) reached · 1 changed symbol(s) · qa-impact @QA_IMPACT_VERSION@

> No scenario catalog is configured (`scenarios.catalogs`), so every reached entry point is listed under "Entry points without a scenario" with a question for QA.

## Scenarios to run (0)

No catalog scenario matches this change.

## Entry points without a scenario (1)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### HTTP (1)

- <a id="q:ep:http:adminhtml:acme_greeting/message/index"></a>HTTP `adminhtml acme_greeting/message/index` — inferred, 1 hop(s) · [evidence](#ep:http:adminhtml:acme_greeting/message/index)
  `Index::execute()` changed (body changed, `app/code/Acme/Greeting/Controller/Adminhtml/Message/Index.php:7`) and HTTP `adminhtml acme_greeting/message/index` reaches it in 1 hop(s), inferred evidence.

## What changed

### Changed symbols (1)

| Change | Symbol | Location |
|---|---|---|
| body changed | <a id="sym:Acme\Greeting\Controller\Adminhtml\Message\Index::execute()"></a>`Acme\Greeting\Controller\Adminhtml\Message\Index::execute()` | `app/code/Acme/Greeting/Controller/Adminhtml/Message/Index.php:7` |

## Evidence: entry points reached (1)

The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.

<details><summary><a id="ep:http:adminhtml:acme_greeting/message/index"></a>HTTP <code>adminhtml acme_greeting/message/index</code> · inferred · 1 hop(s) · Acme_Greeting</summary>

1. HTTP → `Index::execute()` — declared [adminhtml], inferred — `app/code/Acme/Greeting/Controller/Adminhtml/Message/Index.php:5` (route acme_greeting (app/code/Acme/Greeting/etc/adminhtml/routes.xml:4) + controller naming convention)

</details>

## Affected modules (1)

- **With a reached entry point (1):** Acme_Greeting

## Coverage

Changed files 1 (1 php) · seeds 1 · unresolved on traced paths 0 · possible caller sites 0 · vendor: base tracked, head tracked

Catalog scenarios 0 · matched 0 · entry points without a scenario 1 · linked tests 0
