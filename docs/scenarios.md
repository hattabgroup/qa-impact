# Scenario catalogs (`qa-scenarios.yml`)

A scenario catalog is a YAML file your QA team owns. It lists your regression scenarios and, for each one, the parts of the application it exercises. When `qa-impact analyze` runs on a change, it matches the change against the catalog and produces a checklist with two parts:

- **Scenarios to run.** Every scenario the change reaches, sorted by business priority, each with a "why" line that shows the evidence.
- **Entry points without a scenario.** Every reached entry point (REST route, page, cron job …) that no scenario names. Each one comes with a question for QA. Your answer becomes a new scenario, or an extra selector on an existing one.

The catalog is optional. Without one, every reached entry point is listed with a question.

## Setting it up

Keep one file per team, for example in the project repository:

```yaml
# qa-impact.yml at the repository root
scenarios:
  catalogs: [qa/checkout.yml, qa/catalog.yml]
```

- Paths are relative to `qa-impact.yml`.
- You can also set them with `--set scenarios.catalogs=qa/checkout.yml,qa/catalog.yml` or the `QA_IMPACT_SCENARIOS_CATALOGS` environment variable. Those paths are relative to the working directory.
- The files are read from disk where the tool runs (in CI, the checkout), not from the analysed revision.
- Ids must be unique across all the files.

## A scenario

```yaml
version: 1
scenarios:
  - id: CHECKOUT-001                  # stable; never reuse an id
    title: Guest places an order with a saved shipping address
    owner: team-checkout              # optional
    priority: critical                # critical | high | medium | low
    entry_points:                     # what the scenario exercises (at least one)
      - rest: "POST /V1/guest-carts/*/shipping-information"
      - http: "frontend:checkout/index/index"
    steps:
      - "Add a simple product to the cart as a guest"
      - "Enter a shipping address and continue to payment"
      - "Place the order with Check / Money order"
    expected:
      - outcome: "The order is created and the confirmation page shows its number"
        source: { type: jira, ref: "SHOP-1234" }
    tests:                            # optional
      - { type: phpunit, ref: 'Acme\Checkout\Test\Unit\Model\ShippingTest' }
      - { type: mftf, ref: StorefrontGuestCheckoutTest }
```

| Key | Required | Notes |
|---|---|---|
| `id` | yes | Letters, digits, `.`, `_` and `-`. The report links to it as `scn:<id>`. |
| `title` | yes | |
| `priority` | yes | The business priority. The report sorts by it. |
| `entry_points` | yes, unless retired | One or more selectors (below) |
| `owner` | no | |
| `steps` | no, but warned | Shown as a numbered list |
| `expected` | no, but warned | Each outcome **must** have a `source` with `type` (`jira`, `spec`, `confluence`, `test`, `qa-lead`) and `ref`. |
| `tests` | no | `type` and `ref`. A `phpunit` class is looked up in the index. |
| `retired: true` | no | Keeps the id reserved. A retired scenario is never matched. |

## Selectors

Each `entry_points` item has exactly one key. In a value, `*` matches any characters, and matching ignores case. The entry point selectors depend on the framework; a catalog may use those of every adapter that runs on the project.

