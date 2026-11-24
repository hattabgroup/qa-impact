<?php

declare(strict_types=1);

namespace QaImpact\Model;

/**
 * Where a finding comes from: a file at a specific commit, with an inclusive 1-based line span.
 */
final readonly class SourceLocation implements \JsonSerializable
{
    public function __construct(
        public string $rev,
        public string $path,
        public int $startLine,
        public ?int $endLine = null,
    ) {
        if ('' === $rev || '' === $path || $startLine < 1 || (null !== $endLine && $endLine < $startLine)) {
            throw new \InvalidArgumentException(\sprintf('Invalid source location %s:%s:%d-%s.', $rev, $path, $startLine, $endLine ?? ''));
        }
    }

    public function lines(): string
    {
        return null === $this->endLine || $this->endLine === $this->startLine
            ? (string) $this->startLine
            : $this->startLine . '-' . $this->endLine;
    }

    public function __toString(): string
    {
        return \sprintf('%s %s:%s', substr($this->rev, 0, 7), $this->path, $this->lines());
    }

    /**
     * @return array{rev: string, path: string, start_line: int, end_line: int}
     */
    public function jsonSerialize(): array
    {
        return ['rev' => $this->rev, 'path' => $this->path, 'start_line' => $this->startLine, 'end_line' => $this->endLine ?? $this->startLine];
    }
}
