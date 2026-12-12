<?php

declare(strict_types=1);

namespace QaImpact\Adapter;

use QaImpact\Index\Derived\Component;
use QaImpact\Index\IndexReader;
use QaImpact\Index\Snapshot;

/**
 * What an adapter knows about the changed files of its framework, for the core's file
 * classification and partial reasons (ADR 0002).
 */
interface AdapterFiles
{
    /**
     * Directories whose files must belong to a component; a changed file there without one makes
     * the result partial (`unowned_path`), e.g. Magento's "app/code/".
     *
     * @return list<string> repository-relative, with a trailing "/"
     */
    public function codeDirectories(): array;

    /**
     * Whether a file of a component stays component-level code although an extractor reads it,
     * e.g. a Magento template, read for the blocks it creates. Other files an extractor reads are
     * configuration.
     */
    public function isComponentLevel(string $path, Component $owner): bool;

    /**
     * Why a changed view file of a component reaches no entry point, as a sentence for the
     * `untraced_view_file` partial reason, or null when the file is not a view file.
     */
    public function untracedViewFile(IndexReader $reader, Snapshot $snapshot, string $path, Component $owner): ?string;
}
