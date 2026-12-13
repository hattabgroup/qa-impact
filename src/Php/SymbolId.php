<?php

declare(strict_types=1);

namespace QaImpact\Php;

/**
 * Stable identity of a PHP symbol.
 *
 * `key` is the lookup form: class, method and function names are lowercased because PHP
 * treats them case-insensitively; property and constant names keep their case. The suffix
 * tells the kinds apart:
 *
 *   class      acme\pricing\calculator
 *   method     acme\pricing\calculator::total()
 *   function   acme\pricing\round_price()
 *   constant   acme\pricing\calculator::SCALE        (also enum cases)
 *   property   acme\pricing\calculator::$currency
 *   file       file:src/Pricing/helpers.php
 *   closure    closure:routes/web.php@prefix('admin')/get('/users')   (ADR 0004; key = display)
 *   event      event:checkout_cart_add_product_complete
 *   layout     layout:frontend:checkout_index_index     (a page layout handle in an area)
 *
 * `display` keeps the original spelling for reports.
 */
final readonly class SymbolId implements \JsonSerializable, \Stringable
{
    private function __construct(
        public string $key,
        public string $display,
    ) {}

    public static function classLike(string $fqn): self
    {
        $fqn = ltrim($fqn, '\\');

        return new self(strtolower($fqn), $fqn);
    }

    public static function method(string $classFqn, string $method): self
    {
        $class = ltrim($classFqn, '\\');

        return new self(strtolower($class) . '::' . strtolower($method) . '()', $class . '::' . $method . '()');
    }

    public static function function(string $fqn): self
    {
        $fqn = ltrim($fqn, '\\');

        return new self(strtolower($fqn) . '()', $fqn . '()');
    }

    public static function constant(string $classFqn, string $name): self
    {
        $class = ltrim($classFqn, '\\');

        return new self(strtolower($class) . '::' . $name, $class . '::' . $name);
    }

    public static function property(string $classFqn, string $name): self
    {
        $class = ltrim($classFqn, '\\');

        return new self(strtolower($class) . '::$' . $name, $class . '::$' . $name);
    }

    public static function file(string $path): self
    {
        return new self('file:' . $path, $path);
    }

    /**
     * A closure or arrow function, named from the symbol around it (a file's path, a method, a
     * function or another closure) and its anchor: the call chain it is an argument of, with literal
     * arguments (ADR 0004). The key keeps the spelling, so it equals the display.
     */
    public static function closure(self $parent, string $anchor): self
    {
        $name = 'closure:' . $parent->display . '@' . $anchor;

        return new self($name, $name);
    }

    /**
     * An event name as a pseudo-symbol, linking dispatch sites to observers. Event names are
     * case-insensitive (Magento lowercases them before dispatching).
     */
    public static function event(string $name): self
    {
        return new self('event:' . strtolower($name), 'event:' . $name);
    }

    /**
     * A layout handle of an area as a pseudo-symbol, linking the page entry point to the layout
     * files of the handle (and to the handles that include it).
     */
    public static function layoutHandle(string $area, string $handle): self
    {
        return new self('layout:' . $area . ':' . strtolower($handle), 'layout handle ' . $handle);
    }

    /** Rebuilds an id read back from the index. */
    public static function fromStored(string $key, string $display): self
    {
        return new self($key, $display);
    }

    /**
     * Parses a symbol as a user writes it: `Acme\X`, `Acme\X::m()`, `Acme\X::$p`, `Acme\X::CONST`, `Acme\f()`,
     * `event:checkout_cart_add_product_complete`, `file:src/helpers.php`, `closure:routes/web.php@get('/')`.
     */
    public static function fromDisplay(string $text): self
    {
        $text = ltrim(trim($text), '\\');
        if (str_starts_with($text, 'event:')) {
            return self::event(substr($text, 6));
        }
        if (str_starts_with($text, 'closure:')) {
            return new self($text, $text);
        }
        if (str_starts_with($text, 'file:')) {
            return self::file(substr($text, 5));
        }
        $separator = strrpos($text, '::');
        if (false === $separator) {
            return str_ends_with($text, '()') ? self::function(substr($text, 0, -2)) : self::classLike($text);
        }
        $class = substr($text, 0, $separator);
        $member = substr($text, $separator + 2);

        return match (true) {
            str_ends_with($member, '()') => self::method($class, substr($member, 0, -2)),
            str_starts_with($member, '$') => self::property($class, substr($member, 1)),
            default => self::constant($class, $member),
        };
    }

    public function __toString(): string
    {
        return $this->display;
    }

    public function jsonSerialize(): string
    {
        return $this->display;
    }
}
