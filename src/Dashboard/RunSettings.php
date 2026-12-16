<?php

declare(strict_types=1);

namespace QaImpact\Dashboard;

use QaImpact\Store\ReportStore;

/**
 * How the dashboard runs a report for a branch (docs/dashboard.md, "Run a report"), from
 * environment variables, like the test case Settings, so the password never shows in a process
 * list:
 *
 *   QA_IMPACT_GENERATE_PASSWORD   the password, the same one that generates test cases
 *   QA_IMPACT_DASHBOARD_REPOS     the projects, as name=folder pairs separated by commas:
 *                                 hero-zgn=/var/www/hero-zgn,hero-tff=/var/www/hero-tff
 *   QA_IMPACT_DASHBOARD_TARGETS   the branches a branch can be compared with, when origin has them
 *                                 (default main,master,dev,develop,staging,stage,uat,preprod,production)
 */
final readonly class RunSettings
{
    public const array DEFAULT_TARGETS = ['main', 'master', 'dev', 'develop', 'staging', 'stage', 'uat', 'preprod', 'production'];

    /**
     * @param array<string, string> $repositories project name → the folder of its Git work tree
     * @param list<string>          $targets      target branch names, the default first
     * @param ?string               $error        what is wrong with QA_IMPACT_DASHBOARD_REPOS
     */
    public function __construct(
        #[\SensitiveParameter]
        public ?string $password = null,
        public array $repositories = [],
        public array $targets = self::DEFAULT_TARGETS,
        public ?string $error = null,
    ) {}

    /**
     * @param array<string, string>|null $env null: the process environment
     */
    public static function fromEnvironment(?array $env = null): self
    {
        $value = static function (string $name) use ($env): ?string {
            $value = null === $env ? getenv($name) : ($env[$name] ?? false);

            return \is_string($value) && '' !== trim($value) ? trim($value) : null;
        };

        $repositories = [];
        $error = null;
        foreach (preg_split('/[,\n]+/', $value('QA_IMPACT_DASHBOARD_REPOS') ?? '', flags: \PREG_SPLIT_NO_EMPTY) ?: [] as $pair) {
            $pair = trim($pair);
            if ('' === $pair) {
                continue;
            }
            [$name, $folder] = array_map(trim(...), explode('=', $pair, 2) + [1 => '']);
            if (1 !== preg_match(ReportStore::PROJECT_PATTERN, $name) || !str_starts_with($folder, '/')) {
                $error = \sprintf('QA_IMPACT_DASHBOARD_REPOS: "%s" is not name=/absolute/folder (a name has letters, digits, ".", "_" and "-").', $pair);
                break;
            }
            if (isset($repositories[$name])) {
                $error = \sprintf('QA_IMPACT_DASHBOARD_REPOS names the project %s twice.', $name);
                break;
            }
            $repositories[$name] = rtrim($folder, '/');
        }

        $targets = array_values(array_unique(array_filter(
            array_map(trim(...), explode(',', $value('QA_IMPACT_DASHBOARD_TARGETS') ?? implode(',', self::DEFAULT_TARGETS))),
            Branches::isValidName(...),
        )));

        return new self(
            password: $value('QA_IMPACT_GENERATE_PASSWORD'),
            repositories: null === $error ? $repositories : [],
            targets: [] === $targets ? self::DEFAULT_TARGETS : $targets,
            error: $error,
        );
    }

    /** Why the dashboard cannot run reports, or null when it can. */
    public function problem(): ?string
    {
        if (null !== $this->error) {
            return $this->error;
        }
        if (null === $this->password) {
            return 'QA_IMPACT_GENERATE_PASSWORD is not set.';
        }
        if ([] === $this->repositories) {
            return 'QA_IMPACT_DASHBOARD_REPOS is not set.';
        }
        foreach ($this->repositories as $name => $folder) {
            if (!file_exists($folder . '/.git')) {
                return \sprintf('QA_IMPACT_DASHBOARD_REPOS: %s (project %s) is not a Git work tree, or is not mounted.', $folder, $name);
            }
        }

        return null;
    }

    public function repository(string $project): ?string
    {
        return $this->repositories[$project] ?? null;
    }
}
