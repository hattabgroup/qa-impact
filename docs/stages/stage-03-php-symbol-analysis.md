# Stage 3: PHP symbol and reference analysis

**Status:** Done (2026-11-24)  
[← Stage 2](stage-02-git-change-detection.md) · [Plan overview](README.md) · [Stage 4 →](stage-04-dependency-index.md)

**Objective.** Map changed lines to symbols on the correct side, and extract resolvable calls and explicit unresolved references.

**Dependencies.** S2.

**Owner.** Eng A. **Estimate:** 6–9 days.

**Parser decision.** nikic/php-parser ^5.7 (installed: 5.9.0) parses PHP 8.5 syntax. The rationale and the spike are in [ADR 0001](../adr/0001-php-parser.md).

## Tasks

| ID | Task | Result |
|---|---|---|
| 3.1 | ADR and spike | Done. On the internal Magento 2.4.7-p4 project, `app/code` (760 files) parsed in 1.3 s with 12 MB, and the whole repository (6,861 files) in 12.2 s with 30 MB. **0 parse errors.** |
| 3.2 | `SymbolExtractor` | Done as `Php\Internal\SymbolCollector`. It extracts class, interface, trait and enum declarations, methods, functions, class constants, enum cases and properties, plus a **file pseudo-symbol** for code outside every declaration. Spans start at the docblock. Each symbol has a `signatureHash` (printed signature without body or comments) and a `tokenHash` (significant tokens only; class-likes exclude their members). Members of anonymous classes belong to the enclosing method. |
| 3.3 | `ChangedSymbolMapper` | Done. Base ranges are read against the base blob and head ranges against the head blob. The two symbol tables are compared **by `SymbolId`**, so shifted methods are not reported. Kinds: `added`, `removed`, `signature_changed`, `body_changed`, `formatting_only`, `class_level`, `file_level`, plus **`moved`** (the same symbol removed from one file and added to another). |
| 3.4 | `ReferenceExtractor` and `TypeScope` | Done as `Php\Internal\ReferenceCollector` and `TypeResolver`. Details below. |
| 3.5 | Unresolved references | Done. `{source, reason, expression, member, candidates, line}`. The reasons are listed below. |
| 3.6 | Debug commands | Done. `symbols:changed`, plus `symbols:file` (one file at a revision) and `symbols:scan` (the whole tree, used for the spike). |

### Symbol identity

The key is lowercase where PHP is case-insensitive. The display form keeps the original spelling.

| Kind | Key | Display |
|---|---|---|
| class-like | `acme\pricing\calculator` | `Acme\Pricing\Calculator` |
| method | `acme\pricing\calculator::total()` | `Acme\Pricing\Calculator::total()` |
| function | `acme\util\money()` | `Acme\Util\money()` |
| constant, enum case | `acme\pricing\calculator::SCALE` | `Acme\Pricing\Calculator::SCALE` |
| property | `acme\pricing\cart::$items` | `Acme\Pricing\Cart::$items` |
| file (top-level code) | `file:app/code/Acme/Shop/registration.php` | path |

### Reference resolution

| Code | Edge | Strength |
|---|---|---|
| `new X()` | `new` → `X::__construct()` | proven |
| `X::m()`, `self::m()`, `parent::m()` | `static_call` | proven |
| `static::m()`, `new static` | `static_call` / `new` | inferred (late static binding) |
| `$this->m()` | `call` → own class | proven (inferred inside a trait) |
| `$this->prop->m()`: typed, **promoted constructor** or `@var` property | `call` | inferred (`via: property $prop`) |
| `$x->m()`: typed or `@param` parameter, `$x = new X`, inline `/** @var X $x */`, closure `use`, arrow-function parameters | `call` | inferred (`via: variable $x`) |
| `$this->m()->n()` where `m()` declares a return type | `call` | inferred (`via: return type of m()`) |
| `f()` with `use function` or a fully qualified name | `function_call` | proven |
| unqualified `f()` inside a namespace | `function_call` → `Ns\f()` | inferred (`via: namespace fallback`). PHP built-ins are skipped. |
| `X::CONST` | `const_fetch` | proven |
| `extends`, `implements`, `use Trait` | class-level edges | proven |

**Unresolved reasons:**
- `dynamic_method_name`: `$o->$m()`
- `variable_class`: `new $c`, `$c::m()`
- `unknown_receiver_type`: the receiver's type is unknown, including results of other classes' methods
- `union_receiver_type`: the receiver could be one of several types; the candidates are recorded
- `magic_call`: `$this->x()` handled by the class's own `__call`
- `call_user_func`
- `dynamic_function`: `$fn()`
- `anonymous_class`: `$this` inside `new class {}`

## Fixture and result

The fixture is [tests/Support/AcmePricingFixture.php](../../tests/Support/AcmePricingFixture.php), going from `v1` to `v2`. `total()` has a body change, `legacyTotal()` is removed, `format()` is untouched in the same file, and `Cart::checkout()` calls `total()` through a promoted constructor property.

