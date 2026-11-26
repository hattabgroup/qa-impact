<?php

declare(strict_types=1);

namespace QaImpact\Impact;

final readonly class TraceOutcome
{
    /**
     * @param list<ReachedEntryPoint> $entryPoints one per entry point id (shortest path)
     * @param list<Hop>               $hops        every hop the trace followed (for affected modules)
     * @param list<Note>              $notes
     * @param list<Truncation>        $truncations
     * @param list<PossibleCallers>   $possibleCallers
     * @param array<string, ReachedSymbol> $symbols symbol key → shortest way the trace reached it
     */
    public function __construct(
        public array $entryPoints,
        public array $hops,
        public array $notes,
        public array $truncations,
        public int $visited,
        public array $possibleCallers = [],
        public array $symbols = [],
    ) {}
}
