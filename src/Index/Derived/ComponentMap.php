<?php

declare(strict_types=1);

namespace QaImpact\Index\Derived;

/**
 * The components an adapter discovered and the directories they own. A file belongs to the
 * component whose root is its longest matching directory prefix.
 */
final class ComponentMap
{
    /** @var array<string, Component> root → component */
    private array $byRoot = [];

    /** @var array<string, Component> name → component */
    private array $byName = [];

    /**
     * @param list<Component> $components
     */
    public function __construct(public readonly array $components)
    {
        foreach ($components as $component) {
            if ('' !== $component->root) {
                $this->byRoot[$component->root] ??= $component;
            }
            $this->byName[$component->name] ??= $component;
        }
    }

    public function ownerOf(string $path): ?Component
    {
        for ($directory = \dirname($path); '.' !== $directory && '' !== $directory && '/' !== $directory; $directory = \dirname($directory)) {
            if (isset($this->byRoot[$directory])) {
                return $this->byRoot[$directory];
            }
        }

        return null;
    }

    /** The first component of that name, e.g. the one an entry point names. */
    public function named(string $name): ?Component
    {
        return $this->byName[$name] ?? null;
    }
}
