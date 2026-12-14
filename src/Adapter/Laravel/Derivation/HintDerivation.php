<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\SnapshotView;
use QaImpact\Php\SymbolId;

/**
 * Hints for testers (v0.2 stage L5.6): code Laravel runs in ways the trace cannot follow. Each is an
 * issue whose subject is the method (or closure); when the trace visits it, the report lists it
 * under "May also reach" with what runs it. LaravelDescriptor declares the codes as hints.
 *
 * - `policy_ability`: a public method of a policy, registered (`$policies`, `Gate::policy()`,
 *   `#[UsePolicy]`) or discovered (`App\Policies\PostPolicy` for `App\Models\Post`); Laravel calls
 *   it for `can('update', $post)`, `authorize()`, `@can` and the `can:` middleware;
 * - `gate_ability`: what `Gate::define()` names;
 * - `eloquent_accessor` and `eloquent_relation`: a model's accessors, mutators and relations (its
 *   traits' included), which run when code reads `$post->title` or `$post->comments`;
 * - `eloquent_property`: what a model declares for Eloquent to read rather than code (`$with`,
 *   `$casts` or `casts()`, `$appends`, `$fillable`, `$table` …), which applies to every query, save
 *   or serialisation of the model;
 * - `config_file`: a file in the app's configuration directory when it is not config/ (an
 *   `Application::configPath()` override, `useConfigPath()`), which `config('mail.…')` reads;
 * - `config_callable`: a method a configuration file names as a callable (`[Thread::class,
 *   'getFeedItems']` in config/feed.php), which what reads the setting runs, a package often;
 * - `service_provider`: a provider's `register()` and `boot()`, which run on every request and command;
 * - `unrouted_controller_method`: a public method of a controller that no route the analysis read
 *   targets and no code calls: dead, or reached through a route it could not read.
 *
 * Code under tests/ and vendor/ gets no hint.
 */
final class HintDerivation
{
    public const array CODES = ['policy_ability', 'gate_ability', 'eloquent_accessor', 'eloquent_relation', 'eloquent_property', 'config_file', 'config_callable', 'service_provider', 'unrouted_controller_method'];

    /** The properties of a model Eloquent reads, and when: "every query of Post". */
    private const array PROPERTIES = [
        'with' => 'every query of %s eager-loads these relations',
        'withCount' => 'every query of %s counts these relations',
        'table' => 'every query of %s',
        'connection' => 'every query of %s',
        'primaryKey' => 'every query and route binding of %s',
        'keyType' => 'every query and route binding of %s',
        'incrementing' => 'every insert of %s',
        'timestamps' => 'every save of %s',
        'touches' => 'every save of %s touches these relations',
        'casts' => 'reading and writing the attributes of %s',
        'dates' => 'reading and writing the attributes of %s',
        'dateFormat' => 'reading and writing the attributes of %s',
        'attributes' => 'the default attributes of a new %s',
        'fillable' => 'mass assignment of %s (create(), fill(), update())',
        'guarded' => 'mass assignment of %s (create(), fill(), update())',
        'appends' => 'the array and JSON form of %s (toArray(), API responses)',
        'hidden' => 'the array and JSON form of %s (toArray(), API responses)',
        'visible' => 'the array and JSON form of %s (toArray(), API responses)',
        'perPage' => '%s::paginate()',
    ];

    private const string PROVIDER = 'illuminate\support\serviceprovider';
    private const array CONTROLLERS = ['illuminate\routing\controller' => true, 'app\http\controllers\controller' => true];

    public static function derive(SnapshotView $view, ClassChain $chain, RouteTable $routes): DerivedFacts
    {
        $models = $chain->subclassesOf(ClassChain::MODELS);

        return new DerivedFacts([], [], [], [
            ...self::policies($view, $models),
            ...self::gates($view),
            ...self::members($view, $chain),
            ...self::properties($view, $models),
            ...self::configFiles($view),
            ...self::configCallables($view),
            ...self::providers($view, $chain),
            ...self::controllers($view, $chain, $routes),
        ]);
    }

