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

    public function __toString(): string
    {
        return $this->display;
    }

    public function jsonSerialize(): string
    {
        return $this->display;
    }
}
