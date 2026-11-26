<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Scenario;

use PHPUnit\Framework\TestCase;
use QaImpact\Impact\ReachedSymbol;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;
use QaImpact\Scenario\Catalog;
use QaImpact\Scenario\Matcher;
use QaImpact\Scenario\Scenario;
use QaImpact\Scenario\ScenarioMatch;
use QaImpact\Scenario\Selector;

final class MatcherTest extends TestCase
{
    public function testAModuleMatchesOnlyWhenTheChangeTouchesItOrReachesItsEntryPoints(): void
    {
        $modules = [
            ['name' => 'Acme_Changed', 'reasons' => ['changed']],
            ['name' => 'Acme_Templates', 'reasons' => ['module_level_file']],
            ['name' => 'Acme_Api', 'reasons' => ['reached', 'entry_point']],
            ['name' => 'Acme_Between', 'reasons' => ['reached']],
        ];

        $matches = (new Matcher())->match(self::catalog(['module' => 'Acme_*']), [], [], $modules);

        self::assertSame(['module:Acme_Api', 'module:Acme_Changed', 'module:Acme_Templates'], array_column($matches[0]->matches, 'finding'));
    }

    public function testBestEvidenceFirstAndEntryPointsBeforeSymbols(): void
    {
        $entryPoints = [
            ['id' => 'ep:rest:GET:/V1/a', 'strength' => 'inferred', 'hops' => 3, 'paths' => [['seed' => 's1']]],
            ['id' => 'ep:rest:GET:/V1/b', 'strength' => 'proven', 'hops' => 5, 'paths' => [['seed' => 's1']]],
        ];
        $symbols = ['acme\x::m()' => new ReachedSymbol(SymbolId::method('Acme\X', 'm'), Strength::Inferred, 1, 's1')];

        $match = (new Matcher())->match(self::catalog(['rest' => '/V1/*'], ['symbol' => 'Acme\X::m']), $entryPoints, $symbols, [])[0];

        self::assertSame(['ep:rest:GET:/V1/b', 'ep:rest:GET:/V1/a', 'sym:Acme\X::m()'], array_column($match->matches, 'finding'));
        self::assertSame('proven', $match->strength());
        self::assertSame(['ep:rest:GET:/V1/b', 'ep:rest:GET:/V1/a'], $match->coveredEntryPoints(), 'a symbol match covers no entry point');
    }

    public function testNothingReachedMeansNoMatch(): void
    {
        self::assertSame([], (new Matcher())->match(self::catalog(['cron' => 'x'], ['symbol' => 'Acme\X'], ['module' => 'Acme_X']), [], [], []));
        self::assertSame(['proven', 'inferred', 'module'], ScenarioMatch::STRENGTHS);
    }

    /**
     * @param array<string, string> ...$selectors one selector each
     */
    private static function catalog(array ...$selectors): Catalog
    {
        $parsed = [];
        foreach (array_values($selectors) as $i => $selector) {
            $parsed[] = Selector::parse((string) array_key_first($selector), (string) reset($selector), $i + 1);
        }

        return new Catalog([new Scenario('S-1', 'Title', null, 'high', false, $parsed, [], [], [], 'qa.yml', 1)], []);
    }
}
