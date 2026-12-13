<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\Extractor\ScriptExtractor;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * `script_import` edges (v0.2 stage L6.3): a front-end file → a file it imports, and a Blade
 * template → a file it loads with `@vite`, between `file:` nodes. A changed component reaches the
 * Inertia pages that import it, and a changed script or style loaded by a layout reaches the
 * routes of that layout.
 *
 * A specifier resolves as Vite does in a Laravel app: relative to the importing file, `@/` from
 * `resources/js` (laravel-vite-plugin's alias), `/` from the repository root; then with each
 * script and style extension, then as a directory's `index`. Packages (`vue`, `@inertiajs/vue3`)
 * and files the index doesn't have are skipped.
 */
final class ScriptDerivation
{
    public const string KIND = 'script_import';

    private const array EXTENSIONS = ['.vue', '.tsx', '.ts', '.jsx', '.js', '.svelte', '.mjs', '.mts', '.css', '.scss', '.sass', '.less'];

    public static function derive(SnapshotView $view): DerivedFacts
    {
        /** @var array<string, true> $paths */
        $paths = array_fill_keys($view->paths(), true);
        /** @var array<string, DerivedEdge> $edges */
        $edges = [];
        foreach ($view->configFacts([LaravelFacts::SCRIPT_IMPORT, LaravelFacts::BLADE]) as ['path' => $path, 'fact' => $fact]) {
            $blade = LaravelFacts::BLADE === $fact->type;
            if ($blade && 'vite' !== $fact->subject) {
                continue;
            }
            $target = self::resolve($paths, $blade ? '/' . ltrim($fact->value, '/') : $fact->value, $path);
            if (null !== $target && $target !== $path) {
                $via = $blade ? \sprintf("@vite('%s')", $fact->value) : \sprintf("%s '%s'", $fact->name, $fact->value);
                $edges[$path . "\0" . $target] ??= new DerivedEdge(SymbolId::file($path), SymbolId::file($target), self::KIND, Strength::Proven, $via, '*', $path, $fact->line);
            }
        }
        ksort($edges, \SORT_STRING);

        return new DerivedFacts(array_values($edges), [], [], []);
    }

    /**
     * @param array<string, true> $paths
     */
    private static function resolve(array $paths, string $specifier, string $from): ?string
    {
        $specifier = (string) preg_replace('/[?#].*$/', '', $specifier);
        $base = match (true) {
            str_starts_with($specifier, './'), str_starts_with($specifier, '../') => \dirname($from) . '/' . $specifier,
            str_starts_with($specifier, '@/') => 'resources/js/' . substr($specifier, 2),
            str_starts_with($specifier, '/') => substr($specifier, 1),
            // A style's bare specifier is relative (`@import 'variables'`); `sass:math` and packages don't resolve.
            \in_array(strtolower(pathinfo($from, \PATHINFO_EXTENSION)), ScriptExtractor::STYLES, true) && !str_contains($specifier, ':') => \dirname($from) . '/' . $specifier,
            default => null,
        };
        if (null === $base) {
            return null;
        }
        $parts = [];
        foreach (explode('/', $base) as $part) {
            if ('..' === $part) {
                array_pop($parts);
            } elseif ('.' !== $part && '' !== $part) {
                $parts[] = $part;
            }
        }
        $base = implode('/', $parts);
        foreach (['', ...self::EXTENSIONS, ...array_map(static fn(string $e): string => '/index' . $e, self::EXTENSIONS)] as $suffix) {
            if (isset($paths[$base . $suffix])) {
                return $base . $suffix;
            }
        }
        // Sass partials: @use 'variables' is _variables.scss.
        foreach (['.scss', '.sass'] as $extension) {
            $partial = \dirname($base) . '/_' . basename($base) . $extension;
            if (isset($paths[$partial])) {
                return $partial;
            }
        }

        return null;
    }
}
