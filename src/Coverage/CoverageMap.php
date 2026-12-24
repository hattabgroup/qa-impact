<?php

declare(strict_types=1);

namespace QaImpact\Coverage;

/**
 * The coverage of the changed files at the head revision. A changed file is `matched` when the
 * report has a file with its path (CoverageEntry::matchesPath()) and the same SHA-1 as its head
 * contents, `stale` when the report has its path but was measured on other contents, and
 * `not_covered` when no test executed it (or the report's source root does not include it).
 * Only matched files link tests, and only their XML is parsed: a stale report would name tests
 * for lines that moved.
 *
 * Within a changed symbol, the tests are those that executed a changed head line (scope
 * `changed_lines`). When no changed head line was executed, the symbol's whole range is used
 * (scope `symbol`): the change is then a removal, a signature or a non-executable line, and the
 * tests that ran the symbol are the ones that reach it. The report lists only executed lines, so
 * an executable changed line that no test ran also falls back to the symbol.
 */
final readonly class CoverageMap
{
    public const string SCOPE_CHANGED_LINES = 'changed_lines';
    public const string SCOPE_SYMBOL = 'symbol';

    /**
     * @param array<string, CoveredFile>              $matched    path → file
     * @param array<string, list<array{int, int}>>    $changed    path → changed head line ranges
     * @param list<string>                            $stale      paths, sorted
     * @param list<string>                            $notCovered paths, sorted
     */
    private function __construct(
        public string $source,
        private array $matched,
        private array $changed,
        public array $stale,
        public array $notCovered,
    ) {}

    public static function empty(): self
    {
        return new self('', [], [], [], []);
    }

    /**
     * @param array<string, array{contents: string|null, changed: list<array{int, int}>}> $headFiles changed PHP path at
     *        head → its contents (null when unreadable) and its changed line ranges at head
     */
    public static function resolve(PhpunitXmlCoverage $coverage, array $headFiles): self
    {
        $matched = [];
        $changed = [];
        $stale = [];
        $notCovered = [];
        ksort($headFiles, \SORT_STRING);
        foreach ($headFiles as $path => $file) {
            $candidates = $coverage->candidates($path);
            if ([] === $candidates) {
                $notCovered[] = $path;
                continue;
            }
            $sha1 = null === $file['contents'] ? null : sha1($file['contents']);
            $same = array_values(array_filter($candidates, static fn(CoverageEntry $entry): bool => $entry->sha1 === $sha1));
            if ([] === $same) {
                $stale[] = $path;
                continue;
            }
            $matched[$path] = $coverage->file($same[0]);
            $changed[$path] = $file['changed'];
        }

        return new self($coverage->directory, $matched, $changed, $stale, $notCovered);
    }

    public function isEmpty(): bool
    {
        return '' === $this->source;
    }

    /**
     * The tests that executed a changed head line of the symbol's range, or else any line of it,
     * sorted, with the scope used; no tests for a file that is not matched.
     *
     * @return array{tests: list<string>, scope: string}
     */
    public function testsFor(string $path, int $startLine, int $endLine): array
    {
        if (!isset($this->matched[$path])) {
            return ['tests' => [], 'scope' => self::SCOPE_SYMBOL];
        }
        $file = $this->matched[$path];
        $tests = [];
        foreach ($this->changed[$path] ?? [] as [$start, $end]) {
            $tests = [...$tests, ...$file->testsBetween(max($start, $startLine), min($end, $endLine))];
        }
        if ([] !== $tests) {
            $tests = array_values(array_unique($tests));
            sort($tests, \SORT_STRING);

            return ['tests' => $tests, 'scope' => self::SCOPE_CHANGED_LINES];
        }

        return ['tests' => $file->testsBetween($startLine, $endLine), 'scope' => self::SCOPE_SYMBOL];
    }

    /**
     * Counters for the result's coverage object.
     *
     * @return array{files_matched: int, files_stale: int, files_not_covered: int}
     */
    public function counters(): array
    {
        return ['files_matched' => \count($this->matched), 'files_stale' => \count($this->stale), 'files_not_covered' => \count($this->notCovered)];
    }

    /**
     * One warning per stale file, for input.warnings.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        return array_map(
            static fn(string $path): string => \sprintf('Test coverage for %s was measured on other contents than the head revision; tests were not linked to it from coverage. Generate the coverage on the head commit.', $path),
            $this->stale,
        );
    }
}
