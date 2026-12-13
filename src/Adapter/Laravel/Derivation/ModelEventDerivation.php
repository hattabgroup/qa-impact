<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\Extractor\ModelEventCollector;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Model events (v0.2 stage L5.5), as Laravel names them: `event:eloquent.created: App\Models\User`.
 *
 * - `model_event` edges (role `subscription`, like `listener`) from the event to what runs on it:
 *   an observer's method of the same name (`UserObserver::created()`), or a closure
 *   (`static::created(fn …)`);
 *   A trait's `static::deleting(…)` (in `bootHasLikes()`) is on every model using the trait;
 * - `event_dispatch` edges from the event to the event class a model's `$dispatchesEvents` maps it
 *   to, so that class's listeners run on it;
 * - `event_dispatch` edges, inferred, from code that calls a method of the model that fires the
 *   event (`User::create()`, `$user->save()`, `$user->delete()` …) to each event of that method
 *   something runs on. Only calls on a receiver whose type is known are in the index:
 *   `$user->posts()->create()` is not.
 *
 * Declarations and calls under tests/ are left out.
 */
final class ModelEventDerivation
{
    public const string KIND = 'model_event';
    private const string TESTS = 'tests/';

    private const array CREATE = ['saving', 'creating', 'created', 'saved'];
    private const array UPDATE = ['saving', 'updating', 'updated', 'saved'];

    /** The model's methods → the events they fire */
    private const array FIRES = [
        'create' => self::CREATE, 'forceCreate' => self::CREATE, 'firstOrCreate' => self::CREATE, 'createOrFirst' => self::CREATE,
        'save' => [...self::CREATE, 'updating', 'updated'], 'push' => [...self::CREATE, 'updating', 'updated'], 'updateOrCreate' => [...self::CREATE, 'updating', 'updated'],
        'update' => self::UPDATE, 'increment' => self::UPDATE, 'decrement' => self::UPDATE, 'touch' => self::UPDATE,
        'delete' => ['deleting', 'deleted', 'trashed'], 'destroy' => ['deleting', 'deleted', 'trashed'],
        'forceDelete' => ['forceDeleting', 'forceDeleted', 'deleting', 'deleted'], 'forceDestroy' => ['forceDeleting', 'forceDeleted', 'deleting', 'deleted'],
        'restore' => ['restoring', 'restored', ...self::UPDATE],
        'replicate' => ['replicating'],
        'find' => ['retrieved'], 'findOrFail' => ['retrieved'], 'findMany' => ['retrieved'], 'first' => ['retrieved'], 'firstOrFail' => ['retrieved'], 'all' => ['retrieved'], 'sole' => ['retrieved'],
    ];

    public static function derive(SnapshotView $view, ClassChain $chain): DerivedFacts
    {
        /** @var array<string, DerivedEdge> $edges */
        $edges = [];
        $issues = [];
        /** @var list<array{string, string, string, int}> $observers [model, observer, path, line] */
        $observers = [];
        $facts = array_values(array_filter($view->configFacts([LaravelFacts::MODEL_EVENT]), static fn(array $f): bool => !str_starts_with($f['path'], self::TESTS)));
        $models = self::models($view, $chain, array_map(static fn(array $f): string => $f['fact']->subject, $facts));
        foreach ($facts as ['path' => $path, 'fact' => $fact]) {
            if ($fact->bool('dynamic')) {
                $issues[] = new Issue('model_observer_dynamic', $fact->subject, \sprintf('An observer of %s registered at %s:%d is computed, so it is not traced.', $fact->subject, $path, $fact->line), $path, $fact->line);
                continue;
            }
            foreach ($models[$fact->subject] ?? [$fact->subject] as $model) {
                if ('' === $fact->name) {
                    $observers[] = [$model, $fact->value, $path, $fact->line];
                } elseif ('dispatches_events' === $fact->string('source')) {
                    self::add($edges, new DerivedEdge(self::node($model, $fact->name), SymbolId::event($fact->value), EventDerivation::DISPATCH, Strength::Proven, '$dispatchesEvents', '*', $path, $fact->line));
                } else {
                    self::add($edges, new DerivedEdge(self::node($model, $fact->name), SymbolId::fromDisplay($fact->value), self::KIND, Strength::Proven, 'closure' . ($fact->bool('queued') ? ', queued' : ''), '*', $path, $fact->line));
                }
            }
        }
        foreach (self::observerMethods($view, $chain, $observers) as [$model, $event, $method, $path, $line]) {
            self::add($edges, new DerivedEdge(self::node($model, $event), $method, self::KIND, Strength::Proven, 'observer', '*', $path, $line));
        }

        // What fires the events something runs on.
        /** @var array<string, array{string, list<string>}> $sites method key → [model, events] */
        $sites = [];
        $handled = [];
        foreach ($edges as $edge) {
            [$event, $model] = explode(': ', substr($edge->source->display, \strlen('event:eloquent.')), 2);
            $handled[strtolower($model)][$event] = $model;
        }
        foreach ($handled as $events) {
            $model = (string) reset($events);
            foreach (self::FIRES as $method => $fires) {
                $fired = array_values(array_intersect($fires, array_keys($events)));
                if ([] !== $fired) {
                    $sites[SymbolId::method($model, $method)->key] = [$model, $fired];
                }
            }
        }
        foreach ([] === $sites ? [] : $view->edgesTo(['call', 'static_call'], array_keys($sites)) as $call) {
            if (str_starts_with($call['path'], self::TESTS)) {
                continue;
            }
            [$model, $fired] = $sites[$call['dst_key']];
            foreach ($fired as $event) {
                self::add($edges, new DerivedEdge(SymbolId::fromStored($call['src_key'], $call['src_display']), self::node($model, $event), EventDerivation::DISPATCH, Strength::Inferred, $call['dst_display'], '*', $call['path'], $call['line']));
            }
        }
        ksort($edges, \SORT_STRING);

        return new DerivedFacts(array_values($edges), [], [], $issues);
    }