    /**
     * @param array<string, string> $models key → display
     *
     * @return list<Issue>
     */
    private static function policies(SnapshotView $view, array $models): array
    {
        /** @var array<string, array<string, string>> $policies policy key → [model display → policy display] */
        $policies = [];
        foreach ($view->configFacts([LaravelFacts::POLICY]) as ['path' => $path, 'fact' => $fact]) {
            if (self::counts($path)) {
                $policies[SymbolId::classLike($fact->value)->key][$fact->subject] = $fact->value;
            }
        }
        // Discovery, as Gate::guessPolicyName(): the first of the candidates that exists.
        $candidates = [];
        foreach ($models as $model) {
            $candidates[$model] = self::guesses($model);
        }
        $declared = [] === $candidates ? [] : $view->declared(array_map(static fn(string $c): string => SymbolId::classLike($c)->key, array_merge(...array_values($candidates))));
        foreach ($candidates as $model => $guesses) {
            foreach ($guesses as $guess) {
                if (isset($declared[SymbolId::classLike($guess)->key])) {
                    $policies[SymbolId::classLike($guess)->key][$model] ??= $guess;
                    break;
                }
            }
        }
        $issues = [];
        foreach ($policies as $key => $forModels) {
            foreach (self::publicMethods($view, $key) as $method) {
                foreach (array_keys($forModels) as $model) {
                    $ability = 'before' === $method['name'] ? 'any ability' : "'" . $method['name'] . "'";
                    $issues[] = new Issue('policy_ability', $method['key'], \sprintf('can(%s, %s)', $ability, $model), $method['path'], $method['line']);
                }
            }
        }

        return $issues;
    }

    /**
     * `App\Models\Post` → `App\Models\Policies\PostPolicy`, `App\Policies\PostPolicy`,
     * `App\Models\Policies\PostPolicy` … most specific first.
     *
     * @return list<string>
     */
    private static function guesses(string $model): array
    {
        $segments = explode('\\', $model);
        $base = array_pop($segments);
        $namespace = implode('\\', $segments);
        $guesses = [];
        for ($i = 1; $i <= \count($segments); ++$i) {
            $guesses[] = implode('\\', \array_slice($segments, 0, $i)) . '\Policies\\' . $base . 'Policy';
        }
        if (str_contains($namespace . '\\', '\Models\\')) {
            $guesses[] = str_replace('\Models', '\Policies', $namespace) . '\\' . $base . 'Policy';
            $guesses[] = str_replace('\Models', '\Models\Policies', $namespace) . '\\' . $base . 'Policy';
        }

        return array_values(array_unique(array_reverse($guesses)));
    }

    /**
     * @return list<Issue>
     */
    private static function gates(SnapshotView $view): array
    {
        $issues = [];
        foreach ($view->configFacts([LaravelFacts::GATE]) as ['path' => $path, 'fact' => $fact]) {
            if (self::counts($path)) {
                $issues[] = new Issue('gate_ability', SymbolId::fromDisplay($fact->value)->key, \sprintf("can('%s')", $fact->subject), $path, $fact->line);
            }
        }

        return $issues;
    }

