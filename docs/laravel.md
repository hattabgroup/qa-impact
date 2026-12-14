# QA Impact for Laravel

QA Impact reads a Laravel application's code at two commits and lists what a tester should check: the routes, Livewire components, Filament pages, Artisan commands, queued jobs and scheduled tasks that the change can affect. It never boots the application. It reads PHP, Blade and front-end files statically, so it needs no database, no `.env` and no `vendor/`.

This page covers what a Laravel report shows and how to set it up. The [support matrix](support-matrix.md#laravel-adapter-v02) lists each Laravel feature with its status. Laravel 12 and 13 are supported, 11 works, and 10 and older are best effort.

## Try it

Run QA Impact on two commits of your application. Docker needs nothing else installed ([install.md](install.md)):

```
cd your-laravel-app
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:$PWD" -w "$PWD" ghcr.io/hattabgroup/qa-impact:0.2 \
  qa-impact analyze --repo=. --base=origin/main --head=HEAD --out=qa-impact-out
```

The Laravel adapter is chosen on its own when `composer.json` requires `laravel/framework`. `qa-impact config:dump --repo=.` shows `adapters: auto → laravel (default; detected)`. To set it explicitly, add `adapters: [laravel]` to `qa-impact.yml`.

To see a complete report first, build the synthetic shop in [examples/laravel-shop](../examples/laravel-shop/README.md). It has a container binding, an event with a queued listener, a scheduled job, Blade components, a Livewire component and an Inertia page.

In GitHub Actions, use `hattabgroup/qa-impact@v0.2` ([ci-github.md](ci-github.md)). In GitLab CI, see [ci.md](ci.md).

Until 0.2.0 is released, the `:0.2` image and the `@v0.2` action don't exist yet. Use the pre-release instead: the image `ghcr.io/hattabgroup/qa-impact:0.2.0-beta.1`, and `hattabgroup/qa-impact@v0.2.0-beta.1` with `image: ghcr.io/hattabgroup/qa-impact:0.2.0-beta.1`.

## What the report lists

`qa-impact-out/qa-impact.md` is the checklist, and `qa-impact.json` has the same content for tools. For a Laravel application, the entry points are:

| Kind | Shown as | Id | A change reaches it through |
|---|---|---|---|
| `route` | route `GET /users/{user}` | `ep:route:GET:/users/{user}` | Its controller action or closure, its middleware's `handle()`, its FormRequest's hooks, its route model binding, the Blade, Livewire or Inertia views it renders, and the pages that send it requests (`form.post(route('users.store'))`) |
| `route_group` | route group `web (every web route)` | `ep:route_group:web` | A middleware of the group (`global` is the global middleware) |
| `livewire` | Livewire component `cart-summary` | `ep:livewire:cart-summary` | Its class (actions, hooks, `render()`) or its file, and its view |
| `filament` | Filament `admin App\Filament\Resources\OrderResource` | `ep:filament:admin:App\Filament\Resources\OrderResource` | Any method of the resource, page or widget, and the code it calls |
| `command` | command `invoices:send` | `ep:command:invoices:send` | Its `handle()` |
| `job` | queued job `App\Jobs\SendInvoice` | `ep:job:App\Jobs\SendInvoice` | Its `handle()`. Queued listeners are jobs too. |
| `schedule` | schedule `command invoices:send` | `ep:schedule:command:invoices:send` | What the task runs: a command, a job or a callable |

A route, command or scheduled task is also listed as **changed** when its definition changes alone: a route's middleware, a command's signature, or a task's frequency.

The trace also follows how Laravel connects code:
- **Container:** the container bindings, facades and `app(X::class)`.
- **Dispatch:** jobs, events and their listeners, model observers, and mailables and notifications.
- **Eloquent:** local scopes.
- **Methods Laravel calls on your objects:** code that creates an API resource, a validation rule, a `Responsable` or an exception reaches its `toArray()`, `validate()`, `toResponse()` or `render()`. A queued job's `handle()` reaches its `failed()`, `backoff()` and other hooks.

Each step of the evidence names how it was made, for example "container binding `PaymentGateway` → `StripeGateway`".

### Notes: what Laravel runs by convention

Some code runs without a call in your code: Laravel calls it by name or by convention. When the trace reaches such code, the report adds a note under **May also reach**, saying what runs it:

| Note | On | Says |
|---|---|---|
| `policy_ability` | a policy method | `can('update', App\Models\Post)` |
| `gate_ability` | a method `Gate::define()` names | `can('admin')` |
| `eloquent_accessor` | an accessor | `$post->slug` |
| `eloquent_relation` | a relation method | `$post->author, with('author')` |
| `eloquent_property` | `$with`, `casts()`, `$fillable` and the model's other properties | when Eloquent reads it, e.g. "every query of Post eager-loads these relations" |
| `service_provider` | a provider's `register()` or `boot()` | they run on every request and command |
| `config_callable` | a method a configuration file names | `config('feed.feeds.main.items')` names it |
| `config_file` | a file of a configuration directory outside `config/` | `config('mail.…')` |
| `unrouted_controller_method` | a controller method no route reaches | dead code, or a route the tool could not read |
| `dynamic_view_name` | code that renders a computed view name | the expression |

Test what the note names as well as the listed entry points.

### When the report is partial

The report is **partial** (exit code 3) when part of the change can't be followed. The reasons are at the top of the report, so treat the checklist as a minimum. For Laravel, the usual ones are:
- `untraced_file`: a changed configuration file, migration or translation. The message says what to test, for example "the features that use `config('services.…')`", or "run the migration on a copy of production data and test its rollback".
- `untraced_view_file`: a changed template, page or script that no code the tool knows renders or imports. Error pages and overrides of the framework's mail and pagination views get their own message.
- `vendor_not_indexed`: `composer.lock` changed and `vendor/` isn't installed, so package changes aren't compared.

## Scenario catalogs

A catalog maps your regression scenarios to entry points, so the report says which scenarios to run ([scenarios.md](scenarios.md)). Laravel's selectors:

```yaml
version: 1
scenarios:
  - id: CHECKOUT-001
    title: A customer pays an order by card
    priority: critical
    entry_points:
      - route: "POST /checkout"
      - route: "/orders/*"            # any method
      - livewire: "cart-summary"
      - job: 'App\Jobs\CapturePayment'
    steps: ["Add a product to the cart", "Pay with a test card"]
    expected:
      - outcome: "The order is paid and the confirmation page shows its number"
        source: { type: jira, ref: "SHOP-12" }
  - id: ADMIN-003
    title: An admin refunds an order
    priority: high
    entry_points:
      - filament: 'admin:App\Filament\Resources\OrderResource*'
      - view: "orders.refund"         # resources/views/orders/refund.blade.php
    steps: ["Open a paid order in the admin panel", "Refund it in full"]
    expected:
      - outcome: "The order is refunded and the customer gets an e-mail"
        source: { type: qa-lead, ref: "refund checklist" }
```

`route_group`, `command` and `schedule` work the same way (`route_group: web`, `command: "invoices:send"`, `schedule: "command:invoices:send"`). The easiest way to write a selector is to copy it from a report's "Entry points without a scenario". Laravel apps have no components, so `module:` selectors match nothing there.

## Checking what the tool reads

| Command | Shows |
|---|---|
| `qa-impact laravel:routes --repo=.` | Every route read: methods, URI, name, action, middleware, where it is declared, and the route issues. With `--compare=routes.json`, the output of `php artisan route:list --json`, it reports the routes missed and the differences. |
| `qa-impact laravel:bindings --repo=. [type]` | The container bindings and facades, or for one class or interface what it is bound to and the entry points that use it. |
| `qa-impact laravel:filament --repo=.` | Each Filament panel and what it serves. |
| `qa-impact entry-points --repo=. --kind=job` | The entry points of one kind. |
| `qa-impact index:issues --repo=.` | What the tool could not resolve, with file and line. Examples: a computed route URI, a package whose routes aren't read, a view that doesn't exist. |

Each command takes `--rev` for another commit and `--format=json`.

## Limits

The [support matrix](support-matrix.md#laravel-adapter-v02) has the details. The main ones:
- **Routes that packages register aren't read**, since their service providers don't run. The issue `package_routes_not_read` names the package.
- **Custom casts are noted, not traced to routes.** A change in a cast's `get()` or `set()` reaches the models whose casts use it, and the report notes "reading and writing the attributes of User". It doesn't list the routes that read those attributes.
- **Objects created from a class string aren't linked.** `new $rule()` or a resource made in a package doesn't reach the methods Laravel calls on it.
- **Filament is detected, not traced deeply.** A change in a resource lists its pages, but forms, tables and actions aren't followed further.
- **Model events fire only from calls on a model of known type.** `$user->posts()->create()` and query builder calls don't reach observers.
- **`.env` and the database aren't read.** Behaviour that depends on configuration values or data is outside the trace.

A result that looks wrong is worth a report. `qa-impact repro:init --framework=laravel` creates a small repository to reproduce it without your code ([reporting-inaccurate-findings.md](reporting-inaccurate-findings.md)).
