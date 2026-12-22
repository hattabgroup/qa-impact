<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Derivation;

use QaImpact\Adapter\Magento\Area;
use QaImpact\Adapter\Magento\Extractor\ConsoleCommandExtractor;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\SourceLocation;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Technical entry points of enabled modules:
 *
 *   ep:rest:<METHOD>:<url>            webapi.xml route → service interface method       proven
 *   ep:soap:<Interface>::<method>     the same services over SOAP                        inferred
 *   ep:http:<area>:<front>/<c>/<a>    routes.xml frontName + Controller class convention inferred
 *   ep:cron:<job>                     crontab.xml job → instance::method                 proven
 *   ep:consumer:<name>                queue_consumer.xml handler                         proven (inferred without a handler)
 *   ep:graphql:<Type>.<field>         schema.graphqls @resolver class → resolve()         inferred
 *   ep:cli:<name>                     di.xml CommandListInterface "commands" item → execute() inferred
 */
final class EntryPointDerivation
{
    private const array ROUTER_AREAS = ['standard' => 'frontend', 'admin' => 'adminhtml'];

    /** The types whose "commands" argument lists the commands of bin/magento. */
    private const array COMMAND_LISTS = ['magento\\framework\\console\\commandlistinterface', 'magento\\framework\\console\\commandlist'];

    /** @var list<EntryPoint> */
    public array $entryPoints = [];

    /** @var list<Issue> */
    public array $issues = [];

    public function __construct(
        private readonly SnapshotView $view,
        private readonly ModuleMap $modules,
        private readonly DiDerivation $di,
    ) {}

    public function derive(): void
    {
        $this->webapi();
        $this->cron();
        $this->consumers();
        $this->graphql();
        $this->controllers();
        $this->commands();
        usort($this->entryPoints, static fn(EntryPoint $a, EntryPoint $b): int => [$a->id, $a->target->key] <=> [$b->id, $b->target->key]);
    }

    private function webapi(): void
    {
        $soap = [];
        foreach ($this->lastBySubject('webapi_route', 'webapi.xml') as $d) {
            [$method, $url] = explode(' ', $d->fact->subject, 2) + [1 => ''];
            $target = self::callable($d->fact->value);
            if (null === $target) {
                continue;
            }
            $this->add("ep:rest:{$method}:{$url}", 'rest', 'webapi_rest', $target, Strength::Proven, null, $d);
            $soap[$target->key] ??= [$target, $d];
        }
        ksort($soap, \SORT_STRING);
        foreach ($soap as [$target, $d]) {
            $this->add('ep:soap:' . substr($target->display, 0, -2), 'soap', 'webapi_soap', $target, Strength::Inferred, 'SOAP exposes the webapi.xml service', $d);
        }
    }

    private function cron(): void
    {
        foreach ($this->lastBySubject('cron_job', 'crontab.xml') as $d) {
            $target = $this->resolvedCallable($d->fact->value, 'crontab');
            if (null !== $target) {
                $this->add('ep:cron:' . $d->fact->subject, 'cron', 'crontab', $target[0], Strength::Proven, $target[1], $d);
            }
        }
    }

    private function consumers(): void
    {
        foreach ($this->lastBySubject('consumer', 'queue_consumer.xml') as $d) {
            $target = $this->resolvedCallable($d->fact->value, 'global');
            if (null !== $target) {
                $this->add('ep:consumer:' . $d->fact->subject, 'consumer', 'global', $target[0], Strength::Proven, $target[1], $d);
                continue;
            }
            $instance = $d->fact->string('consumerInstance');
            if ('' !== $instance) {
                [$class, $virtual] = $this->di->resolveClass($instance, 'global');
                $this->add('ep:consumer:' . $d->fact->subject, 'consumer', 'global', SymbolId::method($class, 'process'), Strength::Inferred, 'consumerInstance' . (null === $virtual ? '' : ' (' . $virtual . ')'), $d);
            }
            $this->issues[] = new Issue('consumer_handler_unresolved', $d->fact->subject, \sprintf('Consumer %s has no handler attribute; handlers declared in communication.xml are not resolved.', $d->fact->subject), $d->path, $d->fact->line);
        }
    }

    private function graphql(): void
    {
        foreach ($this->lastBySubject('graphql_resolver', 'schema.graphqls') as $d) {
            [$class, $virtual] = $this->di->resolveClass($d->fact->value, 'graphql');
            $this->add('ep:graphql:' . $d->fact->subject, 'graphql', 'graphql', SymbolId::method($class, 'resolve'), Strength::Inferred, '@resolver directive' . (null === $virtual ? '' : ' (' . $virtual . ')'), $d);
        }
    }

