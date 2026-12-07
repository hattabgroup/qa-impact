# ADR 0001: Use nikic/php-parser for PHP analysis

**Status:** Accepted (2026-11-24, Stage 3)

## Context

QA Impact must find the PHP symbols that a Git change touches, and the calls between symbols, in Magento 2.4.7–2.4.9 projects. These include `app/code`, Composer-installed internal packages and third-party modules.

The analysis must:
- run offline;
- never execute or autoload the analysed code;
- work on any revision read straight from Git objects (no checkout, no `vendor/` or `generated/` required);
- parse the PHP syntax those projects use, which is PHP 8.2–8.5;
- run on the tool's own PHP 8.3–8.5 runtime.

## Decision

Use **nikic/php-parser ^5.7**, currently 5.9.0, configured with `ParserFactory::createForNewestSupportedVersion()`, which is PHP 8.5 syntax.

_Update (2026-12-07): now ^5.10. 5.9 added PHP 8.6 syntax (partial function application), so the newest grammar is PHP 8.6._

- **License:** BSD-3-Clause, compatible with the tool's MIT license.
- **Syntax:** 5.7+ parses PHP 8.5 syntax: the pipe operator, `(void)` casts and `clone` with arguments. Parsing with the newest grammar also accepts older code. Only reserved words that became keywords could in theory conflict, and none occurred in the spike below.
- **Robustness:** `ErrorHandler\Collecting` reports syntax errors without exceptions. Files with errors are reported as `parse_error`, and their partial ASTs are **not** used.
- **Names:** `NameResolver` resolves namespaces and `use` imports. Its `NameContext` resolves docblock types (`@var`, `@param`, `@return`) at the right point in the file.
- **Tokens:** token positions on every node give a formatting-insensitive token hash, which separates `formatting_only` from `body_changed`.

## Alternatives rejected

| Option | Why not |
|---|---|
| PHPStan / BetterReflection as the engine | They need an autoloader, and for Magento also `generated/` and a bootstrap. They are heavy and couple the tool to the analysed project's dependencies and PHP version. We may still adopt ideas from PHPStan's Magento extension (generated-class conventions) in Stage 5. |
| microsoft/tolerant-php-parser | Unmaintained, and lacks recent PHP syntax |
| `token_get_all()` with a hand-written parser | Re-implements what php-parser already does correctly |
| Running PHP reflection on the project | Executes project code and requires a working installation |

## Spike result (task 3.1)

`qa-impact symbols:scan` was run on the internal Magento 2.4.7-p4 project, read-only from Git, on PHP 8.3.6:

| Scope | PHP files | Size | Time | Peak memory | Parse errors |
|---|---|---|---|---|---|
| `app/code` | 760 | 2.7 MB | 1.3 s | 12 MB | **0** |
| Whole repository (incl. `lib/`, `setup/`, `dev/`) | 6,861 | 25.7 MB | 12.2 s | 30 MB | **0** |

In `app/code`, 10,649 references were resolved: 64% `proven` and 36% `inferred`. Another 3,908 calls were recorded as unresolved, almost all `unknown_receiver_type`. These are mostly chained calls on values returned by other classes, such as `$this->repo->get($id)->getName()`. Resolving them needs return types from other files, which is the job of the Stage 4 index.

## Consequences

- Single-file analysis is fast enough to run per changed file without caching: 6,861 files take 12 s.
- Cross-file facts (inheritance, return types of other classes, DI preferences) are not available in Stage 3. They are added by the index (Stage 4) and the Magento adapter (Stage 5).
- php-parser releases are tracked so new PHP syntax (8.6) is supported when it ships.
