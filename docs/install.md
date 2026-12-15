# Installing QA Impact

QA Impact is a command-line tool. Install it **on its own**, next to the projects it analyses, not as a dependency of them: it reads the project you point it at with `--repo`, and never runs the project's code. So the PHP version that runs QA Impact doesn't have to match your project's. A Magento 2.4.7 project on PHP 8.2, or a Laravel 10 application on PHP 8.1, can be analysed by QA Impact on PHP 8.4.

It works on Magento 2 and Laravel projects, and finds out which one it is looking at ([support matrix](support-matrix.md); for Laravel, [laravel.md](laravel.md)).

## Requirements

| | |
|---|---|
| PHP | 8.3, 8.4, 8.5 or 8.6 |
| PHP extensions | `dom`, `libxml` and `pdo_sqlite` (required); `phar` (only for `--debug-bundle`) |
| Git | 2.30 or newer |

On Debian and Ubuntu, the extensions come with `php8.3-cli php8.3-xml php8.3-sqlite3` (use your PHP version). The Docker image needs none of this.

## Docker

Nothing else to install. Every release is published at [ghcr.io/hattabgroup/qa-impact](https://github.com/hattabgroup/qa-impact/pkgs/container/qa-impact), tagged with its version (for example `0.1.0`), and stable releases also as `0.1`.

```
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:$PWD" -w "$PWD" ghcr.io/hattabgroup/qa-impact:<version> \
  qa-impact analyze --repo=. --base=origin/main --head=HEAD
```

- `-u "$(id -u):$(id -g)"` writes the report as you, not as root.
- `-v "$PWD:$PWD" -w "$PWD"` mounts the project at the same path inside the container, so the paths in the report are the real ones.
- The index cache goes to `$HOME/.cache/qa-impact`, which is `/tmp` in the container and so is lost with it. To keep it between runs, mount a folder there: `-v "$HOME/.cache/qa-impact:/tmp/.cache/qa-impact"`. A warm cache turns minutes into seconds on a large project.

For GitLab CI, see [ci.md](ci.md); for GitHub Actions, [ci-github.md](ci-github.md).

## Composer

```
composer create-project --no-dev hattabgroup/qa-impact /opt/qa-impact
/opt/qa-impact/bin/qa-impact --version
```

Link it into your `PATH` if you like: `ln -s /opt/qa-impact/bin/qa-impact /usr/local/bin/qa-impact`.

Use `create-project`, not `composer require --dev` in your project: QA Impact's dependencies would then have to fit your project's, and its version would change with your project's branches.

## From source

```
git clone https://github.com/hattabgroup/qa-impact.git
cd qa-impact
composer install --no-dev
bin/qa-impact --version
```

## Check the installation

```
qa-impact --version
```

To see a full report in a minute, build a synthetic example from a clone of this repository, and compare your result with the expected one: [examples/acme-shop](../examples/acme-shop/README.md) for Magento, [examples/laravel-shop](../examples/laravel-shop/README.md) for Laravel.

```
examples/acme-shop/build.sh /tmp/acme
qa-impact analyze --repo=/tmp/acme --base=v1 --head=v2

examples/laravel-shop/build.sh /tmp/shop
qa-impact analyze --repo=/tmp/shop --base=v1 --head=v2
```

On PHP older than 8.3, `qa-impact` prints `QA Impact requires PHP 8.3 or newer; you are running 8.2.x.` and exits with code 2, and `composer create-project` refuses to install it.

## The index cache

The first run on a project indexes it, `vendor/` included when it is installed. That takes a few minutes on a large Magento project, and about a minute on a large Laravel application with its dependencies installed. Later runs reuse the index and take seconds.

- **Where:** `$XDG_CACHE_HOME/qa-impact/<hash of the repository path>`, or `~/.cache/qa-impact/…` when `XDG_CACHE_HOME` isn't set. Change it with `--cache-dir` or `QA_IMPACT_CACHE_DIR`.
- **Cleaning up:** `qa-impact index:gc --repo=<project>` deletes old snapshots. Deleting the folder is also safe: the next run builds it again.
- **Memory:** QA Impact raises PHP's memory limit to 1G. For a very large project, set `QA_IMPACT_MEMORY_LIMIT=2G` (or `-1` for no limit). The Docker image uses 4G. If memory runs out while the result is written, the change reaches most of the code base: from 0.2.2 a result that large lists fewer paths, so upgrade first.

## Upgrading

- **Docker:** use the new tag.
- **Composer:** run `create-project` again into a new folder, then switch your link or `PATH` to it.
- **From source:** `git pull && composer install --no-dev`.

The [changelog](../CHANGELOG.md) lists what changed. The JSON result has its own `schema_version`, which changes only when the result changes in a way that breaks readers.

## Troubleshooting

| Message | What to do |
|---|---|
| `Git refuses to read … because it is owned by another user` | The project belongs to another user, typical in containers and CI. If you trust it, run the `git config --global --add safe.directory …` command the message shows. The Docker image already trusts every folder. |
| `The pdo_sqlite PHP extension is required for the index`, or an error about a missing `DOMDocument` class | A required PHP extension is missing. See [Requirements](#requirements). |
| `Allowed memory size … exhausted` | Raise `QA_IMPACT_MEMORY_LIMIT`, as above. |
| Exit code 4: Git history unavailable | The clone is shallow. Fetch more history (`git fetch --unshallow`) and run again. |
| Exit code 3: partial result | Not an installation problem: the report is written, and its top says what couldn't be followed. |

Every exit code is listed in the [README](../README.md#exit-codes).
