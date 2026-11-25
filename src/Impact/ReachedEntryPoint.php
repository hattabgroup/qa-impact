<?php

declare(strict_types=1);

namespace QaImpact\Impact;

use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Model\Strength;

/**
 * The shortest path from an entry point down to one seed. `hops[0]` is the entry point itself,
 * the last hop ends at the seed.
 */
final readonly class ReachedEntryPoint
{
    /**
     * @param list<Hop> $hops
     */
    public function __construct(
        public EntryPoint $entryPoint,
        public Seed $seed,
        public array $hops,
        /** Other routes that reach the entry point's handler from the same seed */
        public int $alternatives,
    ) {}

    /** A path is as strong as its weakest hop. */
    public function strength(): Strength
    {
        foreach ($this->hops as $hop) {
            if (Strength::Inferred === $hop->strength) {
                return Strength::Inferred;
            }
        }

        return Strength::Proven;
    }

    /** Hop count, not counting the entry point → handler hop. */
    public function length(): int
    {
        return \count($this->hops);
    }

    public function pathKey(): string
    {
        return implode("\0", array_map(static fn(Hop $h): string => $h->sortKey(), $this->hops));
    }
}
