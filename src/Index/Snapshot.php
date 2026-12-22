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
        /** @var list<array{name: string, version: string, installed: ?string, inert: bool}> packages left out of a 'partial' vendor */
        public array $vendorSkipped = [],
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
            self::skipped($row['vendor_skipped'] ?? '[]'),
        );
    }

    /**
     * @return list<array{name: string, version: string, installed: ?string, inert: bool}>
     */
    private static function skipped(mixed $json): array
    {
        $rows = json_decode(\is_string($json) ? $json : '[]', true);
        $skipped = [];
        foreach (\is_array($rows) ? $rows : [] as $row) {
            if (\is_array($row) && \is_string($row['name'] ?? null) && \is_string($row['version'] ?? null)) {
                $skipped[] = ['name' => $row['name'], 'version' => $row['version'], 'installed' => \is_string($row['installed'] ?? null) ? $row['installed'] : null, 'inert' => true === ($row['inert'] ?? null)];
            }
        }

        return $skipped;
    }

    public function isComplete(): bool
    {
        return 'complete' === $this->status;
    }
}
