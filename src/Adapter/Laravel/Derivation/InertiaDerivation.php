<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Inertia (v0.2 stage L6.3): `inertia_page` edges from the PHP that renders a page
 * (`Inertia::render('Users/Show')`, `inertia('Users/Show')`) to the `file:` node of
 * `resources/js/Pages/Users/Show.vue` (or `pages/`, `.tsx`, `.jsx`, `.svelte`, `.ts`, `.js`), so a
 * changed page reaches its routes. `Route::inertia()` routes target the page (RouteEntryPoints).
 * The scripts a page imports reach it through `script_import` edges (ScriptDerivation).
 *
 * Each page also links to the root view Inertia renders it in, `resources/views/app.blade.php`
 * (the default `$rootView`), so a change there, or in the scripts it loads with `@vite`, reaches
 * every page.
 *
 * A computed name with a literal start (`'Reports/' . $type`) links every page under it,
 * inferred. Issues: `dynamic_view_name` (a hint) when a computed name matches no page, and
 * `inertia_page_not_found` for a literal name with no file.
 */
final class InertiaDerivation
{
    public const string KIND = 'inertia_page';

    /** Where Inertia's Vite resolver usually looks (`./Pages`, `./pages`) */
    private const array DIRECTORIES = ['resources/js/Pages', 'resources/js/pages', 'resources/ts/Pages', 'resources/ts/pages'];
    private const array EXTENSIONS = ['.vue', '.tsx', '.jsx', '.svelte', '.ts', '.js'];
    private const string ROOT_VIEW = 'resources/views/app.blade.php';

    /** @var array<string, true> */
    private array $paths = [];

    private function __construct() {}

    public static function pages(SnapshotView $view): self
    {
        $pages = new self();
        foreach ($view->paths() as $path) {
            foreach (self::DIRECTORIES as $directory) {
                if (str_starts_with($path, $directory . '/')) {
                    $pages->paths[$path] = true;
                }
            }
        }

        return $pages;
    }

    /** The file of a page (`Users/Show`, or `Users.Show`); null when the snapshot has none. */
    public function resolve(string $name): ?string
    {
        foreach (array_unique([trim($name, '/'), str_replace('.', '/', trim($name, '/'))]) as $relative) {
            foreach (self::DIRECTORIES as $directory) {
                foreach (self::EXTENSIONS as $extension) {
                    if (isset($this->paths[$directory . '/' . $relative . $extension])) {
                        return $directory . '/' . $relative . $extension;
                    }
                }
            }
        }

        return null;
    }

    /**
     * The pages whose name starts with the prefix (`Reports/` → every page under Reports/).
     *
     * @return list<string>
     */
    public function withPrefix(string $prefix): array
    {
        $found = [];
        foreach (array_keys($this->paths) as $path) {
            foreach (self::DIRECTORIES as $directory) {
                if (str_starts_with($path, $directory . '/' . ltrim($prefix, '/'))) {
                    $found[] = $path;
                }
            }
        }
        sort($found, \SORT_STRING);

        return $found;
    }

    public static function derive(SnapshotView $view, self $pages, RouteTable $routes): DerivedFacts
    {
        /** @var array<string, DerivedEdge> $edges */
        $edges = [];
        $issues = [];
        foreach ($view->configFacts([LaravelFacts::INERTIA]) as ['path' => $path, 'fact' => $fact]) {
            if (str_starts_with($path, 'tests/')) {
                continue;
            }
            $source = SymbolId::fromDisplay($fact->subject);
            if ($fact->bool('dynamic')) {
                $candidates = '' === $fact->string('prefix') ? [] : $pages->withPrefix($fact->string('prefix'));
                foreach ($candidates as $file) {
                    $edges[$source->key . "\0" . $file] ??= new DerivedEdge($source, SymbolId::file($file), self::KIND, Strength::Inferred, $fact->string('expression'), '*', $path, $fact->line);
                }
                if ([] === $candidates) {
                    $issues[] = new Issue(ViewDerivation::DYNAMIC, $source->key, $fact->string('expression'), $path, $fact->line);
                }
                continue;
            }
            $file = $pages->resolve($fact->value);
            if (null === $file) {
                $issues[] = self::notFound($source->key, $fact->value, $path, $fact->line);
                continue;
            }
            $edges[$source->key . "\0" . $file] ??= new DerivedEdge($source, SymbolId::file($file), self::KIND, Strength::Proven, \sprintf("%s('%s')", rtrim($fact->name, '()'), $fact->value), '*', $path, $fact->line);
        }
        $used = [] !== $edges;
        foreach ($routes->routes as $route) {
            if (RouteAction::INERTIA === $route->action->type) {
                $used = true;
                if (null === $pages->resolve((string) $route->action->target)) {
                    $issues[] = self::notFound($route->path . ':' . $route->line, (string) $route->action->target, $route->path, $route->line);
                }
            }
        }
        if ($used && $view->hasPath(self::ROOT_VIEW)) {
            foreach (array_keys($pages->paths) as $page) {
                $edges[$page . "\0" . self::ROOT_VIEW] = new DerivedEdge(SymbolId::file($page), SymbolId::file(self::ROOT_VIEW), self::KIND, Strength::Proven, 'root view', '*', $page, 1);
            }
        }
        ksort($edges, \SORT_STRING);

        return new DerivedFacts(array_values($edges), [], [], $issues);
    }

    private static function notFound(string $subject, string $page, string $path, int $line): Issue
    {
        return new Issue('inertia_page_not_found', $subject, \sprintf("No file renders the Inertia page '%s' used at %s:%d (looked in resources/js/Pages and resources/js/pages).", $page, $path, $line), $path, $line);
    }
}
