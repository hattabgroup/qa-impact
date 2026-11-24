<?php

declare(strict_types=1);

namespace QaImpact\Change;

/**
 * One changed path between the base and head trees.
 */
final readonly class FileChange implements \JsonSerializable
{
    /**
     * @param list<Hunk> $hunks zero-context hunks; empty for binary files, submodules, pure renames and mode-only changes
     */
    public function __construct(
        public ChangeStatus $status,
        public ?string $oldPath,
        public ?string $newPath,
        public ?string $oldBlob,
        public ?string $newBlob,
        public ?string $oldMode,
        public ?string $newMode,
        public ?int $similarity,
        public bool $binary,
        public ?int $addedLines,
        public ?int $deletedLines,
        public array $hunks,
    ) {
        if (null === $oldPath && null === $newPath) {
            throw new \InvalidArgumentException('A file change needs at least one path.');
        }
    }

    /** The path used for ordering and display: the new path, or the old one for deletions. */
    public function path(): string
    {
        $path = $this->newPath ?? $this->oldPath;
        \assert(null !== $path);

        return $path;
    }

    public function oldKind(): ?FileKind
    {
        return null === $this->oldMode ? null : FileKind::fromMode($this->oldMode);
    }

    public function newKind(): ?FileKind
    {
        return null === $this->newMode ? null : FileKind::fromMode($this->newMode);
    }

    public function isSubmodule(): bool
    {
        return FileKind::Submodule === $this->oldKind() || FileKind::Submodule === $this->newKind();
    }

    public function modeChanged(): bool
    {
        return null !== $this->oldMode && null !== $this->newMode && $this->oldMode !== $this->newMode;
    }

    /**
     * Changed lines on the base side (removed or replaced lines).
     *
     * @return list<LineRange>
     */
    public function oldRanges(): array
    {
        return array_values(array_filter(array_map(static fn(Hunk $h): ?LineRange => $h->oldRange(), $this->hunks)));
    }

    /**
     * Changed lines on the head side (added or replacing lines).
     *
     * @return list<LineRange>
     */
    public function newRanges(): array
    {
        return array_values(array_filter(array_map(static fn(Hunk $h): ?LineRange => $h->newRange(), $this->hunks)));
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'status' => $this->status->value,
            'old_path' => $this->oldPath,
            'new_path' => $this->newPath,
            'kind' => ($this->newKind() ?? $this->oldKind())?->value,
            'old_mode' => $this->oldMode,
            'new_mode' => $this->newMode,
            'old_blob' => $this->oldBlob,
            'new_blob' => $this->newBlob,
            'similarity' => $this->similarity,
            'binary' => $this->binary,
            'unsupported' => $this->isSubmodule(),
            'added_lines' => $this->addedLines,
            'deleted_lines' => $this->deletedLines,
            'old_ranges' => $this->oldRanges(),
            'new_ranges' => $this->newRanges(),
            'hunks' => $this->hunks,
        ];
    }
}
