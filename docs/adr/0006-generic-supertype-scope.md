# ADR 0006: Scope dispatch through generic supertypes to the subclass's module

**Status:** Accepted (2026-12-15, 0.2.2).

## Context

When a class `C` overrides `T::m()`, the tracer lifts the change to `T::m()`, because a call typed against `T` may run on a `C` ([stage 6](../stages/stage-06-impact-analysis.md)). That rule is sound, and it is precise when `T` is a real extension point: a shipping carrier, a totals collector, a product type.

It fails for types that nearly every module extends, such as Magento's `DataObject`, `AbstractModel`, `AbstractDb`, `Template` and the UI component data providers. Every module calls their methods on objects of its own. A new model's `getCode()` reached the credit memo page through `Totals::addTotal()`'s `$total->getCode()` on a `DataObject`.

A real deployment moved one module, 113 files, into a Composer package. With 0.1.4:
- 1,841 seeds reached 1,997 entry points, which is every page, API and cron of the store;
- 160,000 paths were written in 1.75 GB of JSON;
- the run died with an out-of-memory error at 4 GB.

Two earlier reports from another store had 19,000 and 28,000 paths. Both had the same cause.

The counts in that store separate the two kinds of type:

| Type | Subtypes, direct or not |
|---|---|
| `DataObject`, `AbstractBlock`, `Action` | 1,700 to 3,100 |
| `AbstractModel`, `AbstractDb`, `AbstractCollection` | 390 to 640 |
| `Generic` (admin form), `Config\Value`, `Column` | 110 to 140 |
| UI `DataProviderInterface`, `AbstractDataProvider` | 97, 64 |
| Payment `AbstractMethod`, `AbstractPrice` | 27 |
| `AbstractCarrier`, `AbstractTotal`, `Product\Type\AbstractType` | 14, 12, 7 |

## Decision

- **A supertype is generic** when 50 or more types extend or implement it, directly or not (`ImpactGraph::GENERIC_SUBTYPES`). The count stops at the threshold, so it stays cheap.
- **A trace lifted from `C` into a generic supertype declared in another component is scoped to `C`.** In a scoped state, the tracer follows a hop or an entry point only when its evidence lies in one of these places:
  - **`C`'s own component.** This ends the scope: that code creates its `C` objects and is followed as usual.
  - **A component that declares one of `C`'s supertypes, or no component.** The scope continues: framework code handles the object on the module's behalf, as `AbstractModel::load()` calls the resource model's `load()`.
- **Nothing is dropped silently.** A scoped method whose other callers are left out gets one `dispatch_scoped` note, at its declaration, shared by every seed that reaches it. The note appears under "May also reach".
- **Only code in a component is scoped.** Laravel declares no components, so Laravel results do not change. Adapters need no new contract.

## Alternatives rejected

| Option | Why not |
|---|---|
| A list of generic types per adapter | The adapter API is frozen for 0.2 (ADR 0002). A list goes stale, and misses third-party bases such as UI data providers. |
| Count direct subtypes only | `DataProviderInterface` has 3 direct implementors and 97 in all. The data provider of the moved module still reached 25 Helpdesk pages. |
| Never lift to generic types | Would lose the module's own code that runs through the framework: `$look->load()` runs `AbstractModel::load()`, which runs the changed resource model. |
| Rely on `max_fanout` | `DataObject::getCode()` has fewer than 200 callers, so the trace still reaches the whole store, one generic method at a time. |
| Receiver type analysis | It would answer which objects reach a call, but it is a new analysis of its own. The component rule fixes the cases seen in practice. |

## Consequences

- On the moved module, the entry points went from 1,997 to 28. 26 of them are the module's own pages, crons and layouts. The other two are a changed add-to-cart observer and a theme style sheet. The run took 32 s on a warm index instead of 8 min 41 s, and visited 6,137 states instead of 6.2 million.
- An extension point with 50 or more subtypes, whose dispatcher sits in a module that declares none of `C`'s supertypes, is no longer followed through that dispatcher. The `dispatch_scoped` note names the method, so a tester can check its callers.
- Reports of ordinary Magento changes lose the same kind of over-reach. On another store's deploy (a removed payment module, two new modules and a plugin on the admin order view: 392 changed symbols), the entry points went from 1,520 to 562. None was added. Each of the 958 that were dropped was reached only through a lift into a generic supertype: 851 through `AbstractModel` methods of the removed model, and the others through `Form\Container::setLayout()` (bundle and downloadable product pages, for the order view plugin), a config field's `_getElementHtml()` (frontend checkout layouts) and `AbstractCollection::addFieldToFilter()`. The removed module's own admin route is still reached. The JSON went from 217 MB to 21 MB, and the run on a warm index from 65 s to 34 s.
- The parity fixtures are unchanged, since none of them has a generic supertype.

## Addendum (0.2.4): the scope through another hierarchy

A scoped trace keeps climbing in the supertypes' code, and there it can lift through another class hierarchy. In Magento's UI components, `Field::prepare()` is lifted to `UiComponentInterface::prepare()`, and `AbstractComponent` calls `$this->prepareChildComponent()`. The tracer resolves such a `$this` call on the class it lifted from, here `Field`. Until 0.2.4 it ended the scope there, as if `Field` were `C`, and followed every caller in every module.

Now a `$this` call resolved on a subclass ends the scope only when that subclass is `C`. In any other case it is the supertypes' code handling the object, and the scope continues.

On a store's merge request that adds a module with admin forms (816 seeds), one data provider had reached 89 entry points within 22 calls, including every admin mass action. Its trace stopped at the 50,000-state limit. With this change it reached 7 entry points in 2,502 states. The whole report kept its entry points, lost all 97 `truncated` places (12,896 stopped traces), and no longer listed 86 entry points "beyond max_depth".
