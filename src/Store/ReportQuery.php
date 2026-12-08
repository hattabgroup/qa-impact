<?php

declare(strict_types=1);

namespace QaImpact\Store;

/**
 * A search of the store. Every word of $search must match: a commit hash prefix (head, base or
 * any commit in the report), a commit subject, a merge request title or reference, the project,
 * the environment or the report id. Matching ignores case.
 */
final readonly class ReportQuery
{
    public const int MAX_LIMIT = 500;

    public function __construct(
        public string $search = '',
        public ?string $project = null,
        public ?string $environment = null,
        public ?string $status = null,
        public int $limit = 50,
        public int $offset = 0,
    ) {}

    /**
     * @return list<string>
     */
    public function words(): array
    {
        return array_values(array_filter(preg_split('/\s+/', trim($this->search)) ?: [], static fn(string $w): bool => '' !== $w));
    }
}
