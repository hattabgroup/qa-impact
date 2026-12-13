# ADR 0004: Named closures

**Status:** Accepted (2026-12-12, v0.2 stage L0). Decision D17. Implemented in [L2](../stages/v0.2/l02-php-layer.md).

## Context

Laravel apps put real logic in closures:
- routes: `Route::get('/', function () {...})`;
- listeners: `Event::listen(...)`;
- the schedule: `Schedule::call(...)`;
- console commands: `Artisan::command(...)`.

In v0.1, code inside a closure at file top level belongs to the `file:<path>` symbol, and `SeedBuilder` never seeds file-level symbols. An edit inside a closure route therefore gives no seed and no warning. That is a silent miss, which the v0.2 ground rules forbid.

## Decision

Each closure is a symbol with a stable, readable name:

```
closure:<path>@<anchor>
```

- **The anchor** is the chain of calls that the closure is an argument of, with literal arguments (strings, numbers, booleans, `X::class`, and arrays of these) kept and other arguments dropped. For example, `Route::prefix('admin')->get('/users', function () {...})` gives `closure:routes/web.php@prefix('admin')/get('/users')`. A closure that is not an argument is anchored by what holds it: `$name`, `['key']`, `return`, or else `closure`.
- **Duplicates:** two closures with the same anchor in one file get `#2`, `#3` in source order.
- **Nesting:** a closure inside another closure, method or function is named from that parent, for example `closure:<parent symbol>@<anchor>`. A route inside a group closure is `closure:closure:routes/web.php@prefix('admin')/group()@get('/users')`.
- **Links:** the code around a closure has a `closure` reference to it (it defines the closure and may run it), so a closure's changes reach the callers of the code around it.
- **Hashing:** a closure's body is excluded from the hash of the file or the closure around it. A change inside one closure seeds that closure only, as `body_changed`.
- **One implementation:** `src/Php/Internal/ClosureNamer.php` is shared by `SymbolCollector`, `ReferenceCollector` and the adapter extractors, so a route's action and the closure symbol always agree.

## Alternatives rejected

| Option | Why not |
|---|---|
| Name by line number (`@L12`) | Any edit above the closure renames it, so every change looks like a removal plus an addition. |
| Seed the whole file on any change | Every route in `routes/web.php` would be reported for a one-line change. |
| Hash of the closure's body | Not readable in a report, and changes on every edit, so base and head never match. |

## Consequences

- Named closures are a PHP-layer feature that an adapter turns on (`PhpAnalysisFeatures`). Magento doesn't, so its extractor id and index stay the same.
- Reordering two closures with the same anchor swaps their `#n` suffixes. They are then reported as changed, which over-reports but never under-reports.
