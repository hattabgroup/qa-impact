<?php

declare(strict_types=1);

namespace QaImpact\Impact;

use QaImpact\Model\SourceLocation;
use QaImpact\Php\SymbolId;

/**
 * Where a trace starts: a changed symbol, a changed configuration relationship or a changed file, traced in the
 * snapshot of `side` (base for removed code and bindings, head otherwise).
 */
final readonly class Seed implements \JsonSerializable
{
    public const string SYMBOL = 'symbol';
    public const string CONFIGURATION = 'configuration';
    /** An entry point whose own definition changed (route, job, consumer …). */
    public const string ENTRY_POINT = 'entry_point';
    /** A changed file the graph links to entry points as a whole (a layout file, a template). */
    public const string FILE = 'file';

    public function __construct(
        public string $id,
        public string $origin,
        public SymbolId $node,
        public string $side,
        /** Area the change applies to: "*" for every area */
        public string $area,
        /** body_changed, removed, preference_added … */
        public string $change,
        public SourceLocation $location,
        /** The changed symbol when the trace starts elsewhere: a property, traced from its class */
        public ?SymbolId $changed = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'origin' => $this->origin,
            'symbol' => $this->node->display,
            'change' => $this->change,
            'side' => $this->side,
            'area' => $this->area,
            'location' => $this->location,
        ];
    }
}
