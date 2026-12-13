<?php

declare(strict_types=1);

namespace QaImpact\Php\Ast;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;

/**
 * Literal values of a parsed file (PhpAst: names already resolved), for extractors that read
 * declarations such as `Route::get('/users', [UserController::class, 'index'])`. Anything computed
 * is null: an extractor then records what it can't read instead of guessing.
 */
final class Literal
{
    private const int MAX_RENDERED = 60;

    /** 'x' and "x" without interpolation. */
    public static function string(?Node $expr): ?string
    {
        return $expr instanceof Scalar\String_ ? $expr->value : null;
    }

    /** `X::class` as the class it names (fully qualified); null for self, static and parent. */
    public static function className(?Node $expr): ?string
    {
        if (!$expr instanceof Expr\ClassConstFetch || !$expr->class instanceof Name || !$expr->name instanceof Node\Identifier || 'class' !== $expr->name->toLowerString()) {
            return null;
        }

        return $expr->class->isSpecialClassName() ? null : $expr->class->toString();
    }

    /**
     * A string or a list of strings, e.g. middleware `'auth'` or `['auth', 'verified']`.
     *
     * @return ?list<string> null when any item is not a literal string or has a key
     */
    public static function strings(?Node $expr): ?array
    {
        $single = self::string($expr);
        if (null !== $single) {
            return [$single];
        }
        if (!$expr instanceof Expr\Array_) {
            return null;
        }
        $strings = [];
        foreach ($expr->items as $item) {
            $value = null === $item->key && !$item->unpack ? self::string($item->value) : null;
            if (null === $value) {
                return null;
            }
            $strings[] = $value;
        }

        return $strings;
    }

    /**
     * A literal argument as a short text, as closure names show it (ADR 0004): 'x', 42, true,
     * X::class (the last part of the name), and arrays of those (`['auth', 'verified']`,
     * `['prefix' => 'admin']`); null for anything else.
     */
    public static function render(Node $expr): ?string
    {
        $text = match (true) {
            $expr instanceof Expr\Array_ => self::renderArray($expr),
            $expr instanceof Scalar\String_ => "'" . addcslashes($expr->value, "'\\") . "'",
            $expr instanceof Scalar\Int_, $expr instanceof Scalar\Float_ => (string) $expr->value,
            $expr instanceof Expr\ConstFetch && \in_array(strtolower($expr->name->toString()), ['true', 'false', 'null'], true) => strtolower($expr->name->toString()),
            $expr instanceof Expr\ClassConstFetch && $expr->class instanceof Name && $expr->name instanceof Node\Identifier && 'class' === strtolower($expr->name->toString()) => $expr->class->getLast() . '::class',
            default => null,
        };

        return null !== $text && \strlen($text) > self::MAX_RENDERED ? substr($text, 0, self::MAX_RENDERED - 1) . '…' : $text;
    }

    private static function renderArray(Expr\Array_ $array): ?string
    {
        $items = [];
        foreach ($array->items as $item) {
            $value = $item->unpack ? null : self::render($item->value);
            $key = null === $item->key ? '' : self::render($item->key);
            if (null === $value || null === $key) {
                return null;
            }
            $items[] = '' === $key ? $value : $key . ' => ' . $value;
        }

        return '[' . implode(', ', $items) . ']';
    }
}
