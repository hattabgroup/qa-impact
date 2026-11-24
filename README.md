# QA Impact

QA Impact is an open-source PHP CLI that turns changes in a Git repository into evidence-backed regression checklists. Magento 2 is the first framework adapter. The core works offline, with no AI.

> **Status:** early development. Stage 1 of 10 is complete, which gives a runnable CLI and configuration loading. See [docs/stages/](docs/stages/README.md) for the staged plan.

## Requirements

- PHP 8.3 or newer (8.3, 8.4 and 8.5 are tested), with `dom`, `libxml` and `pdo_sqlite`
- Git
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
```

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
