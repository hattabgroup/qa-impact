<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Index\SnapshotView;

/**
 * The classes each indexed class extends, read once from the snapshot's `extends` edges and shared
 * by the derivations: is a class a command, a facade, a job; which `handle()` does it inherit.
 *
 * @internal
 */
final class ClassChain
{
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
}
