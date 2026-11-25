<?php

declare(strict_types=1);

namespace QaImpact\Index\Derived;

use QaImpact\Model\SourceLocation;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * A technical entry point: something outside the code base can trigger `target` through it.
 */
final readonly class EntryPoint implements \JsonSerializable
{
    public function __construct(
        /** Stable identifier, e.g. "ep:rest:GET:/V1/acme/greeting", "ep:cron:acme_cleanup" */
        public string $id,
        /** rest, soap, http, graphql, cron, consumer */
        public string $kind,
        public string $area,
        public SymbolId $target,
        public Strength $strength,
        public ?string $via,
        public string $module,
        public SourceLocation $location,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'area' => $this->area,
            'target' => $this->target->display,
            'strength' => $this->strength->value,
            'via' => $this->via,
            'module' => $this->module,
            'location' => $this->location,
        ];
    }
}
