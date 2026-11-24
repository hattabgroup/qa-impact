<?php

declare(strict_types=1);

namespace QaImpact\Php;

final readonly class ParseIssue
{
    public function __construct(
        public string $message,
        public int $line,
    ) {}
}
