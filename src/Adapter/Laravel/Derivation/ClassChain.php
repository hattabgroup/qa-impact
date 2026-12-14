<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Index\SnapshotView;
use QaImpact\Php\SymbolId;

/**
 * The classes each indexed class extends, read once from the snapshot's `extends` edges and shared
 * by the derivations: is a class a command, a facade, a job; which `handle()` does it inherit.
 *
 * @internal
 */
final class ClassChain
{
    /**
     * Eloquent's model and the framework classes apps extend for a model (keys): `App\Models\User`
     * extends `Illuminate\Foundation\Auth\User`, which the index holds only with vendor/.
     */
    public const array MODELS = ['illuminate\database\eloquent\model' => true, 'illuminate\foundation\auth\user' => true, 'illuminate\database\eloquent\relations\pivot' => true, 'illuminate\database\eloquent\relations\morphpivot' => true];

    /** @var array<string, string> class key → its parent's key */
    private array $parents = [];

    /** @var array<string, string> class key → display */
    private array $classes = [];

    public static function read(SnapshotView $view): self
    {
        $chain = new self();
        foreach ($view->edgesOfKinds(['extends']) as $edge) {
            $chain->parents[$edge['src_key']] ??= $edge['dst_key'];
            $chain->classes[$edge['src_key']] ??= $edge['src_display'];
            $chain->classes[$edge['dst_key']] ??= $edge['dst_display'];
        }

        return $chain;
    }

    /** Whether the class extends the ancestor, directly or through other classes (keys, lowercase). */
    public function extends(string $key, string $ancestor): bool
    {
        for ($seen = []; isset($this->parents[$key]) && !isset($seen[$key]); $key = $this->parents[$key]) {
            $seen[$key] = true;
            if ($ancestor === $this->parents[$key]) {
                return true;
            }
        }

        return false;
    }

    /** Whether the class (a key) is an Eloquent model: it extends one of MODELS. */
    public function isModel(string $key): bool
    {
        foreach (array_keys(self::MODELS) as $model) {
            if ($this->extends($key, $model)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The class and the classes it extends, nearest first, up to (not including) `$stop`.
     *
     * @return non-empty-list<string> displays
     */
    public function ancestry(string $class, ?string $stop = null): array
    {
        $chain = [$class];
        for ($key = strtolower($class), $seen = []; isset($this->parents[$key]) && !isset($seen[$key]) && $stop !== $this->parents[$key]; $key = $this->parents[$key]) {
            $seen[$key] = true;
            $chain[] = $this->classes[$this->parents[$key]] ?? $this->parents[$key];
        }

        return $chain;
    }

    /**
     * Every class the chain holds: those that extend another, and those extended.
     *
     * @return array<string, string> key → display
     */
    public function known(): array
    {
        return $this->classes;
    }

    /**
     * The indexed classes that extend any of the ancestors, directly or not.
     *
     * @param array<string, mixed> $ancestors keys (lowercase) of the ancestors
     *
     * @return array<string, string> key → display
     */
    public function subclassesOf(array $ancestors): array
    {
        $found = [];
        foreach (array_keys($this->parents) as $key) {
            for ($link = $key, $seen = []; isset($this->parents[$link]) && !isset($seen[$link]); $link = $this->parents[$link]) {
                $seen[$link] = true;
                if (isset($ancestors[$this->parents[$link]])) {
                    $found[$key] = $this->classes[$key] ?? $key;
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * What Laravel runs for a job, a scheduled job or a listener: `handle()` when the class declares
     * or inherits one, else `__invoke()`; null when neither is in the index.
     *
     * It is the class's own method even when inherited (`SalesReport::handle()`, declared by
     * ReportCommand): a change in a hook the class overrides (`SalesReport::report()`) reaches it
     * through the base's `$this->report()` on that class, and a change in the base's `handle()`
     * reaches it as inherited. Targeting the base's method would miss the first change.
     */
    public function handler(SnapshotView $view, string $class): ?SymbolId
    {
        $candidates = [];
        foreach (['handle', '__invoke'] as $method) {
            foreach ($this->ancestry($class) as $link) {
                $candidates[] = SymbolId::method($link, $method);
            }
        }
        $declared = $view->declared(array_map(static fn(SymbolId $s): string => $s->key, $candidates));
        foreach ($candidates as $candidate) {
            if (isset($declared[$candidate->key])) {
                return SymbolId::method($class, substr($candidate->display, (int) strrpos($candidate->display, '::') + 2, -2));
            }
        }

        return null;
    }
}
