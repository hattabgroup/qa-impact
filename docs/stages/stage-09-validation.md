# Stage 9: Validation across different changes

**Status:** Done (see [Progress](#progress-2026-12-07))  
[← Stage 8](stage-08-gitlab-ci-deployments.md) · [Plan overview](README.md) · [Stage 10 →](stage-10-open-source-release.md)

**Objective.** Use automated tests per stage (already in the definitions of done) plus an empirical evaluation on real history, with release thresholds the team can measure.

**Dependencies.** S1–S8 for the evaluation. Test infrastructure runs from S1.

**Owner.** QA lead for labelling and Eng B for the harness. **Estimate:** 6–9 days (QA 3–4, Eng 3–5).

**Test layers, continuous from S1**
- Unit tests per class.
- Integration tests built on `TempGitRepo`.
- Adapter fixtures under `tests/Fixtures/<capability>/`. Each fixture is named after the capability it proves, such as `php/renamed-method`, `php/shared-interface`, `magento/area-override`, `magento/disabled-plugin` or `impact/cycle`.
- JSON-schema validation of every emitted result.
- A determinism test that runs everything twice and compares the output.
- **Development fixtures never contain evaluation MRs.**

**Evaluation corpus.** About 10 historical MRs from the internal Magento project, stored in a **private** repo `qa-impact-eval` as a manifest `mrs.yml` with base and head SHAs and a category.

| Category | Count |
|---|---|
| PHP-only, single module | 2 |
| PHP-only, cross-module (interface/caller) | 1 |
| XML-only (di.xml preference or plugin) | 2 |
| webapi.xml or route change | 1 |
| Refactor (class move, method rename) | 2 |
| Missing dependency (`composer.lock` bump, or vendor not indexed) | 1 |
| Mixed PHP, template and JS | 1 |

**Protocol**
1. Before the tool is run on an MR, the QA lead labels the expected scenarios (from the pilot catalog) and the expected entry points (free text, mapped to `ep:*` IDs afterwards). The labels are committed with a timestamp.
2. A second QA labeller covers at least 3 MRs, and disagreements are adjudicated.
3. Run the tool twice: cold (empty cache) and warm (base snapshot cached).
4. The script `eval/score.php` compares the JSON against the labels.

**Metrics and proposed v0.1 release thresholds**

| Metric | Definition | Threshold |
|---|---|---|
| Entry-point recall | labelled EPs reported ÷ labelled EPs | ≥ 0.85 |
| Scenario recall | labelled scenarios matched ÷ labelled | ≥ 0.80 |
| Scenario precision | matched and labelled ÷ matched | ≥ 0.60 |
| Missed high or critical scenarios | count across the corpus | ≤ 1, and 0 **silent** |
| Silent misses | misses not explained by any `unresolved`, `partial` reason or `module`-level flag in the report | 0 |
| Checklist prep time | median QA minutes per MR, manual baseline versus with report (timed by QA) | ≥ 30% reduction |
| Runtime, warm | p95 wall clock in CI | ≤ 2 min |
| Runtime, cold | p95, including vendor indexing | ≤ 15 min |

A silent miss is a scenario the tool should have caught with no warning in the report that it might be missing.

**Negative check.** A deliberately broken build of the tool, with plugin edges disabled, must fail the thresholds on the XML-only MRs. This proves the harness can detect regressions.

**Definition of done.**
- The scored report `eval/results-v0.1.md` (private) exists.
- Every miss is classified as bug, unsupported feature or labelling error.
- The thresholds pass, or the release is gated per D10.

## Progress (2026-12-07)

The QA lead validated QA Impact's reports on real deploys across several internal projects, and approved them for v0.1.0. Internal code, merge requests and results stay out of this repository.
