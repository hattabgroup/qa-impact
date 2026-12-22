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
        /** @var list<array{name: string, version: string, installed: string}> packages indexed at the installed version in place of the locked one (vendor.use_installed) */
        public array $vendorSubstituted = [],
    ) {}

    /**
     * The vendor_skipped column: the packages left out, then the ones substituted (marked
     * "substituted"), so that older snapshots read as before.
     *
     * @param list<array{name: string, version: string, installed: ?string, inert: bool}> $skipped
     * @param list<array{name: string, version: string, installed: string}>              $substituted
     */
    public static function vendorColumn(array $skipped, array $substituted): string
    {
        return json_encode([...$skipped, ...array_map(static fn(array $p): array => [...$p, 'substituted' => true], $substituted)], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }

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
            self::substituted($row['vendor_skipped'] ?? '[]'),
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
            if (\is_array($row) && \is_string($row['name'] ?? null) && \is_string($row['version'] ?? null) && true !== ($row['substituted'] ?? null)) {
                $skipped[] = ['name' => $row['name'], 'version' => $row['version'], 'installed' => \is_string($row['installed'] ?? null) ? $row['installed'] : null, 'inert' => true === ($row['inert'] ?? null)];
            }
        }

        return $skipped;
    }

    /**
     * @return list<array{name: string, version: string, installed: string}>
     */
    private static function substituted(mixed $json): array
    {
        $rows = json_decode(\is_string($json) ? $json : '[]', true);
        $substituted = [];
        foreach (\is_array($rows) ? $rows : [] as $row) {
            if (\is_array($row) && true === ($row['substituted'] ?? null) && \is_string($row['name'] ?? null) && \is_string($row['version'] ?? null) && \is_string($row['installed'] ?? null)) {
                $substituted[] = ['name' => $row['name'], 'version' => $row['version'], 'installed' => $row['installed']];
            }
        }

        return $substituted;
    }

    public function isComplete(): bool
    {
        return 'complete' === $this->status;
    }
}