    /**
     * Accessors, mutators and relations of models, and of the traits models use.
     *
     * @return list<Issue>
     */
    private static function members(SnapshotView $view, ClassChain $chain): array
    {
        $facts = array_values(array_filter($view->configFacts([LaravelFacts::MODEL_MEMBER]), static fn(array $f): bool => self::counts($f['path'])));
        $traits = [];
        foreach ([] === $facts ? [] : $view->edgesTo(['uses_trait'], array_map(static fn(array $f): string => SymbolId::classLike($f['fact']->subject)->key, $facts)) as $edge) {
            if ($chain->isModel($edge['src_key'])) {
                $traits[$edge['dst_key']] = true;
            }
        }
        $issues = [];
        foreach ($facts as ['path' => $path, 'fact' => $fact]) {
            $key = SymbolId::classLike($fact->subject)->key;
            $trait = isset($traits[$key]);
            if (!$trait && !$chain->isModel($key)) {
                continue;
            }
            $variable = '$' . ($trait ? 'model' : lcfirst(substr($fact->subject, (int) strrpos('\\' . $fact->subject, '\\'))));
            $issues[] = match ($fact->value) {
                'relation' => new Issue('eloquent_relation', SymbolId::method($fact->subject, $fact->name)->key, \sprintf("%s->%s, with('%s')", $variable, $fact->string('attribute'), $fact->string('attribute')), $path, $fact->line),
                'mutator' => new Issue('eloquent_accessor', SymbolId::method($fact->subject, $fact->name)->key, \sprintf('%s->%s = …', $variable, $fact->string('attribute')), $path, $fact->line),
                default => new Issue('eloquent_accessor', SymbolId::method($fact->subject, $fact->name)->key, \sprintf('%s->%s', $variable, $fact->string('attribute')), $path, $fact->line),
            };
        }

        return $issues;
    }

    /**
     * The properties of models Eloquent reads, and `casts()`, which Laravel 11+ reads as `$casts`.
     *
     * @param array<string, string> $models key → display
     *
     * @return list<Issue>
     */
    private static function properties(SnapshotView $view, array $models): array
    {
        $issues = [];
        foreach ($models as $key => $model) {
            $base = substr($model, (int) strrpos('\\' . $model, '\\'));
            foreach ($view->symbolsWithPrefix($key . '::', ['property', 'method']) as $symbol) {
                $name = substr($symbol['display'], (int) strrpos($symbol['display'], '::') + 2);
                $name = 'property' === $symbol['kind'] ? ltrim($name, '$') : ('casts()' === $name ? 'casts' : null);
                if (null !== $name && isset(self::PROPERTIES[$name]) && self::counts($symbol['path'])) {
                    $issues[] = new Issue('eloquent_property', $symbol['key'], \sprintf(self::PROPERTIES[$name], $base), $symbol['path'], $symbol['line']);
                }
            }
        }

        return $issues;
    }

    /**
     * The files of a configuration directory other than config/ (LaravelFacts::CONFIG_PATH).
     *
     * @return list<Issue>
     */
    private static function configFiles(SnapshotView $view): array
    {
        $issues = [];
        foreach ($view->configFacts([LaravelFacts::CONFIG_PATH]) as ['path' => $path, 'fact' => $fact]) {
            $directory = trim($fact->value, '/');
            if ('' === $directory || 'config' === $directory || !self::counts($path)) {
                continue;
            }
            foreach ($view->symbolsWithPrefix(SymbolId::file($directory . '/')->key, ['file']) as $symbol) {
                $name = substr($symbol['display'], \strlen($directory) + 1, -4);
                if (str_ends_with($symbol['display'], '.php')) {
                    $issues[] = new Issue('config_file', $symbol['key'], \sprintf("config('%s.…'): test the features that use it, and the services it sets up", str_replace('/', '.', $name)), $symbol['path'], 1);
                }
            }
        }

        return $issues;
    }

