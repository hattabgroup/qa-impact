# ADR 0002: Adapter API v1

**Status:** Accepted (2026-12-12, v0.2 stage L0). Implemented in [L1](../stages/v0.2/l01-adapter-api.md); declared stable with 0.2.0. The contract as built is documented in [docs/adapter-api.md](../adapter-api.md). The file rules listed below under the descriptor (excludes, extensions, non-PHP files, partial reasons) ended up in `AdapterFiles`, returned by `files()`.

## Context

v0.1 has one adapter, Magento. `FrameworkAdapter` (`src/Adapter/FrameworkAdapter.php`) is already framework-neutral: per-file extractors, environment files, a `derive()` step and the framework-dispatched methods. The rest of the core still names Magento:
- `SeedBuilder` and `ImpactAnalyzer` import Magento's `Area` and `ModuleMap`, and hold Magento's directories, file classes and view rules.
- `ImpactGraph` and `ImpactTracer` name edge kinds such as `di_preference`, `virtual_type`, `plugin`, `creates_block` and `layout`.
- The entry point kinds are closed lists in `Labels`, `Selector` and the result schema.
- `AdapterRegistry` only knows `magento`.

A second adapter (Laravel) would have to edit all of these. Further adapters would make it worse.

## Decision

An adapter describes itself, and the core reads the description instead of naming kinds.

- **`AdapterDescriptor`**, returned by `FrameworkAdapter::descriptor()`:
  - entry point kinds;
  - edge kinds, each with a role;
  - areas;
  - the component pattern;
  - default excludes;
  - extra file extensions;
  - non-PHP file patterns;
  - the PHP-layer features it turns on;
  - its partial issue codes.
- **`EntryPointKind`**, for each kind:
  - its label and rank;
  - how its name splits;
  - special names;
  - whether it targets a class;
  - whether a definition change makes it `changed`;
  - its selector syntax.
- **`EdgeKind`**, with an **`EdgeRole`**: `call`, `binding`, `alias`, `interception`, `subscription` or `creates`. The tracer follows roles. Magento's `di_preference` is a `binding`, `plugin` an `interception`, and `creates_block` a `creates`.
- **`KindRegistry`** merges the descriptors of the adapters in use. The report labels, the scenario selectors, the test cases and the dashboard read it.
- **New methods on `FrameworkAdapter`:**
  - `detect()`, read-only on the head tree, see [ADR 0003](0003-adapter-selection.md);
  - `files()`, which returns an `AdapterFiles` with the file rules that today live in `ImpactAnalyzer`.
- **`AdapterContractTestCase`** is a test suite every adapter must pass. A `FakeAdapter` in the tests proves the core needs no change for a new adapter.

## Constraints

- **Magento output stays byte-identical.** `MagentoParityTest` compares with goldens from `v0.1.4`. `MagentoDescriptor` describes exactly today's behaviour.
- **No SQLite migration.** Kinds are already stored as strings.
- **Adapters live in this repository** until at least 0.3 (D23). The API is "v1" so contributors can rely on it, not so plugins can load from elsewhere.

## Consequences

- The Laravel adapter (L3–L7) adds files under `src/Adapter/Laravel/` and a registry entry, and nothing in `src/Impact/` or `src/Report/`.
- Labels for unknown kinds fall back to the kind itself, so a report never fails on a kind it doesn't know.
- The descriptor becomes part of the public contract from 0.2.0. Changing it needs an ADR.
