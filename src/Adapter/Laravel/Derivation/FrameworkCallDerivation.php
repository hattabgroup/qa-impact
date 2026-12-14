<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Methods Laravel calls on the app's objects, which no code calls by name: `framework_call` edges,
 * inferred, to each method the class declares or inherits.
 *
 * From the code that creates the object (`new UserResource($user)`, `UserResource::collection()`,
 * `new Uppercase()` in a rules array, `throw new PaymentFailed()`):
 * - an API resource's `toArray()`, `with()`, `withResponse()`, `paginationInformation()` and
 *   `jsonOptions()`, when Laravel turns it into a response;
 * - a validation rule's `validate()` (ValidationRule), `passes()` and `message()` (Rule,
 *   ImplicitRule), `__invoke()` (InvokableRule), `setData()` and `setValidator()`;
 * - a Responsable's `toResponse()`;
 * - an exception's `render()`, `report()` and `context()`, when the exception handler gets it.
 *
 * From what Laravel runs for a queued job or listener (its `handle()`, ClassChain::handler()) to
 * the hooks the queue worker calls around it: `failed()`, `middleware()`, `backoff()`,
 * `retryUntil()`, `uniqueId()`, `tags()` …
 *
 * From a model's casts (`casts()`, or `$casts`, LaravelFacts::MODEL_CAST) to each cast class's
 * `get()`, `set()`, `serialize()`, `compare()` and `castUsing()`: the trace reaches the casts,
 * whose hint says reading and writing the model's attributes is affected.
 *
 * Sites under tests/ are left out.
 */
final class FrameworkCallDerivation
{
    public const string KIND = 'framework_call';
    private const string RESOURCE = 'illuminate\http\resources\json\jsonresource';
    private const array RESOURCE_METHODS = ['toArray', 'with', 'withResponse', 'paginationInformation', 'jsonOptions'];
    private const array RESOURCE_FACTORIES = ['make', 'collection'];

    /** Interfaces (keys) → the methods Laravel calls on an object that implements them. */
    private const array CONTRACTS = [
        'illuminate\contracts\validation\validationrule' => ['validate'],
        'illuminate\contracts\validation\rule' => ['passes', 'message'],
        'illuminate\contracts\validation\implicitrule' => ['passes', 'message'],
        'illuminate\contracts\validation\invokablerule' => ['__invoke'],
        'illuminate\contracts\validation\dataawarerule' => ['setData'],
        'illuminate\contracts\validation\validatorawarerule' => ['setValidator'],
        'illuminate\contracts\support\responsable' => ['toResponse'],
    ];
    private const array EXCEPTION_METHODS = ['render', 'report', 'context'];

    /** What makes a class a queued job or listener, as JobDerivation reads it. */
    private const array QUEUED = ['illuminate\contracts\queue\shouldqueue', 'illuminate\contracts\queue\shouldqueueaftercommit', 'illuminate\foundation\bus\dispatchable'];
    private const array QUEUE_HOOKS = ['failed', 'middleware', 'backoff', 'retryUntil', 'uniqueId', 'uniqueFor', 'uniqueVia', 'tags', 'displayName', 'shouldQueue', 'viaQueue', 'viaConnection', 'withDelay'];

    private const array CAST_METHODS = ['get', 'set', 'serialize', 'compare', 'castUsing'];
    private const string TESTS = 'tests/';

    public static function derive(SnapshotView $view, ClassChain $chain): DerivedFacts
    {
        $edges = [];
        self::created($view, $chain, $edges);
        self::queueHooks($view, $chain, $edges);
        self::casts($view, $chain, $edges);
        ksort($edges, \SORT_STRING);

        return new DerivedFacts(array_values($edges), [], [], []);
    }

