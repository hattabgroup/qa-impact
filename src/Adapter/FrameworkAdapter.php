<?php

declare(strict_types=1);

namespace QaImpact\Adapter;

use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\Extraction\FileExtractor;
use QaImpact\Index\SnapshotView;

/**
 * Teaches the index one framework. Adapters contribute in two steps:
 *
 *  1. per-file extractors, content-keyed like the PHP extractor (raw XML declarations, module
 *     registrations): unchanged files are never re-read;
 *  2. derive(): facts that depend on many files at once (module order, the effective
 *     configuration per area, entry points), computed once per snapshot content.
 */
interface FrameworkAdapter
{
    /** e.g. "magento" */
    public function id(): string;

    /** Version of derive(); bumping it recomputes derived facts. */
    public function version(): string;

    /**
     * @return list<FileExtractor>
     */
    public function fileExtractors(): array;

    /**
     * Repository-relative files the adapter needs even when Git does not track them (they are then
     * read from the working tree and recorded with source "disk"), e.g. Magento's app/etc/config.php.
     *
     * @return list<string>
     */
    public function environmentFiles(): array;

    public function derive(SnapshotView $view): DerivedFacts;
}
