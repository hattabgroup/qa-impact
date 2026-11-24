# Stage 6: Change impact analysis

**Status:** Planned  
[← Stage 5](stage-05-magento-adapter.md) · [Plan overview](README.md) · [Stage 7 →](stage-07-qa-scenarios-reports.md)

**Objective.** Trace backwards from changed symbols and changed XML bindings to callers, modules and entry points, with evidence on every hop.

**Dependencies.** S3–S5.

**Owner.** Eng A, with Eng B as reviewer. **Estimate:** 5–8 days.

| ID | Task |
|---|---|
| 6.1 | **Seed builder.** Seeds are changed PHP symbols (S3), changed XML bindings, and changed entry-point definitions.<br>• For changed XML bindings, the adapter diffs derived facts between the base and head snapshots: preference added, removed or retargeted; plugin added, removed or disabled; route changed.<br>• Seeds for `removed`/`signature_changed` symbols and removed or replaced bindings are traced in the **base** snapshot. `added`/`body_changed` seeds are traced in the **head** snapshot. Results are unioned and labelled with their `side`. |
| 6.2 | **`ImpactTracer`.** A reverse BFS over `call`, `new`, `static_call`, `plugin`, `di_preference` (concrete → interface) and `implements` (`C::m` → `I::m`) edges.<br>• The visited key is `(symbol, area)`, which handles cycles.<br>• `max_depth` defaults to 8, and `max_fanout` to 200 per node. If either limit is hit, the trace is marked `truncated`, which is a partial reason. |
| 6.3 | **`PathSet`.**<br>• Per `(seed, entry point)`, keep the shortest path by hop count. Ties are broken by the lexical order of the hop keys.<br>• Record `alternatives_count`.<br>• Path strength is the weakest hop. |
| 6.4 | **Unresolved references** inside traversed symbols are attached to the result as "may also reach…" warnings with their location. |
| 6.5 | **Draft `AnalysisResult` JSON v1**, plus `JsonWriter` with canonical key order and sorted arrays. Status `partial` when any of these hold:<br>• parse failure on a changed file<br>• `vendor_side_unavailable`<br>• truncation<br>• unreadable `config.php`<br>• `unowned_path` |
| 6.6 | **`analyze` command.**<br>`analyze --repo --base --head \| --mr --target --out=<dir>` writes `qa-impact.json` and a minimal `qa-impact.md`. It works with zero scenarios. |

**Fixture (neutral)**
- `Acme_Cart` calls `GreeterInterface::greet` directly.
- `Acme_Checkout` reaches it indirectly through `Acme_Cart`.
- `Acme_Reports` is unrelated.
- `Acme_Cart` also contains `$this->$handler()`.
- The commit changes `DefaultGreeter::greet()`'s body.

**Expected result (excerpt)**
```
Changed: Acme\Greeting\Model\DefaultGreeter::greet()  [body_changed, head 4a7d…, Model/DefaultGreeter.php:14-22]
Entry points (3):
  ep:rest:GET:/V1/acme/greeting          inferred  hops=2   (direct)
      route etc/webapi.xml:9 → GreeterInterface::greet → DefaultGreeter::greet (preference webapi_rest, etc/di.xml:4)
  ep:rest:POST:/V1/acme/cart/items       inferred  hops=3   (direct caller in Acme_Cart)
      route → Acme\Cart\Model\Adder::add (proven, Adder.php:22)
      → GreeterInterface::greet (typed property, inferred, Adder.php:31) → DefaultGreeter::greet (preference)
  ep:cron:acme_checkout_reminder         inferred  hops=4   (indirect: Acme_Checkout → Acme_Cart)
Not reported: ep:http:frontend:cart/index/add  (frontend preference → FriendlyGreeter, etc/frontend/di.xml:4)
Affected modules: Acme_Greeting, Acme_Cart, Acme_Checkout          (Acme_Reports absent)
Unresolved on traced path: Acme\Cart\Model\Adder::add() `$this->$handler()` Adder.php:40 — dynamic_method_name
```
**Note on the expected result.** The fixture deliberately asserts an area subtlety. Because of the frontend-only preference, the frontend controller does **not** reach `DefaultGreeter`. A second fixture variant changes `FriendlyGreeter` instead and expects only the frontend controller.

**Negative tests**
- A change in `Acme_Reports` yields zero entry points in the other modules.
- A cycle (A→B→A) terminates, with each node visited once.
- A removed preference is traced using the base snapshot's callers.

**Definition of done.**
- Direct, indirect, unrelated, unresolved, area-subtlety, removed-binding and cycle tests pass.
- Every hop in the JSON has `{rev, path, line, kind, strength}`.
- JSON contains no `observed` values.

> **Milestone M2: first technical impact report.** `analyze` on the internal Magento project produces `qa-impact.json` and `qa-impact.md` with zero scenarios configured.
