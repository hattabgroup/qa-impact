# Test cases from a report

A report lists the entry points a change reaches and the evidence for each. A tester still has to turn that into test cases. The dashboard can do the first draft: on a report's page, a QA team member enters a password and clicks **Generate test cases**. An AI model reads the report and writes test cases, which are saved inside the report. Anyone who can open the dashboard can then read them on the page or download them as JSON, Markdown or CSV.

The rest of QA Impact doesn't change: analysis still works offline and with no AI. Without the settings below, the dashboard looks and works exactly as before.

## What the model writes

For each entry point in the report, at least:
- a **happy path** case: the normal use works;
- a **negative** case: invalid input, missing permissions or a failing dependency is handled;
- an **edge** case: limits and unusual but valid situations, such as a zero quantity, a very long name, or a guest instead of a signed-in user.

The instructions are the same for every project, with notes on the frameworks the report's analysis read (Magento 2, Laravel): what their entry points are and what their tests usually need. They are in `resources/prompts/`.

Each test case has a title, a priority (high, medium or low), the entry points it checks, preconditions, steps, one expected result, test data when needed, and **assumptions**: anything the report doesn't say that the model had to guess. Entry points that run the same code, such as the REST and SOAP endpoints of one service, can share test cases.

A changed file the analysis could not connect to an entry point (an `untraced_view_file` or `untraced_file` partial reason), such as a template or a configuration file, gets a test case that asks the tester to find where it shows or takes effect.

**Check the test cases before you rely on them.** The model writes from the report's evidence: class and method names, files, the call paths, and commit and merge request messages. It doesn't see the application or its data, so it can be wrong about what a page shows. The page and the files say they were written by an AI model, and which one.

**What is checked before saving:**
- the answer must match the test case schema, and every entry point it names must be one of the report's;
- an answer that fails these checks is asked for once more, with the reasons; a second failure is shown as an error;
- entry points the model wrote no test case for are listed under "Entry points without a test case".

**Large reports.** The model gets at most 60 entry points, the ones with the strongest evidence and the shortest paths first. Evidence paths longer than 8 steps keep their first and last 4. The entry points left out are listed under "Entry points not sent to the model".

## What is sent

The report's facts, not the source code:
- file paths and their change status;
- changed classes and methods, by name;
- each entry point's evidence path: class and method names, files and line numbers;
- configuration changes, such as a new plugin or preference;
- commit messages and merge request titles;
- the titles and steps of matching QA scenarios;
- the reasons a report is partial.

Sending this to a provider outside your network shares it with that provider, under its data terms. To keep everything inside your network, use a local model with Ollama, vLLM or LM Studio (see below).

## Turn it on

Set these environment variables on the dashboard. They are read when it starts; restart it after a change.

| Variable | Meaning |
|---|---|
| `QA_IMPACT_GENERATE_PASSWORD` | **Required.** The password the button asks for. Without it, there is no button. |
| `QA_IMPACT_AI_PROVIDER` | `anthropic` (the default) or `openai-compatible`. |
| `QA_IMPACT_AI_MODEL` | The model. Default for `anthropic`: `claude-opus-5-5`. Required for `openai-compatible`. |
| `ANTHROPIC_API_KEY` | The key for `anthropic`. |
| `QA_IMPACT_AI_BASE_URL` | Required for `openai-compatible`: the API's base URL, which ends before `/chat/completions`. |
| `QA_IMPACT_AI_API_KEY` | The key for `openai-compatible`. Leave it unset for a local model without a key. |
| `QA_IMPACT_AI_EFFORT` | `anthropic` only: `low`, `medium`, `high` (the default), `xhigh` or `max`. Higher effort thinks longer and costs more. |

**Claude** (the default), with Docker:

```
docker run -d --init --restart=unless-stopped --name qa-impact-dashboard \
  -u "$(id -u):$(id -g)" -p 5555:5555 -v /srv/qa-impact:/srv/qa-impact \
  -e QA_IMPACT_GENERATE_PASSWORD='choose-a-password' \
  -e ANTHROPIC_API_KEY='sk-ant-…' \
  ghcr.io/hattabgroup/qa-impact:0.1 qa-impact dashboard --store=/srv/qa-impact --listen=0.0.0.0:5555
```

