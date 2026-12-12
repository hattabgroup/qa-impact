<?php

declare(strict_types=1);

namespace QaImpact\Adapter;

/**
 * One kind of edge an adapter derives, such as Magento's `plugin`.
 */
final readonly class EdgeKind
{
    public function __construct(
        /** Stored in the index and shown in evidence steps, e.g. "plugin" */
        public string $id,
        public EdgeRole $role,
        /** Compared between the two revisions as configuration (added, removed, changed), giving configuration seeds */
        public bool $comparedAsConfiguration = false,
    ) {
        if (1 !== preg_match('/^[a-z][a-z0-9_]*$/', $id)) {
            throw new \InvalidArgumentException(\sprintf('Edge kind "%s" must match ^[a-z][a-z0-9_]*$.', $id));
        }
    }
}
