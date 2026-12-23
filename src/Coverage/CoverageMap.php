<?php

declare(strict_types=1);

namespace QaImpact\Coverage;

/**
 * The coverage of the changed files at the head revision. A changed file is `matched` when the
 * report has a file with its path (see CoveredFile::matchesPath()) and the same SHA-1 as its head
 * contents, `stale` when the report has its path but was measured on other contents, and
 * `not_covered` when no test executed it (or the report's source root does not include it).
 * Only matched files link tests: a stale report would name tests for lines that moved.
 */
final readonly class CoverageMap
{
    public const string MATCHED = 'matched';
    public const string STALE = 'stale';
    public const string NOT_COVERED = 'not_covered';

    /**
     * @param array<string, CoveredFile> $matched path → file
     * @param list<string>               $stale   paths, sorted
     * @param list<string>               $notCovered paths, sorted
     */
    private function __construct(
        public string $source,
        private array $matched,
        public array $stale,
        public array $notCovered,
    ) {}

    public static function empty(): self
    {
        return new self('', [], [], []);
    }

    /**
     * @param array<string, string|null> $headContents changed PHP path at head → its contents (null when unreadable)
     */
    public static function resolve(PhpunitXmlCoverage $coverage, array $headContents): self
    {
        $matched = [];
        $stale = [];
        $notCovered = [];
        ksort($headContents, \SORT_STRING);
        foreach ($headContents as $path => $contents) {
            $candidates = $coverage->candidates($path);
            if ([] === $candidates) {
                $notCovered[] = $path;
                continue;
            }
            $sha1 = null === $contents ? null : sha1($contents);
            $same = array_values(array_filter($candidates, static fn(CoveredFile $file): bool => $file->sha1 === $sha1));
            if ([] === $same) {
                $stale[] = $path;
                continue;
            }
            $matched[$path] = $same[0];
        }

        return new self($coverage->directory, $matched, $stale, $notCovered);
    }

    public function isEmpty(): bool
    {
        return '' === $this->source;
    }

    /**
     * The tests that executed a line of the range of a matched file, sorted; [] otherwise.
     *
     * @return list<string>
     */
    public function testsFor(string $path, int $startLine, int $endLine): array
    {
        return isset($this->matched[$path]) ? $this->matched[$path]->testsBetween($startLine, $endLine) : [];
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