    /**
     * routes.xml gives a frontName and the modules serving it; each concrete class under the module's
     * Controller (or Controller\Adminhtml) directory answers <frontName>/<controller>/<action>.
     */
    private function controllers(): void
    {
        $routes = [];
        foreach (Declaration::inMergeOrder($this->view->configFacts(['route']), $this->modules, 'routes.xml') as $d) {
            $area = self::ROUTER_AREAS[$d->fact->subject] ?? null;
            if (null === $area || '' === $d->fact->name) {
                continue;
            }
            $key = $area . "\0" . $d->fact->name;
            $route = $routes[$key] ?? ['area' => $area, 'id' => $d->fact->name, 'frontName' => '', 'modules' => [], 'decl' => $d];
            if ('' !== $d->fact->value) {
                $route['frontName'] = $d->fact->value;
                $route['decl'] = $d;
            }
            foreach (\is_array($d->fact->data['modules'] ?? null) ? $d->fact->data['modules'] : [] as $module) {
                if (\is_array($module) && \is_string($module['name'] ?? null) && !\in_array($module['name'], $route['modules'], true)) {
                    $route['modules'][] = $module['name'];
                }
            }
            $routes[$key] = $route;
        }
        ksort($routes, \SORT_STRING);

        foreach ($routes as $route) {
            if ('' === $route['frontName']) {
                continue;
            }
            $d = $route['decl'];
            foreach ($route['modules'] as $module) {
                if (!$this->modules->isEnabled($module)) {
                    continue;
                }
                $namespace = strtolower(ModuleMap::namespaceOf($module)) . '\controller\\';
                $prefix = 'adminhtml' === $route['area'] ? $namespace . 'adminhtml\\' : $namespace;
                foreach ($this->view->symbolsWithPrefix($prefix, ['class']) as $class) {
                    if (\in_array('abstract', explode(' ', $class['flags']), true)
                        || ('frontend' === $route['area'] && str_starts_with($class['key'], $namespace . 'adminhtml\\'))) {
                        continue;
                    }
                    $segments = explode('\\', substr($class['key'], \strlen($prefix)));
                    if (\count($segments) < 2) {
                        continue;
                    }
                    $action = array_pop($segments);
                    $url = $route['frontName'] . '/' . implode('_', $segments) . '/' . $action;
                    $this->entryPoints[] = new EntryPoint(
                        'ep:http:' . $route['area'] . ':' . $url,
                        'http',
                        $route['area'],
                        SymbolId::method($class['display'], 'execute'),
                        Strength::Inferred,
                        \sprintf('route %s (%s:%d) + controller naming convention', $route['id'], $d->path, $d->fact->line),
                        $module,
                        new SourceLocation($this->view->commit, $class['path'], $class['line']),
                    );
                }
            }
        }
    }

    /**
     * bin/magento commands: the items of the "commands" argument of CommandListInterface in a global
     * di.xml, named by the class (ConsoleCommandExtractor), or by the item when the class does not
     * say. Each runs its execute() (Symfony's Command::run() calls it).
     */
    private function commands(): void
    {
        $names = [];
        foreach ($this->view->configFacts([ConsoleCommandExtractor::FACT]) as ['fact' => $fact]) {
            $names[strtolower($fact->subject)] ??= $fact->value;
        }
        $items = [];
        foreach (Declaration::inMergeOrder($this->view->configFacts(['argument']), $this->modules, 'di.xml') as $d) {
            if (Area::GLOBAL !== $d->fact->area || !\in_array(strtolower(ltrim($d->fact->subject, '\\')), self::COMMAND_LISTS, true) || !str_starts_with($d->fact->name, 'commands/')) {
                continue;
            }
            $items[substr($d->fact->name, \strlen('commands/'))] = $d; // a later module replaces an item of the same name
        }
        ksort($items, \SORT_STRING);
        foreach ($items as $item => $d) {
            [$class, $virtual] = $this->di->resolveClass($d->fact->value, Area::GLOBAL);
            $name = $names[strtolower(ltrim($class, '\\'))] ?? null;
            $via = \sprintf('bin/magento command list item "%s"', $item) . (null === $virtual ? '' : ' (' . $virtual . ')') . (null === $name ? '; the class names no command, so the item name stands in' : '');
            $this->add('ep:cli:' . ($name ?? $item), 'cli', Area::GLOBAL, SymbolId::method($class, 'execute'), Strength::Inferred, $via, $d);
        }
    }

    /**
     * Declarations of one type from enabled modules, the last one per subject winning.
     *
     * @return list<Declaration> ordered by subject
     */
    private function lastBySubject(string $type, string $fileName): array
    {
        $last = [];
        foreach (Declaration::inMergeOrder($this->view->configFacts([$type]), $this->modules, $fileName, false) as $d) {
            $last[$d->fact->subject] = $d;
        }
        ksort($last, \SORT_STRING);

        return array_values($last);
    }

    private function add(string $id, string $kind, string $area, SymbolId $target, Strength $strength, ?string $via, Declaration $d): void
    {
        $this->entryPoints[] = new EntryPoint($id, $kind, $area, $target, $strength, $via, $d->module, new SourceLocation($this->view->commit, $d->path, $d->fact->line));
    }

    /** "Class::method" → method symbol */
    private static function callable(string $value): ?SymbolId
    {
        $parts = explode('::', $value, 2);

        return 2 === \count($parts) && '' !== $parts[0] && '' !== $parts[1] ? SymbolId::method($parts[0], $parts[1]) : null;
    }

    /**
     * @return array{SymbolId, ?string}|null
     */
    private function resolvedCallable(string $value, string $area): ?array
    {
        $parts = explode('::', $value, 2);
        if (2 !== \count($parts) || '' === $parts[0] || '' === $parts[1]) {
            return null;
        }
        [$class, $virtual] = $this->di->resolveClass($parts[0], $area);

        return [SymbolId::method($class, $parts[1]), $virtual];
    }
}
