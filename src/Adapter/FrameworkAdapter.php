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
     * Whether the repository at this tree is a project of this framework, for `adapters: [auto]`
     * (ADR 0003). Read-only and cheap: a few files, not the whole tree when it can be avoided.
     */
    public function detect(RepositoryTree $tree): bool;

    /** The entry point kinds, edge kinds and areas this adapter adds (ADR 0002). */
    public function descriptor(): AdapterDescriptor;

    /** The framework's file rules: code directories, component-level files, untraced view files. */
    public function files(): AdapterFiles;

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

    /**
     * Interface methods only the framework's generic machinery calls (an event invoker, a resolver
     * runner), for implementations the adapter already links to their real callers through
     * configuration (events.xml observers, schema resolvers). The tracer does not lift an
     * implementation to them: from there it would reach every dispatch site in the code base.
     *
     * @return list<string> method keys, e.g. "magento\\framework\\event\\observerinterface::execute()"
     */
    public function frameworkDispatchedMethods(): array;
}
