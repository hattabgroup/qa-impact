# QA Impact

QA Impact is an open-source PHP CLI that turns changes in a Git repository into evidence-backed regression checklists. Magento 2 is the first framework adapter. The core works offline, with no AI.

> **Status:** early development. Stages 1–4 of 10 are complete: a runnable CLI, configuration loading, Git change detection (`qa-impact changes`), PHP symbol analysis (`qa-impact symbols:changed`) and the SQLite dependency index (`qa-impact index:build`). See [docs/stages/](docs/stages/README.md) for the staged plan.

## Requirements

- PHP 8.3 or newer (8.3, 8.4 and 8.5 are tested), with `dom`, `libxml` and `pdo_sqlite` (the index needs SQLite)
- Git 2.30 or newer
- Composer 2

## Install (from source)

```
git clone <repository-url> qa-impact
cd qa-impact
composer install
bin/qa-impact --version      # QA Impact 0.1.0-dev
```

Install QA Impact **standalone**, not as a `require-dev` dependency of the project you analyse. The tool reads the target repository from `--repo`:

```
bin/qa-impact config:dump --repo=/path/to/your/project
bin/qa-impact changes --repo=/path/to/your/project --base=v1.2.0 --head=v1.3.0
bin/qa-impact changes --repo=/path/to/your/project --mr --target=origin/main --format=json
bin/qa-impact symbols:changed --repo=/path/to/your/project --base=v1.2.0 --head=v1.3.0
bin/qa-impact symbols:file app/code/Acme/Shop/Model/Cart.php --repo=/path/to/your/project --rev=HEAD
bin/qa-impact index:build --repo=/path/to/your/project --rev=HEAD
bin/qa-impact index:callers 'Acme\Shop\Model\Cart::save()' --repo=/path/to/your/project
```

The target repository is only read. Nothing is checked out, fetched or written.

## Development

The tool's own checks run in Docker, so the host PHP version does not matter:

```
make install
make check            # php-cs-fixer, phpstan (level 8), phpunit on PHP 8.3
make check PHP=8.5
make check-all        # 8.3, 8.4 and 8.5
```

## Exit codes

| Code | Meaning |
|---|---|
| 0 | Completed |
| 1 | Internal error |
| 2 | Usage, input or configuration error |
| 3 | Completed with partial results |
| 4 | Git history unavailable (deepen the fetch and retry) |
| 5 | Transient resource error (retry) |
