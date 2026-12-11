# Stage 14: Test cases from a report (0.1.4)

**Status:** In progress: 0.1.4 is prepared, and a generation with Claude on the example report worked; turning it on for the team's dashboard remains  
[← Stage 13](stage-13-vendor-package-diff.md) · [Plan overview](README.md)

**Objective.** A QA team member opens a report on the dashboard and clicks **Generate test cases**. An AI model reads the report and writes test cases, which are saved in the report, shown on its page and downloadable as JSON, Markdown or CSV.

**Dependencies.** S11 (report store and dashboard; the store already had `has_test_cases`).

**Decisions.**
- **Any provider, one at a time.** Claude through Anthropic's official PHP SDK is the default. Any OpenAI-compatible Chat Completions API also works: OpenAI, Gemini, OpenRouter, Azure OpenAI, or a local model. An MCP server was considered and moved to the backlog: MCP lets an AI client call the tool, while here the tool calls a model.
- **A password guards the button only.** Reading and downloading stay as open as the rest of the dashboard.
- **Regenerate replaces.** Only the latest test cases are kept; the form asks for a confirmation first.
- **Opt-in.** Without `QA_IMPACT_GENERATE_PASSWORD`, the dashboard is the same as in 0.1.3. The analysis, the JSON result (schema 1.1) and the index don't change.
- **No source code is sent.** The model gets the report's facts: paths, symbol names, evidence paths, configuration changes, commit messages and merge request titles.

| ID | Task |
|---|---|
| 14.1 | `ReportDigest`: the report for the model. Commits, merge requests, changed files and symbols, configuration changes, existing scenarios, partial reasons, and each entry point with its shortest evidence path. At most 60 entry points (strongest and nearest first); paths over 8 steps keep their first and last 4. What is left out is recorded. |
| 14.2 | The system prompt (`resources/prompts/test-cases.md`) and `TestCaseSet`: the answer's JSON Schema (strict: every property required, no others) and its checks: types, priorities, non-empty steps, an entry point or a file per case, and only the report's entry point ids. |
| 14.3 | `Writer` with two providers. `AnthropicWriter`: the SDK's beta messages stream with `MessageAccumulator`, adaptive thinking, effort (default `high`), structured output, server-side fallbacks (`fallbacks: "default"`), and `stop_reason` checks for refusals and cut-off answers. `OpenAiCompatibleWriter`: `response_format` `json_schema`, then `json_object` with the schema in the instructions when the provider rejects it. |
| 14.4 | `Generator`: digest, prompt, answer, checks; one retry with the reasons; the `test-cases.json` document with the report's SHA-256, the model, the time, the attempts and the token usage (`resources/schema/qa-test-cases.v1.json`). `Renderer`: Markdown grouped by entry point and type, and CSV with numbered steps, a byte order mark, and no formulas. |
| 14.5 | `ReportStore`: a status file per report, claimed under a lock, so one generation runs at a time; a generation older than 15 minutes counts as failed; `saveTestCases` writes the three files atomically and sets `has_test_cases`. |
| 14.6 | `qa-impact reports:test-cases --store --report [--replace]`. The dashboard runs it detached, so the request returns at once. |
| 14.7 | Dashboard: `POST /r/<project>/<id>/test-cases` (same-origin check, password with `hash_equals` and a one-second wait when wrong, `replace=1` when test cases exist), a 303 back to the report. The report page's **Test cases** section: the running generation with a meta refresh (no script), the last error, the test cases and their downloads, and the form. A **Test cases** column in the list. `Referrer-Policy: same-origin`, so browsers send the origin with the form. |
| 14.8 | Packaging: `anthropic-ai/sdk` and `guzzlehttp/guzzle`; the image checks `curl` and `openssl`. Docs: [test-cases.md](../test-cases.md), [dashboard.md](../dashboard.md), the CHANGELOG. |

**Tests.**
- `GeneratorTest`: the digest of the acme-shop report (commit messages, evidence steps, the scenario); a large report cut down, weakest evidence first; a saved document valid against the schema, naming the entry points without test cases; a rejected answer asked for again with the reasons; two rejected answers fail; a report with nothing to test is refused without a request; a fenced answer; a case without an entry point or a file.
- `WritersTest`, with recorded HTTP answers and no network: the Claude request (stream, fallbacks and their beta header, adaptive thinking, effort, the schema, the system prompt) and its reply; a refusal and a cut-off answer; an API error; an OpenAI-compatible request with the schema and the bearer key; the JSON mode retry for a provider without `json_schema`; rate limits, refusals and cut-off answers; the Azure `api-key` header; the settings from the environment, and the Anthropic key never going to another provider.
- `RendererTest`: grouping and order, escaped model text, the CSV.
- `ReportStoreTest`: one generation at a time, a failure, a stale generation, saving.
- `DashboardTest`: no password, no button, and a POST is refused; the right password starts one generation, and a second click is refused; a wrong password or another site's form starts nothing; saved test cases are shown and downloaded, and replaced only when ticked; a failure is shown with the button.
- `ReportsTestCasesCommandTest`: saving, `--replace`, a failure recorded for the dashboard, a missing provider setting.
- By hand: the dashboard under `php -S`, a real POST, the detached command and a fake OpenAI-compatible API: the page refreshes, then shows the test cases, and the downloads work.

**Done when.**
- `make check-all` passes on PHP 8.3-8.6, and the image builds and serves the dashboard.
- A generation on a real project's report, with Claude, gives test cases that QA finds useful.
