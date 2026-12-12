# QA Impact — 97d4a2e..1b9c47d (explicit)

**Status: COMPLETE** · 0 scenario(s) to run · 1 entry point(s) without a scenario · 1 entry point(s) reached · 0 changed symbol(s) · qa-impact @QA_IMPACT_VERSION@

> No scenario catalog is configured (`scenarios.catalogs`), so every reached entry point is listed under "Entry points without a scenario" with a question for QA.

## Scenarios to run (0)

No catalog scenario matches this change.

## Entry points without a scenario (1)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### consumer (1)

- <a id="q:ep:consumer:acme.greeting.send"></a>consumer `acme.greeting.send` — inferred, 2 hop(s) · [evidence](#ep:consumer:acme.greeting.send)
  `Sender::send()` changed (plugin removed, `app/code/Acme/Greeting/etc/di.xml:10`) and consumer `acme.greeting.send` reaches it in 2 hop(s), inferred evidence, through its handler `SendConsumer::process()`.

## What changed

### Changed symbols (0)

No PHP symbol changed.

### Configuration changes (2)

- <a id="cfg:plugin:Acme\Greeting\Model\Sender→Acme\Greeting\Plugin\SenderAuditPlugin@*:removed"></a>removed plugin `Acme\Greeting\Model\Sender` → `Acme\Greeting\Plugin\SenderAuditPlugin` [*] — `app/code/Acme/Greeting/etc/di.xml:10` (plugin acme_sender_audit)
- <a id="cfg:plugin:Acme\Greeting\Model\Sender::send()→Acme\Greeting\Plugin\AbstractAuditPlugin::afterSend()@*:removed"></a>removed plugin `Acme\Greeting\Model\Sender::send()` → `Acme\Greeting\Plugin\AbstractAuditPlugin::afterSend()` [*] — `app/code/Acme/Greeting/etc/di.xml:10` (after plugin acme_sender_audit, method inherited by Acme\Greeting\Plugin\SenderAuditPlugin)

## Evidence: entry points reached (1)

The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.

<details><summary><a id="ep:consumer:acme.greeting.send"></a>consumer <code>acme.greeting.send</code> · inferred · 2 hop(s) · Acme_Greeting</summary>

1. consumer → `SendConsumer::process()` — declared [global], proven — `app/code/Acme/Greeting/etc/queue_consumer.xml:4`
2. `SendConsumer::process()` → `Sender::send()` — call, inferred — `app/code/Acme/Greeting/Model/SendConsumer.php:13` (property $sender)

</details>

## Affected modules (1)

- **With a reached entry point (1):** Acme_Greeting

## Coverage

Changed files 1 (1 configuration) · seeds 1 · unresolved on traced paths 0 · possible caller sites 0 · vendor: base tracked, head tracked

Catalog scenarios 0 · matched 0 · entry points without a scenario 1 · linked tests 0
