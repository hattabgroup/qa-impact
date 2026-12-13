<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Extractor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use QaImpact\Php\Ast\Literal;

/**
 * Values of Laravel declarations that are read statically: strings (literal concatenations
 * included), file paths and middleware. Anything computed is null.
 *
 * @internal
 */
final class Values
{
    /** Marks a path anchored at the repository root while it is being built. */
    private const string ROOT = "\0/";

    /** A literal string, or a concatenation of literal strings. */
    public static function string(?Node $expr): ?string
    {
        if ($expr instanceof Expr\BinaryOp\Concat) {
            $left = self::string($expr->left);
            $right = self::string($expr->right);

            return null === $left || null === $right ? null : $left . $right;
        }

        return Literal::string($expr);
    }

    /** `X::class`, or a class name in a string (`'App\Http\Controllers\UserController'`). */
    public static function className(?Node $expr): ?string
    {
        $class = Literal::className($expr) ?? self::string($expr);

        return null === $class || '' === trim($class, '\\') ? null : ltrim($class, '\\');
    }

    /**
     * A file path relative to the repository root, from `__DIR__ . '/../routes/web.php'`,
     * `base_path('routes/web.php')`, `app_path()`, `resource_path()`, `database_path()` or
     * `dirname(__DIR__)`; null for anything else, or a path outside the repository.
     */
    public static function path(?Node $expr, string $file): ?string
    {
        $path = self::pathExpr($expr, $file);
        if (null === $path || !str_starts_with($path, self::ROOT)) {
            return null;
        }
        $parts = [];
        foreach (explode('/', substr($path, \strlen(self::ROOT))) as $part) {
            if ('..' === $part) {
                if ([] === $parts) {
                    return null;
                }
                array_pop($parts);
            } elseif ('' !== $part && '.' !== $part) {
                $parts[] = $part;
            }
        }

        return [] === $parts ? null : implode('/', $parts);
    }

    /**
     * Middleware as written: `'auth'`, `X::class`, `X::class . ':admin'`, `X::using('api')`
     * (`X:api`), or a list of these (several arguments, or an array).
     *
     * @param array<Node\Arg> $args
     *
     * @return array{list<string>, bool} the middleware read, and whether any could not be read
     */
    public static function middleware(array $args, bool $closures = false): array
    {
        $items = [];
        foreach ($args as $arg) {
            if ($arg->unpack) {
                return [[], true];
            }
            if ($arg->value instanceof Expr\Array_) {
                foreach ($arg->value->items as $item) {
                    if (null !== $item->key || $item->unpack) {
                        return [[], true];
                    }
                    $items[] = $item->value;
                }
            } elseif (!($arg->value instanceof Expr\ConstFetch && 'null' === $arg->value->name->toLowerString())) {
                $items[] = $arg->value;
            }
        }
        $read = [];
        $dynamic = false;
        foreach ($items as $item) {
            // A controller may pass a closure, which route:list shows as "Closure".
            $value = $closures && ($item instanceof Expr\Closure || $item instanceof Expr\ArrowFunction) ? 'Closure' : self::oneMiddleware($item);
            null === $value ? $dynamic = true : $read[] = $value;
        }

        return [$read, $dynamic];
    }

    /** One middleware entry, or null. */
    public static function oneMiddleware(Node $expr): ?string
    {
        if ($expr instanceof Expr\BinaryOp\Concat) {
            $class = Literal::className($expr->left);
            $suffix = self::string($expr->right);
            if (null !== $class && null !== $suffix) {
                return $class . $suffix;
            }
        }
        if ($expr instanceof Expr\StaticCall && $expr->class instanceof Name && !$expr->class->isSpecialClassName()) {
            // Middleware::using('a', 'b') and the like build "Class:a,b".
            $params = [];
            foreach (self::args($expr) as $arg) {
                $param = self::string($arg->value) ?? (\is_int($v = self::int($arg->value)) ? (string) $v : null);
                if (null === $param) {
                    return null;
                }
                $params[] = $param;
            }

            return $expr->class->toString() . ([] === $params ? '' : ':' . implode(',', $params));
        }

        return Literal::className($expr) ?? self::string($expr);
    }

