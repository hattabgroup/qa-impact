<?php

declare(strict_types=1);

namespace QaImpact\Impact;

/**
 * A node the tracer stopped expanding: deeper than analysis.max_depth, with more callers than
 * analysis.max_fanout, or reached after the trace already held ImpactTracer::MAX_STATES states.
 * Makes the result partial.
 */
final readonly class Truncation implements \JsonSerializable
{
    public function __construct(
        public string $symbol,
        /** max_depth, max_fanout or max_states */
        public string $reason,
        public int $callers,
        public int $followed,
        public string $seed,
        public string $side,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return ['symbol' => $this->symbol, 'reason' => $this->reason, 'callers' => $this->callers, 'followed' => $this->followed, 'seed' => $this->seed, 'side' => $this->side];
    }
}
