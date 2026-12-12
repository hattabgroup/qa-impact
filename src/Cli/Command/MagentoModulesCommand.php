<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Index\Derived\Component;
use QaImpact\Index\Derived\ComponentMap;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'magento:modules', description: 'List Magento modules and components discovered at a revision')]
final class MagentoModulesCommand extends SnapshotCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this
            ->addOption('status', null, InputOption::VALUE_REQUIRED, 'Only modules with this status: enabled, disabled, unlisted, missing')
            ->addOption('owner', null, InputOption::VALUE_REQUIRED, 'Print the component that owns this repository-relative path');
        $this->setHelp(<<<'HELP'
            Modules come from registration.php files (app/code, app/design, vendor …); their status and
            load order from app/etc/config.php (read from the revision, or from disk when git-ignored).

              enabled    listed with 1             disabled   listed with 0
              unlisted   registered, not listed: treated as enabled (setup:upgrade would enable it)
              missing    listed, but no registration.php found (e.g. vendor/ not indexed)

            Compare the counts with `bin/magento module:status` on an installation of the same revision.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        [$reader, $revision, $snapshot] = $this->openSnapshot($input, $output);
        $components = $reader->components($snapshot);
        $status = $this->stringOption($input, 'status');
        if (null !== $status && !\in_array($status, [Component::ENABLED, Component::DISABLED, Component::UNLISTED, Component::MISSING], true)) {
            throw new InvalidInputException(\sprintf('Unsupported --status "%s"; use enabled, disabled, unlisted or missing.', $status));
        }

        $owner = $this->stringOption($input, 'owner');
        if (null !== $owner) {
            $component = (new ComponentMap($components))->ownerOf(ltrim($owner, '/'));
            if ('json' === $this->format($input)) {
                $this->writeJson($output, ['rev' => $revision, 'path' => $owner, 'owner' => $component]);
            } else {
                $this->line($output, null === $component ? \sprintf('%s: no component owns it (unowned path)', $owner) : \sprintf('%s: %s %s (%s, %s)', $owner, $component->type, $component->name, $component->status, $component->root));
            }

            return ExitCode::Complete->value;
        }

        $modules = array_values(array_filter($components, static fn(Component $c): bool => 'module' === $c->type && (null === $status || $status === $c->status)));
        $others = array_values(array_filter($components, static fn(Component $c): bool => 'module' !== $c->type));
        if ('json' === $this->format($input)) {
            $this->writeJson($output, ['rev' => $revision, 'modules' => $modules, 'components' => null === $status ? $others : []]);

            return ExitCode::Complete->value;
        }

        $counts = array_count_values(array_map(static fn(Component $c): string => $c->status, array_filter($components, static fn(Component $c): bool => 'module' === $c->type)));
        ksort($counts);
        $this->line($output, \sprintf('Magento modules %s: %d (%s)', self::header($revision), array_sum($counts), implode(', ', array_map(static fn(string $s, int $n): string => "{$n} {$s}", array_keys($counts), $counts)) ?: 'none'));
        foreach ($modules as $m) {
            $this->line($output, \sprintf('  %4d  %-9s %-45s %s', $m->sequence + 1, $m->status, $m->name, '' === $m->root ? '-' : $m->root));
        }
        if (null === $status && [] !== $others) {
            $this->line($output, \sprintf('Other components: %d', \count($others)));
            foreach ($others as $c) {
                $this->line($output, \sprintf('        %-9s %-45s %s', $c->type, $c->name, $c->root));
            }
        }

        return ExitCode::Complete->value;
    }
}
