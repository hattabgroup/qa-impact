# ADR 0005: Result schema 1.2

**Status:** Accepted (2026-12-12, v0.2 stage L0). Decision D16. Implemented in [L1.8](../stages/v0.2/l01-adapter-api.md) (2026-12-12).

## Context

The JSON result (`resources/schema/qa-impact-result.v1.json`) is at `1.1`. Several of its lists are closed:
- the entry point kinds: an enum, and the `ep:(rest|soap|http|layout|graphql|cron|consumer):` id pattern;
- the file kinds;
- the partial reason codes.

Laravel needs new values: route, route group, command, schedule, job, Livewire and Filament kinds, the file kind `view`, and the partial code `untraced_file`.

The compatibility policy says a minor version only adds. Consumers of 1.1, such as the dashboard, CI scripts and the backlog's Hakam integration, must keep reading Magento results unchanged.

## Decision

- **Schema `1.2`** opens the entry point kinds to the pattern `^[a-z][a-z0-9_]*$`, with ids `^ep:[a-z][a-z0-9_]*:`. It also adds the file kind `view` and the partial code `untraced_file`. `untraced_view_file` (from 0.1.2) stays for view files that can't be traced.
- **The lowest version that fits:** a document is written as `1.2` only when it uses a value that 1.2 added. A Magento result is still written as `1.1`, byte for byte.
- **One schema file.** The `v1` schema file accepts `1.0`, `1.1` and `1.2`, and keeps the closed lists for documents that say `1.0` or `1.1`.
- **The scenario schema** (`qa-scenarios.v1.json`) stays at version 1. It only becomes more lenient: new selector kinds are allowed, and the module pattern is relaxed.

## Alternatives rejected

| Option | Why not |
|---|---|
| Always write `1.2` | Every Magento result would change version with nothing else different, and strict 1.1 consumers would reject it. |
| Schema 2.0 | Nothing is removed or renamed. A major version would break consumers for no reason. |
| Keep closed lists and add Laravel's kinds | Each new adapter would need a schema release. Labels come from the adapter's descriptor anyway ([ADR 0002](0002-adapter-api-v1.md)). |

## Consequences

- Consumers that read `kind` must accept unknown values. The docs say so from 0.2.0.
- `SchemaAssert` in the tests checks both the 1.1 and the 1.2 rules.
