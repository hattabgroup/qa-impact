<?php

declare(strict_types=1);

namespace QaImpact\Scenario;

use QaImpact\Adapter\KindRegistry;
use QaImpact\Impact\Seed;
use QaImpact\Report\Labels;

/**
 * One question for QA per reached entry point that no scenario covers, quoting the evidence:
 * what changed and where, how the entry point reaches it, and how strong the evidence is. The
 * answers are what grows the catalog.
 */
final class QuestionBuilder
{
    public const string ASK = 'No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?';

    private readonly Labels $labels;

    /**
     * @param ?KindRegistry $kinds the entry point kinds to name; every built-in adapter's by default
     */
    public function __construct(?KindRegistry $kinds = null)
    {
        $this->labels = new Labels($kinds ?? KindRegistry::builtIn());
    }

    /**
     * @param list<array<string, mixed>> $uncovered entry points as in the result
     * @param array<string, Seed>        $seeds     by id
     *
     * @return list<array{id: string, entry_point: string, seed: ?string, text: string}>
     */
    public function build(array $uncovered, array $seeds): array
    {
        $questions = [];
        foreach ($uncovered as $ep) {
            $id = \is_string($ep['id'] ?? null) ? $ep['id'] : '';
            $paths = \is_array($ep['paths'] ?? null) ? array_values(array_filter($ep['paths'], 'is_array')) : [];
            $first = $paths[0] ?? [];
            $seed = $seeds[\is_string($first['seed'] ?? null) ? $first['seed'] : ''] ?? null;
            [$kind, $name] = $this->labels->entryPoint($id);
            $label = $kind . ' `' . $name . '`';
            $hops = \is_int($first['hops'] ?? null) ? $first['hops'] : 0;
            $strength = \is_string($first['strength'] ?? null) ? $first['strength'] : 'inferred';

            if (null === $seed) {
                $text = \sprintf('A change reaches %s. %s', $label, self::ASK);
            } elseif (Seed::ENTRY_POINT === $seed->origin) {
                $text = \sprintf('The definition of %s changed (%s, `%s:%d`). %s', $label, str_replace('_', ' ', substr($seed->change, \strlen('entry_point_'))), $seed->location->path, $seed->location->startLine, self::ASK);
            } else {
                $steps = \is_array($first['steps'] ?? null) ? $first['steps'] : [];
                // A file seed reaches a page through its layout handle, which is not a handler.
                $handler = Seed::FILE !== $seed->origin && \is_array($steps[0] ?? null) && \is_string($steps[0]['to'] ?? null) ? $steps[0]['to'] : null;
                $text = \sprintf(
                    '`%s` changed (%s, `%s:%d`) and %s reaches it in %d hop(s), %s evidence%s.%s %s',
                    Labels::shortSymbol($seed->node->display),
                    str_replace('_', ' ', $seed->change),
                    $seed->location->path,
                    $seed->location->startLine,
                    $label,
                    $hops,
                    $strength,
                    null === $handler || strtolower($handler) === strtolower($seed->node->display) ? '' : ', through its handler `' . Labels::shortSymbol($handler) . '`',
                    \count($paths) > 1 ? \sprintf(' %d other change(s) reach it too.', \count($paths) - 1) : '',
                    self::ASK,
                );
            }
            $questions[] = ['id' => 'q:' . $id, 'entry_point' => $id, 'seed' => $seed?->id, 'text' => $text];
        }

        return $questions;
    }
}
