<?php

declare(strict_types=1);

namespace QaImpact\Index\Derived;

/**
 * Something an adapter could not resolve or deliberately ignored, with the location that caused it.
 * Reports list issues instead of dropping the affected configuration silently.
 */
final readonly class Issue implements \JsonSerializable
{
    public function __construct(
        public string $code,
        public string $subject,
        public string $message,
        public string $path,
        public int $line,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return ['code' => $this->code, 'subject' => $this->subject, 'message' => $this->message, 'path' => '' === $this->path ? null : $this->path, 'line' => $this->line];
    }
}
