<?php

declare(strict_types=1);

namespace QaImpact\Php;

use QaImpact\Change\ChangeSet;
use QaImpact\Change\FileChange;
use QaImpact\Change\FileKind;
use QaImpact\Change\LineRange;
use QaImpact\Exception\HistoryUnavailableException;
use QaImpact\Git\BlobReader;
use QaImpact\Model\SourceLocation;

/**
 * Maps the changed lines of a ChangeSet onto PHP symbols on the correct side of the diff:
 * base-side ranges against the base blob, head-side ranges against the head blob.
 *
 * Classification compares the two symbol tables by SymbolId, so a change is detected from the
 * code itself, not only from line overlap: inserting lines above a method shifts it without
 * reporting it, and a method whose text changed is reported even inside a pure rename.
 */
final class ChangedSymbolMapper
{
    /** @var list<string> */
    public const array PHP_EXTENSIONS = ['php'];

    public function __construct(
        private readonly BlobReader $blobs,
        private readonly PhpFileAnalyzer $analyzer = new PhpFileAnalyzer(),
    ) {}

    public function map(ChangeSet $changeSet): ChangedSymbols
    {
        /** @var list<array{SymbolChange, ?Symbol, ?Symbol}> $found */
        $found = [];
        $parseErrors = [];
        $skipped = [];
        $analyses = [];

        foreach ($changeSet->files as $file) {
            $reason = $this->skipReason($file);
            if (null !== $reason) {
                $skipped[] = ['path' => $file->path(), 'reason' => $reason];
                continue;
            }

            $old = null !== $file->oldBlob && null !== $file->oldPath && self::isPhp($file->oldPath)
                ? $this->analyze($file->oldBlob, $changeSet->base->commit, $file->oldPath)
                : null;
            $new = null !== $file->newBlob && null !== $file->newPath && self::isPhp($file->newPath)
                ? $this->analyze($file->newBlob, $changeSet->head->commit, $file->newPath)
                : null;

            $failed = false;
            foreach (['base' => $old, 'head' => $new] as $side => $analysis) {
                if (null === $analysis) {
                    continue;
                }
                $analyses[$side . ':' . $analysis->path] = $analysis;
                foreach ($analysis->parseErrors as $error) {
                    $parseErrors[] = ['location' => $analysis->location($error->line), 'message' => $error->message];
                    $failed = true;
                }
            }
            if (!$failed) {
                $found = [...$found, ...$this->compare($old, $new, $file)];
            }
        }

        $changes = $this->reconcileMoves($found);
        usort($changes, static function (SymbolChange $a, SymbolChange $b): int {
            $la = $a->primaryLocation();
            $lb = $b->primaryLocation();

            return strcmp($la->path, $lb->path) ?: ($la->startLine <=> $lb->startLine) ?: strcmp($a->symbol->key, $b->symbol->key);
        });

        return new ChangedSymbols($changeSet, $changes, $parseErrors, $skipped, $analyses);
    }

    public static function isPhp(string $path): bool
    {
        return \in_array(strtolower(pathinfo($path, \PATHINFO_EXTENSION)), self::PHP_EXTENSIONS, true);
    }

    private function skipReason(FileChange $file): ?string
    {
        return match (true) {
            $file->isSubmodule() => 'submodule',
            $file->binary => 'binary',
            FileKind::Symlink === $file->oldKind() || FileKind::Symlink === $file->newKind() => 'symlink',
            !self::isPhp($file->oldPath ?? '') && !self::isPhp($file->newPath ?? '') => 'not_php',
            default => null,
        };
    }

    private function analyze(string $blob, string $rev, string $path): FileAnalysis
    {
        $code = $this->blobs->read($blob);
        if (null === $code) {
            throw new HistoryUnavailableException(\sprintf('The content of %s at %s (blob %s) is not available locally. Fetch more history and retry.', $path, substr($rev, 0, 12), $blob));
        }

        return $this->analyzer->analyze($code, $rev, $path);
    }

    /**
     * @return list<array{SymbolChange, ?Symbol, ?Symbol}> each change with its base and head symbol
     */
    private function compare(?FileAnalysis $old, ?FileAnalysis $new, FileChange $file): array
    {
        $oldSymbols = $this->declarations($old);
        $newSymbols = $this->declarations($new);
        $oldRanges = $file->oldRanges();
        $newRanges = $file->newRanges();
        $found = [];

        foreach ($oldSymbols as $key => $symbol) {
            if (!isset($newSymbols[$key])) {
                \assert(null !== $old);
                $found[] = [new SymbolChange(SymbolChangeKind::Removed, $symbol->id, $symbol->kind, $old->location($symbol->startLine, $symbol->endLine), null), $symbol, null];
            }
        }

        foreach ($newSymbols as $key => $symbol) {
            \assert(null !== $new);
            $before = $oldSymbols[$key] ?? null;
            if (null === $before) {
                $found[] = [new SymbolChange(SymbolChangeKind::Added, $symbol->id, $symbol->kind, null, $new->location($symbol->startLine, $symbol->endLine)), null, $symbol];
                continue;
            }
            \assert(null !== $old);
            $kind = $this->classify($before, $symbol, $oldRanges, $newRanges);
            if (null !== $kind) {
                $found[] = [new SymbolChange($kind, $symbol->id, $symbol->kind, $old->location($before->startLine, $before->endLine), $new->location($symbol->startLine, $symbol->endLine)), $before, $symbol];
            }
        }

        $fileLevel = $this->fileLevel($old, $new, $oldRanges, $newRanges, [] === $oldSymbols, [] === $newSymbols);

        return null === $fileLevel ? $found : [...$found, [$fileLevel, null, null]];
    }

