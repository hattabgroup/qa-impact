<?php

declare(strict_types=1);

namespace QaImpact\Impact;

use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * A symbol a trace reached: its code can run the changed code, through `hops` hops from `seed`.
 */
final readonly class ReachedSymbol
{
    public function __construct(
        public SymbolId $symbol,
        public Strength $strength,
        public int $hops,
        public string $seed,
    ) {}

    /** Shorter first, then stronger. */
    public function isBetterThan(self $other): bool
    {
        return [$this->hops, $this->strength->rank(), $this->seed] < [$other->hops, $other->strength->rank(), $other->seed];
    }
}
