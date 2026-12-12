# QA Impact — eef86c0..65958e8 (explicit)

**Status: COMPLETE** · 0 scenario(s) to run · 1 entry point(s) without a scenario · 1 entry point(s) reached · 1 changed symbol(s) · qa-impact @QA_IMPACT_VERSION@

> No scenario catalog is configured (`scenarios.catalogs`), so every reached entry point is listed under "Entry points without a scenario" with a question for QA.

## Scenarios to run (0)

No catalog scenario matches this change.

## Entry points without a scenario (1)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### cron (1)

- <a id="q:ep:cron:report_build"></a>cron `report_build` — inferred, 4 hop(s) · [evidence](#ep:cron:report_build)
  `ReportLogger` changed (body changed, `app/code/Acme/Shapes/Plugin/ReportLogger.php:7`) and cron `report_build` reaches it in 4 hop(s), inferred evidence, through its handler `ReportBuild::execute()`.

## What changed

### Changed symbols (1)

| Change | Symbol | Location |
|---|---|---|
| body changed | <a id="sym:Acme\Shapes\Plugin\ReportLogger::$prefix"></a>`Acme\Shapes\Plugin\ReportLogger::$prefix` | `app/code/Acme/Shapes/Plugin/ReportLogger.php:7` |

## Evidence: entry points reached (1)

The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.

<details><summary><a id="ep:cron:report_build"></a>cron <code>report_build</code> · inferred · 4 hop(s) · Acme_Shapes</summary>

1. cron → `ReportBuild::execute()` — declared [crontab], proven — `app/code/Acme/Shapes/etc/crontab.xml:11`
2. `ReportBuild::execute()` → `Report::build()` — call, inferred — `app/code/Acme/Shapes/Cron/ReportBuild.php:13` (property $shape)
3. `Report::build()` → `ReportLogger::beforeBuild()` — plugin, proven — `app/code/Acme/Shapes/etc/di.xml:3` (before plugin log)
4. `ReportLogger::beforeBuild()` → `ReportLogger` — member, inferred — `app/code/Acme/Shapes/Plugin/ReportLogger.php:9`

</details>

## Affected modules (1)

- **With a reached entry point (1):** Acme_Shapes

## Coverage

Changed files 1 (1 php) · seeds 1 · unresolved on traced paths 0 · possible caller sites 0 · vendor: base none, head none

Catalog scenarios 0 · matched 0 · entry points without a scenario 1 · linked tests 0
