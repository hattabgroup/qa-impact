<?php

declare(strict_types=1);

namespace QaImpact\Php\Internal;

/**
 * What ReferenceCollector knows about the class-like it is inside.
 *
 * @internal
 */
final class ClassContext
{
    /** @var array<string, list<string>> property name → class FQNs (typed, promoted or @var) */
    public array $propertyTypes = [];

    /** @var array<string, list<string>> lowercase method name → declared return class FQNs */
    public array $returnTypes = [];

    /** @var array<string, true> lowercase names of methods declared in this class-like */
    public array $methods = [];

    public function __construct(
        /** null for an anonymous class */
        public readonly ?string $fqn,
        public readonly ?string $parent,
        public readonly bool $isTrait,
    ) {}

    /**
     * True when `$this->$method()` can only be handled by this class's own `__call`: the class
     * declares `__call`, does not declare the method, and has no parent that might declare it.
     */
    public function handlesMagicCalls(string $method): bool
    {
        return isset($this->methods['__call']) && !isset($this->methods[strtolower($method)]) && null === $this->parent;
    }
}
