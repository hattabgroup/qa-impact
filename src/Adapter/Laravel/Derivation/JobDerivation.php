<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\SourceLocation;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Jobs (v0.2 stage L5.3): `job_dispatch` edges from the code that dispatches a job to the method
 * the job runs, and `ep:job:<class>` entry points for queued ones.
 *
 * A job runs its `handle()`, else its `__invoke()`, declared or inherited (ClassChain::handler). It
 * is dispatched by:
 *
 * - `Job::dispatch()` and the other static methods of Dispatchable (`dispatchSync`, `dispatchIf`,
 *   `withChain` …), for a class that implements ShouldQueue or uses the Bus Dispatchable trait,
 *   directly or through a parent: proven;
 * - a dispatcher it is handed to (DispatchCollector: `dispatch(new Job)`, `$this->dispatchSync()`,
 *   `Bus::chain([…])`, `Queue::push()` …): proven, or inferred when a static method of the job
 *   class builds it (`CreateThread::fromRequest()`). Any class with a `handle()` or `__invoke()` is
 *   a job here: laravel.io's command-bus jobs implement nothing;
 * - creating a ShouldQueue or Dispatchable job, `new Job(…)`, which covers a job built in one place
 *   and dispatched in another: inferred, as an object may be created and not dispatched.
 *
 * A job dispatched by a computed expression (`dispatch($job)`) gives `job_dispatch_dynamic`.
 *
 * A queued job (ShouldQueue, not abstract) is an entry point: it runs in a queue worker, outside
 * the request or command that dispatched it, so QA checks it on its own. A queued listener is one
 * too. Jobs and dispatches under tests/ are left out.
 */
final class JobDerivation
{
    public const string KIND = 'job';
    public const string DISPATCH = 'job_dispatch';
    private const array SHOULD_QUEUE = ['illuminate\contracts\queue\shouldqueue', 'illuminate\contracts\queue\shouldqueueaftercommit'];
    private const string DISPATCHABLE = 'illuminate\foundation\bus\dispatchable';
    private const array DISPATCH_METHODS = ['dispatch', 'dispatchIf', 'dispatchUnless', 'dispatchSync', 'dispatchNow', 'dispatchAfterResponse', 'withChain'];
    private const string TESTS = 'tests/';

    public static function derive(SnapshotView $view, ClassChain $chain): DerivedFacts
    {
        // Classes that implement ShouldQueue or use Dispatchable themselves, then their subclasses.
        $queued = [];
        $jobs = [];
        foreach ($view->edgesTo(['implements', 'uses_trait'], [...self::SHOULD_QUEUE, self::DISPATCHABLE]) as $edge) {
            $jobs[$edge['src_key']] = $edge['src_display'];
            if (self::DISPATCHABLE !== $edge['dst_key']) {
                $queued[$edge['src_key']] = true;
            }
        }
        $jobs += $chain->subclassesOf($jobs);
        $queued += array_fill_keys(array_keys($chain->subclassesOf($queued)), true);

        $entryPoints = [];
        $handlers = [];
        foreach ($jobs as $key => $class) {
            $declaration = self::declaration($view, $key);
            if (null === $declaration || str_starts_with($declaration['path'], self::TESTS)) {
                continue;
            }
            $handler = $chain->handler($view, $class);
            if (null === $handler) {
                continue; // a mailable or notification (L5.5), or a job whose code isn't indexed
            }
            $handlers[$key] = [$class, $handler];
            if (isset($queued[$key]) && !$declaration['abstract']) {
                $entryPoints[] = new EntryPoint('ep:job:' . $class, self::KIND, '*', $handler, Strength::Proven, 'queued', '', new SourceLocation($view->commit, $declaration['path'], $declaration['line']));
            }
        }

        /** @var array<string, array{SymbolId, string}> $sites target key → [handler, job class] */
        $sites = [];
        foreach ($handlers as [$class, $handler]) {
            foreach (self::DISPATCH_METHODS as $method) {
                $sites[SymbolId::method($class, $method)->key] = [$handler, $class];
            }
            $sites[SymbolId::method($class, '__construct')->key] = [$handler, $class];
        }
        /** @var array<string, DerivedEdge> $edges */
        $edges = [];
        foreach ([] === $sites ? [] : $view->edgesTo(['static_call', 'new'], array_keys($sites)) as $edge) {
            [$handler, $class] = $sites[$edge['dst_key']];
            if (!str_starts_with($edge['path'], self::TESTS)) {
                $dispatches = 'static_call' === $edge['kind'];
                self::add($edges, new DerivedEdge(SymbolId::fromStored($edge['src_key'], $edge['src_display']), $handler, self::DISPATCH, $dispatches ? Strength::Proven : Strength::Inferred, $dispatches ? $edge['dst_display'] : 'new ' . $class, '*', $edge['path'], $edge['line']));
            }
        }

        // Jobs handed to a dispatcher: any class, marked or not.
        $issues = [];
        foreach ($view->configFacts([LaravelFacts::DISPATCH]) as ['path' => $path, 'fact' => $fact]) {
            if (str_starts_with($path, self::TESTS)) {
                continue;
            }
            if ($fact->bool('dynamic')) {
                $issues[] = new Issue('job_dispatch_dynamic', $fact->subject, \sprintf('The job %s hands to %s() at %s:%d is computed, so what it runs is not traced.', $fact->subject, $fact->name, $path, $fact->line), $path, $fact->line);
                continue;
            }
            $handler = $handlers[strtolower($fact->value)][1] ?? $chain->handler($view, $fact->value);
            if (null === $handler) {
                continue; // not a job (an event), or a job whose code isn't indexed
            }
            $factory = $fact->bool('factory');
            $via = \sprintf('%s(%s)', $fact->name, $factory ? $fact->value . '::…' : 'new ' . $fact->value);
            self::add($edges, new DerivedEdge(SymbolId::fromDisplay($fact->subject), $handler, self::DISPATCH, $factory ? Strength::Inferred : Strength::Proven, $via, '*', $path, $fact->line));
        }
        ksort($edges, \SORT_STRING);
        usort($entryPoints, static fn(EntryPoint $a, EntryPoint $b): int => strcmp($a->id, $b->id));

        return new DerivedFacts(array_values($edges), $entryPoints, [], $issues);
    }

    /**
     * One edge per dispatching symbol and job; a proven one replaces an inferred one.
     *
     * @param array<string, DerivedEdge> $edges
     */
    private static function add(array &$edges, DerivedEdge $edge): void
    {
        if ($edge->source->key === $edge->target->key) {
            return; // a job that dispatches itself again
        }
        $id = $edge->source->key . "\0" . $edge->target->key;
        if (!isset($edges[$id]) || (Strength::Proven === $edge->strength && Strength::Inferred === $edges[$id]->strength)) {
            $edges[$id] = $edge;
        }
    }

    /**
     * Where the class is declared, and whether it is abstract; null when it isn't in the index.
     *
     * @return ?array{path: string, line: int, abstract: bool}
     */
    private static function declaration(SnapshotView $view, string $key): ?array
    {
        foreach ($view->symbolsWithPrefix($key, ['class']) as $symbol) {
            if ($symbol['key'] === $key) {
                return ['path' => $symbol['path'], 'line' => $symbol['line'], 'abstract' => \in_array('abstract', explode(' ', $symbol['flags']), true)];
            }
        }

        return null;
    }
}
