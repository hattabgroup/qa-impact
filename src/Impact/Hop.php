<?php

declare(strict_types=1);

namespace QaImpact\Impact;

use QaImpact\Model\SourceLocation;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * One step of an impact path, in call direction: running `from` can run `to`. `location` is the
 * evidence (the call site, the di.xml declaration, the route …).
 */
final readonly class Hop implements \JsonSerializable
{
    public function __construct(
        public SymbolId $from,
        public SymbolId $to,
        /** Edge kind (call, di_preference, plugin …) or a tracer rule: implements, extends, inherited, member, entry_point */
        public string $kind,
        public Strength $strength,
        /** "*" or one area */
        public string $area,
        public ?string $via,
        public SourceLocation $location,
    ) {}

    public function sortKey(): string
    {
        return implode("\0", [$this->from->key, $this->kind, $this->area, $this->location->path, str_pad((string) $this->location->startLine, 8, '0', \STR_PAD_LEFT), $this->to->key]);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'from' => $this->from->display,
            'to' => $this->to->display,
            'kind' => $this->kind,
            'strength' => $this->strength->value,
            'area' => $this->area,
            'via' => $this->via,
            'rev' => $this->location->rev,
            'path' => $this->location->path,
            'line' => $this->location->startLine,
        ];
    }
}