It uses the Anthropic API through Anthropic's PHP SDK, with structured outputs so the answer matches the schema. If Claude declines a request for policy reasons, the API retries it on Anthropic's default fallback model (server-side fallbacks); the saved test cases name the model that answered. Another Claude model needs adaptive thinking, so Claude 4.6 or later.

**Any OpenAI-compatible API.** Set `QA_IMPACT_AI_PROVIDER=openai-compatible`, plus the base URL, the model and the key:

| Provider | `QA_IMPACT_AI_BASE_URL` | `QA_IMPACT_AI_MODEL`, for example |
|---|---|---|
| OpenAI | `https://api.openai.com/v1` | `gpt-5` |
| Google Gemini | `https://generativelanguage.googleapis.com/v1beta/openai` | `gemini-2.5-pro` |
| OpenRouter | `https://openrouter.ai/api/v1` | `anthropic/claude-opus-5-5` |
| Azure OpenAI | `https://<resource>.openai.azure.com/openai/v1` | your deployment's name |
| Ollama, on the Docker host | `http://host.docker.internal:11434/v1` (add `--add-host=host.docker.internal:host-gateway` on Linux) | `qwen3:32b` |

The dashboard asks for an answer that matches the JSON Schema (`response_format` `json_schema`). If the provider rejects that, it asks again in plain JSON mode, with the schema in the instructions. Small local models may write weaker test cases, or answers that fail the checks.

## Use it

1. Open a report on the dashboard. The **Test cases** section is under the commits.
2. Enter the password and click **Generate test cases**.
3. The page says the test cases are being written and reloads itself every 10 seconds. This usually takes a few minutes. You can close the page; the generation goes on.
4. When they are ready, the page shows them grouped by entry point, with links to download them:
   - **JSON** (`test-cases.json`), described by [resources/schema/qa-test-cases.v1.json](../resources/schema/qa-test-cases.v1.json);
   - **Markdown** (`test-cases.md`);
   - **CSV** (`test-cases.csv`), one row per test case, for a spreadsheet or a test management tool.

**Regenerate** writes new test cases in place of the saved ones. Only the latest are kept, so the button asks you to tick "Replace the N saved test cases" first.

If the generation fails, for example with a wrong key or a rate limit, the page shows the error and the button again. A generation that hasn't finished after 15 minutes counts as failed. One generation runs per report at a time: a second click while one runs is refused.

The report list has a **Test cases** column that links to the reports that have them.

**From the command line,** with the same environment variables but no password:

```
qa-impact reports:test-cases --store=/srv/qa-impact --report=shop/20261208T091500Z-44b6088ba0da
qa-impact reports:test-cases --store=/srv/qa-impact --report=shop/20261208T091500Z-44b6088ba0da --replace
```

## Security

- **Only the button needs the password.** Reading and downloading stay as open as the rest of the dashboard; see [dashboard.md](dashboard.md#security).
- **Each wrong password waits a second,** to slow down guessing. Choose a long password: the dashboard has no account lockout.
- **The form only works from the dashboard itself.** A form on another site that posts to it is refused, even if the browser fills in the password.
- **The password and the keys are environment variables,** not command options, so they don't show in a process list. The background process that writes the test cases inherits them.
- **Every generation costs API credits.** Give the password only to the people who should spend them.
- **The model's text is escaped** on the page, and the CSV cells can't run as spreadsheet formulas.

## In the store

The files are saved next to the report:

```
reports/<project>/<report id>/
├── qa-impact.json
├── qa-impact.md
├── test-cases.json      # the test cases, with the model, the time and the token usage
├── test-cases.md
├── test-cases.csv
└── test-cases.log       # the last generation's output, to look into a failure
```

`test-cases.json` records the SHA-256 of the `qa-impact.json` it was written from, the provider, the model that answered, when, the number of attempts and the tokens used.
