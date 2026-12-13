<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Events (v0.2 stage L5.4), as Magento's are: `event_dispatch` edges from the code that dispatches
 * an event to its node, `event:<class or name>`, and `listener` edges from that node to each
 * listener's method. A change in a listener reaches its event, then everything that dispatches it;
 * an added or removed listener is a configuration change of its event.
 *
 * Listeners come from a provider's `$listen`, `Event::listen()`, registered subscribers
 * (`$subscribe`, `Event::subscribe()`), and discovery: in app/Listeners (or the directories
 * `withEvents(discover: …)` names), every public `handle*()` and `__invoke()` method of a
 * non-abstract class listens to the classes its first parameter is typed with. Discovery is on
 * with `Application::configure()` (Laravel 11+'s structure) and in an app whose provider's
 * `shouldDiscoverEvents()` returns true. A wildcard listener (`Event::listen('orders.*', …)`) listens to each known event
 * it matches, inferred. Listeners and dispatches under tests/ are left out.
 *
 * Dispatches: `event()`, `broadcast()`, `Event::dispatch()` (EventCollector), and the static
 * methods of the Events Dispatchable trait, `OrderShipped::dispatch()`, read from the PHP index.
 * Laravel also runs listeners of the interfaces an event class implements; those are not linked.
 */
final class EventDerivation
{
    public const string DISPATCH = 'event_dispatch';
    public const string LISTENER = 'listener';
    private const string DISPATCHABLE = 'illuminate\foundation\events\dispatchable';
    private const array DISPATCH_METHODS = ['dispatch', 'dispatchIf', 'dispatchUnless', 'broadcast'];
    private const string DISCOVERED = 'app/Listeners';
    private const string TESTS = 'tests/';

    public static function derive(SnapshotView $view, ClassChain $chain): DerivedFacts
    {
        /** @var array<string, DerivedEdge> $edges */
        $edges = [];
        $issues = [];
        /** @var array<string, string> lowercase event → event, every event dispatched or listened to */
        $known = [];

        foreach ($view->configFacts([LaravelFacts::EVENT]) as ['path' => $path, 'fact' => $fact]) {
            if (str_starts_with($path, self::TESTS)) {
                continue;
            }
            if ($fact->bool('dynamic')) {
                $issues[] = new Issue('event_dispatch_dynamic', $fact->subject, \sprintf('The event %s hands to %s() at %s:%d is computed, so its listeners are not traced.', $fact->subject, $fact->name, $path, $fact->line), $path, $fact->line);
                continue;
            }
            $known[strtolower($fact->value)] = $fact->value;
            $via = \sprintf('%s(%s)', $fact->name, $fact->bool('name') ? "'" . $fact->value . "'" : ($fact->bool('factory') ? $fact->value . '::…' : 'new ' . $fact->value));
            self::add($edges, new DerivedEdge(SymbolId::fromDisplay($fact->subject), SymbolId::event($fact->value), self::DISPATCH, $fact->bool('factory') ? Strength::Inferred : Strength::Proven, $via, '*', $path, $fact->line));
        }
        foreach (self::dispatchableCalls($view, $chain) as $edge) {
            if (!str_starts_with($edge['path'], self::TESTS)) {
                $event = substr($edge['dst_display'], 0, (int) strrpos($edge['dst_display'], '::'));
                $known[strtolower($event)] = $event;
                self::add($edges, new DerivedEdge(SymbolId::fromStored($edge['src_key'], $edge['src_display']), SymbolId::event($event), self::DISPATCH, Strength::Proven, $edge['dst_display'], '*', $edge['path'], $edge['line']));
            }
        }

        $discovery = self::discoveryPaths($view);
        $subscribers = [];
        foreach ($view->configFacts([LaravelFacts::EVENT_SUBSCRIBER]) as ['path' => $path, 'fact' => $fact]) {
            if (!str_starts_with($path, self::TESTS)) {
                $subscribers[strtolower($fact->subject)] = true;
            }
        }
        $wildcards = [];
        foreach ($view->configFacts([LaravelFacts::LISTENER]) as ['path' => $path, 'fact' => $fact]) {
            if (str_starts_with($path, self::TESTS) || !self::registered($fact, $path, $discovery, $subscribers)) {
                continue;
            }
            if ($fact->bool('dynamic') || $fact->bool('event_dynamic')) {
                $what = $fact->bool('dynamic') ? 'listener' : 'event it listens to';
                $issues[] = new Issue('event_listener_dynamic', $path . ':' . $fact->line, \sprintf('The %s registered at %s:%d is computed, so it is not traced.', $what, $path, $fact->line), $path, $fact->line);
                continue;
            }
            $handler = self::handler($view, $chain, $fact);
            if (null === $handler) {
                continue; // a listener whose code isn't indexed (a package's)
            }
            $via = match ($fact->string('source')) {
                'discovery' => 'discovered',
                'subscriber' => 'subscriber ' . $fact->string('subscriber'),
                default => $fact->string('source'),
            } . ($fact->bool('queued') ? ', queued' : '');
            if (str_contains($fact->subject, '*')) {
                $wildcards[] = [$fact->subject, $handler, $via, $path, $fact->line];
                continue;
            }
            $known[strtolower($fact->subject)] = $fact->subject;
            self::add($edges, new DerivedEdge(SymbolId::event($fact->subject), $handler, self::LISTENER, Strength::Proven, $via, '*', $path, $fact->line));
        }
        foreach ($wildcards as [$pattern, $handler, $via, $path, $line]) {
            $regex = '/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/';
            foreach ($known as $event) {
                if (1 === preg_match($regex, $event)) {
                    self::add($edges, new DerivedEdge(SymbolId::event($event), $handler, self::LISTENER, Strength::Inferred, $via . ' (' . $pattern . ')', '*', $path, $line));
                }
            }
        }
        ksort($edges, \SORT_STRING);

        return new DerivedFacts(array_values($edges), [], [], $issues);
    }

    /**
     * @param list<string>         $discovery
     * @param array<string, true>  $subscribers
     */
    private static function registered(ConfigFact $fact, string $path, array $discovery, array $subscribers): bool
    {
        return match ($fact->string('source')) {
            'discovery' => !$fact->bool('abstract') && [] !== array_filter($discovery, static fn(string $dir): bool => str_starts_with($path, $dir . '/')),
            'subscriber' => isset($subscribers[strtolower($fact->string('subscriber'))]),
            default => true,
        };
    }

    /** A closure; `Class::method()`; a class's `handle()`, else `__invoke()`. */
    private static function handler(SnapshotView $view, ClassChain $chain, ConfigFact $fact): ?SymbolId
    {
        if ($fact->bool('closure')) {
            return SymbolId::fromDisplay($fact->name);
        }
        if ('' === $fact->value) {
            return $chain->handler($view, $fact->name);
        }
        $method = SymbolId::method($fact->name, $fact->value);

        return 'discovery' === $fact->string('source') || isset($view->declared([$method->key])[$method->key]) ? $method : null;
    }

    /**
     * The directories event discovery scans. It is on with `Application::configure()` (Laravel 11+)
     * or a provider whose `shouldDiscoverEvents()` returns true; it scans app/Listeners, or the
     * directories `withEvents(discover: […])` names, and `withEvents(discover: false)` turns it off.
     *
     * @return list<string>
     */
    private static function discoveryPaths(SnapshotView $view): array
    {
        [$on, $off, $paths] = [false, false, []];
        foreach ($view->configFacts([LaravelFacts::EVENT_DISCOVERY]) as ['path' => $path, 'fact' => $fact]) {
            if (str_starts_with($path, self::TESTS)) {
                continue;
            }
            if ('off' === $fact->name) {
                $off = true;
            } elseif ('path' !== $fact->name) {
                $on = true;
            } elseif ('' !== $fact->subject) {
                $paths[] = rtrim($fact->subject, '/');
            }
        }
        if ($off || (!$on && [] === $paths)) {
            return [];
        }

        return [] === $paths ? [self::DISCOVERED] : $paths;
    }

    /**
     * `Event::dispatch()` and the like on event classes that use the Events Dispatchable trait.
     *
     * @return list<array{src_key: string, src_display: string, dst_key: string, dst_display: string, kind: string, path: string, line: int}>
     */
    private static function dispatchableCalls(SnapshotView $view, ClassChain $chain): array
    {
        $events = [];
        foreach ($view->edgesTo(['uses_trait'], [self::DISPATCHABLE]) as $edge) {
            $events[$edge['src_key']] = $edge['src_display'];
        }
        $events += $chain->subclassesOf($events);
        $targets = [];
        foreach ($events as $event) {
            foreach (self::DISPATCH_METHODS as $method) {
                $targets[] = SymbolId::method($event, $method)->key;
            }
        }

        return [] === $targets ? [] : $view->edgesTo(['static_call'], $targets);
    }

    /**
     * @param array<string, DerivedEdge> $edges
     */
    private static function add(array &$edges, DerivedEdge $edge): void
    {
        $id = $edge->kind . "\0" . $edge->source->key . "\0" . $edge->target->key;
        if (!isset($edges[$id]) || (Strength::Proven === $edge->strength && Strength::Inferred === $edges[$id]->strength)) {
            $edges[$id] = $edge;
        }
    }
}
