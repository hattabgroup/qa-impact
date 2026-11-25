<?php

declare(strict_types=1);

namespace QaImpact\Index\Derived;

use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * A relationship that comes from merged configuration (a preference effective in an area, a
 * plugin, an observer …). `path`/`line` cite the declaration that decided it.
 */
final readonly class DerivedEdge
{
    public function __construct(
        public SymbolId $source,
        public SymbolId $target,
        public string $kind,
        public Strength $strength,
        public ?string $via,
        /** "*" for every area, otherwise one area */
        public string $area,
        public string $path,
        public int $line,
    ) {}
}
