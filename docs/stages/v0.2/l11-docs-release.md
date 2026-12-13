# Stage L11: Docs and release

**Status:** Not started  
[← L10](l10-validation.md) · [Plan overview](README.md)

**Objective.** Document the stable adapter contract and the Laravel support, and release 0.2.0.

**Dependencies.** L1–L10. Estimate: 3–5 days.

| ID | Task |
|---|---|
| L11.1 | `docs/adapter-api.md`: the stable contract ([ADR 0002](../../adr/0002-adapter-api-v1.md)). |
| L11.2 | A Laravel section in the [support matrix](../../support-matrix.md), with **Resolved**, **Partial**, **Detected** and **Not supported** per feature (Filament: **Detected**, L7); `docs/laravel.md`; Laravel selectors in `docs/scenarios.md`; README and `docs/install.md`. |
| L11.3 | The CHANGELOG lists every change: `adapters: auto`, the new commands, result schema 1.2, the action, GitHub merge attribution. |
| L11.4 | `0.2.0-beta.1` after L1–L6, L8 and L9. |
| L11.5 | `0.2.0` after the L10 gates, one outside Laravel project running the action, and two weeks with no blocking issue. Adapter API v1 is then declared stable. |

**Done when.** `0.2.0` is tagged, the image is published, and the docs describe what each Laravel feature supports.
