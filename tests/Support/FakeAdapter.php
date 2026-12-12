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
 * An adapter for a framework the core has never heard of. It declares nothing but the files the
 * index records, so tests see the core's own behaviour. (v0.2 stage L1.10 extends it into the
 * adapter contract's reference.)
 */
final class FakeAdapter implements FrameworkAdapter, AdapterFiles
{
    /**
     * @param list<string> $extensions indexed besides php
     * @param list<string> $excludes   default excludes
     */
    public function __construct(
        private readonly array $extensions = ['xml'],
        private readonly array $excludes = ['generated/'],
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
        return new AdapterDescriptor('fake', [], [], [], 'package', '^[a-z*]+$', 'shop');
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
        return new DerivedFacts();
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

    public function untracedViewFile(IndexReader $reader, Snapshot $snapshot, string $path, Component $owner): ?string
    {
        return null;
    }
}
