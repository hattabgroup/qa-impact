<?php

declare(strict_types=1);

namespace QaImpact\Php\Internal;

use PhpParser\NameContext;
use PhpParser\Node;
use PhpParser\Node\Name;

/**
 * Turns declared types (native type nodes and docblock type strings) into class names.
 * Scalars and pseudo-types are dropped; `self`/`static`/`$this` map to the current class.
 *
 * @internal
 */
final class TypeResolver
{
    private const array NON_CLASS_TYPES = [
        'int', 'integer', 'string', 'bool', 'boolean', 'float', 'double', 'array', 'mixed', 'null',
        'void', 'callable', 'iterable', 'object', 'false', 'true', 'resource', 'never', 'list',
        'scalar', 'numeric', 'number', 'array-key', 'class-string',
    ];

    public function __construct(private readonly NameContext $nameContext) {}

    /**
     * @return list<string> class FQNs without leading backslash
     */
    public function fromNode(Node|string|null $type, ?string $selfClass, ?string $parentClass): array
    {
        if (null === $type || \is_string($type)) {
            return [];
        }
        if ($type instanceof Node\NullableType) {
            return $this->fromNode($type->type, $selfClass, $parentClass);
        }
        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            $result = [];
            foreach ($type->types as $member) {
                $result = [...$result, ...$this->fromNode($member, $selfClass, $parentClass)];
            }

            return array_values(array_unique($result));
        }
        if ($type instanceof Name) {
            $special = $this->special($type->toLowerString(), $selfClass, $parentClass);
            if (null !== $special) {
                return $special;
            }

            // Child nodes may not have been visited by NameResolver yet (class pre-scan, the
            // right-hand side of an assignment), so resolve against the current name context.
            return [$type->isFullyQualified() ? $type->toString() : $this->nameContext->getResolvedClassName($type)->toString()];
        }

        return []; // Identifier: a built-in type such as int or string
    }

    /**
     * Parses a docblock type such as `?\Foo\Bar|null`, `Bar[]`, `Collection<int, Item>`.
     *
     * @return list<string>
     */
    public function fromDocType(string $docType, ?string $selfClass, ?string $parentClass): array
    {
        // Drop generic arguments and array shapes: Foo<int, Bar> → Foo, array{a: B} → array.
        do {
            $docType = (string) preg_replace('/<[^<>]*>|\{[^{}]*\}|\([^()]*\)/', '', $docType, -1, $count);
        } while ($count > 0);

        $result = [];
        foreach (preg_split('/[|&]/', $docType) ?: [] as $part) {
            $part = ltrim(trim($part), '?');
            $lower = strtolower($part);
            if ('' === $part || str_ends_with($part, '[]') || str_contains($part, '-') || \in_array($lower, self::NON_CLASS_TYPES, true)) {
                continue;
            }
            if (1 !== preg_match('/^\\\\?[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*$|^\$this$/', $part)) {
                continue;
            }
            $special = $this->special('$this' === $lower ? 'static' : $lower, $selfClass, $parentClass);
            if (null !== $special) {
                $result = [...$result, ...$special];
                continue;
            }
            $name = str_starts_with($part, '\\') ? new Name\FullyQualified(substr($part, 1)) : new Name($part);
            $result[] = $this->nameContext->getResolvedClassName($name)->toString();
        }

        return array_values(array_unique($result));
    }

    /**
     * @return list<string>|null null when the name is not self/static/parent
     */
    private function special(string $lower, ?string $selfClass, ?string $parentClass): ?array
    {
        return match ($lower) {
            'self', 'static' => null === $selfClass ? [] : [$selfClass],
            'parent' => null === $parentClass ? [] : [$parentClass],
            default => null,
        };
    }
}