    /**
     * @param list<LineRange> $oldRanges
     * @param list<LineRange> $newRanges
     */
    private function classify(Symbol $before, Symbol $after, array $oldRanges, array $newRanges): ?SymbolChangeKind
    {
        if ($before->kind->isClassLike() || $after->kind->isClassLike()) {
            return match (true) {
                $before->signatureHash !== $after->signatureHash => SymbolChangeKind::SignatureChanged,
                $before->tokenHash !== $after->tokenHash => SymbolChangeKind::ClassLevel,
                default => null, // member changes are reported on the members themselves
            };
        }

        return match (true) {
            $before->signatureHash !== $after->signatureHash => SymbolChangeKind::SignatureChanged,
            $before->tokenHash !== $after->tokenHash => SymbolChangeKind::BodyChanged,
            self::touches($before, $oldRanges) || self::touches($after, $newRanges) => SymbolChangeKind::FormattingOnly,
            default => null,
        };
    }

    /**
     * Changes outside every class and function. A file that contains only top-level code
     * (e.g. Magento's registration.php) is reported as added/removed as a whole.
     *
     * @param list<LineRange> $oldRanges
     * @param list<LineRange> $newRanges
     */
    private function fileLevel(?FileAnalysis $old, ?FileAnalysis $new, array $oldRanges, array $newRanges, bool $oldIsScript, bool $newIsScript): ?SymbolChange
    {
        $oldFile = $old?->symbols[0] ?? null;
        $newFile = $new?->symbols[0] ?? null;

        if (null !== $oldFile && null !== $newFile) {
            if ($oldFile->tokenHash === $newFile->tokenHash) {
                return null;
            }

            return new SymbolChange(
                SymbolChangeKind::FileLevel,
                $newFile->id,
                SymbolKind::File,
                $this->uncoveredLocation($old, $oldRanges),
                $this->uncoveredLocation($new, $newRanges),
            );
        }
        if (null !== $newFile && $newIsScript) {

            return new SymbolChange(SymbolChangeKind::Added, $newFile->id, SymbolKind::File, null, $new->location(1, $newFile->endLine));
        }
        if (null !== $oldFile && $oldIsScript) {

            return new SymbolChange(SymbolChangeKind::Removed, $oldFile->id, SymbolKind::File, $old->location(1, $oldFile->endLine), null);
        }

        return null;
    }

    /**
     * The first changed range that lies outside every declaration, as the evidence location.
     *
     * @param list<LineRange> $ranges
     */
    private function uncoveredLocation(FileAnalysis $analysis, array $ranges): SourceLocation
    {
        $declarations = \array_slice($analysis->symbols, 1);
        foreach ($ranges as $range) {
            for ($line = $range->start; $line <= $range->end; ++$line) {
                $covered = false;
                foreach ($declarations as $symbol) {
                    if ($symbol->overlaps($line, $line)) {
                        $covered = true;
                        break;
                    }
                }
                if (!$covered) {
                    return $analysis->location($line, $range->end);
                }
            }
        }

        return $analysis->location(1, $analysis->symbols[0]->endLine);
    }

    /**
     * Pairs a symbol removed from one file with the same symbol added to another file.
     *
     * @param list<array{SymbolChange, ?Symbol, ?Symbol}> $found
     *
     * @return list<SymbolChange>
     */
    private function reconcileMoves(array $found): array
    {
        $removed = [];
        $added = [];
        foreach ($found as $index => [$change, $before, $after]) {
            if (SymbolChangeKind::Removed === $change->change && null !== $before) {
                $removed[$change->symbol->key] = $index;
            } elseif (SymbolChangeKind::Added === $change->change && null !== $after) {
                $added[$change->symbol->key] = $index;
            }
        }

        $result = [];
        $consumed = [];
        foreach ($found as $index => [$change, $before, $after]) {
            if (isset($consumed[$index])) {
                continue;
            }
            $key = $change->symbol->key;
            if (SymbolChangeKind::Removed === $change->change && isset($added[$key]) && null !== $before) {
                [$addedChange, , $moved] = $found[$added[$key]];
                \assert(null !== $moved);
                $consumed[$added[$key]] = true;
                $kind = match (true) {
                    $before->signatureHash !== $moved->signatureHash => SymbolChangeKind::SignatureChanged,
                    $before->tokenHash !== $moved->tokenHash => $moved->kind->isClassLike() ? SymbolChangeKind::ClassLevel : SymbolChangeKind::BodyChanged,
                    default => SymbolChangeKind::Moved,
                };
                $result[] = new SymbolChange($kind, $moved->id, $moved->kind, $change->base, $addedChange->head);
                continue;
            }
            if (SymbolChangeKind::Added === $change->change && isset($removed[$key])) {
                continue; // emitted together with its removal above
            }
            $result[] = $change;
        }

        return $result;
    }

    /**
     * @return array<string, Symbol> declarations keyed by SymbolId key (the file pseudo-symbol excluded)
     */
    private function declarations(?FileAnalysis $analysis): array
    {
        if (null === $analysis) {
            return [];
        }
        $byKey = $analysis->symbolsByKey();
        unset($byKey[$analysis->symbols[0]->id->key]);

        return $byKey;
    }

    /**
     * @param list<LineRange> $ranges
     */
    private static function touches(Symbol $symbol, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if ($symbol->overlaps($range->start, $range->end)) {
                return true;
            }
        }

        return false;
    }
}
