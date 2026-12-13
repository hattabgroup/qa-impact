<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Adapter\Laravel\Derivation\Route;
use QaImpact\Adapter\Laravel\Derivation\RouteDerivation;
use QaImpact\Adapter\Laravel\Derivation\RouteIssues;
use QaImpact\Adapter\Laravel\Derivation\RouteListComparison;
use QaImpact\Adapter\Laravel\LaravelAdapter;
use QaImpact\Cli\ExitCode;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\SnapshotView;
use QaImpact\Php\SymbolId;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'laravel:routes', description: 'List the routes read statically at a revision, or compare them with route:list --json')]
final class LaravelRoutesCommand extends SnapshotCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addOption('compare', null, InputOption::VALUE_REQUIRED, 'The output of `php artisan route:list --json` for the same code, to compare with');
        $this->setHelp(<<<'HELP'
            The routes as qa-impact reads them from the code, without running the app: methods, URI,
            name, action, middleware (groups by name) and the declaration. Issues list what could not
            be read.

            --compare takes the output of `php artisan route:list --json` for the same revision and
            reports recall (the share of its routes found), the routes missed (marked "outside the
            project" when a package registers them), the routes found that it doesn't list, and
            differences in action, name or middleware.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $comparePath = $this->stringOption($input, 'compare');
        $baseline = null === $comparePath ? null : RouteListComparison::readBaseline($comparePath);
        [, $revision, $snapshot, $service] = $this->openSnapshot($input, $output);
        if ([] === array_filter($service->settings()->adapters, static fn(object $a): bool => $a instanceof LaravelAdapter)) {
            throw new InvalidInputException('The laravel adapter is not enabled for this repository (set adapters: [laravel] if it is a Laravel project).');
        }

        $view = new SnapshotView($service->database(), $snapshot->id, $snapshot->commit);
        $table = RouteDerivation::derive($view);
        $issues = RouteIssues::derive($view, $table);
        $comparison = null === $baseline ? null : RouteListComparison::compare($table->routes, $baseline, static function (array $classes) use ($view): array {
            $keys = [];
            foreach ($classes as $class) {
                $keys[$class] = SymbolId::classLike($class)->key;
            }
            $declared = $view->declared(array_values($keys));

            return array_map(static fn(): bool => true, array_filter($keys, static fn(string $key): bool => isset($declared[$key])));
        });

        if ('json' === $this->format($input)) {
            $this->writeJson($output, null === $comparison
                ? ['rev' => $revision, 'routes' => $table->routes, 'issues' => $issues]
                : ['rev' => $revision, 'baseline' => $comparePath, 'derived_routes' => \count($table->routes), ...$comparison->jsonSerialize(), 'issues' => $issues]);

            return ExitCode::Complete->value;
        }

        if (null === $comparison) {
            $this->line($output, \sprintf('%d route(s) %s', \count($table->routes), self::header($revision)));
            foreach ($table->routes as $route) {
                $this->line($output, '  ' . self::describe($route));
            }
        } else {
            $this->writeComparison($output, $comparison, (string) $comparePath, \count($table->routes));
        }
        $this->writeIssues($output, $issues);

        return ExitCode::Complete->value;
    }

    private function writeComparison(OutputInterface $output, RouteListComparison $comparison, string $path, int $derived): void
    {
        $outside = \count(array_filter($comparison->missed, static fn(array $m): bool => $m['outside']));
        $this->line($output, \sprintf('Compared with %s: %d route(s) in the baseline, %d read statically', $path, $comparison->baselineCount, $derived));
        $this->line($output, \sprintf('  recall %.3f (%d of %d found); %d missed (%d outside the project); %d not in the baseline; %d with an unreadable URI', $comparison->recall(), \count($comparison->matched), $comparison->baselineCount, \count($comparison->missed), $outside, \count($comparison->extra), \count($comparison->unreadable)));

        if ([] !== $comparison->missed) {
            $this->line($output, 'Missed (in the baseline only):');
            foreach ($comparison->missed as ['baseline' => $entry, 'outside' => $isOutside]) {
                $this->line($output, \sprintf('  %-9s %s  %s%s', $entry->methodList(), self::uri($entry->uri, $entry->domain), $entry->action, $isOutside ? '  (outside the project)' : ''));
            }
        }
        if ([] !== $comparison->extra) {
            $this->line($output, 'Not in the baseline (read statically only):');
            foreach ($comparison->extra as $route) {
                $this->line($output, '  ' . self::describe($route));
            }
        }
        if ([] !== $comparison->unreadable) {
            $this->line($output, 'Not compared (URI not readable):');
            foreach ($comparison->unreadable as $route) {
                $this->line($output, '  ' . self::describe($route));
            }
        }
        if ([] !== $comparison->differences) {
            $this->line($output, 'Differences in found routes:');
            foreach ($comparison->differences as $d) {
                $this->line($output, \sprintf('  %-9s %s  %s: baseline %s, read %s', $d['route']->methodList(), self::uri($d['route']->uri, $d['route']->domain), $d['field'], self::value($d['baseline']), self::value($d['derived'])));
            }
        }
    }

    /**
     * @param list<Issue> $issues
     */
    private function writeIssues(OutputInterface $output, array $issues): void
    {
        if ([] === $issues) {
            return;
        }
        $this->line($output, \sprintf('%d issue(s):', \count($issues)));
        foreach ($issues as $issue) {
            $this->line($output, \sprintf('  %s  %s', $issue->code, $issue->message));
        }
    }

    private static function describe(Route $route): string
    {
        $middleware = RouteListComparison::middleware($route, false);

        return \sprintf(
            '%-9s %s%s  %s%s  %s:%d%s',
            '' === $route->methodList() ? '?' : $route->methodList(),
            '' === $route->uri ? '?' : self::uri($route->uri, $route->domain),
            null === $route->name ? '' : '  (' . $route->name . ')',
            '' === $route->action->display() ? '?' : $route->action->display(),
            [] === $middleware ? '' : '  [' . implode(', ', $middleware) . ']',
            $route->path,
            $route->line,
            [] === $route->flags ? '' : '  {' . implode(', ', $route->flags) . '}',
        );
    }

    private static function uri(string $uri, ?string $domain): string
    {
        return null === $domain ? $uri : $domain . ' ' . $uri;
    }

    /**
     * @param string|list<string>|null $value
     */
    private static function value(string|array|null $value): string
    {
        return match (true) {
            null === $value => '(none)',
            \is_array($value) => '[' . implode(', ', $value) . ']',
            default => '"' . $value . '"',
        };
    }
}
