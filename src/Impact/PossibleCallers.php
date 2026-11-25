<?php

declare(strict_types=1);

namespace QaImpact\Impact;

use QaImpact\Index\IndexedUnresolved;

/**
 * Call sites the index could not resolve (unknown receiver type) that call a method with the same
 * name as a traced method. Any of them may be another way to reach the change: the report lists
 * them so a miss is never silent.
 */
final readonly class PossibleCallers implements \JsonSerializable
{
    /**
     * @param list<string>            $methods traced methods with this name
     * @param list<IndexedUnresolved> $sample  the first sites in (path, line) order
     */
    public function __construct(
        public string $member,
        public array $methods,
        public int $total,
        public array $sample,
        public string $side,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'member' => $this->member,
            'side' => $this->side,
            'traced_methods' => $this->methods,
            'sites' => $this->total,
            'sample' => array_map(static fn(IndexedUnresolved $u): array => ['symbol' => $u->source->display, 'expression' => $u->expression, 'reason' => $u->reason->value, 'location' => $u->location], $this->sample),
        ];
    }
}
