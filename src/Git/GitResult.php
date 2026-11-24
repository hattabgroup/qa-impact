<?php

declare(strict_types=1);

namespace QaImpact\Git;

final readonly class GitResult
{
    /**
     * @param list<string> $args
     */
    public function __construct(
        public array $args,
        public int $exitCode,
        public string $stdout,
        public string $stderr,
    ) {}

    public function isSuccessful(): bool
    {
        return 0 === $this->exitCode;
    }
}
