<?php

declare(strict_types=1);

namespace QaImpact\Change;

/**
 * Every file that differs between two revisions, in a stable order.
 */
final readonly class ChangeSet implements \JsonSerializable
{
    public const int FORMAT_VERSION = 1;

    /** @var list<FileChange> sorted by path(), then old path */
    public array $files;

    /**
     * @param list<FileChange>      $files
     * @param list<string>          $warnings
     * @param array<string, string> $outsideGit blob SHA → absolute path, for the contents of changed files Git does not
     *                                          have (vendor/ packages compared by VendorChanges); not part of the JSON
     */
    public function __construct(
        public ComparisonMode $mode,
        public Revision $base,
        public Revision $head,
        public ?Revision $target,
        array $files,
        public bool $shallow,
        public array $warnings = [],
        public array $outsideGit = [],
    ) {
        // Byte order (strcmp), never <=>: PHP compares numeric-looking strings ("10", "9") as numbers.
        usort($files, static fn(FileChange $a, FileChange $b): int => strcmp($a->path(), $b->path()) ?: strcmp($a->oldPath ?? '', $b->oldPath ?? ''));
        $this->files = $files;
    }

    public function isEmpty(): bool
    {
        return [] === $this->files;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'format_version' => self::FORMAT_VERSION,
            'mode' => $this->mode->value,
            'base' => $this->base,
            'head' => $this->head,
            'target' => $this->target,
            'shallow' => $this->shallow,
            'warnings' => $this->warnings,
            'files' => $this->files,
        ];
    }
}