    /**
     * The methods the files of the configuration directories (config/, and LaravelFacts::CONFIG_PATH's)
     * name as callables.
     *
     * @return list<Issue>
     */
    private static function configCallables(SnapshotView $view): array
    {
        $directories = ['config' => true];
        foreach ($view->configFacts([LaravelFacts::CONFIG_PATH]) as ['path' => $path, 'fact' => $fact]) {
            if (self::counts($path) && '' !== trim($fact->value, '/')) {
                $directories[trim($fact->value, '/')] = true;
            }
        }
        $issues = [];
        foreach ($view->configFacts([LaravelFacts::CONFIG_CALLABLE]) as ['path' => $path, 'fact' => $fact]) {
            $directory = \dirname($path);
            while (!isset($directories[$directory]) && '.' !== $directory) {
                $directory = \dirname($directory);
            }
            if ('.' === $directory) {
                continue;
            }
            $setting = str_replace('/', '.', substr($path, \strlen($directory) + 1, -4)) . ('' === $fact->value ? '' : '.' . $fact->value);
            $issues[] = new Issue('config_callable', SymbolId::method($fact->subject, $fact->name)->key, \sprintf("config('%s') names it: what reads the setting runs it (often a package)", $setting), $path, $fact->line);
        }

        return $issues;
    }

    /**
     * @return list<Issue>
     */
    private static function providers(SnapshotView $view, ClassChain $chain): array
    {
        $issues = [];
        foreach (array_keys($chain->subclassesOf([self::PROVIDER => true])) as $key) {
            foreach (self::publicMethods($view, $key) as $method) {
                if (\in_array($method['name'], ['register', 'boot'], true)) {
                    $issues[] = new Issue('service_provider', $method['key'], $method['name'] . '() runs on every request and command', $method['path'], $method['line']);
                }
            }
        }

        return $issues;
    }

    /**
     * @return list<Issue>
     */
    private static function controllers(SnapshotView $view, ClassChain $chain, RouteTable $routes): array
    {
        $routed = [];
        $classes = $chain->subclassesOf(self::CONTROLLERS);
        foreach ($routes->routes as $route) {
            if (null !== $route->action->class && null !== $route->action->method) {
                $classes[strtolower($route->action->class)] ??= $route->action->class;
                foreach ($chain->ancestry($route->action->class) as $class) {
                    $routed[SymbolId::method($class, $route->action->method)->key] = true;
                }
            }
        }
        /** @var array<string, array{key: string, name: string, path: string, line: int}> $unrouted */
        $unrouted = [];
        /** @var array<string, string> $calledAs a subclass's key for the method → the method's key */
        $calledAs = [];
        foreach ($classes as $key => $class) {
            foreach (self::publicMethods($view, $key) as $method) {
                if (!isset($routed[$method['key']]) && ('__invoke' === $method['name'] || !str_starts_with($method['name'], '__'))) {
                    $unrouted[$method['key']] = $method;
                    foreach ([$class, ...array_values($chain->subclassesOf([$key => true]))] as $owner) {
                        $calledAs[SymbolId::method($owner, $method['name'])->key] = $method['key'];
                    }
                }
            }
        }
        foreach ([] === $calledAs ? [] : $view->edgesTo(['call', 'static_call'], array_keys($calledAs)) as $call) {
            unset($unrouted[$calledAs[$call['dst_key']]]);
        }
        $issues = [];
        foreach ($unrouted as $method) {
            $issues[] = new Issue('unrouted_controller_method', $method['key'], 'no route reaches it', $method['path'], $method['line']);
        }

        return $issues;
    }

    /**
     * The public, non-static methods a class declares.
     *
     * @return list<array{key: string, name: string, path: string, line: int}>
     */
    private static function publicMethods(SnapshotView $view, string $classKey): array
    {
        $methods = [];
        foreach ($view->symbolsWithPrefix($classKey . '::', ['method']) as $symbol) {
            $flags = explode(' ', $symbol['flags']);
            if (\in_array('public', $flags, true) && !\in_array('static', $flags, true) && self::counts($symbol['path'])) {
                $methods[] = ['key' => $symbol['key'], 'name' => substr($symbol['display'], (int) strrpos($symbol['display'], '::') + 2, -2), 'path' => $symbol['path'], 'line' => $symbol['line']];
            }
        }

        return $methods;
    }

    private static function counts(string $path): bool
    {
        return !str_starts_with($path, 'tests/') && !str_starts_with($path, 'vendor/');
    }
}
