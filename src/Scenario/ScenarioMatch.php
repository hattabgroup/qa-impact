<?php

declare(strict_types=1);

namespace QaImpact\Scenario;

/**
 * A scenario the change reaches, with every selector match that put it on the checklist.
 */
final readonly class ScenarioMatch
{
    /** Evidence strengths of a match, strongest first ("module": the change touches the module). */
    public const array STRENGTHS = ['proven', 'inferred', 'module'];

    /**
     * @param list<array{selector: string, finding: string, strength: string, hops: ?int, seed: ?string}> $matches strongest first
     */
    public function __construct(
        public Scenario $scenario,
        public array $matches,
    ) {}

    /** The strongest evidence among the matches. */
    public function strength(): string
    {
        return $this->matches[0]['strength'];
    }

    /**
     * Entry point ids this scenario covers: those named by its entry point selectors.
     *
     * @return list<string>
     */
    public function coveredEntryPoints(): array
    {
        return array_values(array_unique(array_map(
            static fn(array $m): string => $m['finding'],
            array_filter($this->matches, static fn(array $m): bool => str_starts_with($m['finding'], 'ep:')),
        )));
    }

    /**
     * @param list<string> $tests linked test ids
     *
     * @return array<string, mixed>
     */
    public function toArray(array $tests): array
    {
        $s = $this->scenario;

        return [
            'id' => 'scn:' . $s->id,
            'scenario' => $s->id,
            'title' => $s->title,
            'owner' => $s->owner,
            'priority' => $s->priority,
            'strength' => $this->strength(),
            'matched_by' => $this->matches,
            'steps' => $s->steps,
            'expected' => $s->expected,
            'tests' => $tests,
            'catalog' => ['path' => $s->file, 'line' => $s->line],
        ];
    }

    public static function strengthRank(string $strength): int
    {
        return (int) array_search($strength, self::STRENGTHS, true);
    }
}
