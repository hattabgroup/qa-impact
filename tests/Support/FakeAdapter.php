<?php

declare(strict_types=1);

namespace QaImpact\Tests\Support;

use QaImpact\Adapter\AdapterDescriptor;
use QaImpact\Adapter\AdapterFiles;
use QaImpact\Adapter\FrameworkAdapter;
use QaImpact\Adapter\RepositoryTree;
use QaImpact\Index\Derived\Component;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\IndexReader;
use QaImpact\Index\Snapshot;
use QaImpact\Index\SnapshotView;

/**
 * An adapter for a framework the core has never heard of. By default it declares nothing but the
 * files the index records, so tests see the core's own behaviour; a test can give it a descriptor
 * and the facts its derive() returns. (v0.2 stage L1.10 extends it into the adapter contract's
 * reference.)
 */
final class FakeAdapter implements FrameworkAdapter, AdapterFiles
{
    /**
     * @param list<string>                             $extensions indexed besides php
     * @param list<string>                             $excludes   default excludes
     * @param ?\Closure(SnapshotView): DerivedFacts    $derive     the derived facts of a snapshot; none by default
     * @param list<string>                             $views      fnmatch patterns of view files
     * @param array<string, string>                    $untraced   fnmatch pattern → why such a file is not traced
     */
    public function __construct(
        private readonly array $extensions = ['xml'],
        private readonly array $excludes = ['generated/'],
        private readonly ?AdapterDescriptor $descriptor = null,
        private readonly ?\Closure $derive = null,
        private readonly array $views = [],
        private readonly array $untraced = [],
    ) {}

    public function id(): string
    {
        return 'fake';
    }

    public function version(): string
    {
        return '1';
    }

    public function detect(RepositoryTree $tree): bool
    {
        return false;
    }

    public function descriptor(): AdapterDescriptor
    {
        return $this->descriptor ?? new AdapterDescriptor('fake', [], [], [], 'package', '^[a-z*]+$', 'shop');
    }

    public function files(): AdapterFiles
    {
        return $this;
    }

    public function fileExtractors(): array
    {
        return [];
    }

    public function environmentFiles(): array
    {
        return [];
    }

    public function derive(SnapshotView $view): DerivedFacts
    {
        return null === $this->derive ? new DerivedFacts() : ($this->derive)($view);
    }

    public function frameworkDispatchedMethods(): array
    {
        return [];
    }

    public function indexedExtensions(): array
    {
        return $this->extensions;
    }

    public function defaultExcludes(): array
    {
        return $this->excludes;
    }

    public function isVendorConfiguration(string $path): bool
    {
        return false;
    }

    public function notPhpSuffixes(): array
    {
        return [];
    }

    public function codeDirectories(): array
    {
        return [];
    }

    public function isComponentLevel(string $path, Component $owner): bool
    {
        return false;
    }

    public function isView(string $path): bool
    {
        return [] !== array_filter($this->views, static fn(string $pattern): bool => fnmatch($pattern, $path));
    }

    public function untracedFile(string $path): ?string
    {
        foreach ($this->untraced as $pattern => $why) {
            if (fnmatch($pattern, $path)) {
                return $why;
            }
        }

        return null;
    }

    public function untracedViewFile(IndexReader $reader, Snapshot $snapshot, string $path, Component $owner): ?string
    {
        return null;
    }
}
