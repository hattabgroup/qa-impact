<?php

declare(strict_types=1);

namespace QaImpact\Index;

/**
 * One revision's view of the index.
 */
final readonly class Snapshot
{
    public function __construct(
        public int $id,
        public string $commit,
        public string $inputHash,
        public string $contentHash,
        public string $status,
        public string $vendorState,
        public int $fileCount,
        public int $createdAt,
        public int $lastUsedAt,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (string) $row['commit_sha'],
            (string) $row['input_hash'],
            (string) $row['content_hash'],
            (string) $row['status'],
            (string) $row['vendor_state'],
            (int) $row['file_count'],
            (int) $row['created_at'],
            (int) $row['last_used_at'],
        );
    }

    public function isComplete(): bool
    {
        return 'complete' === $this->status;
    }
}
