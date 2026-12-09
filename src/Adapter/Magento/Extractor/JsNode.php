<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

/**
 * A value JsLiteral read: an object, an array, a string, a boolean, or "other" (anything that is
 * not a literal).
 */
final readonly class JsNode
{
    /**
     * @param list<array{key: string, value: JsNode, line: int}> $entries object entries
     * @param list<JsNode>                                      $items   array items
     */
    public function __construct(
        public string $type,
        public int $line,
        public string|bool|null $value = null,
        public array $entries = [],
        public array $items = [],
    ) {}

    public static function other(int $line = 1): self
    {
        return new self('other', $line);
    }

    /** The value of an object entry, or null. */
    public function entry(string $key): ?self
    {
        foreach ($this->entries as $entry) {
            if ($entry['key'] === $key) {
                return $entry['value'];
            }
        }

        return null;
    }

    /** The string, or null for any other value. */
    public function string(): ?string
    {
        return 'string' === $this->type && \is_string($this->value) ? $this->value : null;
    }

    public function isTrue(): bool
    {
        return 'bool' === $this->type && true === $this->value;
    }

    /**
     * Every string value of the given keys anywhere inside, e.g. all `component` values of a
     * jsLayout tree.
     *
     * @param list<string> $keys
     *
     * @return list<array{key: string, value: string, line: int}>
     */
    public function stringsOf(array $keys): array
    {
        $found = [];
        foreach ($this->entries as $entry) {
            $string = $entry['value']->string();
            if (null !== $string && \in_array($entry['key'], $keys, true)) {
                $found[] = ['key' => $entry['key'], 'value' => $string, 'line' => $entry['line']];
            }
            $found = [...$found, ...$entry['value']->stringsOf($keys)];
        }
        foreach ($this->items as $item) {
            $found = [...$found, ...$item->stringsOf($keys)];
        }

        return $found;
    }
}
