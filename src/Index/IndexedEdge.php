<?php

declare(strict_types=1);

namespace QaImpact\Index;

use QaImpact\Model\SourceLocation;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * A relationship read from a snapshot, with the evidence location of the code that creates it.
 */
final readonly class IndexedEdge implements \JsonSerializable
{
    public function __construct(
        public SymbolId $source,
        public SymbolId $target,
        public string $kind,
        public Strength $strength,
        public ?string $via,
        public string $area,
        public SourceLocation $location,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'source' => $this->source->display,
            'target' => $this->target->display,
            'kind' => $this->kind,
            'strength' => $this->strength->value,
            'via' => $this->via,
            'area' => $this->area,
            'location' => $this->location,
        ];
    }
}
