<?php

declare(strict_types=1);

namespace QaImpact\Adapter;

use QaImpact\Git\BlobReader;
use QaImpact\Git\GitRunner;
use QaImpact\Git\TreeLister;

/**
 * One commit's files, read from Git without a checkout: what an adapter's detect() looks at.
 * Reading is lazy, so a cheap check (one file) never lists the whole tree.
 */
final class RepositoryTree
{
    /** @var list<string>|null */
    private ?array $paths = null;

    private ?BlobReader $blobs = null;

    public function __construct(
        private readonly string $repositoryRoot,
        public readonly string $commit,
    ) {}

    public function __destruct()
    {
        $this->blobs?->close();
    }

    public function has(string $path): bool
    {
        return null !== $this->read($path);
    }

    /** The file's content at the commit, or null when it is not a file there. */
    public function read(string $path): ?string
    {
        if ('' === $path || str_contains($path, "\n") || str_contains($path, "\0")) {
            return null;
        }
        $this->blobs ??= new BlobReader($this->repositoryRoot);

        return $this->blobs->read($this->commit . ':' . $path);
    }

    /**
     * @return list<string> every file path at the commit, sorted
     */
    public function paths(): array
    {
        return $this->paths ??= array_column((new TreeLister(new GitRunner($this->repositoryRoot)))->files($this->commit), 'path');
    }
}
