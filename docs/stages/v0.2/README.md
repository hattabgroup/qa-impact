# QA Impact — Implementation Plan (v0.2: Laravel)

This folder holds the plan for v0.2, with one document per stage. When work lands, update that stage's **Status** line and this index. The v0.1 plan is in the [parent folder](../README.md).

## Summary

v0.1 ships one framework adapter, Magento 2. v0.2 adds **Laravel**, and makes the adapter contract stable so further adapters fit without touching the core. It is two things, in this order:

1. **Adapter API v1.** The core stops naming Magento: entry point kinds, edge kinds, areas, file rules and labels come from the adapter. Magento's output stays byte-identical, checked against goldens from `v0.1.4`.
2. **The Laravel adapter.** Routes and controllers (with middleware and form requests), jobs, events and listeners, artisan commands and the schedule, Blade views, Livewire, Inertia, and Filament at a "detected" level. Laravel users run it with a GitHub Action.

**Who it is for.** The community: no internal Laravel projects are involved. Validation uses public MIT-licensed Laravel apps ([eval/laravel](../../../eval/laravel/)) and synthetic fixtures. Only manifests, route lists and labels are stored, never the apps' code.

**Ground rules.**
1. **Magento output stays byte-identical.** `MagentoParityTest` compares every Magento fixture and `examples/acme-shop` with goldens built from `v0.1.4`. No SQLite migration. New PHP-layer features are opt-in per adapter, so Magento's extractor ids and the `index_settings` hash don't change.
2. **The tool never runs the analysed app,** Laravel included. Everything is static.
3. **Nothing is dropped silently.** Every Laravel construct the tool can't read becomes an issue, an unresolved reference, a partial reason or a hint note in the report.

**Versions.** `main` is `0.2.0-dev`. Fixes for Magento users of 0.1 go on the `0.1.x` branch (cut from `v0.1.4`, released as 0.1.5 and up) and are merged forward into `main`.

**Size.** About 70–100 engineer-days. Order: L1 → L2 → L3 → L4/L5 → L6 → L9 → `0.2.0-beta.1` → L7/L10 → `0.2.0`. L8 runs alongside L3–L7.

## Stage documents

| Stage | Title | Document | Status |
|---|---|---|---|
| L0 | Decisions and baselines | [l00-decisions-baselines.md](l00-decisions-baselines.md) | Done |
| L1 | Adapter API v1, Magento unchanged | [l01-adapter-api.md](l01-adapter-api.md) | Done |
| L2 | PHP-layer features: named closures, container resolution | [l02-php-layer.md](l02-php-layer.md) | Done |
| L3 | Laravel core, detection and routes | [l03-laravel-routes.md](l03-laravel-routes.md) | Done |
| L4 | Console: commands and the schedule | [l04-console.md](l04-console.md) | Done |
| L5 | Container, dispatch and hints | [l05-container-dispatch.md](l05-container-dispatch.md) | Done |
| L6 | Blade, Livewire and Inertia | [l06-views.md](l06-views.md) | Done |
| L7 | Filament (detected level) | [l07-filament.md](l07-filament.md) | Done |
| L8 | Example, fixtures and repro | [l08-example-fixtures.md](l08-example-fixtures.md) | Done |
| L9 | GitHub Actions | [l09-github-actions.md](l09-github-actions.md) | Done |
| L10 | Validation on public apps | [l10-validation.md](l10-validation.md) | Done |
| L11 | Docs and release | [l11-docs-release.md](l11-docs-release.md) | Done (0.2.0 released 2026-12-14) |

Decisions D15–D23 are in [Open decisions](../open-decisions.md). The ADRs are [0002 Adapter API v1](../../adr/0002-adapter-api-v1.md), [0003 Adapter selection](../../adr/0003-adapter-selection.md), [0004 Named closures](../../adr/0004-named-closures.md) and [0005 Result schema 1.2](../../adr/0005-result-schema-1-2.md).

## Release gates

| Release | When |
|---|---|
| `0.2.0-beta.1` | L1–L6, L8 and L9 are done. |
| `0.2.0` | The L10 gates pass, one outside Laravel project runs the action, and two weeks pass with no blocking issue. Adapter API v1 is then declared stable. Released on 2026-12-14 with the L10 gates met; the soak and the outside project were waived ([L11.5](l11-docs-release.md)). |
