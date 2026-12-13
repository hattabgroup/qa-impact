<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Adapter\Laravel\Derivation\BindingDerivation;
use QaImpact\Adapter\Laravel\Derivation\FacadeDerivation;
use QaImpact\Adapter\Laravel\LaravelAdapter;
use QaImpact\Cli\ExitCode;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\IndexedEdge;
use QaImpact\Php\SymbolId;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'laravel:bindings', description: 'Show the container bindings and facades read statically, or those of one class or interface')]
final class LaravelBindingsCommand extends SnapshotCommand
{
    private const array ISSUES = ['container_binding_unresolved', 'facade_accessor_unresolved'];

    protected function configure(): void
    {
        parent::configure();
        $this->addArgument('type', InputArgument::OPTIONAL, 'Class or interface, e.g. "App\Contracts\PaymentGateway"');
        $this->setHelp(<<<'HELP'
            The container bindings (bind, singleton, scoped, contextual bindings, $bindings and
            $singletons, #[Bind]) and facades as qa-impact reads them from the code, without booting
            the app. Every binding read is listed: which one wins depends on the order providers
            register in and on the environment. Issues list bindings and facades that could not be
            linked to a class.

            With a type: what it is bound to, what it is bound for, the facades that stand for it or
            the class it stands for, and the entry points that target its methods.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $argument = $input->getArgument('type');
        $type = \is_string($argument) && '' !== trim($argument, '\\ ') ? SymbolId::classLike(trim($argument)) : null;
        [$reader, $revision, $snapshot, $service] = $this->openSnapshot($input, $output);
        if ([] === array_filter($service->settings()->adapters, static fn(object $a): bool => $a instanceof LaravelAdapter)) {
            throw new InvalidInputException('The laravel adapter is not enabled for this repository (set adapters: [laravel] if it is a Laravel project).');
        }

        $touches = static fn(IndexedEdge $e): bool => null === $type || $e->source->key === $type->key || $e->target->key === $type->key;
        $bindings = array_values(array_filter($reader->derivedEdges($snapshot, [BindingDerivation::KIND]), $touches));
        $facades = array_values(array_filter($reader->derivedEdges($snapshot, [FacadeDerivation::KIND]), $touches));
        $issues = [];
        foreach (self::ISSUES as $code) {
            foreach ($reader->issues($snapshot, $code) as $issue) {
                if (null === $type || strtolower(ltrim($issue->subject, '\\')) === $type->key) {
                    $issues[] = $issue;
                }
            }
        }
        $entryPoints = null === $type ? [] : array_values(array_filter($reader->entryPoints($snapshot), static fn(EntryPoint $ep): bool => str_starts_with($ep->target->key, $type->key . '::')));

        if ('json' === $this->format($input)) {
            $row = static fn(string $from, string $to): \Closure => static fn(IndexedEdge $e): array => [$from => $e->source->display, $to => $e->target->display, 'via' => $e->via, 'strength' => $e->strength->value, 'location' => $e->location];
            $this->writeJson($output, [
                'rev' => $revision,
                ...(null === $type ? [] : ['type' => $type->display]),
                'bindings' => array_map($row('abstract', 'concrete'), $bindings),
                'facades' => array_map($row('facade', 'class'), $facades),
                ...(null === $type ? [] : ['entry_points' => $entryPoints]),
                'issues' => $issues,
            ]);

            return ExitCode::Complete->value;
        }

        if (null === $type) {
            $this->line($output, \sprintf('%d binding(s) %s', \count($bindings), self::header($revision)));
            foreach ($bindings as $e) {
                $this->line($output, '  ' . $e->source->display . ' → ' . self::describe($e, $e->target));
            }
            $this->line($output, \sprintf('%d facade(s):', \count($facades)));
            foreach ($facades as $e) {
                $this->line($output, '  ' . $e->source->display . ' → ' . self::describe($e, $e->target));
            }
        } else {
            $this->line($output, \sprintf('%s %s', $type->display, self::header($revision)));
            $sections = [
                'Bound to' => array_map(static fn(IndexedEdge $e): string => self::describe($e, $e->target), array_filter($bindings, static fn(IndexedEdge $e): bool => $e->source->key === $type->key)),
                'Bound for' => array_map(static fn(IndexedEdge $e): string => self::describe($e, $e->source), array_filter($bindings, static fn(IndexedEdge $e): bool => $e->target->key === $type->key)),
                'Facades for it' => array_map(static fn(IndexedEdge $e): string => self::describe($e, $e->source), array_filter($facades, static fn(IndexedEdge $e): bool => $e->target->key === $type->key)),
                'A facade for' => array_map(static fn(IndexedEdge $e): string => self::describe($e, $e->target), array_filter($facades, static fn(IndexedEdge $e): bool => $e->source->key === $type->key)),
                'Entry points targeting it' => array_map(static fn(EntryPoint $ep): string => \sprintf('%s → %s  %s:%d', $ep->id, $ep->target->display, $ep->location->path, $ep->location->startLine), $entryPoints),
            ];
            if ([] === array_merge(...array_values($sections)) && [] === $issues) {
                $this->line($output, '  No binding or facade names it.');
            }
            foreach ($sections as $title => $rows) {
                if ([] !== $rows) {
                    $this->line($output, $title . ':');
                    foreach ($rows as $row) {
                        $this->line($output, '  ' . $row);
                    }
                }
            }
        }
        $this->writeIssues($output, $issues);

        return ExitCode::Complete->value;
    }

    /**
     * @param list<Issue> $issues
     */
    private function writeIssues(OutputInterface $output, array $issues): void
    {
        if ([] !== $issues) {
            $this->line($output, \sprintf('%d issue(s):', \count($issues)));
            foreach ($issues as $issue) {
                $this->line($output, \sprintf('  %s  %s', $issue->code, $issue->message));
            }
        }
    }

    /** `App\Services\StripeGateway  (singleton)  app/Providers/AppServiceProvider.php:14` */
    private static function describe(IndexedEdge $edge, SymbolId $other): string
    {
        return \sprintf(
            '%s%s%s  %s:%d',
            $other->display,
            null === $edge->via || '' === $edge->via ? '' : '  (' . $edge->via . ')',
            'inferred' === $edge->strength->value ? '  [inferred]' : '',
            $edge->location->path,
            $edge->location->startLine,
        );
    }
}
