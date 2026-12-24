<?php

declare(strict_types=1);

namespace QaImpact\Coverage;

/**
 * One file listed in index.xml of a PHPUnit XML coverage report: its path below the report's
 * source root, the SHA-1 of the contents PHPUnit measured, and the XML file with its lines.
 */
final readonly class CoverageEntry
{
    public function __construct(
        public string $path,
        public string $sha1,
        public string $href,
    ) {}

    /**
     * Whether a repository path is this file: the same path, or the path ends with `/` and this
     * file's path (the report's source root is usually a directory of the repository).
     */
    public function matchesPath(string $repositoryPath): bool
    {
        return $repositoryPath === $this->path || str_ends_with($repositoryPath, '/' . $this->path);
    }
}
