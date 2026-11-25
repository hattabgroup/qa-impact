<?php

declare(strict_types=1);

namespace QaImpact\Index\Derived;

final readonly class DerivedFacts
{
    /**
     * @param list<DerivedEdge> $edges
     * @param list<EntryPoint>  $entryPoints
     * @param list<Component>   $components
     * @param list<Issue>       $issues
     */
    public function __construct(
        public array $edges = [],
        public array $entryPoints = [],
        public array $components = [],
        public array $issues = [],
    ) {}
}
