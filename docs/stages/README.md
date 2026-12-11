# QA Impact — Implementation Plan (v0.1)

This folder holds the staged implementation plan, with one document per stage. When work lands, update that stage's **Status** line and this index.

## الملخص التنفيذي

QA Impact أداة سطر أوامر مفتوحة المصدر بلغة PHP تُثبَّت عبر Composer. تقرأ الفرق بين مراجعتين في Git وتحوّله إلى قائمة اختبارات انحدار مدعومة بالأدلة. يعمل جوهر الأداة دون اتصال وبدون ذكاء اصطناعي، ويخزّن فهرس الاعتماديات في SQLite. تصدر النتيجة في وثيقة JSON ذات إصدار، ومنها يُولَّد تقرير Markdown لفريق الجودة.

نبني الأداة على عشر مراحل، وتضيف كل مرحلة قدرة تقنية واحدة يمكن تشغيلها والتحقق منها:
- **أول CLI قابل للتشغيل:** في نهاية الأسبوع الأول.
- **أول تقرير أثر تقني:** في نهاية المرحلة 6، ويعمل دون أي سيناريوهات أعمال.
- **أول قائمة فحص لفريق الجودة:** في نهاية المرحلة 7.

Magento هو أول محوّل إطار عمل. يغطي في v0.1 تفضيلات di.xml والإضافات (plugins) ومسارات REST، ويبلّغ صراحةً عن كل ما يدعمه جزئيًا أو لا يدعمه.

ملف سيناريوهات الجودة `qa-scenarios.yml` اختياري، ويملكه كل فريق.

التقدير الإجمالي 49–74 يوم عمل هندسي، أي نحو 7–10 أسابيع بفريق من مهندسَين ودعم جزئي من قائد الجودة ومهندس CI. ونقيس جودة الأداة على نحو عشرة طلبات دمج تاريخية، يصنّفها فريق الجودة قبل أن يرى التقرير.

## Stage documents

