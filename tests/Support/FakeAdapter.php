<?php

declare(strict_types=1);

namespace QaImpact\Tests\Support;

use QaImpact\Adapter\AdapterDescriptor;
use QaImpact\Adapter\AdapterFiles;
use QaImpact\Adapter\EdgeKind;
use QaImpact\Adapter\EdgeRole;
use QaImpact\Adapter\EntryPointKind;
use QaImpact\Adapter\FrameworkAdapter;
use QaImpact\Adapter\RepositoryTree;
use QaImpact\Adapter\SelectorSyntax;
use QaImpact\Index\Derived\Component;
use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\IndexReader;
use QaImpact\Index\Snapshot;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\SourceLocation;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * An adapter for a framework the core has never heard of. By default it declares nothing but the
 * files the index records, so tests see the core's own behaviour; a test can give it a descriptor
 * and the facts its derive() returns. reference() is a complete one, with a project of its own
 * (writeProject()): it passes AdapterContractTestCase, and the core traces it without a change
 * (ADR 0002).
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
        /** detect() matches a tree with this file; never when null */
        private readonly ?string $marker = null,
    ) {}

    /**
     * A queue framework: `app/Jobs/<Name>.php` is a queued task (kind `task`, a kind neither the core nor
     * the shipped adapters know), and the container binds the interface App\Mailer to App\SmtpMailer (a `binding` edge),
     * which does not implement it, so only the binding links them.
     */
    public static function reference(): self
    {
        $descriptor = new AdapterDescriptor(
            'fake',
            [new EntryPointKind('task', 'queued task', 10, false, SelectorSyntax::Name, 'SendWelcome')],
            [new EdgeKind('fake_binding', EdgeRole::Binding, comparedAsConfiguration: true)],
            [],
            'package',
            '^[a-z*]+$',
            'shop',
        );

        return new self(['tpl'], ['storage/'], $descriptor, self::referenceFacts(...), marker: 'fake.json');
    }

    /** The project reference() reads; committed as "v1". */
    public static function writeProject(TempGitRepo $repo): TempGitRepo
    {
        return $repo
            ->write('fake.json', "{}\n")
            ->write('app/Mailer.php', "<?php\nnamespace App;\n\ninterface Mailer\n{\n    public function send(string \$to): string;\n}\n")
            ->write('app/SmtpMailer.php', self::smtpMailer('Hello'))
            ->write('app/Jobs/SendWelcome.php', "<?php\nnamespace App\\Jobs;\n\nuse App\\Mailer;\n\nclass SendWelcome\n{\n    public function __construct(private Mailer \$mailer)\n    {\n    }\n\n    public function handle(): string\n    {\n        return \$this->mailer->send('new user');\n    }\n}\n");
    }

    /** App\SmtpMailer, whose send() starts the greeting with $greeting. */
    public static function smtpMailer(string $greeting): string
    {
        return "<?php\nnamespace App;\n\nclass SmtpMailer\n{\n    public function send(string \$to): string\n    {\n        return '{$greeting} ' . \$to;\n    }\n}\n";
    }

    private static function referenceFacts(SnapshotView $view): DerivedFacts
    {
        $entryPoints = [];
        foreach ($view->paths() as $path) {
            if (1 === preg_match('#^app/Jobs/([A-Za-z0-9]+)\.php$#', $path, $m)) {
                $entryPoints[] = new EntryPoint('ep:task:' . $m[1], 'task', '*', SymbolId::method('App\\Jobs\\' . $m[1], 'handle'), Strength::Proven, null, '', new SourceLocation($view->commit, $path, 1));
            }
        }
        $edges = $view->hasPath('app/SmtpMailer.php')
            ? [new DerivedEdge(SymbolId::classLike('App\\Mailer'), SymbolId::classLike('App\\SmtpMailer'), 'fake_binding', Strength::Proven, 'container binding', '*', 'fake.json', 1)]
            : [];

        return new DerivedFacts($edges, $entryPoints);
    }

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
        return null !== $this->marker && $tree->has($this->marker);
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

    public function untracedViewFile(IndexReader $reader, Snapshot $snapshot, string $path, ?Component $owner): ?string
    {
        return null;
    }
}
