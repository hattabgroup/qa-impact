<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\SourceLocation;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Artisan commands as entry points (v0.2 stage L4.1): `ep:command:<name>`.
 *
 * A class is a command when it names one and extends Illuminate\Console\Command, directly or
 * through the project's own base commands; abstract classes and those under tests/ are not.
 * Laravel runs `handle()`, or `__invoke()` when there is none, declared by the class or inherited;
 * the target is the class's own method either way (ClassChain::handler). When neither is in the
 * index (a package's base command), every method of the class is, inferred. An
 * `Artisan::command()` closure is its own target. The signature is the definition (`via`), so a
 * change of arguments or options alone makes the command `changed`.
 */
final class CommandEntryPoints
{
    public const string KIND = 'command';
    private const string COMMAND_CLASS = 'illuminate\console\command';
    /** Commands declared in the application's tests are test doubles the application doesn't register */
    private const string TESTS = 'tests/';

    private function __construct(
        private readonly SnapshotView $view,
        private readonly ClassChain $chain,
    ) {}

    public static function derive(SnapshotView $view, ClassChain $chain): DerivedFacts
    {
        $derivation = new self($view, $chain);

        $entryPoints = [];
        $issues = [];
        $commands = [];
        foreach ($view->configFacts([LaravelFacts::COMMAND]) as ['path' => $path, 'fact' => $fact]) {
            if (str_starts_with($path, self::TESTS)) {
                continue;
            }
            $isClass = 'closure' !== $fact->string('source');
            if ($isClass && ($fact->bool('abstract') || !$chain->extends(strtolower($fact->subject), self::COMMAND_CLASS))) {
                continue;
            }
            if ($fact->bool('name_dynamic')) {
                $at = $path . ':' . $fact->line;
                $what = $isClass ? 'command ' . $fact->subject : 'Artisan::command()';
                $issues[] = new Issue('command_name_dynamic', $isClass ? $fact->subject : $at, \sprintf('The name of the %s at %s is computed, so it has no entry point.', $what, $at), $path, $fact->line);
                continue;
            }
            if ('' !== $fact->subject) {
                $commands[] = [$path, $fact, $isClass];
            }
        }

        $targets = $derivation->targets(array_map(static fn(array $c): string => $c[1]->subject, array_filter($commands, static fn(array $c): bool => $c[2])));
        foreach ($commands as [$path, $fact, $isClass]) {
            $location = new SourceLocation($view->commit, $path, $fact->line);
            $via = self::via($fact);
            foreach ($isClass ? $targets[strtolower($fact->subject)] : [[SymbolId::fromDisplay($fact->subject), Strength::Proven]] as [$target, $strength]) {
                $entryPoints[] = new EntryPoint('ep:command:' . $fact->name, self::KIND, '*', $target, $strength, $via, '', $location);
            }
        }
        usort($entryPoints, static fn(EntryPoint $a, EntryPoint $b): int => [$a->id, $a->target->key] <=> [$b->id, $b->target->key]);

        return new DerivedFacts([], $entryPoints, [], $issues);
    }

    /** What the command is defined as: its signature (arguments and options), or its name. */
    private static function via(ConfigFact $fact): string
    {
        // Whitespace is collapsed: re-indenting a multi-line signature changes nothing.
        return \in_array($fact->string('source'), ['signature', 'closure'], true) ? 'signature ' . preg_replace('/\s+/', ' ', trim($fact->value)) : 'name ' . $fact->name;
    }

    /**
     * The method Laravel runs for each command class: the first `handle()` declared up the chain,
     * else the first `__invoke()`, else every method of the class (inferred).
     *
     * @param array<string> $classes
     *
     * @return array<string, list<array{SymbolId, Strength}>> class key → targets
     */
    private function targets(array $classes): array
    {
        $chains = [];
        $keys = [];
        foreach ($classes as $class) {
            $chain = $this->chain->ancestry($class, self::COMMAND_CLASS);
            $chains[strtolower($class)] = $chain;
            foreach ($chain as $link) {
                array_push($keys, SymbolId::method($link, 'handle')->key, SymbolId::method($link, '__invoke')->key);
            }
        }
        $declared = [] === $keys ? [] : $this->view->declared($keys);

        $targets = [];
        foreach ($chains as $lower => $chain) {
            $targets[$lower] = [];
            foreach (['handle', '__invoke'] as $method) {
                foreach ($chain as $link) {
                    $symbol = SymbolId::method($link, $method);
                    if (isset($declared[$symbol->key])) {
                        // The command's own method, inherited or not: a change in a hook it overrides
                        // reaches it through the base's `$this->hook()` (ClassChain::handler).
                        $targets[$lower] = [[SymbolId::method($chain[0], $method), Strength::Proven]];
                        continue 3;
                    }
                }
            }
            $targets[$lower] = array_map(static fn(array $s): array => [SymbolId::fromStored($s['key'], $s['display']), Strength::Inferred], $this->view->symbolsWithPrefix($lower . '::', ['method']));
        }

        return $targets;
    }
}
