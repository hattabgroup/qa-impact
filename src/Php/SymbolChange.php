<?php

declare(strict_types=1);

namespace QaImpact\Php;

use QaImpact\Model\SourceLocation;

/**
 * One changed symbol, located on the side(s) where it exists.
 */
final readonly class SymbolChange implements \JsonSerializable
{
    public function __construct(
        public SymbolChangeKind $change,
        public SymbolId $symbol,
        public SymbolKind $kind,
        public ?SourceLocation $base,
        public ?SourceLocation $head,
        /** The symbol's name at base when it moved to another namespace (ModuleMoves); not in the JSON */
        public ?SymbolId $baseSymbol = null,
    ) {
        if (null === $base && null === $head) {
            throw new \InvalidArgumentException('A symbol change needs a location on at least one side.');
        }
    }

    /** The location to show first: head when the symbol still exists, otherwise base. */
    public function primaryLocation(): SourceLocation
    {
        $location = $this->head ?? $this->base;
        \assert(null !== $location);

        return $location;
    }

    public function side(): string
    {
        return null !== $this->head ? 'head' : 'base';
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'change' => $this->change->value,
            'kind' => $this->kind->value,
            'symbol' => $this->symbol->display,
            'key' => $this->symbol->key,
            'base' => $this->base,
            'head' => $this->head,
        ];
    }
}