    /**
     * Resources, rules, Responsables and exceptions, from the code that creates them.
     *
     * @param array<string, DerivedEdge> $edges
     */
    private static function created(SnapshotView $view, ClassChain $chain, array &$edges): void
    {
        /** @var array<string, array{string, list<string>}> $classes key → [display, method names] */
        $classes = [];
        foreach ($chain->subclassesOf([self::RESOURCE => true]) as $key => $class) {
            $classes[$key] = [$class, self::RESOURCE_METHODS];
        }
        $implementers = [];
        foreach ($view->edgesTo(['implements'], array_keys(self::CONTRACTS)) as $edge) {
            $implementers[$edge['src_key']] = [...$implementers[$edge['src_key']] ?? [], ...self::CONTRACTS[$edge['dst_key']]];
            $classes[$edge['src_key']] = [$edge['src_display'], [...$classes[$edge['src_key']][1] ?? [], ...self::CONTRACTS[$edge['dst_key']]]];
        }
        foreach ([] === $implementers ? [] : $chain->subclassesOf($implementers) as $key => $class) {
            foreach ($chain->ancestry($class) as $link) {
                $classes[$key] = [$class, [...$classes[$key][1] ?? [], ...$implementers[strtolower($link)] ?? []]];
            }
        }
        $throwables = array_filter($chain->known(), static fn(string $key): bool => 1 === preg_match('/(exception|error)$/', $key), \ARRAY_FILTER_USE_KEY);
        foreach ($chain->subclassesOf($throwables) as $key => $class) {
            $classes[$key] = [$class, [...$classes[$key][1] ?? [], ...self::EXCEPTION_METHODS]];
        }

        $sites = [];
        foreach ($classes as $key => [$class, $names]) {
            $methods = self::methods($view, $chain, $class, $names);
            if ([] === $methods) {
                continue;
            }
            $factories = $chain->extends($key, self::RESOURCE) ? self::RESOURCE_FACTORIES : [];
            foreach (['__construct', ...$factories] as $factory) {
                $sites[SymbolId::method($class, $factory)->key] = [$class, $methods];
            }
        }
        foreach ([] === $sites ? [] : $view->edgesTo(['new', 'static_call'], array_keys($sites)) as $site) {
            if (str_starts_with($site['path'], self::TESTS)) {
                continue;
            }
            [$class, $methods] = $sites[$site['dst_key']];
            $via = 'new' === $site['kind'] ? 'new ' . $class : $site['dst_display'];
            foreach ($methods as [$method]) {
                $edges[$site['src_key'] . "\0" . $method->key] ??= new DerivedEdge(SymbolId::fromStored($site['src_key'], $site['src_display']), $method, self::KIND, Strength::Inferred, $via, '*', $site['path'], $site['line']);
            }
        }
    }

    /**
     * A queued job's or listener's handler → the hooks the queue worker calls.
     *
     * @param array<string, DerivedEdge> $edges
     */
    private static function queueHooks(SnapshotView $view, ClassChain $chain, array &$edges): void
    {
        $queued = [];
        foreach ($view->edgesTo(['implements', 'uses_trait'], self::QUEUED) as $edge) {
            $queued[$edge['src_key']] = $edge['src_display'];
        }
        $queued += $chain->subclassesOf($queued);
        ksort($queued);
        foreach ($queued as $class) {
            $handler = $chain->handler($view, $class);
            if (null === $handler) {
                continue;
            }
            foreach (self::methods($view, $chain, $class, self::QUEUE_HOOKS) as [$hook, $path, $line]) {
                if (str_starts_with($path, self::TESTS)) {
                    continue;
                }
                $edges[$handler->key . "\0" . $hook->key] ??= new DerivedEdge($handler, $hook, self::KIND, Strength::Inferred, 'queued ' . $class, '*', $path, $line);
            }
        }
    }

    /**
     * A model's casts → the methods of each cast class.
     *
     * @param array<string, DerivedEdge> $edges
     */
    private static function casts(SnapshotView $view, ClassChain $chain, array &$edges): void
    {
        foreach ($view->configFacts([LaravelFacts::MODEL_CAST]) as ['path' => $path, 'fact' => $fact]) {
            if (str_starts_with($path, self::TESTS)) {
                continue;
            }
            $source = 'method' === $fact->string('source') ? SymbolId::method($fact->subject, 'casts') : SymbolId::property($fact->subject, 'casts');
            foreach (self::methods($view, $chain, $fact->value, self::CAST_METHODS) as [$method]) {
                $edges[$source->key . "\0" . $method->key] ??= new DerivedEdge($source, $method, self::KIND, Strength::Inferred, \sprintf("'%s' => %s", $fact->name, $fact->value), '*', $path, $fact->line);
            }
        }
    }

    /**
     * The named methods the class declares or inherits from the project's own base classes, each
     * as the class's own method, with where it is declared.
     *
     * @param list<string> $names
     *
     * @return list<array{SymbolId, string, int}>
     */
    private static function methods(SnapshotView $view, ClassChain $chain, string $class, array $names): array
    {
        $wanted = array_fill_keys(array_map('strtolower', $names), true);
        $found = [];
        foreach ($chain->ancestry($class) as $link) {
            foreach ($view->symbolsWithPrefix(strtolower($link) . '::', ['method']) as $symbol) {
                $name = substr($symbol['display'], (int) strrpos($symbol['display'], '::') + 2, -2);
                if (isset($wanted[strtolower($name)])) {
                    $found[strtolower($name)] ??= [SymbolId::method($class, $name), $symbol['path'], $symbol['line']];
                }
            }
        }
        ksort($found);

        return array_values($found);
    }
}
