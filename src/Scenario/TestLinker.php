<?php

declare(strict_types=1);

namespace QaImpact\Scenario;

use QaImpact\Impact\Seed;
use QaImpact\Index\IndexReader;
use QaImpact\Index\Snapshot;
use QaImpact\Model\Strength;

/**
 * Links automated tests to a change, only through a relationship the index can show:
 *
 *   references_change  a test class (under a Test/ or tests/ directory) statically references a
 *                      changed symbol, its class or the class's constructor; strength is that of
 *                      the reference;
 *   declared           a matched scenario lists the test in `tests:` (a PHPUnit class is looked up
 *                      in the index; when it also references the change it is references_change).
 *
 * No name-similarity guesses: `FooTest` is not linked to `Foo` unless it references it.
 */
final class TestLinker
{
    private const string TEST_PATH = '#(^|/)(Test|Tests|tests)/#';

    private const array REFERENCE_KINDS = ['call', 'static_call', 'new', 'const_fetch', 'function_call', 'extends', 'implements', 'uses_trait'];

    private const int REFERENCES_SHOWN = 5;

    /**
     * @param array<string, Snapshot> $snapshots side → snapshot
     */
    public function __construct(
        private readonly IndexReader $reader,
        private readonly array $snapshots,
    ) {}

    /**
     * @param list<Seed>          $seeds
     * @param list<ScenarioMatch> $matches
     *
     * @return array{list<array<string, mixed>>, array<string, list<string>>} test rows sorted by id; scenario id → test ids
     */
    public function link(array $seeds, array $matches): array
    {
        /** @var array<string, array<string, mixed>> $tests */
        $tests = [];
        foreach ($seeds as $seed) {
            if (Seed::SYMBOL !== $seed->origin) {
                continue;
            }
            $snapshot = $this->snapshots[$seed->side];
            foreach (self::keys($seed->node->key) as $key) {
                foreach ($this->reader->callersOf($snapshot, $key, self::REFERENCE_KINDS) as $edge) {
                    if (1 !== preg_match(self::TEST_PATH, $edge->location->path)) {
                        continue;
                    }
                    $class = self::classOf($edge->source->display);
                    $id = 'test:phpunit:' . $class;
                    $tests[$id] ??= self::row($id, 'phpunit', $class, 'references_change', $edge->location->path);
                    $tests[$id]['strength'] = Strength::Proven === $edge->strength || 'proven' === $tests[$id]['strength'] ? 'proven' : 'inferred';
                    $tests[$id]['references'][] = ['from' => $edge->source->display, 'symbol' => $edge->target->display, 'kind' => $edge->kind, 'strength' => $edge->strength->value, 'rev' => $edge->location->rev, 'path' => $edge->location->path, 'line' => $edge->location->startLine];
                }
            }
        }

        $byScenario = [];
        foreach ($matches as $match) {
            foreach ($match->scenario->tests as $declared) {
                $isPhpunit = 'phpunit' === strtolower($declared['type']);
                $id = 'test:' . ($isPhpunit ? 'phpunit' : $declared['type']) . ':' . $declared['ref'];
                $existing = $this->find($tests, $id);
                if (null === $existing) {
                    $existing = $id;
                    $tests[$id] = self::row($id, $isPhpunit ? 'phpunit' : $declared['type'], $declared['ref'], 'declared', null);
                    $tests[$id]['indexed'] = $isPhpunit ? $this->indexed($declared['ref']) : null;
                }
                $tests[$existing]['declared_by'][] = 'scn:' . $match->scenario->id;
                $byScenario[$match->scenario->id][] = $existing;
            }
        }

        foreach ($tests as $id => $test) {
            $references = \is_array($test['references']) ? $test['references'] : [];
            usort($references, static fn(array $a, array $b): int => [$a['path'], $a['line'], $a['symbol']] <=> [$b['path'], $b['line'], $b['symbol']]);
            $tests[$id]['reference_count'] = \count($references);
            $tests[$id]['references'] = \array_slice(array_values(array_unique($references, \SORT_REGULAR)), 0, self::REFERENCES_SHOWN);
            $declaredBy = \is_array($test['declared_by']) ? array_values(array_unique($test['declared_by'])) : [];
            sort($declaredBy);
            $tests[$id]['declared_by'] = $declaredBy;
        }
        ksort($tests, \SORT_STRING);

        return [array_values($tests), array_map(static fn(array $ids): array => array_values(array_unique($ids)), $byScenario)];
    }

    /**
     * The changed symbol, its class and the class's constructor.
     *
     * @return list<string>
     */
    private static function keys(string $key): array
    {
        $separator = strpos($key, '::');
        $class = false === $separator ? $key : substr($key, 0, $separator);

        return array_values(array_unique([$key, $class, $class . '::__construct()']));
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(string $id, string $type, string $ref, string $link, ?string $path): array
    {
        return ['id' => $id, 'type' => $type, 'ref' => $ref, 'link' => $link, 'strength' => 'references_change' === $link ? 'inferred' : null, 'indexed' => 'references_change' === $link ? true : null, 'path' => $path, 'reference_count' => 0, 'references' => [], 'declared_by' => []];
    }

    /**
     * @param array<string, array<string, mixed>> $tests
     */
    private function find(array $tests, string $id): ?string
    {
        foreach (array_keys($tests) as $existing) {
            if (strtolower($existing) === strtolower($id)) {
                return $existing;
            }
        }

        return null;
    }

    private function indexed(string $class): bool
    {
        foreach ($this->snapshots as $snapshot) {
            if ([] !== $this->reader->findSymbol($snapshot, strtolower(ltrim($class, '\\')))) {
                return true;
            }
        }

        return false;
    }

    private static function classOf(string $display): string
    {
        $separator = strpos($display, '::');

        return false === $separator ? $display : substr($display, 0, $separator);
    }
}
