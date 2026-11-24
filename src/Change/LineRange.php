<?php

declare(strict_types=1);

namespace QaImpact\Change;

/**
 * An inclusive, 1-based range of lines on one side of a diff.
 */
final readonly class LineRange implements \JsonSerializable
{
    public function __construct(
        public int $start,
        public int $end,
    ) {
        if ($start < 1 || $end < $start) {
            throw new \InvalidArgumentException(\sprintf('Invalid line range %d-%d.', $start, $end));
        }
    }

    public function contains(int $line): bool
    {
        return $line >= $this->start && $line <= $this->end;
    }

    public function overlaps(int $start, int $end): bool
    {
        return $this->start <= $end && $start <= $this->end;
    }

    public function __toString(): string
    {
        return $this->start === $this->end ? (string) $this->start : $this->start . '-' . $this->end;
    }

    /**
     * @return array{int, int}
     */
    public function jsonSerialize(): array
    {
        return [$this->start, $this->end];
    }
}
