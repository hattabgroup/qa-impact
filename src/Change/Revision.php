<?php

declare(strict_types=1);

namespace QaImpact\Change;

/**
 * A ref as the user gave it, and the full commit SHA it resolved to.
 */
final readonly class Revision implements \JsonSerializable
{
    public function __construct(
        public string $ref,
        public string $commit,
    ) {}

    public function short(): string
    {
        return substr($this->commit, 0, 7);
    }

    /**
     * @return array{ref: string, commit: string}
     */
    public function jsonSerialize(): array
    {
        return ['ref' => $this->ref, 'commit' => $this->commit];
    }
}
