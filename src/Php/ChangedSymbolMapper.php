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
 *
 * Code moved to another namespace (a module moved from app/code into a Composer package under the
 * package vendor's namespace) is compared across the move: the base file is translated into the
 * head's namespaces (ModuleMoves) and compared with its counterpart, so only what really changed is
 * a change and the rest is `moved`.
 */
final class ChangedSymbolMapper
{
    public function __construct(
        private readonly BlobReader $blobs,
        /** Which files are PHP code (IndexSettings::$php: adapters name `.php` files that are not) */
        private readonly PhpFiles $php = new PhpFiles(),
        private readonly PhpFileAnalyzer $analyzer = new PhpFileAnalyzer(),
    ) {}

    public function map(ChangeSet $changeSet): ChangedSymbols
    {
        /** @var list<array{SymbolChange, ?Symbol, ?Symbol}> $found */
        $found = [];
        $parseErrors = [];
        $skipped = [];
        $analyses = [];
        /** @var array<string, FileChange> $baseFiles base path → change, for files whose base side is analysed */
        $baseFiles = [];

        foreach ($changeSet->files as $file) {
            $reason = $this->skipReason($file);
            if (null !== $reason) {
                $skipped[] = ['path' => $file->path(), 'reason' => $reason];
                continue;
            }

            $old = null !== $file->oldBlob && null !== $file->oldPath && $this->php->isPhp($file->oldPath)
                ? $this->analyze($file->oldBlob, $changeSet->base->commit, $file->oldPath)
                : null;
            $new = null !== $file->newBlob && null !== $file->newPath && $this->php->isPhp($file->newPath)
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
                if (null !== $old) {
                    $baseFiles[$file->oldPath] = $file;
                }
            }
        }

        [$found, $moves] = $this->acrossNamespaceMoves($found, $analyses, $baseFiles, $changeSet->base->commit);
        $changes = $this->reconcileMoves($found);
        usort($changes, static function (SymbolChange $a, SymbolChange $b): int {
            $la = $a->primaryLocation();
            $lb = $b->primaryLocation();

            return strcmp($la->path, $lb->path) ?: ($la->startLine <=> $lb->startLine) ?: strcmp($a->symbol->key, $b->symbol->key);
        });

        return new ChangedSymbols($changeSet, $changes, $parseErrors, $skipped, $analyses, $moves);
    }

    /**
     * Finds code that moved to another namespace (ModuleMoves::namespacesOf()) and compares each moved
     * file with its counterpart instead of reporting all its symbols as removed and added.
     *
     * @param list<array{SymbolChange, ?Symbol, ?Symbol}> $found
     * @param array<string, FileAnalysis>                 $analyses
     * @param array<string, FileChange>                   $baseFiles base path → change
     *
     * @return array{list<array{SymbolChange, ?Symbol, ?Symbol}>, ModuleMoves}
     */
    private function acrossNamespaceMoves(array $found, array $analyses, array $baseFiles, string $baseCommit): array
    {
        $removed = [];
        $added = [];
        $addedNames = [];
        foreach ($found as [$change]) {
            if (!$change->kind->isClassLike()) {
                continue;
            }
            if (SymbolChangeKind::Removed === $change->change && null !== $change->base) {
                $removed[$change->symbol->display] = $change->base->path;
            } elseif (SymbolChangeKind::Added === $change->change && null !== $change->head) {
                $added[$change->symbol->key] = $change->head->path;
                $addedNames[] = $change->symbol->display;
            }
        }
        $namespaces = ModuleMoves::namespacesOf(array_keys($removed), $addedNames);
        $moves = new ModuleMoves($namespaces);

        // Files whose classes moved: translated (another namespace) or not (the same class elsewhere).
        /** @var array<string, array<string, true>> $targets base path → head paths */
        $targets = [];
        /** @var array<string, array<string, true>> $sources head path → base paths */
        $sources = [];
        $translated = [];
        foreach ($removed as $class => $oldPath) {
            $name = strtolower($moves->translateName($class));
            $newPath = $added[$name] ?? null;
            if (null === $newPath || $newPath === $oldPath) {
                continue;
            }
            $targets[$oldPath][$newPath] = true;
            $sources[$newPath][$oldPath] = true;
            if ($name !== strtolower($class)) {
                $translated[$oldPath] = true;
            }
        }
        $pairs = [];
        ksort($targets, \SORT_STRING);
        foreach ($targets as $oldPath => $newPaths) {
            $newPath = (string) array_key_first($newPaths);
            // A file split across several files, or several merged into one, is left as removed and added.
            if (1 === \count($newPaths) && 1 === \count($sources[$newPath])) {
                $pairs[(string) $oldPath] = $newPath;
            }
        }
        $moved = [];
        foreach ($pairs as $oldPath => $newPath) {
            $moved[] = [$oldPath, $newPath];
        }
        $moves = new ModuleMoves($namespaces, ModuleMoves::directoriesOf($moved));
        if ([] === $namespaces) {
            return [$found, $moves];
        }

        foreach ($pairs as $oldPath => $newPath) {
            $file = $baseFiles[$oldPath] ?? null;
            $original = $analyses['base:' . $oldPath] ?? null;
            $new = $analyses['head:' . $newPath] ?? null;
            if (!isset($translated[$oldPath]) || null === $file?->oldBlob || null === $original || null === $new) {
                continue;
            }
            $code = $this->blobs->read($file->oldBlob);
            if (null === $code) {
                continue;
            }
            $old = $this->analyzer->analyze($moves->translateCode($code), $baseCommit, $oldPath);
            if ([] !== $old->parseErrors || \count($old->symbols) !== \count($original->symbols)) {
                continue;
            }
            $found = [
                ...array_filter($found, static function (array $entry) use ($oldPath, $newPath): bool {
                    $change = $entry[0];
                    $base = $change->base?->path;
                    $head = $change->head?->path;

                    return !(($base === $oldPath || null === $base) && ($head === $newPath || null === $head) && ($base === $oldPath || $head === $newPath));
                }),
                ...$this->compareMoved($original, $old, $new),
            ];
        }

        return [$found, $moves];
    }

    /**
     * A moved file against its counterpart: $translated is $original in the head's namespaces.
     * A symbol only at base keeps its base name, so it is traced in the base snapshot; an unchanged
     * one is `moved`.
     *
     * @return list<array{SymbolChange, ?Symbol, ?Symbol}>
     */
    private function compareMoved(FileAnalysis $original, FileAnalysis $translated, FileAnalysis $new): array
    {
        // The translation renames, it never adds or removes a declaration: both lists are in source order.
        $originals = [];
        foreach (\array_slice($translated->symbols, 1) as $i => $symbol) {
            $originals[$symbol->id->key] = $original->symbols[$i + 1];
        }
        $baseOf = static fn(Symbol $translated): ?Symbol => $originals[$translated->id->key] ?? null;

        $oldSymbols = $this->declarations($translated);
        $newSymbols = $this->declarations($new);
        $found = [];
        foreach ($oldSymbols as $key => $symbol) {
            $before = $baseOf($symbol);
            if (!isset($newSymbols[$key]) && null !== $before) {
                $found[] = [new SymbolChange(SymbolChangeKind::Removed, $before->id, $before->kind, $original->location($before->startLine, $before->endLine), null), $before, null];
            }
        }
        foreach ($newSymbols as $key => $symbol) {
            $before = $oldSymbols[$key] ?? null;
            $head = $new->location($symbol->startLine, $symbol->endLine);
            if (null === $before) {
                $found[] = [new SymbolChange(SymbolChangeKind::Added, $symbol->id, $symbol->kind, null, $head), null, $symbol];
                continue;
            }
            $kind = $this->classify($before, $symbol, [], []) ?? SymbolChangeKind::Moved;
            $found[] = [new SymbolChange($kind, $symbol->id, $symbol->kind, $translated->location($before->startLine, $before->endLine), $head, $baseOf($before)?->id), null, null];
        }
        $fileLevel = $this->fileLevel($translated, $new, [], [], [] === $oldSymbols, [] === $newSymbols);

        return null === $fileLevel ? $found : [...$found, [$fileLevel, null, null]];
    }

    private function skipReason(FileChange $file): ?string
    {
        return match (true) {
            $file->isSubmodule() => 'submodule',
            $file->binary => 'binary',
            FileKind::Symlink === $file->oldKind() || FileKind::Symlink === $file->newKind() => 'symlink',
            !$this->php->isPhp($file->oldPath ?? '') && !$this->php->isPhp($file->newPath ?? '') => 'not_php',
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
