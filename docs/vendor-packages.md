# Code changes inside Composer packages

Your own modules may ship as Composer packages in `vendor/`. When a merge request installs or upgrades one, the project's Git diff shows only `composer.lock`. Without help, QA Impact cannot see what changed inside the package, so an upgrade gives a partial report (`vendor_packages_skipped`).

The `vendor.diff_packages` setting fixes this for the packages you name. QA Impact compares their code at the two versions `composer.lock` records, and analyses the files that differ like your own code: changed methods, configuration, entry points and evidence. In a deployment report, they belong to the merge request that changed `composer.lock`.

## Turn it on

List the packages, as `fnmatch` patterns on the package name. Name only the packages you change often, usually your own. A Magento upgrade would add thousands of files to a report.

In `qa-impact.yml`:

```yaml
vendor:
  diff_packages:
    - acme/*
    - other/single-package
```

Or with an environment variable, comma-separated:

```
QA_IMPACT_VENDOR_DIFF_PACKAGES='acme/*,other/single-package'
```

Or on the command line: `--set vendor.diff_packages=acme/*`.

The default is no package: the report then stays as in 0.1.2.

## Where the other version comes from

Nothing is downloaded and no credentials are needed. The installed `vendor/` holds one version of each package, usually the new one. QA Impact finds the other version in the first of these places:

1. **`vendor/` itself,** when the installed `composer.lock` has that version.
2. **The package archive** in the cache directory (`<cache_dir>/packages/`). Every run with the setting saves a copy of the installed version of each named package, once per version, and only the files the index reads. A server that analyses every deploy therefore already has the old version when the next upgrade arrives.
3. **The package's own Git clone.** Composer installs a package from source as a Git clone (`vendor/<name>/.git`). QA Impact reads the locked commit from it, with `git ls-tree` and `git cat-file`, and saves it to the archive.

When the version is in none of them, the report stays partial. The reason names the package and says that its next upgrade will be compared. This happens the first time, for a package installed as a zip that the archive does not have yet.

## When vendor/ was installed from another composer.lock

This is about the `vendor/` the analysis reads, not about a package the merge request upgrades. A runner or dashboard server often holds a `vendor/` installed weeks earlier, or from another branch. QA Impact indexes only the packages whose installed version is the one each revision locks. The others are left out, because their code would be the wrong code.

Since 0.2.4, only packages that can add modules, themes or providers make the report partial (`vendor_packages_skipped`). These are Magento modules, themes and libraries such as `magento/framework`, any package with a `registration.php` among its autoload files, and Laravel packages with `extra.laravel`. Plain libraries (an SDK, Guzzle, Laminas), Composer plugins, coding standards and Magento language packs are counted in the message, but on their own they leave the report complete. The coverage line still says `vendor: partial`.

To avoid the reason altogether, keep the analysed `vendor/` in step with the code:

- Run `composer install` from the head revision's `composer.lock` before the analysis. In CI this is the job's normal install. On a dashboard server, run it in the project folder after the fetch.
- Name your own packages in `vendor.diff_packages` (for example `revton/*`). Each run then archives their installed version, and a later report can read the version it needs even when `vendor/` has moved on.

## What the report shows

- **What changed → Composer packages:** one line per package, with the number of files that differ.
- **Changed symbols, configuration changes and evidence** cite the files as `vendor/<name>/<path>`. These paths are not in the project's Git.
- **An installed package:** its files are listed as added. Its entry points are reported as added, and its plugins, preferences and observers are traced to the existing code they change.
- **A removed package:** its files are listed as deleted, and its entry points as removed. The old version must be in the archive, since `vendor/` no longer has it.
- **Coverage:** `vendor` is `indexed` on both sides, and configuration is compared `with_vendor`.

The JSON schema does not change (1.1). Package versions are not in the JSON yet.

## Cost

The archive takes a few MB for a few dozen packages; 58 packages of a real project took 13 MB. Only the packages composer.lock moved are compared, so a run without a package change costs nothing extra apart from archiving new versions.
