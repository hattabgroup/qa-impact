# ADR 0003: Adapter selection

**Status:** Accepted (2026-12-12, v0.2 stage L0). Decision D15. Implemented in [L1.6](../stages/v0.2/l01-adapter-api.md).

## Context

In v0.1 the `adapters` setting accepts only `magento`, and it is the default. With Laravel added, a Laravel user who installs the tool without a configuration file would get the Magento adapter. That adapter finds nothing, and the report looks empty rather than wrong.

## Decision

The default becomes `adapters: [auto]`. `AdapterDetector` runs each adapter's `detect()` on the **head** tree, read from Git like everything else, without a checkout:

| Adapter | Detected when |
|---|---|
| Laravel | `composer.json` requires `laravel/framework` |
| Magento | `app/etc/config.php` or `bin/magento` exists, or a `registration.php` calls `ComponentRegistrar::register` |

- If both match, both run, with a warning on stderr; the report carries it from result schema 1.2 ([ADR 0005](0005-result-schema-1-2.md)).
- If neither matches, `magento` runs as in v0.1, with a warning that nothing was detected.
- An explicit list in the configuration always wins, and detection doesn't run.
- `config:dump` shows the result, for example `auto → laravel (detected)`.

## Alternatives rejected

| Option | Why not |
|---|---|
| Keep `magento` as the default | Laravel users would get empty reports with no hint why. |
| Detect on the base tree, or on both | A framework upgrade or migration would then pick different adapters for the two sides. The head tree is the code being shipped. |
| Detect from `vendor/` | `vendor/` is often absent in CI, and is not in Git. |

## Consequences

- Existing Magento users see no change: detection finds Magento, or falls back to it.
- `tests/Unit/Config/ConfigLoaderTest.php` changes its expected default from `['magento']` to `['auto']`. This is the only expected-value edit L1 allows.
- The index settings hash includes the resolved adapters, not `auto`. A repository that starts matching another framework rebuilds its index once.
