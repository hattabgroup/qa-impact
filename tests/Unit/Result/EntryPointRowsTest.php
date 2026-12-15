<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Result;

use PHPUnit\Framework\TestCase;
use QaImpact\Ci\Delivery;
use QaImpact\Ci\Deployment;
use QaImpact\Impact\Hop;
use QaImpact\Impact\ReachedEntryPoint;
use QaImpact\Impact\Seed;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Model\SourceLocation;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;
use QaImpact\Result\AnalysisResult;

/**
 * A change that reaches most of a code base from hundreds of seeds (a whole module moved or
 * deleted) wrote one full path per seed and entry point: gigabytes of JSON. Past
 * AnalysisResult::MAX_PATHS, each entry point lists its shortest few.
 */
final class EntryPointRowsTest extends TestCase
{
    public function testListsEveryPathWhenThereAreFewEnough(): void
    {
        $rows = AnalysisResult::entryPointRows(self::reached(seeds: 3, entryPoints: 4));

        self::assertCount(4, $rows);
        foreach ($rows as $row) {
            self::assertCount(3, $row['paths']);
        }
    }

    public function testListsTheShortestPathsOfEachEntryPointPastTheLimit(): void
    {
        $seeds = intdiv(AnalysisResult::MAX_PATHS, 10) + 1;
        $reached = self::reached(seeds: $seeds, entryPoints: 10);
        self::assertTrue(AnalysisResult::pathsCapped(\count($reached)));

        $rows = AnalysisResult::entryPointRows($reached);

        self::assertCount(10, $rows);
        foreach ($rows as $row) {
            self::assertCount(AnalysisResult::PATHS_PER_ENTRY_POINT, $row['paths']);
            // The last seed reaches every entry point in one hop: its path stays first, as uncapped.
            self::assertSame(self::seedId($seeds - 1), $row['paths'][0]['seed']);
            self::assertSame(1, $row['hops']);
            // Strength and sides still count every path: only the seed on the base side is proven.
            self::assertSame('proven', $row['strength']);
            self::assertSame(['base', 'head'], $row['sides']);
        }
    }

    public function testMergeRequestsCountPathsTheRowsLeaveOut(): void
    {
        $seeds = intdiv(AnalysisResult::MAX_PATHS, 10) + 1;
        $reached = self::reached(seeds: $seeds, entryPoints: 10);
        $listed = array_merge([], ...array_map(static fn(array $row): array => array_column($row['paths'], 'seed'), AnalysisResult::entryPointRows($reached)));
        self::assertNotContains(self::seedId(5), $listed);

        $deployment = new Deployment('dev', [new Delivery('mr:shop!5', 'shop!5', 'TICKET-5', 'Seed 5', ['abc'], [self::path(5)])]);
        $seeds = [];
        foreach ($reached as $path) {
            $seeds[$path->seed->id] = $path->seed;
        }
        $row = $deployment->toArray(array_values($seeds), $reached, [], [])['deliveries'][0];

        self::assertCount(10, $row['entry_points']);
    }

    /**
     * Every seed reaches every entry point. Seed i's path has 2 hops, the last seed's has 1; only
     * seed 0 is on the base side and proven.
     *
     * @return list<ReachedEntryPoint>
     */
    private static function reached(int $seeds, int $entryPoints): array
    {
        $reached = [];
        for ($e = 0; $e < $entryPoints; ++$e) {
            $target = SymbolId::method('Acme\Shop\Controller\Page' . $e, 'execute');
            $ep = new EntryPoint('ep:http:frontend:page/' . $e, 'http', 'frontend', $target, Strength::Proven, null, 'Acme_Shop', self::location('etc/frontend/routes.xml'));
            for ($s = 0; $s < $seeds; ++$s) {
                $proven = 0 === $s;
                $seed = new Seed(self::seedId($s), Seed::SYMBOL, SymbolId::method('Acme\Shop\Model\Thing' . $s, 'run'), $proven ? 'base' : 'head', '*', 'body_changed', self::location(self::path($s)));
                $hops = [new Hop(SymbolId::fromStored($ep->id, $ep->id), $target, 'entry_point', Strength::Proven, 'frontend', null, self::location('etc/frontend/routes.xml'))];
                if ($s !== $seeds - 1) {
                    $hops[] = new Hop($target, $seed->node, 'call', $proven ? Strength::Proven : Strength::Inferred, '*', null, self::location('Controller/Page' . $e . '.php'));
                }
                $reached[] = new ReachedEntryPoint($ep, $seed, $hops, 0);
            }
        }

        return $reached;
    }

    private static function seedId(int $seed): string
    {
        return 'sym:Acme\Shop\Model\Thing' . $seed . '::run()@' . (0 === $seed ? 'base' : 'head');
    }

    private static function path(int $seed): string
    {
        return 'app/code/Acme/Shop/Model/Thing' . $seed . '.php';
    }

    private static function location(string $path): SourceLocation
    {
        return new SourceLocation(str_repeat('a', 40), $path, 1);
    }
}