| Selector | Example | Matches |
|---|---|---|
| **Magento** | | |
| `rest` | `"GET /V1/carts/mine"`, `"/V1/carts/*"` (any method) | A REST route from `webapi.xml` |
| `soap` | `'Magento\Quote\Api\CartManagementInterface::placeOrder'` | A SOAP service operation |
| `http` | `"frontend:checkout/cart/add"`, `"checkout/cart/*"` (any area) | A controller: `[area:]frontName/controller/action` |
| `layout` | `"frontend:catalog_product_view"`, `"default"` (every page), `"customer_account*"` | A page by its layout handle: `[area:]handle`. The handle is the layout file's name, which for a page is usually `frontName_controller_action`. |
| `graphql` | `"Query.products"`, `"Mutation.placeOrder"` | A GraphQL field with a resolver |
| `cron` | `"sales_clean_quotes"` | A cron job |
| `consumer` | `"async.operations.all"` | A message-queue consumer |
| `cli` | `"indexer:reindex"`, `"acme:*"` | A `bin/magento` command by its name |
| **Laravel** ([laravel.md](laravel.md)) | | |
| `route` | `"GET /users/{user}"`, `"/users/*"` (any method) | A route: `METHOD /uri`, with its parameters as written (`{user}`, `{post?}`). `PUT` stands for `PUT\|PATCH`, and `ANY` for `Route::any()`. |
| `route_group` | `"web"`, `"api"`, `"global"` | Every route of a middleware group, reached through the group's middleware (`global`: the global middleware) |
| `livewire` | `"cart-summary"`, `"pages::settings"` | A Livewire component by its name |
| `filament` | `'admin:App\Filament\Resources\OrderResource'`, `'admin:App\Filament\Resources\OrderResource*'` (with its pages) | What a Filament panel serves: `panel:class` |
| `command` | `"invoices:send"` | An Artisan command by its name |
| `job` | `'App\Jobs\SendInvoice'` | A queued job, or a queued listener, by its class |
| `schedule` | `"command:invoices:send"`, `'job:App\Jobs\Prune'`, `"call:*"` | A scheduled task: `command:`, `job:` or `call:` and what it runs |
| **Any framework** | | |
| `entry_point` | `"ep:rest:POST:/V1/carts/mine/*"` | Any entry point id as it appears in the report |
| `event` | `"sales_order_place_after"` | An event the change's trace passes through |
| `symbol` | `'Magento\Quote\Model\QuoteManagement::placeOrder'` or `'Acme\Cart\Model\Adder'` | A PHP method (or a class and all its methods) whose code can run the changed code |
| `view` | `"posts.show"`, `"posts.*"`, `"blog::post"`, `"Users/Show"`, or a path such as `"resources/views/layouts/app.blade.php"` | A view file the change's trace passes through, the changed file included. Laravel: a Blade dot name (`resources/views/posts/show.blade.php`), a package view by its namespace (the app's override or the package's file), or an Inertia page (`resources/js/Pages/Users/Show.*`). Other frameworks: the file's path. |
| `module` | `"Magento_Checkout"` | A module with a changed file, or whose entry point the change reaches. A module the trace only passes through does not count. Laravel apps have no components, so it matches nothing there. |

Only the entry-point selectors (Magento's and Laravel's, and `entry_point`) **cover** an entry point. A scenario matched through `symbol`, `event`, `view` or `module` is still listed under "Scenarios to run", but it does not remove entry points from "Entry points without a scenario". Prefer entry-point selectors: they say what QA actually calls.

The easiest way to write a selector is to copy it from a report. The "Entry points without a scenario" section shows each entry point as, for example, REST `POST /V1/carts/mine`, which you write as `rest: "POST /V1/carts/mine"`, or route `GET /users/{user}`, which you write as `route: "GET /users/{user}"`.

## Checking a catalog

```
qa-impact scenarios:validate --repo=. qa/checkout.yml qa/catalog.yml
qa-impact scenarios:validate --repo=.                 # the files from qa-impact.yml
qa-impact scenarios:validate --repo=. --syntax-only   # no index needed
```

**Errors** (exit code 2) are listed all at once, each as `file:line: message`:
- invalid YAML;
- an unknown or missing key;
- a duplicate id;
- an unknown or malformed selector;
- an expected outcome without a source.

`analyze` refuses an invalid catalog the same way before it starts.

**Warnings** (exit code 0):
- a scenario without steps or without expected outcomes;
- a selector that matches nothing in the index of `--rev` (default `HEAD`). That is usually a typo, or code that moved.

Editors can also check the file against [resources/schema/qa-scenarios.v1.json](../resources/schema/qa-scenarios.v1.json). With the YAML language server, add a first line `# yaml-language-server: $schema=<path to that file>`.

## Reading the checklist

- **Evidence** is how certain the link is:
  - `proven`: every step is an exact reference;
  - `inferred`: at least one step relies on a declared type, an interface, a di.xml preference, a container binding or a convention;
  - `module`: matched by a module selector.
- **Why** shows the chain from the changed code to what the scenario names, with a file and line for each step. For example: *`DefaultGreeter::greet()` changed ← `GreeterInterface::greet()` (di preference) ← REST `GET /V1/acme/greeting`*.
- **Linked tests** are tests the scenario declares, and tests that reference the changed code directly. The tool never guesses tests from similar names.
- If the report says **PARTIAL**, the analysis could not follow everything. The reasons are at the top of the report, so treat the checklist as a minimum.
