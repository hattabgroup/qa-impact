<?php

declare(strict_types=1);

namespace QaImpact\Scenario;

/**
 * A problem in a catalog file, at a line a QA author can jump to.
 */
final readonly class CatalogIssue implements \Stringable
{
    public function __construct(
        public string $file,
        public int $line,
        public string $message,
        public ?string $scenario = null,
    ) {}

    public function __toString(): string
    {
        return \sprintf('%s:%d: %s%s', $this->file, $this->line, null === $this->scenario ? '' : $this->scenario . ': ', $this->message);
    }

    public function sortKey(): string
    {
        return $this->file . "\0" . str_pad((string) $this->line, 8, '0', \STR_PAD_LEFT) . "\0" . $this->message;
    }
}
