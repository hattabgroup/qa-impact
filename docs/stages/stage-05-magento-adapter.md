# Stage 5: Magento adapter

**Status:** Planned  
[← Stage 4](stage-04-dependency-index.md) · [Plan overview](README.md) · [Stage 6 →](stage-06-impact-analysis.md)

**Objective.** Discover enabled modules and source roots, and contribute DI, plugin, area and REST relationships to the shared index. Publish an honest support matrix.

**Dependencies.** S4.

**Owner.** Eng B (Magento). **Estimate:** 8–12 days.

**Adapter contract.**
```php
interface FrameworkAdapter {
  public function id(): string;                     // "magento"
  public function detect(SnapshotSource $s): bool;  // app/etc/config.php or magento/framework in composer.lock
  public function fileExtractors(): array;          // per-file, content-keyed (XML readers)
  public function deriveFacts(SnapshotView $v): DerivedFacts; // merged multi-file facts (areas, order)
}
```

| ID | Task |
|---|---|
| 5.1 | **`ModuleDiscovery`.**<br>• Enabled modules and their order come from `app/etc/config.php` at the revision. That order is already Magento's sequence-sorted order, so it serves as the merge order.<br>• Roots: `app/code/<V>/<M>/registration.php`, and `vendor/*/*/registration.php`, which is parsed statically for `ComponentRegistrar::register(MODULE, '<Name>', __DIR__)`.<br>• Each file maps to the module whose root is its longest matching prefix.<br>• Composer-installed internal packages and third-party modules are handled the same way. |
| 5.2 | **`DiConfigReader` and `AreaMerger`.**<br>• Reads `etc/di.xml` (global) and `etc/{frontend,adminhtml,webapi_rest,webapi_soap,graphql,crontab}/di.xml`.<br>• The effective config for area X is global merged in module order, then area X merged in module order.<br>• `preference` edges are emitted per effective area. A preference that appears only in `frontend` is **not** emitted for `adminhtml`. |
| 5.3 | **`PluginReader`.**<br>• Reads `<type><plugin name type sortOrder disabled>` per area and honours `disabled="true"` overrides.<br>• Plugin methods `before|around|after<Method>` become edges `Plugin::aroundX → Target::x`, of kind `plugin`.<br>• Plugins declared on an interface or parent apply to implementors through the hierarchy. |
| 5.4 | **`WebapiReader`.** `<route url method><service class method>` becomes the entry point `ep:rest:<METHOD>:<url>`, targeting `Interface::method`. The concrete class is resolved through the `webapi_rest` preferences. |
| 5.5 | **Partial readers.**<br>• `EventsReader`: `events.xml` observers per area, linked to `->dispatch('<literal>')` sites.<br>• `CrontabReader`: `ep:cron:<job>`.<br>• `RoutesReader`: `routes.xml` frontName plus the Controller path convention gives `ep:http:<area>:<front>/<ctrl>/<action>`.<br>• `QueueReader`: `queue_consumer.xml` gives `ep:consumer:<name>`. |
| 5.6 | **`GeneratedClassMapper`.** Maps `XFactory` → `X::__construct`, `X\Proxy` → `X`, `X\Interceptor` → `X`, and `*ExtensionInterface`/`*Extension` → owner. Never reads `generated/`. |
| 5.7 | **Non-PHP changed files** (`.phtml`, layout XML, `.js`, `.less`, UI components) are associated with their module at `module` strength. They are not partial. |
| 5.8 | **Support matrix doc and reuse/licensing assessment** (below). |

**Fixture (neutral).**
- Modules `Acme_Greeting` and `Acme_GreetingFriendly` define `GreeterInterface`.
- The global preference is `DefaultGreeter`. A **frontend-only** preference points to `FriendlyGreeter`.
- `LoggingPlugin` is enabled globally and `disabled="true"` in `adminhtml`.
- `webapi.xml` declares `GET /V1/acme/greeting` → `GreeterInterface::greet`.

**Expected result** (`index:query bindings GreeterInterface`):
```
global      preference → Acme\Greeting\Model\DefaultGreeter        etc/di.xml:4           proven
frontend    preference → Acme\GreetingFriendly\Model\FriendlyGreeter etc/frontend/di.xml:4 proven
adminhtml   preference → Acme\Greeting\Model\DefaultGreeter        (inherited global)     proven
webapi_rest preference → Acme\Greeting\Model\DefaultGreeter        (inherited global)     proven
plugin LoggingPlugin::aroundGreet → greet  areas: global, frontend, webapi_rest (NOT adminhtml)
```

**Negative test.** A module listed as `0` (disabled) in `config.php` contributes no edges, and a query for its preference returns nothing.

**Support matrix (v0.1)**

| Feature | v0.1 status | How it is reported |
|---|---|---|
| Module discovery (app/code, Composer) | **Resolved** | Unknown files are reported as `unowned_path` |
| di.xml preferences, global and area | **Resolved** | `proven` |
| Plugins (before/around/after, disabled, area, inherited) | **Resolved** | `proven`, or `inferred` when matched through the hierarchy |
| webapi.xml REST | **Resolved** | Entry point `ep:rest:*` |
| webapi.xml SOAP | Partial | Same service binding, marked `inferred` |
| Observers and events | Partial | Literal event names are linked. Dynamic names (`$this->_eventPrefix.'_save_after'`) become `unresolved(dynamic_event_name)`. |
| Virtual types | Partial | Name aliased to its base type. `<argument>` overrides are recorded as evidence and not traced. |
| Generated classes | Partial (convention) | `inferred`, with the convention named in the evidence |
| Dynamic dispatch, magic getters, `call_user_func` | Unresolved | Listed with reason and location, and counted in `coverage` |
| GraphQL | Detected only | `schema.graphqls` `@resolver(class:)` extracted by pattern into `ep:graphql:<Type.field>`, marked `inferred` |
| Controllers | Partial | Entry points by routes.xml and path convention. URL rewrites are not resolved. |
| Cron | **Resolved** | `ep:cron:<job>` |
| Queues (consumers) | Partial | Consumer handler is resolved. Publisher-to-topic links are not resolved. |
| Layout, templates, JS, UI components | Module-level | `module` strength |

**Reuse and licensing assessment (task 5.8)**
- **Magector** is a semantic code search for Magento. It is an npm package with ONNX embeddings and HNSW vector search, exposed as an MCP server.
  - It provides similarity ranking, not a static dependency graph.
  - It needs a Node runtime and a model.
  - That conflicts with a deterministic, offline, AI-off core.
  - Its license was not confirmed. Check the repository's LICENSE before any integration.
  - **Recommendation:** no dependency in v0.1. Revisit it as an optional source for the AI-assisted wording backlog item.
- **Magento framework code** is OSL-3.0 or AFL-3.0. Do not copy merge logic or XSDs into the tool. Reimplement it from the public documentation and verify it with fixtures, which keeps the tool's license clean.
- **bitexpert/phpstan-magento** (MIT) is useful only as a reference for the generated-class conventions.

**Definition of done.**
- The area-override fixture passes for all 4 areas.
- Disabled-module and disabled-plugin tests pass.
- Building against the internal 2.4.7-p4 project completes with discovery counts matching `bin/magento module:status`, checked once manually by Eng B.
- `docs/support-matrix.md` is published.
