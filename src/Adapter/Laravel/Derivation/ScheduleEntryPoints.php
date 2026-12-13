<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\SourceLocation;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Scheduled tasks as entry points (v0.2 stage L4.2): `ep:schedule:command|job|call:<target>`.
 *
 * A scheduled command targets what its `command` entry point targets, so a change reached from the
 * command lists both; a command given by class is found by the class's name. A job targets its
 * `handle()` (or `__invoke()`), the first declared up its class chain; a call its closure or
 * method. A task whose code is not in the index (a framework or package command such as
 * `model:prune`, an `exec` shell command) has no entry point. The calls after the task (frequency,
 * constraints) and a command's arguments are its definition, so changing when it runs makes it
 * `changed`. One entry point per target: the same command scheduled twice has both definitions.
 */
final class ScheduleEntryPoints
{
    public const string KIND = 'schedule';
    private const string TESTS = 'tests/';

    /** @var array<string, string> class key → its parent's key */
    private array $parents = [];

    /** @var array<string, string> class key → display */
    private array $classes = [];

    private function __construct(private readonly SnapshotView $view) {}

    /**
     * @param DerivedFacts $commands the command entry points (CommandEntryPoints)
     */
    public static function derive(SnapshotView $view, DerivedFacts $commands): DerivedFacts
    {
        $derivation = new self($view);
        foreach ($view->edgesOfKinds(['extends']) as $edge) {
            $derivation->parents[$edge['src_key']] ??= $edge['dst_key'];
            $derivation->classes[$edge['src_key']] ??= $edge['src_display'];
            $derivation->classes[$edge['dst_key']] ??= $edge['dst_display'];
        }
        $commandTargets = [];
        foreach ($commands->entryPoints as $ep) {
            $commandTargets[$ep->id][] = [$ep->target, $ep->strength];
        }
        $commandNames = [];
        foreach ($view->configFacts([LaravelFacts::COMMAND]) as ['fact' => $fact]) {
            if ('closure' !== $fact->string('source') && '' !== $fact->name) {
                $commandNames[strtolower($fact->subject)] = $fact->name;
            }
        }

        $tasks = [];
        $issues = [];
        foreach ($view->configFacts([LaravelFacts::SCHEDULE]) as ['path' => $path, 'fact' => $fact]) {
            if (str_starts_with($path, self::TESTS) || 'exec' === $fact->subject) {
                continue;
            }
            if ($fact->bool('target_dynamic')) {
                $at = $path . ':' . $fact->line;
                $issues[] = new Issue('schedule_target_dynamic', $at, \sprintf('The %s scheduled at %s is computed, so the task has no entry point.', self::noun($fact->subject), $at), $path, $fact->line);
                continue;
            }
            [$target, $targets] = match ($fact->subject) {
                'command' => self::command($fact->name, $fact->bool('class'), $commandNames, $commandTargets),
                'job' => [$fact->name, $derivation->job($fact->name)],
                default => [$fact->name, $derivation->call($fact->name)],
            };
            if ([] === $targets) {
                continue;
            }
            $id = 'ep:schedule:' . $fact->subject . ':' . $target;
            $tasks[$id] ??= ['targets' => [], 'via' => [], 'path' => $path, 'line' => $fact->line];
            $tasks[$id]['via'][self::via($fact->value, $fact->string('parameters'))] = true;
            foreach ($targets as [$symbol, $strength]) {
                $tasks[$id]['targets'][$symbol->key] ??= [$symbol, $strength];
            }
        }

        $entryPoints = [];
        foreach ($tasks as $id => $task) {
            $via = implode(' | ', array_keys($task['via']));
            foreach ($task['targets'] as [$symbol, $strength]) {
                $entryPoints[] = new EntryPoint((string) $id, self::KIND, '*', $symbol, $strength, $via, '', new SourceLocation($view->commit, $task['path'], $task['line']));
            }
        }
        usort($entryPoints, static fn(EntryPoint $a, EntryPoint $b): int => [$a->id, $a->target->key] <=> [$b->id, $b->target->key]);

        return new DerivedFacts([], $entryPoints, [], $issues);
    }

    /**
     * @param array<string, string>                                   $names   class key → command name
     * @param array<string, list<array{SymbolId, Strength}>>          $targets command entry point id → its targets
     *
     * @return array{string, list<array{SymbolId, Strength}>}
     */
    private static function command(string $command, bool $isClass, array $names, array $targets): array
    {
        $name = $isClass ? $names[strtolower($command)] ?? $command : $command;

        return [$name, $targets['ep:command:' . $name] ?? []];
    }

    /**
     * A job's `handle()`, else its `__invoke()`, the first declared up its class chain.
     *
     * @return list<array{SymbolId, Strength}>
     */
    private function job(string $class): array
    {
        $chain = [$class];
        for ($key = strtolower($class), $seen = []; isset($this->parents[$key]) && !isset($seen[$key]); $key = $this->parents[$key]) {
            $seen[$key] = true;
            $chain[] = $this->classes[$this->parents[$key]] ?? $this->parents[$key];
        }
        $candidates = [];
        foreach (['handle', '__invoke'] as $method) {
            foreach ($chain as $link) {
                $candidates[] = SymbolId::method($link, $method);
            }
        }
        $declared = $this->view->declared(array_map(static fn(SymbolId $s): string => $s->key, $candidates));
        foreach ($candidates as $candidate) {
            if (isset($declared[$candidate->key])) {
                return [[$candidate, Strength::Proven]];
            }
        }

        return [];
    }

    /**
     * A closure (always in the index: it was read there), or a declared `Class::method`.
     *
     * @return list<array{SymbolId, Strength}>
     */
    private function call(string $callable): array
    {
        if (str_starts_with($callable, 'closure:')) {
            return [[SymbolId::fromDisplay($callable), Strength::Proven]];
        }
        [$class, $method] = explode('::', $callable, 2) + [1 => ''];
        $symbol = SymbolId::method($class, $method);

        return isset($this->view->declared([$symbol->key])[$symbol->key]) ? [[$symbol, Strength::Proven]] : [];
    }

    private static function via(string $after, string $parameters): string
    {
        $parts = '' === $parameters ? [] : ['arguments ' . $parameters];
        $parts[] = '' === $after ? 'no frequency' : $after;

        return implode('; ', $parts);
    }

    private static function noun(string $type): string
    {
        return match ($type) {
            'command' => 'command',
            'job' => 'job',
            default => 'callable',
        };
    }
}
