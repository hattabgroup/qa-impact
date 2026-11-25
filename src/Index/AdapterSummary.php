<?php

declare(strict_types=1);

namespace QaImpact\Index;

/**
 * Counts of what one adapter derived for a snapshot.
 */
final readonly class AdapterSummary implements \JsonSerializable
{
    /**
     * @param array<string, int> $modules     module status → count
     * @param array<string, int> $components  non-module component type → count
     * @param array<string, int> $edges       edge kind → count
     * @param array<string, int> $entryPoints entry point kind → count
     * @param array<string, int> $issues      issue code → count
     */
    public function __construct(
        public string $adapter,
        public array $modules,
        public array $components,
        public array $edges,
        public array $entryPoints,
        public array $issues,
    ) {}

    public function moduleCount(): int
    {
        return array_sum($this->modules);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'modules' => (object) $this->modules,
            'components' => (object) $this->components,
            'edges' => (object) $this->edges,
            'entry_points' => (object) $this->entryPoints,
            'issues' => (object) $this->issues,
        ];
    }
}
