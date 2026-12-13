<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Local Eloquent scopes (v0.2 stage L5.5): `eloquent_scope` edges from `User::active()`, the method
 * code calls, to `User::scopeActive()`, the method that runs. A call on the model class
 * (`User::active()`) is in the index; one on a query builder (`User::where(…)->active()`) has no
 * known receiver type, and is listed among the possible callers of `active()`. A scope declared
 * with `#[Scope]` (Laravel 12) is called by its own name and needs no edge. Global scopes, which run
 * on every query of a model, are not linked.
 */
final class ScopeDerivation
{
    public const string KIND = 'eloquent_scope';
    private const string MODEL = 'illuminate\database\eloquent\model';

    public static function derive(SnapshotView $view, ClassChain $chain): DerivedFacts
    {
        $edges = [];
        foreach ($chain->subclassesOf([self::MODEL => true]) as $key => $model) {
            foreach ($view->symbolsWithPrefix($key . '::scope', ['method']) as $symbol) {
                $method = substr($symbol['display'], (int) strrpos($symbol['display'], '::') + 2, -2);
                if (1 !== preg_match('/^scope([A-Z_]\w*)$/', $method, $m) || $symbol['key'] !== SymbolId::method($model, $method)->key) {
                    continue;
                }
                $called = SymbolId::method($model, lcfirst($m[1]));
                $edges[$called->key] = new DerivedEdge($called, SymbolId::fromStored($symbol['key'], $symbol['display']), self::KIND, Strength::Proven, 'scope', '*', $symbol['path'], $symbol['line']);
            }
        }
        ksort($edges, \SORT_STRING);

        return new DerivedFacts(array_values($edges), [], [], []);
    }
}
