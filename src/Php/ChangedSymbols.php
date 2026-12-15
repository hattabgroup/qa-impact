<?php

declare(strict_types=1);

namespace QaImpact\Php;

use QaImpact\Change\ChangeSet;
use QaImpact\Model\SourceLocation;

/**
 * The result of mapping a ChangeSet onto PHP symbols.
 */
final readonly class ChangedSymbols implements \JsonSerializable
{
    public const int FORMAT_VERSION = 1;

    /**
     * @param list<SymbolChange>                                     $changes     sorted by primary path, line, symbol
     * @param list<array{location: SourceLocation, message: string}> $parseErrors files that could not be classified
     * @param list<array{path: string, reason: string}>              $skipped     changed files not analysed as PHP
     * @param array<string, FileAnalysis>                            $analyses    "base:<path>" / "head:<path>" → analysis
     */
    public function __construct(
        public ChangeSet $changeSet,
        public array $changes,
        public array $parseErrors,
        public array $skipped,
        public array $analyses,
        /** Code moved to another namespace and directory; its symbols are compared across the move */
        public ModuleMoves $moves = new ModuleMoves(),
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'format_version' => self::FORMAT_VERSION,
            'mode' => $this->changeSet->mode->value,
            'base' => $this->changeSet->base,
            'head' => $this->changeSet->head,
            'target' => $this->changeSet->target,
            'changes' => $this->changes,
            'parse_errors' => $this->parseErrors,
            'skipped' => $this->skipped,
            'warnings' => $this->changeSet->warnings,
        ];
    }
}
