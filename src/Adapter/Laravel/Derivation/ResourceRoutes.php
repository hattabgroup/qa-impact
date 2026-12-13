<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\Extractor\RouteContext;

/**
 * The routes of a resource registration, as Laravel's ResourceRegistrar adds them: `resource`,
 * `apiResource`, `singleton` and `apiSingleton`, nested (`photos.comments`) or prefixed
 * (`admin/photos`), with `only`, `except`, `names`, `parameters`, `shallow`, `creatable` and
 * `destroyable`.
 */
final class ResourceRoutes
{
    private const array ORDER = [
        'resource' => ['index', 'create', 'store', 'show', 'edit', 'update', 'destroy'],
        'apiResource' => ['index', 'store', 'show', 'update', 'destroy'],
        'singleton' => ['create', 'store', 'show', 'edit', 'update', 'destroy'],
        'apiSingleton' => ['store', 'show', 'update', 'destroy'],
    ];

    private const array MEMBER = ['show', 'edit', 'update', 'destroy'];

    /**
     * @param array<mixed> $options the fact's options
     *
     * @return array{list<array{action: string, methods: list<string>, uri: string, name: string}>, bool} the routes, and whether only/except could not be read
     */
    public static function expand(string $kind, string $resource, array $options): array
    {
        [$actions, $dynamic] = self::actions($kind, $options);
        $prefix = '';
        if (str_contains($resource, '/')) {
            $prefix = substr($resource, 0, (int) strrpos($resource, '/'));
            $resource = substr($resource, (int) strrpos($resource, '/') + 1);
        }
        $parameters = $options['parameters'] ?? null;
        $segments = explode('.', $resource);
        $last = $segments[\count($segments) - 1];
        $singleton = str_ends_with(strtolower($kind), 'singleton');
        $parents = implode('/', array_map(static fn(string $s): string => $s . '/{' . self::wildcard($s, $parameters) . '}', \array_slice($segments, 0, -1)));
        $collection = trim($parents . '/' . $last, '/');
        $member = $singleton ? $collection : $collection . '/{' . self::wildcard($last, $parameters) . '}';
        $shallow = !$singleton && true === ($options['shallow'] ?? false) && \count($segments) > 1;
        $names = $options['names'] ?? null;

        $routes = [];
        foreach ($actions as $action) {
            $isMember = \in_array($action, self::MEMBER, true);
            $base = $shallow && $isMember ? $last . '/{' . self::wildcard($last, $parameters) . '}' : $member;
            [$methods, $uri] = match ($action) {
                'index' => [['GET', 'HEAD'], $collection],
                'create' => [['GET', 'HEAD'], $collection . '/create'],
                'store' => [['POST'], $collection],
                'show' => [['GET', 'HEAD'], $base],
                'edit' => [['GET', 'HEAD'], $base . '/edit'],
                'update' => [['PUT', 'PATCH'], $base],
                default => [['DELETE'], $base],
            };
            $name = \is_array($names) && \is_string($names[$action] ?? null)
                ? $names[$action]
                : (\is_string($names) ? $names : ($shallow && $isMember ? $last : $resource)) . '.' . $action;
            $routes[] = ['action' => $action, 'methods' => $methods, 'uri' => RouteContext::joinUri($prefix, $uri), 'name' => $name];
        }

        return [$routes, $dynamic];
    }

    /**
     * @param array<mixed> $options
     *
     * @return array{list<string>, bool}
     */
    private static function actions(string $kind, array $options): array
    {
        $order = self::ORDER[$kind] ?? self::ORDER['resource'];
        if ('singleton' === $kind || 'apiSingleton' === $kind) {
            $default = 'singleton' === $kind ? ['show', 'edit', 'update'] : ['show', 'update'];
            if (true === ($options['creatable'] ?? false)) {
                $default = [...$default, 'singleton' === $kind ? 'create' : 'store', 'store', 'destroy'];
            }
            if (true === ($options['destroyable'] ?? false)) {
                $default[] = 'destroy';
            }
            $order = array_values(array_intersect($order, $default));
        }
        $dynamic = false;
        foreach (['only' => true, 'except' => false] as $option => $keep) {
            $list = $options[$option] ?? null;
            if (!\is_array($list)) {
                continue;
            }
            if (\in_array('?', $list, true)) {
                $dynamic = true;
                continue;
            }
            $order = array_values($keep ? array_intersect($order, $list) : array_diff($order, $list));
        }

        return [$order, $dynamic];
    }

    /** `{photo}` for `photos`, or what `parameters` names it; `-` becomes `_`. */
    private static function wildcard(string $segment, mixed $parameters): string
    {
        $name = \is_array($parameters) && \is_string($parameters[$segment] ?? null) ? $parameters[$segment] : Inflector::singular($segment);

        return str_replace('-', '_', $name);
    }
}
