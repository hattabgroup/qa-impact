<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Impact;

use PHPUnit\Framework\TestCase;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Impact\Truncation;

final class CollapseTruncationsTest extends TestCase
{
    public function testKeepsEveryRowUpToTheLimit(): void
    {
        $rows = [new Truncation('A::busy()', 'max_depth', 3, 0, 'sym:a@head', 'head'), new Truncation('A::busy()', 'max_depth', 3, 0, 'sym:b@head', 'head')];

        self::assertSame($rows, ImpactAnalyzer::collapseTruncations($rows, 2));
    }

    public function testListsEachPlaceOncePastTheLimit(): void
    {
        $rows = [
            new Truncation('A::busy()', 'max_depth', 3, 0, 'sym:a@base', 'base'),
            new Truncation('A::busy()', 'max_depth', 3, 0, 'sym:a@head', 'head'),
            new Truncation('B::wide()', 'max_fanout', 300, 200, 'sym:a@head', 'head'),
            new Truncation('A::busy()', 'max_depth', 3, 0, 'sym:b@head', 'head'),
            new Truncation('B::wide()', 'max_fanout', 300, 200, 'sym:b@head', 'head'),
        ];

        $places = ImpactAnalyzer::collapseTruncations($rows, 4);

        self::assertSame([$rows[0], $rows[1], $rows[2]], $places);
    }
}
