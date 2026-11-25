<?php

declare(strict_types=1);

namespace QaImpact\Index;

/**
 * One file that belongs in a snapshot.
 */
final readonly class SourceEntry
{
    public const string GIT = 'git';
    public const string VENDOR = 'vendor';
    /** An untracked environment file an adapter needs, read from the working tree (e.g. app/etc/config.php). */
    public const string DISK = 'disk';

    public function __construct(
        public string $path,
        /** Git blob SHA; for untracked vendor files computed with Git's blob hashing. */
        public string $contentSha,
        public string $source,
        /** Absolute path for files read from disk (vendor, environment files); null for Git blobs. */
        public ?string $absolutePath = null,
    ) {}

    public static function blobSha(string $content): string
    {
        return sha1('blob ' . \strlen($content) . "\0" . $content);
    }
}
