<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Extractor;

use PhpParser\NodeTraverser;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\Extraction\FileExtractor;
use QaImpact\Index\Extraction\FileFacts;
use QaImpact\Php\Ast\PhpAst;
use QaImpact\Php\Ast\ScopeTracker;

/**
 * What Laravel declares in PHP, read statically from the syntax tree the PHP extractor shares
 * (PhpAst): routes and their groups (RouteCollector), middleware (MiddlewareCollector), the
 * class-typed parameters of controller methods (ParameterCollector), Artisan commands
 * (CommandCollector), scheduled tasks (ScheduleCollector), container bindings
 * (BindingCollector), facades (FacadeCollector), dispatched jobs (DispatchCollector), events
 * (EventCollector), model events (ModelEventCollector), policies and gates (AuthCollector),
 * model accessors and relations (ModelMemberCollector), views (ViewCollector), Filament panels
 * (FilamentCollector), a configuration directory other than config/ (ConfigPathCollector) and the
 * methods a returned array names as callables (ConfigCallableCollector).
 * Facts are in LaravelFacts. A file PHP cannot parse yields nothing: its errors are the PHP extractor's.
 */
final class LaravelPhpExtractor implements FileExtractor
{
    /** Files that mention none of these declare nothing this extractor reads, and are not parsed again. */
    private const array MARKERS = ['route', 'middleware', 'authorize', 'controller', 'command', 'signature', 'schedule', 'bind', 'singleton', 'scoped', '->give', 'getFacadeAccessor', 'dispatch', 'Queue::', 'event', 'listen', 'handle', 'broadcast', 'observe', 'dispatchesEvents', 'Gate', 'polic', 'Attribute', 'view', 'markdown', '->text', 'Content', 'Blade::', 'Livewire::', 'inertia', 'Panel', 'getRelations', 'getWidgets', 'configPath', 'casts', ...ModelEventCollector::EVENTS, ...ModelMemberCollector::RELATIONS];

    public function id(): string
    {
        return 'laravel-php@1';
    }

    public function supports(string $path): bool
    {
        return str_ends_with(strtolower($path), '.php') && !str_ends_with(strtolower($path), '.blade.php');
    }

    public function extract(string $content, string $commit, string $path): FileFacts
    {
        if (!self::mentionsAny($content)) {
            return new FileFacts();
        }
        $ast = PhpAst::parse($content, $path);
        if (!$ast->ok()) {
            return new FileFacts();
        }
        $scope = new ScopeTracker($path);
        $routes = new RouteCollector($path, $scope);
        $middleware = new MiddlewareCollector();
        $parameters = new ParameterCollector();
        $commands = new CommandCollector();
        $schedule = new ScheduleCollector();
        $bindings = new BindingCollector();
        $facades = new FacadeCollector();
        $dispatches = new DispatchCollector($scope);
        $events = new EventCollector($path, $scope);
        $models = new ModelEventCollector($scope);
        $auth = new AuthCollector();
        $members = new ModelMemberCollector($scope);
        $casts = new CastCollector($scope);
        $views = new ViewCollector($path, $scope);
        $filament = new FilamentCollector($path, $scope);
        $configPath = new ConfigPathCollector($path);
        (new NodeTraverser($scope, $routes, $middleware, $parameters, $commands, $schedule, $bindings, $facades, $dispatches, $events, $models, $auth, $members, $casts, $views, $filament, $configPath))->traverse($ast->stmts);

        $facts = [...$routes->facts(), ...$middleware->facts, ...$parameters->facts, ...$commands->facts, ...$schedule->facts, ...$bindings->facts, ...$facades->facts, ...$dispatches->facts, ...$events->facts, ...$models->facts, ...$auth->facts, ...$members->facts, ...$casts->facts, ...$views->facts, ...$filament->facts, ...$configPath->facts, ...ConfigCallableCollector::facts($ast->stmts)];
        usort($facts, static fn(ConfigFact $a, ConfigFact $b): int => $a->line <=> $b->line);

        return new FileFacts(config: $facts);
    }

    private static function mentionsAny(string $content): bool
    {
        // A file that returns an array may be configuration that names callables (ConfigCallableCollector).
        if (1 === preg_match('/^return\s*\[/m', $content)) {
            return true;
        }
        foreach (self::MARKERS as $marker) {
            if (false !== stripos($content, $marker)) {
                return true;
            }
        }

        return false;
    }
}