    /**
     * Strings or a list of strings, from one argument or several (`only('index', 'show')`).
     *
     * @param array<Node\Arg> $args
     *
     * @return ?list<string>
     */
    public static function strings(array $args): ?array
    {
        $strings = [];
        foreach ($args as $arg) {
            $values = $arg->unpack ? null : Literal::strings($arg->value);
            if (null === $values) {
                return null;
            }
            array_push($strings, ...$values);
        }

        return $strings;
    }

    /**
     * An array of literal strings by literal string key, e.g. `['create' => 'photos.build']`.
     *
     * @return ?array<string, string>
     */
    public static function stringMap(?Node $expr): ?array
    {
        if (!$expr instanceof Expr\Array_) {
            return null;
        }
        $map = [];
        foreach ($expr->items as $item) {
            $key = self::string($item->key);
            $value = Literal::className($item->value) ?? self::string($item->value);
            if (null === $key || null === $value) {
                return null;
            }
            $map[$key] = $value;
        }

        return $map;
    }

    public static function bool(?Node $expr): ?bool
    {
        return $expr instanceof Expr\ConstFetch && \in_array($expr->name->toLowerString(), ['true', 'false'], true)
            ? 'true' === $expr->name->toLowerString() : null;
    }


    /**
     * The literal start of a computed string: `'errors.' . $code` → `errors.`,
     * `"notifications.{$type}"` → `notifications.`; null when it starts with no literal text.
     */
    public static function prefix(?Node $expr): ?string
    {
        $prefix = match (true) {
            $expr instanceof Expr\BinaryOp\Concat => self::string($expr->left) ?? self::prefix($expr->left),
            $expr instanceof Node\Scalar\InterpolatedString => ($expr->parts[0] ?? null) instanceof Node\InterpolatedStringPart ? $expr->parts[0]->value : null,
            default => null,
        };

        return null === $prefix || '' === $prefix ? null : $prefix;
    }

    /**
     * A call's arguments; none for a first-class callable (`foo(...)`), which has no arguments to read.
     *
     * @return list<Node\Arg>
     */
    public static function args(Expr\CallLike $call): array
    {
        return $call->isFirstClassCallable() ? [] : array_values($call->getArgs());
    }
    /**
     * The argument at a position, or by name (PHP named arguments).
     *
     * @param array<Node\Arg|Node\VariadicPlaceholder> $args
     */
    public static function arg(array $args, int $position, string $name): ?Node\Arg
    {
        foreach ($args as $i => $arg) {
            if (!$arg instanceof Node\Arg) {
                return null;
            }
            if (null !== $arg->name ? $arg->name->toString() === $name : $i === $position) {
                return $arg;
            }
        }

        return null;
    }

    private static function int(Node $expr): ?int
    {
        return $expr instanceof Scalar\Int_ ? $expr->value : null;
    }

    private static function pathExpr(?Node $expr, string $file): ?string
    {
        if ($expr instanceof Scalar\MagicConst\Dir) {
            $dir = \dirname($file);

            return self::ROOT . ('.' === $dir ? '' : $dir);
        }
        if ($expr instanceof Expr\BinaryOp\Concat) {
            $left = self::pathExpr($expr->left, $file);
            $right = self::pathExpr($expr->right, $file);

            return null === $left || null === $right || str_starts_with($right, self::ROOT) ? null : $left . $right;
        }
        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Name) {
            $args = self::args($expr);
            $function = strtolower($expr->name->getLast());
            if ('dirname' === $function) {
                $path = self::pathExpr($args[0]->value ?? null, $file);
                $levels = isset($args[1]) ? self::int($args[1]->value) : 1;
                if (null === $path || null === $levels || !str_starts_with($path, self::ROOT)) {
                    return null;
                }
                $inner = substr($path, \strlen(self::ROOT));
                for ($i = 0; $i < $levels; ++$i) {
                    $inner = \dirname($inner);
                }

                return self::ROOT . ('.' === $inner ? '' : $inner);
            }
            $base = ['base_path' => '', 'app_path' => 'app', 'resource_path' => 'resources', 'database_path' => 'database', 'config_path' => 'config'][$function] ?? null;
            if (null === $base) {
                return null;
            }
            $tail = isset($args[0]) ? self::string($args[0]->value) : '';

            return null === $tail ? null : self::ROOT . $base . '/' . $tail;
        }

        return self::string($expr);
    }
}
