<?php

declare(strict_types=1);

namespace QaImpact\Scenario;

/**
 * A regression scenario from a team's catalog (`qa-scenarios.yml`).
 */
final readonly class Scenario
{
    public const array PRIORITIES = ['critical', 'high', 'medium', 'low'];
    public const array SOURCE_TYPES = ['jira', 'spec', 'confluence', 'test', 'qa-lead'];

    /**
     * @param list<Selector>                                                   $selectors
     * @param list<string>                                                     $steps
     * @param list<array{outcome: string, source: array{type: string, ref: string}}> $expected
     * @param list<array{type: string, ref: string}>                           $tests
     */
    public function __construct(
        public string $id,
        public string $title,
        public ?string $owner,
        /** Business priority: critical, high, medium or low */
        public string $priority,
        /** A retired scenario keeps its id reserved and is never matched. */
        public bool $retired,
        public array $selectors,
        public array $steps,
        public array $expected,
        public array $tests,
        /** Catalog file as the report shows it, and the line of the scenario */
        public string $file,
        public int $line,
    ) {}

    public function priorityRank(): int
    {
        return (int) array_search($this->priority, self::PRIORITIES, true);
    }
}
