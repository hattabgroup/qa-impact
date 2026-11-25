<?php

declare(strict_types=1);

namespace QaImpact\Index;

use QaImpact\Model\SourceLocation;
use QaImpact\Php\SymbolId;
use QaImpact\Php\UnresolvedReason;

final readonly class IndexedUnresolved implements \JsonSerializable
{
    /**
     * @param list<string> $candidates
     */
    public function __construct(
        public SymbolId $source,
        public UnresolvedReason $reason,
        public string $expression,
        public ?string $member,
        public array $candidates,
        public SourceLocation $location,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'source' => $this->source->display,
            'reason' => $this->reason->value,
            'expression' => $this->expression,
            'member' => $this->member,
            'candidates' => $this->candidates,
            'location' => $this->location,
        ];
    }
}
