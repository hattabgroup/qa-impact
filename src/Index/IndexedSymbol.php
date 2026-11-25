<?php

declare(strict_types=1);

namespace QaImpact\Index;

use QaImpact\Model\SourceLocation;
use QaImpact\Php\SymbolId;
use QaImpact\Php\SymbolKind;

final readonly class IndexedSymbol implements \JsonSerializable
{
    public function __construct(
        public SymbolId $id,
        public SymbolKind $kind,
        public ?string $parentKey,
        public string $signatureHash,
        public string $tokenHash,
        public SourceLocation $location,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return ['symbol' => $this->id->display, 'kind' => $this->kind->value, 'location' => $this->location];
    }
}
