<?php

declare(strict_types=1);

namespace QaImpact\Change;

/**
 * One zero-context hunk: `@@ -oldStart,oldLines +newStart,newLines @@`.
 *
 * When a side has zero lines, its start is the anchor: the line *after which*
 * content was inserted (old side) or removed (new side), as Git reports it.
 */
final readonly class Hunk implements \JsonSerializable
{
    public function __construct(
        public int $oldStart,
        public int $oldLines,
        public int $newStart,
        public int $newLines,
    ) {}

    public function oldRange(): ?LineRange
    {
        return $this->oldLines > 0 ? new LineRange($this->oldStart, $this->oldStart + $this->oldLines - 1) : null;
    }

    public function newRange(): ?LineRange
    {
        return $this->newLines > 0 ? new LineRange($this->newStart, $this->newStart + $this->newLines - 1) : null;
    }

    /**
     * @return array{int, int, int, int}
     */
    public function jsonSerialize(): array
    {
        return [$this->oldStart, $this->oldLines, $this->newStart, $this->newLines];
    }
}
