<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Extractor;

use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Extraction\ConfigFact;

/**
 * The methods a configuration file names as callables (v0.2 stage L10.2): `[Thread::class,
 * 'getFeedItems']` in the array a file returns, as spatie/laravel-feed's config/feed.php does. What
 * reads the setting (a package, often) runs the method. Only files whose code returns an array are
 * read; which of them are configuration is the derivation's call. See LaravelFacts::CONFIG_CALLABLE.
 *
 * @internal
 */
final class ConfigCallableCollector
{
    /**
     * @param array<\PhpParser\Node> $stmts the file's top-level statements
     *
     * @return list<ConfigFact>
     */
    public static function facts(array $stmts): array
    {
        $facts = [];
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Stmt\Return_ && $stmt->expr instanceof Expr\Array_) {
                self::walk($stmt->expr, [], $facts);
            }
        }

        return $facts;
    }

    /**
     * @param list<string>     $keys  the keys of the arrays around it
     * @param list<ConfigFact> $facts
     */
    private static function walk(Expr\Array_ $array, array $keys, array &$facts): void
    {
        $callable = self::callable($array);
        if (null !== $callable) {
            $facts[] = new ConfigFact(LaravelFacts::CONFIG_CALLABLE, '*', $callable[0], $callable[1], implode('.', $keys), [], $array->getStartLine());

            return;
        }
        foreach ($array->items as $i => $item) {
            if ($item->value instanceof Expr\Array_) {
                $key = $item->key instanceof Scalar\String_ || $item->key instanceof Scalar\Int_ ? (string) $item->key->value : (null === $item->key ? (string) $i : '*');
                self::walk($item->value, [...$keys, $key], $facts);
            }
        }
    }

    /**
     * `[X::class, 'method']` or `['App\X', 'method']`.
     *
     * @return array{string, string}|null
     */
    private static function callable(Expr\Array_ $array): ?array
    {
        if (2 !== \count($array->items) || null !== $array->items[0]->key || null !== $array->items[1]->key) {
            return null;
        }
        [$class, $method] = [$array->items[0]->value, $array->items[1]->value];
        $class = $class instanceof Expr\ClassConstFetch ? Values::className($class) : ($class instanceof Scalar\String_ && str_contains($class->value, '\\') ? ltrim($class->value, '\\') : null);
        if (null === $class || !$method instanceof Scalar\String_ || 1 !== preg_match('/^[A-Za-z_]\w*$/', $method->value)) {
            return null;
        }

        return [$class, $method->value];
    }
}