```
$ bin/qa-impact symbols:changed --repo=<fixture> --base=v1 --head=v2
Comparing v1 (…) .. v2 (…)  [explicit]
body_changed  method  Acme\Pricing\Calculator::total()        head <sha> src/Pricing/Calculator.php:11-19
removed       method  Acme\Pricing\Calculator::legacyTotal()  base <sha> src/Pricing/Calculator.php:21-27
Not analysed as PHP (1): README.md (not_php)

$ bin/qa-impact symbols:file src/Pricing/Cart.php --repo=<fixture> --rev=v2
…
References:
  :16   call          inferred Acme\Pricing\Cart::checkout() -> Acme\Pricing\Calculator::total()  (via property $calculator)
  :18   call          inferred Acme\Pricing\Cart::checkout() -> Acme\Pricing\Calculator::format()  (via property $calculator)
```

`format()` is absent: it moved up two lines but its tokens are unchanged. The removal is located at the **base** revision and the body change at the **head** revision. The JSON also records the base location of the body change.

## Negative tests

| Case | Result |
|---|---|
| `$this->$name()` | One `unresolved(dynamic_method_name)` with its line and expression, and no edge |
| A file with a syntax error | `parse_errors` gets `{location: {rev, path, line}, message}`. Other files are still classified, and the exit code is still 0. |
| Unknown path in `symbols:file` | exit 2 |
| Working-tree edits | Ignored. Files are always read from Git objects at the requested revision. |

## Definition of done

| Criterion | Evidence |
|---|---|
| 100% of the fixture assertions pass | `ChangedSymbolMapperTest::testPlanFixtureBodyChangeRemovalAndUntouchedNeighbour` and `PhpFileAnalyzerTest::testFixtureCartReferencesCalculatorThroughPromotedProperty` |
| Every symbol, edge and unresolved record has a rev, path and line | `SourceLocation` rejects empty values. Covered by `testEveryFindingHasRevisionPathAndLine` and `testEveryRecordCanBeLocated`. JSON from `symbols:file` carries `rev` and `path` with each record's line. |
| Spike: zero parser crashes on the internal project | 0 parse errors in 6,861 files (see ADR 0001) |
| Quality gates | 86 tests, green on PHP 8.3.37, 8.4.28 and 8.5.13, and on the host (PHP 8.3.6, Git 2.43). PHPStan level 8 is clean. |

**Real-repository check (read-only).** `symbols:changed` on the internal project:
- 1 commit: 48 changed symbols in 0.33 s.
- 20 commits: 525 symbols in 0.58 s.
- The full 89-commit first-parent history: 8,823 symbols in 6.8 s and 137 MB.
- 0 parse errors, and the repository index was byte-identical afterwards.

## Deviations from the original plan

- **`moved` change kind added.** A class that moves to another file below Git's rename threshold would otherwise appear as a removal plus an addition.
- **File pseudo-symbol added.** Changes to imports, `declare` or top-level code are reported as `file_level`. Files with only top-level code, such as Magento's `registration.php`, are reported as added or removed as a whole.
- **Constants, properties and enum cases** have no separate signature. Any token change is `body_changed`, meaning the definition changed.
- **`magic_call` covers only the class's own `__call`** (no parent class). Inherited `__call`, such as Magento's `DataObject` getters, needs the class hierarchy and is resolved in Stage 4/5. Until then these calls are edges to a method that may not exist.
- **Two extra debug commands:** `symbols:file` and `symbols:scan`.
- **`ComparisonCommand` base class.** `changes` and `symbols:changed` share the `--base/--head/--mr/--target/--format` handling.

## Files

```
src/Model/{SourceLocation,Strength}.php
src/Php/{PhpFileAnalyzer,FileAnalysis,Symbol,SymbolId,SymbolKind,Reference,ReferenceKind,
         UnresolvedReference,UnresolvedReason,ParseIssue,ChangedSymbolMapper,ChangedSymbols,
         SymbolChange,SymbolChangeKind}.php
src/Php/Internal/{SymbolCollector,ReferenceCollector,ClassContext,TypeResolver,TokenHasher}.php
src/Git/TreeLister.php
src/Cli/Command/{ComparisonCommand,SymbolsChangedCommand,SymbolsFileCommand,SymbolsScanCommand}.php
docs/adr/0001-php-parser.md
tests/Support/AcmePricingFixture.php
tests/Unit/Php/PhpFileAnalyzerTest.php
tests/Integration/Php/ChangedSymbolMapperTest.php
tests/Integration/Cli/SymbolsCommandsTest.php
```

## Notes for Stage 4

- `FileAnalysis` is a pure function of (blob content, path, analyser version), apart from the `rev` used in locations. Store facts keyed by blob SHA and attach `rev`/`path` from the snapshot.
- Edges point at the **declared** target (`Calculator::total()`). The index must resolve inherited methods (`$this->m()` defined in a parent or trait), interfaces to implementations, and `__call` fallbacks.
- `unknown_receiver_type` records keep `member` (the method name), so the index can later resolve some of them using return types from other files.
