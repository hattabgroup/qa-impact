<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Index\IndexDatabase;
use QaImpact\Index\IndexService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'index:status', description: 'List the snapshots in the index')]
final class IndexStatusCommand extends TargetCommand
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->loadConfig($input);
        $path = $config->cacheDir() . '/' . IndexDatabase::FILE_NAME;
        if (!is_file($path)) {
            $output->writeln(OutputFormatter::escape(\sprintf('No index yet at %s. Run `qa-impact index:build`.', $path)));

            return ExitCode::Complete->value;
        }

        $service = IndexService::forConfig($config);
        $snapshots = $service->reader()->snapshots();
        $output->writeln(OutputFormatter::escape(\sprintf('Index %s (%.1f MB), %d snapshot(s)', $path, filesize($path) / 1048576, \count($snapshots))));
        foreach ($snapshots as $s) {
            $output->writeln(\sprintf(
                '  #%-4d %s  %-8s  %6d files  vendor: %-11s  last used %s',
                $s->id,
                substr($s->commit, 0, 12),
                $s->status,
                $s->fileCount,
                $s->vendorState,
                gmdate('Y-m-d H:i', $s->lastUsedAt) . ' UTC',
            ));
        }

        return ExitCode::Complete->value;
    }
}
