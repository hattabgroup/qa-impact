# Stage 3: PHP symbol and reference analysis

**Status:** Planned  
[← Stage 2](stage-02-git-change-detection.md) · [Plan overview](README.md) · [Stage 4 →](stage-04-dependency-index.md)

**Objective.** Map changed lines to symbols on the correct side, and extract resolvable calls and explicit unresolved references.

**Dependencies.** S2.

**Owner.** Eng A. **Estimate:** 6–9 days.

**Parser evaluation (task 3.1).** The decision is **nikic/php-parser ^5.7**.
- It is BSD-3, has no runtime autoload, tolerates errors (`ErrorHandler\Collecting`), provides `NameResolver`, and supports PHP 8.5 syntax.
- Rejected alternatives:
  - PHPStan or BetterReflection as a primary engine: these need autoload and Magento `generated/` code, are heavy, and couple us to a bootstrap.
  - microsoft/tolerant-php-parser: unmaintained.
- Record this as an ADR in `docs/adr/0001-php-parser.md`.

| ID | Task |
|---|---|
| 3.1 | Write the ADR above, plus a spike that parses the full internal Magento project and records time, memory and the error count. |
| 3.2 | Write `SymbolExtractor`.<br>• Extracts namespaces, `use` imports (class, function, const), classes, interfaces, traits, enums, methods, functions, class constants and properties.<br>• Each symbol records start and end lines, a signature hash and a normalized body token hash.<br>• `SymbolId` is the FQN key, lowercased for classes and methods, with the display form preserved. |
| 3.3 | Write `ChangedSymbolMapper`.<br>• Old ranges map to old-blob symbols, and new ranges to new-blob symbols.<br>• Classification diffs the two symbol tables by `SymbolId`: `added`, `removed`, `signature_changed`, `body_changed`, `formatting_only` (lines changed but token hash equal), or `class_level`/`file_level` for lines outside any method. |
| 3.4 | Write `ReferenceExtractor` and `TypeScope`. Resolved targets:<br>• `new X` → `X::__construct`<br>• `X::m()`<br>• `$this->m()`, `self::`, `static::`, `parent::`<br>• `$this->prop->m()` when `prop` is typed through a constructor-promoted param, a typed property or a `@var` docblock (the Magento DI pattern)<br>• typed parameters<br>• `$x = new X` in the same scope<br>• `extends` and `implements` edges |
| 3.5 | Write the unresolved-reference record `{reason, expr_text, location}`. Reasons: `dynamic_method_name`, `variable_class`, `unknown_receiver_type`, `magic_call` (`__call`, DataObject getters), `call_user_func`. |
| 3.6 | Add a debug command, `symbols:changed --base --head`. |

**Fixture.** A neutral class `Acme\Pricing\Calculator` across 2 commits:
- `total()` has a body change.
- `legacyTotal()` is removed.
- `format()` is untouched but sits in the same file.
- `Acme\Pricing\Cart::checkout()` calls `$this->calculator->total()` through a promoted constructor property.

**Expected result**
```
body_changed  Acme\Pricing\Calculator::total()       head 4a7d… src/Pricing/Calculator.php:21-29
removed       Acme\Pricing\Calculator::legacyTotal() base 9e1c… src/Pricing/Calculator.php:31-38
edge(call, inferred) Acme\Pricing\Cart::checkout() → Calculator::total()  head 4a7d… src/Pricing/Cart.php:17
```
`format()` is absent from the output.

**Negative tests**
- `$this->$name()` produces one `unresolved(dynamic_method_name)` with its location and no edge.
- A file with a syntax error yields `parse_error` for that path at that revision, and the other files still analyze.

**Definition of done.**
- 100% of the fixture assertions pass.
- Every symbol, edge and unresolved record has a non-null rev, path and line.
- The spike parses the internal Magento project's `app/code` with zero parser crashes; parse errors, if any, are listed.