    /** `event:eloquent.created: App\Models\User`, the name Laravel dispatches the event with */
    public static function node(string $model, string $event): SymbolId
    {
        return SymbolId::event('eloquent.' . $event . ': ' . $model);
    }

    /**
     * The models each subject stands for: itself, or for a trait (`static::deleting(…)` in
     * `bootHasLikes()`) the classes that use it and their subclasses, since Laravel boots a model's
     * traits with the model as `static`.
     *
     * @param list<string> $subjects
     *
     * @return array<string, list<string>> subject → models
     */
    private static function models(SnapshotView $view, ClassChain $chain, array $subjects): array
    {
        $keys = [];
        foreach ($subjects as $subject) {
            $keys[SymbolId::classLike($subject)->key] = $subject;
        }
        $users = [];
        foreach ([] === $keys ? [] : $view->edgesTo(['uses_trait'], array_keys($keys)) as $edge) {
            $users[$keys[$edge['dst_key']]][$edge['src_key']] = $edge['src_display'];
        }
        $models = [];
        foreach ($keys as $subject) {
            $models[$subject] = isset($users[$subject]) ? array_values(array_unique([...array_values($users[$subject]), ...array_values($chain->subclassesOf($users[$subject]))])) : [$subject];
        }

        return $models;
    }

    /**
     * The observer methods named after a model event, declared by the observer or inherited (the
     * observer's own method either way, as ClassChain::handler does).
     *
     * @param list<array{string, string, string, int}> $observers
     *
     * @return list<array{string, string, SymbolId, string, int}> [model, event, method, path, line]
     */
    private static function observerMethods(SnapshotView $view, ClassChain $chain, array $observers): array
    {
        $candidates = [];
        foreach ($observers as [, $observer]) {
            foreach ($chain->ancestry($observer) as $link) {
                foreach (ModelEventCollector::EVENTS as $event) {
                    $candidates[] = SymbolId::method($link, $event)->key;
                }
            }
        }
        $declared = [] === $candidates ? [] : $view->declared($candidates);
        $methods = [];
        foreach ($observers as [$model, $observer, $path, $line]) {
            foreach (ModelEventCollector::EVENTS as $event) {
                foreach ($chain->ancestry($observer) as $link) {
                    if (isset($declared[SymbolId::method($link, $event)->key])) {
                        $methods[] = [$model, $event, SymbolId::method($observer, $event), $path, $line];
                        break;
                    }
                }
            }
        }

        return $methods;
    }

    /**
     * @param array<string, DerivedEdge> $edges
     */
    private static function add(array &$edges, DerivedEdge $edge): void
    {
        $edges[$edge->kind . "\0" . $edge->source->key . "\0" . $edge->target->key] ??= $edge;
    }
}
