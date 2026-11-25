<?php

declare(strict_types=1);

namespace QaImpact\Index;

final readonly class SourceListing
{
    /** index.vendor = none */
    public const string VENDOR_DISABLED = 'disabled';
    /** vendor/ is committed to Git and indexed like any other path */
    public const string VENDOR_TRACKED = 'tracked';
    /** no vendor/ directory on disk */
    public const string VENDOR_NONE = 'none';
    /** vendor/ on disk matches this revision's composer.lock and was indexed */
    public const string VENDOR_INDEXED = 'indexed';
    /** vendor/ on disk was installed from a different composer.lock than this revision's */
    public const string VENDOR_UNAVAILABLE = 'unavailable';

    /** @var list<SourceEntry> sorted by path */
    public array $entries;

    /**
     * @param list<SourceEntry> $entries
     */
    public function __construct(
        array $entries,
        public string $vendorState,
        public string $vendorDir,
    ) {
        usort($entries, static fn(SourceEntry $a, SourceEntry $b): int => strcmp($a->path, $b->path));
        $this->entries = $entries;
    }

    public function contentHash(): string
    {
        $context = hash_init('sha1');
        foreach ($this->entries as $entry) {
            hash_update($context, $entry->path . "\0" . $entry->contentSha . "\0" . $entry->source . "\n");
        }

        return hash_final($context);
    }
}
