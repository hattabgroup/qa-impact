<?php

declare(strict_types=1);

namespace QaImpact\Adapter;

/**
 * One kind of entry point an adapter declares, such as Magento's `rest`. Its id is the second part of
 * an entry point id (`ep:rest:GET:/V1/x`).
 */
final readonly class EntryPointKind
{
    /**
     * @param array<string, string> $specialNames names that need a word of explanation in reports, e.g. the layout handle "default" → "every page"
     */
    public function __construct(
        public string $id,
        /** Shown in reports, e.g. "REST", "page layout" */
        public string $label,
        /** Report order: lower first (APIs, then pages, then background work) */
        public int $rank,
        /**
         * The name has two parts separated by its first ":" (`GET:/V1/x`, `frontend:a/b/c`), shown
         * with a space ("GET /V1/x"). Otherwise the name is shown as it is.
         */
        public bool $twoPartName,
        public SelectorSyntax $selector,
        /** A catalog example of the selector value, used in error messages, e.g. "GET /V1/carts/mine" */
        public string $selectorExample,
        public array $specialNames = [],
        /**
         * The entry point targets a class (a page creating a block) and is reached through any of the
         * class's methods. Otherwise it targets the symbol that handles it.
         */
        public bool $targetsClass = false,
        /** A change to its definition (`via`) alone makes the entry point "changed" */
        public bool $compareDefinition = false,
    ) {
        if (1 !== preg_match('/^[a-z][a-z0-9_]*$/', $id)) {
            throw new \InvalidArgumentException(\sprintf('Entry point kind "%s" must match ^[a-z][a-z0-9_]*$.', $id));
        }
    }
}
