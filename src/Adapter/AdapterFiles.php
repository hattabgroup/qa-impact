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
     * File extensions the index records besides `php`, e.g. Magento's "xml" and "phtml". Files
     * without an extractor are listed with their content SHA only.
     *
     * @return list<string> lower-case, without the dot
     */
    public function indexedExtensions(): array;

    /**
     * Paths the index leaves out unless `index.exclude` is set: build output, caches, uploads,
     * tests of installed packages. fnmatch patterns (`*` also matches `/`); a trailing "/" means
     * the directory and everything below.
     *
     * @return list<string>
     */
    public function defaultExcludes(): array;

    /**
     * What `index.vendor: xml-only` keeps of vendor/: the files that declare configuration and
     * which component owns which directory, e.g. Magento's XML and registration.php.
     */
    public function isVendorConfiguration(string $path): bool;

    /**
     * File name endings of `.php` files that are not PHP code, e.g. Laravel's ".blade.php".
     *
     * @return list<string>
     */
    public function notPhpSuffixes(): array;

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
     * Whether a changed file is a view (file kind `view`, result schema 1.2), e.g. a Blade
     * template. Magento has none: its templates stay `module_level`, as in 1.1.
     */
    public function isView(string $path): bool;

    /**
     * Why a changed file is one the trace does not follow, as a sentence for the `untraced_file`
     * partial reason (result schema 1.2), or null when it is traced or plain code. E.g. Laravel's
     * configuration, migrations and `lang/`. Views use untracedViewFile() instead.
     */
    public function untracedFile(string $path): ?string;

    /**
     * Why a changed view file reaches no entry point, as a sentence for the `untraced_view_file`
     * partial reason, or null when the file is not a view file. The owner is the component the
     * file belongs to, null when none does (a Laravel app's own files).
     */
    public function untracedViewFile(IndexReader $reader, Snapshot $snapshot, string $path, ?Component $owner): ?string;
}
