<?php

declare(strict_types=1);

namespace QaImpact\Scenario;

/**
 * Every scenario of the configured catalog files, merged and sorted by id.
 */
final readonly class Catalog
{
    /**
     * @param list<Scenario>                                          $scenarios
     * @param list<array{path: string, sha256: string, scenarios: int}> $files
     * @param list<CatalogIssue>                                       $warnings
     */
    public function __construct(
        public array $scenarios,
        public array $files,
        public array $warnings = [],
    ) {}

    public static function empty(): self
    {
        return new self([], []);
    }

    /**
     * @return list<Scenario>
     */
    public function active(): array
    {
        return array_values(array_filter($this->scenarios, static fn(Scenario $s): bool => !$s->retired));
    }
}
