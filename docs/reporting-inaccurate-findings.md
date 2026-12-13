# Reporting an inaccurate finding

A wrong result is the most important kind of bug in QA Impact: a QA team trusts the report to say what to retest. This page shows how to report one so it can be fixed without seeing your project's code.

**What counts as an inaccurate finding:**
- **False positive:** the report lists an entry point or scenario that the change can't reach.
- **Missed impact:** the change reaches an entry point or scenario, and the report doesn't list it, and doesn't warn about it either (a partial reason, a possible caller, or a module-level match).
- **Wrong evidence:** a path, file, line or strength in the evidence is wrong.
- **Wrong change detection:** a changed method or file is missing, or reported wrongly.

A missed impact that the report *does* warn about, for example under "Possible callers the index could not prove", is a known limit rather than a bug. Reports of those are still welcome as feature requests.

## 1. Collect the facts: `--debug-bundle`

Run the same analysis again with `--debug-bundle`:

```
qa-impact analyze --repo=. --base=<base> --head=<head> --debug-bundle
```

It writes `qa-impact-bundle.zip` (into `--out` when given, else into the current folder; `--debug-bundle=<file.zip>` picks the name). Inside:

| File | What it holds |
|---|---|
| `qa-impact.json`, `qa-impact.md` | The result and the report. The finding ids (`ep:…`, `sym:…`, `scn:…`) are the report's anchors. |
| `config.json` | The resolved configuration, and where each value came from |
| `environment.json` | The versions of QA Impact, its Magento adapter, PHP and its extensions, SQLite and Git, and the command line |
| `sources/<commit>/<path>` | Only with `--include-sources`: the files the change touched, and every file the evidence cites, at those commits |

The path of your repository is written as `<repo>`, and your home folder as `~`.

**Check the bundle before you share it.** The result names your classes, methods, files and modules, and quotes short code excerpts. With `--include-sources`, the bundle holds your project's code. For a closed-source project, don't attach the bundle to a public issue. Use it to write the reproducer below, and copy only the versions from `environment.json`.

## 2. Reproduce it with made-up code: `repro:init`

```
qa-impact repro:init /tmp/repro
```

This creates a small Git repository with one Magento-shaped module and two commits, tagged `base` and `head`. It contains no Magento code. Its `README.md` walks you through reshaping it:

1. `git reset -q --hard base`, then add the classes, XML and calls that have the same shape as your case, with made-up names. Keep only what the problem needs: usually the changed method, the chain of calls, preferences or plugins to the entry point, and the entry point's declaration (`webapi.xml`, `routes.xml`, `crontab.xml` …).
2. Save that as `base`, make the change, and save it as `head`. The exact commands are in the README.
3. Run `qa-impact analyze --repo=/tmp/repro --base=base --head=head` and check that it shows the same problem.

Use `--module=Vendor_Module` for a different module name, and add modules as your case needs them (listing each in `app/etc/config.php`).

For a Laravel project, use `--framework=laravel`:

```
qa-impact repro:init /tmp/repro --framework=laravel
```

This creates a Laravel 12 application with no Laravel code and no `vendor/`. An interface is bound in `AppServiceProvider`, and the controller of `GET /greeting/{name}` uses it; `head` changes the bound class. Reshape it the same way: keep only the routes, controllers, bindings, commands, jobs, listeners, templates or components the problem needs. Set your Laravel version in `composer.json` and `composer.lock`, with the packages your case uses (Livewire, Inertia, Filament). For Laravel 10 or earlier, replace `bootstrap/app.php` with the HTTP and Console Kernels.

If the problem only appears with a real dependency in `vendor/`, write a small stand-in package under `vendor/` in the reproducer, with a `registration.php`, instead of the real one.

## 3. Open the issue

Use the [inaccurate finding](https://github.com/hattabgroup/qa-impact/issues/new?template=inaccurate-finding.yml) form, with:
- the finding id from the report (for a missed impact, the entry point you expected);
- what the report says and what it should say, and why: for example, the call chain you know exists;
- the reproducer: a link to a public repository, or the folder packed with `tar -czf qa-impact-repro.tar.gz .` (`.git` included) and attached;
- the command you ran, and the versions from `environment.json`.

## What happens next

A maintainer turns the reproducer into a test that fails, fixes the tool until it passes, and links the fix to your issue. The test keeps the problem from coming back. If you'd like to fix it yourself, [CONTRIBUTING.md](../CONTRIBUTING.md) explains how: start with the failing test.
