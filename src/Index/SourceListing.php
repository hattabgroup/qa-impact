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
    /**
     * vendor/ on disk was installed from a different composer.lock than this revision's; only the
     * packages at the same version and reference in both lock files were indexed
     */
    public const string VENDOR_PARTIAL = 'partial';

    /** @var list<SourceEntry> sorted by path */
    public array $entries;

    /**
     * @param list<SourceEntry>                                                  $entries
     * @param list<array{name: string, version: string, installed: ?string, inert: bool}> $vendorSkipped packages this revision locks that vendor/ does not hold at the same version (VENDOR_PARTIAL)
     * @param list<array{name: string, version: string, installed: string}>              $vendorSubstituted packages indexed at the installed version in place of the locked one (vendor.use_installed)
     */
    public function __construct(
        array $entries,
        public string $vendorState,
        public string $vendorDir,
        public array $vendorSkipped = [],
        public array $vendorSubstituted = [],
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
        // The packages left out are part of what the snapshot says about vendor/.
        if ([] !== $this->vendorSkipped) {
            hash_update($context, "vendor_skipped\0" . json_encode($this->vendorSkipped, \JSON_THROW_ON_ERROR));
        }
        if ([] !== $this->vendorSubstituted) {
            hash_update($context, "vendor_substituted\0" . json_encode($this->vendorSubstituted, \JSON_THROW_ON_ERROR));
        }

        return hash_final($context);
    }
}
