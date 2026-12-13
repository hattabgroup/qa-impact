<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\SnapshotView;
use QaImpact\Php\SymbolId;

/**
 * The Livewire components of a snapshot (v0.2 stage L6.2), by the name templates and routes use:
 *
 * - class components: the classes extending `Livewire\Component` (not abstract, not under tests/
 *   or vendor/), named by `Livewire::component()` or from the class under `App\Livewire` (or
 *   Livewire 2's `App\Http\Livewire`): `App\Livewire\Posts\CreatePost` is `posts.create-post`;
 * - single-file components (Livewire 4): a template whose PHP block declares the component
 *   (BladeExtractor's `livewire_sfc` fact), named from where it is: `resources/views/components/`
 *   and `resources/views/livewire/` give `counter` for `⚡counter.blade.php`, `pages/` and
 *   `layouts/` give `pages::…` and `layouts::…`;
 * - multi-file components: a directory `⚡counter/` there holding `counter.php` and
 *   `counter.blade.php`.
 *
 * @internal
 */
final class LivewireComponents
{
    public const string BASE = 'livewire\component';

    /** Where Livewire 4 looks for single- and multi-file components, and the namespace each gives. */
    private const array LOCATIONS = ['resources/views/components/' => '', 'resources/views/livewire/' => '', 'resources/views/pages/' => 'pages::', 'resources/views/layouts/' => 'layouts::'];

    /** Where class components are named from. */
    private const array CLASS_NAMESPACES = ['App\Livewire\\', 'App\Http\Livewire\\'];

    /**
     * Lower-case name → component. `file` is the PHP of a single- or multi-file component, `template` its Blade file.
     *
     * @var array<string, array{name: string, class: ?string, file: ?string, template: ?string, path: string, line: int}>
     */
    private array $components = [];

    /** @var array<string, string> class key → name */
    private array $classNames = [];

    public static function read(SnapshotView $view, ClassChain $chain): self
    {
        $components = new self();
        $aliases = [];
        foreach ($view->configFacts([LaravelFacts::LIVEWIRE_COMPONENT]) as ['path' => $path, 'fact' => $fact]) {
            if (!str_starts_with($path, 'tests/')) {
                $aliases[SymbolId::classLike($fact->value)->key] ??= $fact->subject;
            }
        }
        foreach ($chain->subclassesOf([self::BASE => true]) as $key => $display) {
            foreach ($view->symbolsWithPrefix($key, ['class']) as $symbol) {
                if ($symbol['key'] !== $key || str_starts_with($symbol['path'], 'tests/') || str_starts_with($symbol['path'], 'vendor/') || \in_array('abstract', explode(' ', $symbol['flags']), true)) {
                    continue;
                }
                $name = $aliases[$key] ?? self::className($symbol['display']);
                $components->classNames[$key] = $name;
                $components->components[strtolower($name)] ??= ['name' => $name, 'class' => $symbol['display'], 'file' => null, 'template' => null, 'path' => $symbol['path'], 'line' => $symbol['line']];
            }
        }
        foreach ($view->configFacts([LaravelFacts::BLADE]) as ['path' => $path, 'fact' => $fact]) {
            if ('livewire_sfc' === $fact->subject && null !== ($name = self::fileName($path))) {
                $components->components[strtolower($name)] ??= ['name' => $name, 'class' => null, 'file' => $path, 'template' => $path, 'path' => $path, 'line' => $fact->line];
            }
        }
        foreach ($view->paths() as $path) {
            // resources/views/components/⚡counter/counter.php next to counter.blade.php
            if (!str_ends_with($path, '.blade.php') && 1 === preg_match('#/(?:\x{26A1})?([^/]+)/\1\.php$#u', $path)) {
                $template = substr($path, 0, -\strlen('.php')) . '.blade.php';
                if ($view->hasPath($template) && null !== ($name = self::fileName($path))) {
                    $components->components[strtolower($name)] ??= ['name' => $name, 'class' => null, 'file' => $path, 'template' => $template, 'path' => $path, 'line' => 1];
                }
            }
        }
        ksort($components->components, \SORT_STRING);

        return $components;
    }

    /**
     * The component a template or route names (`counter`, `posts.create-post`, `pages::post.create`)
     * or a class component by its class; null when the index has none.
     *
     * @return array{name: string, class: ?string, file: ?string, template: ?string, path: string, line: int}|null
     */
    public function resolve(string $name): ?array
    {
        $name = trim($name);
        if (isset($this->classNames[SymbolId::classLike($name)->key]) && str_contains($name, '\\')) {
            $name = $this->classNames[SymbolId::classLike($name)->key];
        }

        return $this->components[strtolower($name)] ?? $this->components[strtolower($name) . '.index'] ?? null;
    }

    /**
     * @return list<array{name: string, class: ?string, file: ?string, template: ?string, path: string, line: int}>
     */
    public function all(): array
    {
        return array_values($this->components);
    }

    /**
     * What Livewire runs for the component: a class component's `__invoke()`, or the file of a single- or multi-file one.
     *
     * @param array{name: string, class: ?string, file: ?string, template: ?string, path: string, line: int} $component
     */
    public static function target(array $component): SymbolId
    {
        return null !== $component['class'] ? SymbolId::method($component['class'], '__invoke') : SymbolId::file((string) $component['file']);
    }

    /** `App\Livewire\Posts\CreatePost` → `posts.create-post`; a class elsewhere keeps its name. */
    private static function className(string $class): string
    {
        foreach (self::CLASS_NAMESPACES as $namespace) {
            if (0 === stripos($class, $namespace)) {
                $segments = explode('\\', substr($class, \strlen($namespace)));

                return implode('.', array_map(static fn(string $s): string => strtolower((string) preg_replace('/(.)(?=[A-Z])/u', '$1-', $s)), $segments));
            }
        }

        return $class;
    }

    /**
     * A single- or multi-file component's name from its path: `resources/views/components/⚡counter.blade.php`
     * → `counter`, `…/pages/post/⚡create.blade.php` → `pages::post.create`, `…/⚡counter/counter.php`
     * → `counter`, `…/post/index.blade.php` → `post`. Null outside Livewire's locations.
     */
    private static function fileName(string $path): ?string
    {
        foreach (self::LOCATIONS as $directory => $namespace) {
            if (str_starts_with($path, $directory)) {
                $relative = (string) preg_replace('/(\.blade)?\.php$/', '', substr($path, \strlen($directory)));
                $segments = explode('/', str_replace("\u{26A1}", '', $relative));
                $count = \count($segments);
                if ($count > 1 && ($segments[$count - 1] === $segments[$count - 2] || 'index' === $segments[$count - 1])) {
                    array_pop($segments);
                }

                return $namespace . implode('.', $segments);
            }
        }

        return null;
    }
}
