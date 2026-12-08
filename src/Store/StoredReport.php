<?php

declare(strict_types=1);

namespace QaImpact\Store;

/**
 * One report in the store: the facts the dashboard lists and searches. The report itself is
 * the qa-impact.json and qa-impact.md in its folder.
 */
final readonly class StoredReport
{
    /**
     * @param list<array{sha: string, subject: string, merge_request: ?string, title: ?string}> $commits empty unless loaded by ReportStore::find()
     */
    public function __construct(
        public string $project,
        public string $id,
        public ?string $environment,
        public string $mode,
        public string $base,
        public string $head,
        public string $status,
        public string $generatedAt,
        public int $entryPoints,
        public int $scenarios,
        public int $uncovered,
        public bool $hasTestCases,
        public string $resultSha256,
        public array $commits = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'project' => $this->project,
            'id' => $this->id,
            'environment' => $this->environment,
            'mode' => $this->mode,
            'base' => $this->base,
            'head' => $this->head,
            'status' => $this->status,
            'generated_at' => $this->generatedAt,
            'entry_points' => $this->entryPoints,
            'scenarios' => $this->scenarios,
            'uncovered_entry_points' => $this->uncovered,
            'has_test_cases' => $this->hasTestCases,
        ];
    }
}