| Stage | Title | Document | Status |
|---|---|---|---|
| 1 | Package and CLI foundation | [stage-01-package-cli-foundation.md](stage-01-package-cli-foundation.md) | Done |
| 2 | Git change detection | [stage-02-git-change-detection.md](stage-02-git-change-detection.md) | Done |
| 3 | PHP symbol and reference analysis | [stage-03-php-symbol-analysis.md](stage-03-php-symbol-analysis.md) | Done |
| 4 | Repository and dependency index | [stage-04-dependency-index.md](stage-04-dependency-index.md) | Done |
| 5 | Magento adapter | [stage-05-magento-adapter.md](stage-05-magento-adapter.md) | Done |
| 6 | Change impact analysis | [stage-06-impact-analysis.md](stage-06-impact-analysis.md) | Done |
| 7 | QA scenario mapping and reports | [stage-07-qa-scenarios-reports.md](stage-07-qa-scenarios-reports.md) | Done (milestone M3 awaits the QA pilot catalog) |
| 8 | GitLab CI and the deployed revision | [stage-08-gitlab-ci-deployments.md](stage-08-gitlab-ci-deployments.md) | Done |
| 9 | Validation across different changes | [stage-09-validation.md](stage-09-validation.md) | Done |
| 10 | Open-source release | [stage-10-open-source-release.md](stage-10-open-source-release.md) | In progress (0.1.0 prepared; the outside acceptance run remains) |
| 11 | Report store and dashboard (0.1.1) | [stage-11-dashboard.md](stage-11-dashboard.md) | In progress (0.1.1 prepared; the rollout on a real project remains) |
| 12 | Fewer partial reports: the vendor lock fix and front-end tracing (0.1.2) | [stage-12-frontend-tracing.md](stage-12-frontend-tracing.md) | In progress (0.1.2 prepared; the re-run on the CI server remains) |
| 13 | Code changes inside Composer packages (0.1.3) | [stage-13-vendor-package-diff.md](stage-13-vendor-package-diff.md) | In progress (0.1.3 prepared; the run on the CI server remains) |
| 14 | Test cases from a report (0.1.4) | [stage-14-test-cases.md](stage-14-test-cases.md) | In progress (0.1.4 prepared; turning it on for the team's dashboard remains) |

Also see the [Post-v0.1 backlog](backlog-post-v0.1.md), the [Open decisions](open-decisions.md) and the [Support matrix](../support-matrix.md).

## Context and inputs

**Why.** QA currently builds regression checklists by hand from MR descriptions and memory. QA Impact turns a Git change into a list of affected technical entry points, such as REST routes, controllers, cron jobs and consumers. Every hop in that list carries evidence. Where a team supplies a scenario catalog, the tool maps the entry points onto those business scenarios.

**Repository inspection (read-only).**

| Item | Finding | Consequence |
|---|---|---|
| `qa-impact-repo/` | Empty, not yet a Git repo. This is the **tool** repository. | Greenfield plan. Every path and command below is a **proposal**. |
| `docs/qa-impact-planning-prompt.md` | Requirements only | None |
| An internal Magento project in the workspace | Magento **2.4.7-p4** application with custom vendors in `app/code`. This is an **analyzed application**, not the tool. | Candidate private target for the Stage 9 evaluation. Never use its code, names or data in public fixtures. |
| Host CLI | PHP **8.3.6**, git present; `pdo_sqlite` installed, `dom` missing | Meets the 8.3 floor (D2, resolved). The index needs `pdo_sqlite` (Stage 4) and the Magento adapter needs `dom` (Stage 5): install `php8.3-sqlite3` and `php8.3-xml`, or use the Docker images. |

**Facts to re-verify before the support matrix is published** (task 10.3). Checked on 2026-12-07; the results are in the [support matrix](../support-matrix.md#target-magento-versions): Adobe lists PHP 8.5 only for 2.4.9, PHP 8.6 was released on 2026-11-19 and is now tested, and nikic/php-parser 5.9 added PHP 8.6 syntax.
- Secondary sources disagree on Magento 2.4.9 PHP support. All agree that 2.4.9 adds PHP 8.5. Some say 8.4 is supported, and others say it is allowed only for upgrades. Adobe's official system-requirements page is the source of truth.
- PHP 8.6 is treated as **provisional** until it is GA and green in CI.
- nikic/php-parser 5.7 lists PHP 8.5 syntax: the pipe operator, the `(void)` cast and `clone` with arguments.
- The tool's runtime PHP is **independent** of the target project's PHP. The tool parses code; it never executes Magento. The tool supports PHP **8.3, 8.4 and 8.5** (8.6 once it is GA). It can therefore run inside a Magento 2.4.7 (PHP 8.3) container or on a separate PHP 8.4+ runner, and analyze any of 2.4.7, 2.4.8 and 2.4.9.

**Staffing assumption.**
- **Eng A:** senior PHP engineer and tech lead (1.0 FTE).
- **Eng B:** PHP engineer with Magento depth (1.0 FTE).
- **QA lead:** about 20%, rising to about 50% during Stage 9.
- **CI engineer:** about 20% during Stages 1 and 8.

Day estimates are engineer-days for the owner role. Add 15% contingency at program level.

## Architecture

```
                  bin/qa-impact  (Symfony Console)
   changes | index:build | index:verify | analyze | scenarios:validate | report:render
        │            │                  │                     │
   Config loader   Git layer ──────► Extractors ──────► Index (SQLite)
  (flags>env>yml)  ChangeSet,        PHP (nikic/       blobs → symbols, edges,
                   BlobReader        php-parser)       entry points, unresolved
                   (never checks     Adapters:         snapshots (per revision)
                    out files)       Magento                  │
                                                              ▼
                                              Impact tracer (reverse BFS, per-side graphs)
                                                              │
                         qa-scenarios.yml (optional) ──► Scenario mapper
                                                              │
                                      AnalysisResult JSON v1 ─┴─► Markdown renderer
                                                                   (reads JSON only)
```

**Invariants**
1. The target repository is read-only. File contents are read with `git cat-file --batch` at a given revision, and the working tree is never checked out. The only files read from disk are an untracked `vendor/` (Stage 4) and a git-ignored `app/etc/config.php` (Stage 5).
2. Every finding carries `{rev, path, line}` evidence, and every hop is labelled with its evidence strength.
3. Output is deterministic. Identical inputs produce byte-identical JSON, apart from `run.generated_at`, which honours `SOURCE_DATE_EPOCH`.
4. Markdown is rendered **only** from the JSON document. It is never computed separately.

**Evidence-strength vocabulary.** Every hop gets one value, and a path takes the weakest value among its hops.

| Value | Meaning |
|---|---|
| `proven` | Resolved static edge, such as an exact FQN call, `new`, or an XML binding |
| `inferred` | Resolved through a declared type, an interface, a naming convention or an area merge |
| `module` | File-to-module association only (templates, JS, layout) |
| `observed` | Reserved for post-v0.1 runtime data. Never produced in v0.1. |

Business `priority` comes only from the scenario catalog and is kept in a separate field.

**Exit codes.** These are fixed in Stage 1 and wired in Stage 8.

| Code | Meaning | Artifacts | Retry |
|---|---|---|---|
| 0 | Analysis complete | written | – |
| 1 | Internal error (bug) | none | no |
| 2 | Usage, input or config error (bad ref, invalid yml) | none | no |
| 3 | Completed with **partial** results (`status: partial`) | written | no |
| 4 | Git history unavailable (shallow clone, missing merge base or object) | none | yes, after deepening the fetch |
| 5 | Transient resource error (index lock timeout, I/O) | none | yes, with backoff |

## Staged directory tree

The tag in brackets is the stage in which each component first becomes necessary.

```
qa-impact/
├── bin/qa-impact                                   [S1]
├── composer.json  phpunit.xml.dist  phpstan.neon.dist  .php-cs-fixer.dist.php   [S1]
├── src/
│   ├── Cli/Application.php, ExitCode.php           [S1]
│   ├── Cli/Command/{TargetCommand,ConfigDumpCommand}.php   [S1]
│   ├── Config/{ConfigLoader,ConfigSchema,Config,TargetRepository}.php   [S1]
│   ├── Exception/{QaImpactException,InvalidInputException}.php      [S1]
│   ├── Git/{GitRunner,RevisionResolver,DiffParser,ChangeDetector,BlobReader}.php   [S2]
│   ├── Change/{ChangeSet,FileChange,Hunk,LineRange,Revision,ChangeStatus}.php      [S2]
│   ├── Support/Json.php                             [S2]
│   ├── Cli/Command/ChangesCommand.php              [S2]
│   ├── Model/{SourceLocation,Strength}.php          [S3]
│   ├── Php/{PhpFileAnalyzer,ChangedSymbolMapper,SymbolId,Symbol,Reference,…}.php   [S3]
│   ├── Php/Internal/{SymbolCollector,ReferenceCollector,TypeResolver,TokenHasher}.php [S3]
│   ├── Index/{schema/001_initial.sql,IndexDatabase,Migrator,BuildLock,SourceLister,
│   │          IndexBuilder,IndexReader,CanonicalDump,GarbageCollector,IndexService}.php [S4]
│   ├── Index/{Extraction,Derived}/, Index/SnapshotView.php, schema/002_adapters.sql   [S5]
│   ├── Adapter/{FrameworkAdapter,AdapterRegistry}.php               [S5]
│   ├── Adapter/Magento/{MagentoAdapter,Area}.php                    [S5]
│   ├── Adapter/Magento/Extractor/{Di,Webapi,Events,Crontab,Routes,QueueConsumer,
│   │     Module}XmlExtractor.php, {Registration,ModuleConfig,GraphqlSchema}Extractor.php   [S5]
│   ├── Adapter/Magento/Derivation/{ModuleDiscovery,ModuleMap,DiDerivation,EventDerivation,
│   │     EntryPointDerivation,GeneratedClassMapper,Declaration,AreaCompressor}.php   [S5]
│   ├── Impact/{ImpactTracer,PathSet,EntryPoint}.php                 [S6]
│   ├── Result/{AnalysisResult,JsonWriter}.php       [S6]
│   ├── Report/MarkdownRenderer.php                  [S6 minimal → S7 full]
│   ├── Scenario/{CatalogLoader,Matcher,QuestionBuilder,TestLinker}.php  [S7]
│   └── Ci/{DeploymentRange,MrAttribution}.php       [S8]
├── resources/schema/qa-impact-result.v1.json        [S6 draft → S7 frozen]
├── resources/schema/qa-scenarios.v1.json            [S7]
├── tests/Support/TempGitRepo.php                    [S2]
├── tests/{Unit,Integration,Fixtures}/               [S1+]
├── ci/gitlab/qa-impact.gitlab-ci.yml  ci/deploy-hook.sh             [S8]
├── eval/README.md   (corpus lives in a private repo)                [S9]
├── examples/acme-shop/build.sh                      [S10]
├── docs/{install,configuration,support-matrix,result-schema,
│         scenarios,reporting-inaccurate-findings}.md               [S5–S10]
└── LICENSE  CHANGELOG.md  CONTRIBUTING.md  .github/ISSUE_TEMPLATE/  [S10]
```

## Schedule and milestones

Two engineers work in parallel from week 3. Eng B starts the S5 XML readers on the S4 schema while Eng A finishes the S4 incremental work.

| Week | Eng A | Eng B | Milestone |
|---|---|---|---|
| 1 | S1, S2 start | S1 review, `TempGitRepo` | **M1: runnable CLI** |
| 2–3 | S2, S3 | S3 spike on the internal project | |
| 3–4 | S4 | S5 (discovery, di, plugins) | |
| 5–6 | S6 | S5 (webapi, partial readers, matrix) | **M2: technical impact report** |
| 6–7 | S8 with CI eng | S7 with QA lead | **M3: first QA checklist** |
| 8–9 | S9 fixes | S9 harness; QA labelling | Evaluation gate |
| 9–10 | S10 | S10 docs and example | **v0.1.0** |

**Total:** 49–74 engineer-days plus 15% contingency, about 7–10 calendar weeks.

## First five implementation tickets (in order)

| # | Ticket | Acceptance test |
|---|---|---|
| QI-001 ✅ | Composer skeleton, `bin/qa-impact`, `Application` with version and help, `ExitCode` enum, CI for the tool repo (1.1–1.3, 1.6) | In fresh `php:8.3-cli`, `php:8.4-cli` and `php:8.5-cli` containers, `composer install && bin/qa-impact --version` prints exactly `QA Impact 0.1.0-dev` and exits 0. `bin/qa-impact list` exits 0. PHPStan level 8 is clean. |
| QI-002 ✅ | `TargetRepository`, `ConfigLoader` (precedence and cache dir outside the target), `config:dump` (1.4–1.5) | A PHPUnit test sets a key in yml, env and flag, and `config:dump` shows the flag value with source `flag`. `--repo=/nonexistent` exits 2 with the documented message. Running from inside the tool dir with `--repo=<tmp repo>` resolves to the tmp repo. |
| QI-003 ✅ | `TempGitRepo` test helper, `GitRunner`, `RevisionResolver` (2.1, 2.2, 2.6) | Tests create a repo with 3 commits and resolve `HEAD~1` to a 40-char SHA. An unknown ref exits 2. `--mr` on a `--depth=1` clone without the merge base exits 4. |
| QI-004 ✅ | `DiffParser` and the `ChangeSet` model (2.3) | Fixture repos produce the exact expected ChangeSet JSON for add, edit, delete, rename+edit (similarity ≥ 50), binary and empty. Unicode and space paths round-trip. |
| QI-005 ✅ | `BlobReader` and the `changes` command with JSON and text output (2.4, 2.5) | `bin/qa-impact changes --repo=<tmp> --base=v1 --head=v2 --format=json` equals the golden file byte for byte across 3 runs. The working tree and the index of the target repo are unchanged afterwards (`git status --porcelain` is empty, and `.git/index` mtime is unchanged). |
