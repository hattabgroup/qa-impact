# Post-v0.1 Backlog

[Plan overview](README.md)

Integrations that publish results must be **idempotent**:
- Each publication carries a marker key `qa-impact:<project>:<mr_iid|env>` and the `result_hash` (sha256 of the canonical JSON without `run`).
- The publisher finds its previous item by the marker and updates it in place. It skips the update when the hash is unchanged and never creates duplicates.
- A retry is therefore always safe.

| Rank | Item | Adoption trigger | Prerequisite |
|---|---|---|---|
| 1 | GitLab MR comment (single, updated in place) | QA opens artifacts on more than 50% of MRs, or asks for inline visibility | JSON v1 frozen; project access token; marker as a hidden HTML comment in the note |
| 2 | Deeper Magento coverage (`_eventPrefix` events, virtualType arguments, GraphQL schema parsing, layout XML → block classes, publishers) | Stage 9 misses classified as "unsupported feature" | Support matrix; one evaluation MR per new feature |
| 3 | Jira updates after deployment (self-hosted, REST v2) | The deployed-range report is used for 4 consecutive weeks | Issue-key extraction from MR or commit; Jira PAT; entity property `qa-impact.result` holding the hash |
| 4 | GitHub Actions and PR comments | The first GitHub-hosted consumer, or the public repo gets external users | CI-agnostic CLI (8.6); GitHub context mapping; same marker scheme |
| 5 | Hakam consumes the versioned JSON | The Hakam team commits to an integration | JSON v1 published with a compatibility policy (minor = additive) |
| 6 | HTML report | Markdown checklists regularly exceed about 50 items, or QA needs filtering | JSON v1; renderer parity test reused |
| 7 | Optional AI-assisted wording of steps and questions | QA requests prose drafts | Opt-in flag; offline core unchanged; output labelled "AI-drafted"; no source sent without explicit config. Generated test cases shipped in 0.1.4 ([Stage 14](stage-14-test-cases.md)). |
| 8 | Additional framework adapters (for example Laravel, Symfony) | External demand with a contributor | Adapter API marked stable in v0.2. Laravel is planned for v0.2 ([plan](v0.2/README.md)). |
| 9 | A `widget` (or `cms`) entry point kind for widget templates placed in CMS content | Reports still partial because of widget templates after 0.1.2 | Result schema 1.2 (0.2); the `widget_template` edges of 0.1.2 |
| 10 | An MCP server, so an AI client (Claude Code, Claude Desktop) can search the store, read a report and save test cases | QA or developers ask for reports inside their AI client | The report store (0.1.1) and test cases (0.1.4); read-only tools first |
