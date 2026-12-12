# QA Impact — 97d4a2e..0968f03 (explicit)

**Status: COMPLETE** · 0 scenario(s) to run · 1 entry point(s) without a scenario · 1 entry point(s) reached · 0 changed symbol(s) · qa-impact @QA_IMPACT_VERSION@

> No scenario catalog is configured (`scenarios.catalogs`), so every reached entry point is listed under "Entry points without a scenario" with a question for QA.

## Scenarios to run (0)

No catalog scenario matches this change.

## Entry points without a scenario (1)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### cron (1)

- <a id="q:ep:cron:acme_checkout_reminder"></a>cron `acme_checkout_reminder` — proven, 1 hop(s) · [evidence](#ep:cron:acme_checkout_reminder)
  The definition of cron `acme_checkout_reminder` changed (removed, `app/code/Acme/Checkout/etc/crontab.xml:4`).

## What changed

### Changed symbols (0)

No PHP symbol changed.

## Evidence: entry points reached (1)

The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.

<details><summary><a id="ep:cron:acme_checkout_reminder"></a>cron <code>acme_checkout_reminder</code> · proven · 1 hop(s) · Acme_Checkout</summary>

1. cron → `Reminder::execute()` — declared [crontab], proven — `app/code/Acme/Checkout/etc/crontab.xml:4`

</details>

## Affected modules (1)

- **With a reached entry point (1):** Acme_Checkout

## Coverage

Changed files 1 (1 configuration) · seeds 1 · unresolved on traced paths 0 · possible caller sites 0 · vendor: base tracked, head tracked

Catalog scenarios 0 · matched 0 · entry points without a scenario 1 · linked tests 0
