<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\SnapshotView;
use QaImpact\Php\SymbolId;

/**
 * Resolves view names and Blade component tags to the files and classes of a snapshot, as Laravel's
 * view finder and component compiler do (v0.2 stage L6.1).
 *
 * - `posts.show` (or `posts/show`) → `resources/views/posts/show.blade.php`, else `.php`;
 * - `blog::post` → the app's override `resources/views/vendor/blog/post.blade.php` when there is one,
 *   else the directories `loadViewsFrom()` or `View::addNamespace()` give `blog`;
 * - `<x-alert>` → a class registered with `Blade::component()`, else `App\View\Components\Alert`,
 *   else an anonymous component: `components/alert.blade.php`, `components/alert/index.blade.php`
 *   or `components/alert/alert.blade.php`, also under `Blade::anonymousComponentPath()`.
 *
 * @internal
 */
final class ViewFiles
{
    private const string VIEWS = 'resources/views';
    private const array EXTENSIONS = ['.blade.php', '.php'];

    /** @var array<string, true> */
    private array $paths = [];

    /** @var array<string, list<string>> namespace → directories */
    private array $namespaces = [];

    /** @var array<string, string> alias → class */
    private array $aliases = [];

    /** @var array<string, string> prefix → class namespace */
    private array $classNamespaces = [];

    /** @var list<array{string, string}> [prefix, directory] */
    private array $anonymousPaths = [];

    /** @var array<string, bool> class key → declared */
    private array $classes = [];

    private function __construct(private readonly SnapshotView $view) {}

    public static function read(SnapshotView $view): self
    {
        $files = new self($view);
        foreach ($view->paths() as $path) {
            if (str_ends_with($path, '.php')) {
                $files->paths[$path] = true;
            }
        }
        foreach ($view->configFacts([LaravelFacts::VIEW_NAMESPACE, LaravelFacts::BLADE_COMPONENT]) as ['path' => $path, 'fact' => $fact]) {
            if (str_starts_with($path, 'tests/') || '' === $fact->value) {
                continue;
            }
            if (LaravelFacts::VIEW_NAMESPACE === $fact->type) {
                $files->namespaces[strtolower($fact->subject)][] = rtrim($fact->value, '/');
            } else {
                match ($fact->name) {
                    'alias' => $files->aliases[strtolower($fact->subject)] ??= $fact->value,
                    'namespace' => $files->classNamespaces[strtolower($fact->subject)] ??= trim($fact->value, '\\'),
                    default => $files->anonymousPaths[] = [strtolower($fact->subject), rtrim($fact->value, '/')],
                };
            }
        }

        return $files;
    }

    /** The file a view name renders; null when the snapshot has none. */
    public function resolve(string $name): ?string
    {
        [$namespace, $relative] = str_contains($name, '::') ? explode('::', $name, 2) : [null, $name];
        $relative = str_replace('.', '/', trim((string) $relative, '/.'));
        foreach ($this->directories($namespace) as $directory) {
            foreach (self::EXTENSIONS as $extension) {
                if (isset($this->paths[$directory . '/' . $relative . $extension])) {
                    return $directory . '/' . $relative . $extension;
                }
            }
        }

        return null;
    }

    /**
     * The files of the views whose name starts with the prefix (`auth.form-` →
     * `resources/views/auth/form-ldap.blade.php` …), for a name computed from it.
     *
     * @return list<string>
     */
    public function withPrefix(string $prefix): array
    {
        [$namespace, $relative] = str_contains($prefix, '::') ? explode('::', $prefix, 2) : [null, $prefix];
        $relative = str_replace('.', '/', ltrim((string) $relative, '/'));
        $found = [];
        foreach ($this->directories($namespace) as $directory) {
            $start = $directory . '/' . $relative;
            foreach (array_keys($this->paths) as $path) {
                if (str_starts_with($path, $start)) {
                    // The first directory wins, as the app's override of a package view does.
                    $found[(string) preg_replace('/(\.blade)?\.php$/', '', substr($path, \strlen($directory) + 1))] ??= $path;
                }
            }
        }
        ksort($found, \SORT_STRING);

        return array_values($found);
    }

