<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Adapter\Laravel\Derivation\ClassChain;
use QaImpact\Adapter\Laravel\Derivation\FilamentPanels;
use QaImpact\Adapter\Laravel\LaravelAdapter;
use QaImpact\Cli\ExitCode;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Index\SnapshotView;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'laravel:filament', description: 'List the Filament panels read statically, with the resources, pages and widgets each serves, and the parts of each resource')]
final class LaravelFilamentCommand extends SnapshotCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->setHelp(<<<'HELP'
            The Filament panels as qa-impact reads them from each PanelProvider's panel() method,
            without running the app: the id and path, and the resources, pages, widgets and clusters
            the panel lists or discovers (discoverResources(), discoverPages(), …), and under each
            resource its pages, relation managers and widgets (getPages(), getRelations(),
            getWidgets()). Each of these is an entry point ep:filament:<panel>:<class>. Issues list
            discoveries that could not be read.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        [, $revision, $snapshot, $service] = $this->openSnapshot($input, $output);
        if ([] === array_filter($service->settings()->adapters, static fn(object $a): bool => $a instanceof LaravelAdapter)) {
            throw new InvalidInputException('The laravel adapter is not enabled for this repository (set adapters: [laravel] if it is a Laravel project).');
        }
        $view = new SnapshotView($service->database(), $snapshot->id, $snapshot->commit);
        $panels = FilamentPanels::read($view, ClassChain::read($view));

        if ('json' === $this->format($input)) {
            $this->writeJson($output, ['rev' => $revision, 'panels' => $panels->panels, 'issues' => $panels->issues]);

            return ExitCode::Complete->value;
        }

        $this->line($output, \sprintf('%d panel(s) %s', \count($panels->panels), self::header($revision)));
        foreach ($panels->panels as $panel) {
            $this->line($output, \sprintf('%s%s  /%s  %s  %s:%d', $panel['id'], $panel['default'] ? ' (default)' : '', ltrim($panel['path'], '/'), $panel['provider'], ...$panel['location']));
            foreach ($panel['members'] as $member) {
                $this->line($output, \sprintf('  %-9s %s  (%s)%s', rtrim($member['kind'], 's'), $member['class'], $member['via'], null === $member['location'] ? '' : \sprintf('  %s:%d', ...$member['location'])));
                foreach ($member['parts'] as $part) {
                    $this->line($output, \sprintf('    %-9s %s%s  %s:%d', rtrim($part['kind'], 's'), $part['class'], 'pages' === $part['kind'] ? \sprintf("  '%s' %s", $part['name'], $part['path']) : '', ...$part['location']));
                }
            }
        }
        if ([] !== $panels->issues) {
            $this->line($output, \sprintf('%d issue(s):', \count($panels->issues)));
            foreach ($panels->issues as $issue) {
                $this->line($output, \sprintf('  %s  %s', $issue->code, $issue->message));
            }
        }

        return ExitCode::Complete->value;
    }
}
