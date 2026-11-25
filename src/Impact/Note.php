<?php

declare(strict_types=1);

namespace QaImpact\Impact;

use QaImpact\Model\SourceLocation;

/**
 * Something on a traced path that may lead further than the trace could follow: an unresolved
 * call, a computed event name, an implementation only reachable through di.xml arguments …
 * Reported as "may also reach", never dropped.
 */
final readonly class Note implements \JsonSerializable
{
    public function __construct(
        public string $symbol,
        public string $reason,
        public string $detail,
        public SourceLocation $location,
        public string $side,
    ) {}

    public function sortKey(): string
    {
        return implode("\0", [$this->location->path, str_pad((string) $this->location->startLine, 8, '0', \STR_PAD_LEFT), $this->reason, $this->detail, $this->side]);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return ['symbol' => $this->symbol, 'reason' => $this->reason, 'detail' => $this->detail, 'side' => $this->side, 'location' => $this->location];
    }
}
