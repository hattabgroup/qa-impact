<?php

declare(strict_types=1);

namespace QaImpact\Php;

use QaImpact\Model\Strength;

/**
 * A resolved relationship from the symbol that contains the code (`source`) to its target.
 */
final readonly class Reference
{
    public function __construct(
        public SymbolId $source,
        public SymbolId $target,
        public ReferenceKind $kind,
        public Strength $strength,
        public int $line,
        /** Why the target is only inferred, e.g. "typed property $calculator". */
        public ?string $via = null,
    ) {}
}
