<?php

declare(strict_types=1);

namespace QaImpact\Php;

use QaImpact\Model\SourceLocation;

/**
 * Everything the PHP analyser extracted from one file at one revision.
 * When `parseErrors` is non-empty the other lists are empty: partial ASTs are not trusted.
 */
final readonly class FileAnalysis implements \JsonSerializable
{
    /**
     * @param list<Symbol>              $symbols     in source order; the file pseudo-symbol first
     * @param list<Reference>           $references
     * @param list<UnresolvedReference> $unresolved
     * @param list<ParseIssue>          $parseErrors
     */
    public function __construct(
        public string $rev,
        public string $path,
        public array $symbols,
        public array $references,
        public array $unresolved,
        public array $parseErrors,
    ) {}

    public function hasParseErrors(): bool
    {
        return [] !== $this->parseErrors;
    }

    /**
     * @return array<string, Symbol> keyed by SymbolId::$key
     */
    public function symbolsByKey(): array
    {
        $byKey = [];
        foreach ($this->symbols as $symbol) {
            $byKey[$symbol->id->key] = $symbol;
        }

        return $byKey;
    }

    public function location(int $startLine, ?int $endLine = null): SourceLocation
    {
        return new SourceLocation($this->rev, $this->path, $startLine, $endLine);
    }

    /**
     * Every record's line refers to this file at this revision (`rev`, `path`).
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'rev' => $this->rev,
            'path' => $this->path,
            'parse_errors' => array_map(static fn(ParseIssue $e): array => ['line' => $e->line, 'message' => $e->message], $this->parseErrors),
            'symbols' => array_map(static fn(Symbol $s): array => [
                'symbol' => $s->id->display,
                'key' => $s->id->key,
                'kind' => $s->kind->value,
                'start_line' => $s->startLine,
                'end_line' => $s->endLine,
            ], $this->symbols),
            'references' => array_map(static fn(Reference $r): array => [
                'source' => $r->source->display,
                'target' => $r->target->display,
                'kind' => $r->kind->value,
                'strength' => $r->strength->value,
                'line' => $r->line,
                'via' => $r->via,
            ], $this->references),
            'unresolved' => array_map(static fn(UnresolvedReference $u): array => [
                'source' => $u->source->display,
                'reason' => $u->reason->value,
                'expression' => $u->expression,
                'member' => $u->member,
                'candidates' => $u->candidates,
                'line' => $u->line,
            ], $this->unresolved),
        ];
    }
}
