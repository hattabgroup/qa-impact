<?php

declare(strict_types=1);

namespace QaImpact\Scenario;

use QaImpact\Coverage\CoverageMap;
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
 *                      in the index; when it also references the change it is references_change);
 *   covers_change      with test coverage (tests.coverage_xml), a test executed a line of a changed
 *                      symbol at the head revision; strength is proven, since the run shows it. A test
 *                      linked another way keeps its link and gets the executions as extra evidence.
 *
 * No name-similarity guesses: `FooTest` is not linked to `Foo` unless it references it.
 */
final class TestLinker
{
    private const string TEST_PATH = '#(^|/)(Test|Tests|tests)/#';

    private const array REFERENCE_KINDS = ['call', 'static_call', 'new', 'const_fetch', 'function_call', 'extends', 'implements', 'uses_trait'];

    private const int REFERENCES_SHOWN = 5;

    private const int EXECUTIONS_SHOWN = 5;

    /**
     * @param array<string, Snapshot> $snapshots side → snapshot
     */
    public function __construct(
        private readonly IndexReader $reader,
        private readonly array $snapshots,
        private readonly ?CoverageMap $coverage = null,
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

        $this->linkCoverage($seeds, $tests);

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
            if (\array_key_exists('executions', $test)) {
                $executions = \is_array($test['executions']) ? array_values(array_unique($test['executions'], \SORT_REGULAR)) : [];
                usort($executions, static fn(array $a, array $b): int => [$a['path'], $a['symbol'], $a['test']] <=> [$b['path'], $b['symbol'], $b['test']]);
                // After declared_by, count first (as reference_count before references).
                unset($tests[$id]['executions']);
                $tests[$id]['execution_count'] = \count($executions);
                $tests[$id]['executions'] = \array_slice($executions, 0, self::EXECUTIONS_SHOWN);
            }
        }
        ksort($tests, \SORT_STRING);

        return [array_values($tests), array_map(static fn(array $ids): array => array_values(array_unique($ids)), $byScenario)];
    }

    /**
     * Links the tests that executed a changed symbol at the head revision. Base-side seeds (removed
     * code, old signatures) are skipped: the coverage was measured on the head.
     *
     * @param list<Seed>                          $seeds
     * @param array<string, array<string, mixed>> $tests
     */
    private function linkCoverage(array $seeds, array &$tests): void
    {
        if (null === $this->coverage || $this->coverage->isEmpty()) {
            return;
        }
        foreach ($seeds as $seed) {
            if (Seed::SYMBOL !== $seed->origin || 'head' !== $seed->side) {
                continue;
            }
            $location = $seed->location;
            foreach ($this->coverage->testsFor($location->path, $location->startLine, $location->endLine ?? $location->startLine) as $name) {
                [$type, $ref] = self::testOf($name);
                $id = $this->find($tests, 'test:' . $type . ':' . $ref);
                if (null === $id) {
                    $id = 'test:' . $type . ':' . $ref;
                    $tests[$id] = self::row($id, $type, $ref, 'covers_change', null);
                    $tests[$id]['strength'] = 'proven';
                    [$tests[$id]['indexed'], $tests[$id]['path']] = 'phpunit' === $type ? $this->located($ref) : [null, null];
                }
                $tests[$id]['executions'][] = ['test' => $name, 'symbol' => $seed->node->display, 'rev' => $location->rev, 'path' => $location->path, 'lines' => $location->lines()];
            }
        }
    }

    /**
     * A PHPUnit test name (`Acme\FooTest::testBar`, `…::testBar with data set #1`, `…::testBar#1`) is
     * its class; a name without `::` is a .phpt file.
     *
     * @return array{string, string} type and ref
     */
    private static function testOf(string $name): array
    {
        $separator = strpos($name, '::');

        return false === $separator ? ['phpt', $name] : ['phpunit', ltrim(substr($name, 0, $separator), '\\')];
    }

    /**
     * Whether a test class is in the index, and its file at the head (else base) revision.
     *
     * @return array{bool, string|null}
     */
    private function located(string $class): array
    {
        foreach (['head', 'base'] as $side) {
            if (!isset($this->snapshots[$side])) {
                continue;
            }
            $found = $this->reader->findSymbol($this->snapshots[$side], strtolower(ltrim($class, '\\')));
            if ([] !== $found) {
                return [true, $found[0]->location->path];
            }
        }

        return [false, null];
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
