<?php

declare(strict_types=1);

namespace QaImpact\Impact;

use QaImpact\Model\SourceLocation;

/**
 * An effective configuration relationship that differs between base and head: a preference
 * added, removed or retargeted, a plugin enabled, disabled or re-ordered, an observer, a route …
 */
final readonly class ConfigChange implements \JsonSerializable
{
    /**
     * @param list<string> $areas ["*"] for every area
     */
    public function __construct(
        /** added, removed, changed */
        public string $change,
        public string $kind,
        public string $source,
        public string $target,
        public array $areas,
        public ?string $via,
        public ?string $viaBefore,
        public string $side,
        public SourceLocation $location,
    ) {}

    public function id(): string
    {
        return 'cfg:' . $this->kind . ':' . $this->source . '→' . $this->target . '@' . implode(',', $this->areas) . ':' . $this->change;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id(),
            'change' => $this->change,
            'kind' => $this->kind,
            'source' => $this->source,
            'target' => $this->target,
            'areas' => $this->areas,
            'via' => $this->via,
            'via_before' => $this->viaBefore,
            'side' => $this->side,
            'location' => $this->location,
        ];
    }
}
