<?php

declare(strict_types=1);

namespace QaImpact\Coverage;

/**
 * One source file of a PHPUnit XML coverage report: its path below the report's source root,
 * the SHA-1 of the contents PHPUnit measured, and for each executed line the tests that ran it.
 */
final readonly class CoveredFile
{
    /**
     * @param array<int, list<string>> $lines line number → test names, as PHPUnit writes them
     */
    public function __construct(
        public string $path,
        public string $sha1,
        public array $lines,
    ) {}

    /**
     * The tests that executed at least one line of the range, sorted.
     *
     * @return list<string>
     */
    public function testsBetween(int $startLine, int $endLine): array
    {
        $tests = [];
        foreach ($this->lines as $line => $names) {
            if ($line >= $startLine && $line <= $endLine) {
                foreach ($names as $name) {
                    $tests[$name] = true;
                }
            }
        }
        $tests = array_keys($tests);
        sort($tests, \SORT_STRING);

        return $tests;
    }

    /**
     * Whether a repository path is this file: the same path, or the path ends with `/` and this
     * file's path (the report's source root is usually a directory of the repository).
     */
    public function matchesPath(string $repositoryPath): bool
    {
        return $repositoryPath === $this->path || str_ends_with($repositoryPath, '/' . $this->path);
    }
}