    /**
     * Whether the index holds every view of the name's namespace: no namespace, or one registered
     * with a directory that has indexed files. The app's overrides (`resources/views/vendor/blog`)
     * are not enough: the package supplies the views the app does not override, and its own
     * directory is not indexed without vendor/.
     */
    public function knowsNamespace(string $name): bool
    {
        if (!str_contains($name, '::')) {
            return true;
        }
        foreach ($this->namespaces[strtolower(explode('::', $name, 2)[0])] ?? [] as $directory) {
            foreach (array_keys($this->paths) as $path) {
                if (str_starts_with($path, $directory . '/')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * What a component tag (`alert`, `forms.input`, `blog::card`) renders.
     *
     * @return array{class: string}|array{file: string}|null
     */
    public function component(string $name): ?array
    {
        $lower = strtolower($name);
        if (isset($this->aliases[$lower])) {
            return ['class' => $this->aliases[$lower]];
        }
        if (str_contains($name, '::')) {
            [$prefix, $rest] = explode('::', $name, 2);
            if (isset($this->classNamespaces[strtolower($prefix)])) {
                $class = $this->classNamespaces[strtolower($prefix)] . '\\' . self::studly($rest);
                if ($this->declared($class)) {
                    return ['class' => $class];
                }
            }
            foreach ($this->anonymousPaths as [$pathPrefix, $directory]) {
                if (strtolower($prefix) === $pathPrefix && null !== ($file = $this->anonymous($directory, $rest))) {
                    return ['file' => $file];
                }
            }
            foreach ([$prefix . '::components.' . $rest, $prefix . '::' . $rest] as $view) {
                if (null !== ($file = $this->resolveComponentView($view))) {
                    return ['file' => $file];
                }
            }

            return null;
        }
        $class = 'App\View\Components\\' . self::studly($name);
        if ($this->declared($class)) {
            return ['class' => $class];
        }
        foreach ($this->anonymousPaths as [$pathPrefix, $directory]) {
            if ('' === $pathPrefix && null !== ($file = $this->anonymous($directory, $name))) {
                return ['file' => $file];
            }
        }
        $file = $this->resolveComponentView('components.' . $name);

        return null === $file ? null : ['file' => $file];
    }

    /** `components.alert`, else `components.alert.index`, else `components.alert.alert` */
    private function resolveComponentView(string $view): ?string
    {
        $last = substr($view, (int) strrpos(str_replace('::', '.', $view), '.') + 1);

        return $this->resolve($view) ?? $this->resolve($view . '.index') ?? $this->resolve($view . '.' . $last);
    }

    private function anonymous(string $directory, string $name): ?string
    {
        $relative = str_replace('.', '/', $name);
        $last = basename($relative);
        foreach ([$relative, $relative . '/index', $relative . '/' . $last] as $candidate) {
            if (isset($this->paths[$directory . '/' . $candidate . '.blade.php'])) {
                return $directory . '/' . $candidate . '.blade.php';
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function directories(?string $namespace): array
    {
        if (null === $namespace) {
            return [self::VIEWS];
        }
        $lower = strtolower($namespace);

        return [
            self::VIEWS . '/vendor/' . $namespace,
            // Markdown mail components (`mail::message`) render the published html/ views.
            ...('mail' === $lower ? [self::VIEWS . '/vendor/mail/html'] : []),
            ...$this->namespaces[$lower] ?? [],
        ];
    }

    private function declared(string $class): bool
    {
        $key = SymbolId::classLike($class)->key;

        return $this->classes[$key] ??= [] !== $this->view->declared([$key]);
    }

    /** `forms.user-profile` → `Forms\UserProfile` */
    private static function studly(string $name): string
    {
        return implode('\\', array_map(static fn(string $part): string => str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $part))), explode('.', $name)));
    }
}
