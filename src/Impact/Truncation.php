<?php

declare(strict_types=1);

namespace QaImpact\Impact;

/**
 * A node the tracer stopped expanding: deeper than analysis.max_depth, with more callers than
 * analysis.max_fanout, or reached after the trace already held ImpactTracer::MAX_STATES states.
 * Makes the result partial, unless the tracer showed that nothing was lost (see $beyond).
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
        /**
         * For max_depth: the ids of the entry points the callers beyond the limit reach, found by a
         * probe without the depth limit. [] = the cut lost nothing. Null = not known (another limit,
         * or the probe ran out of states). Not part of the JSON.
         *
         * @var list<string>|null
         */
        public ?array $beyond = null,
    ) {}

    /**
     * Whether the cut may hide an entry point the report does not list.
     *
     * @param array<string, true> $reachedIds entry point id → true, for every entry point reached
     */
    public function hides(array $reachedIds): bool
    {
        if (null === $this->beyond) {
            return true;
        }
        foreach ($this->beyond as $id) {
            if (!isset($reachedIds[$id])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return ['symbol' => $this->symbol, 'reason' => $this->reason, 'callers' => $this->callers, 'followed' => $this->followed, 'seed' => $this->seed, 'side' => $this->side];
    }
}
