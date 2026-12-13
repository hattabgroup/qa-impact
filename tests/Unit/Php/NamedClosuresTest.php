<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Php;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QaImpact\Index\Extraction\PhpExtractor;
use QaImpact\Php\FileAnalysis;
use QaImpact\Php\Internal\ClosureNamer;
use QaImpact\Php\PhpAnalysisFeatures;
use QaImpact\Php\PhpFileAnalyzer;
use QaImpact\Php\PhpFiles;
use QaImpact\Php\Reference;
use QaImpact\Php\Symbol;
use QaImpact\Php\SymbolKind;

/**
 * Named closures (ADR 0004, v0.2 stage L2.1): each closure is a symbol named from its parent and
 * anchor, its body is its own, and with the feature off nothing changes.
 */
#[CoversClass(ClosureNamer::class)]
#[CoversClass(PhpAnalysisFeatures::class)]
final class NamedClosuresTest extends TestCase
{
    private const string REV = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const string ROUTES = <<<'PHP'
        <?php
        use App\Users;
        use Illuminate\Support\Facades\Route;

        Route::get('/', function () {
            return 'welcome';
        });

        Route::prefix('admin')->middleware('auth')->group(function () {
            Route::get('/users', fn () => Users::all());
            Route::get('/users', fn () => 'again');
        });

        $handler = function () {
            return 1;
        };

        return ['boot' => static fn (int $x): int => $x];
        PHP;

    public function testEachClosureIsNamedFromItsParentAndAnchor(): void
    {
        $group = "closure:routes/web.php@prefix('admin')/middleware('auth')/group()";

        self::assertSame([
            "closure:routes/web.php@get('/')" => [5, 7],
            $group => [9, 12],
            "closure:{$group}@get('/users')" => [10, 10],
            "closure:{$group}@get('/users')#2" => [11, 11],
            'closure:routes/web.php@$handler' => [14, 16],
            "closure:routes/web.php@['boot']" => [18, 18],
        ], self::closures($this->analyze(self::ROUTES)));
    }

    public function testAClosureInAMethodIsNamedFromTheMethod(): void
    {
        $analysis = $this->analyze(<<<'PHP'
            <?php
            namespace App;

            class Report
            {
                public function rows(array $rows): array
                {
                    return array_map(fn (array $r): string => implode(',', $r), array_filter($rows, function ($r) {
                        return [] !== $r;
                    }));
                }
            }
            PHP, 'app/Report.php');

        self::assertSame(['closure:App\Report::rows()@array_map()', 'closure:App\Report::rows()@array_filter()'], array_keys(self::closures($analysis)));
    }

    public function testCodeInsideAClosureIsTheClosuresAndItsParentLinksToIt(): void
    {
        $references = array_map(
            static fn(Reference $r): string => \sprintf('%s -%s-> %s', $r->source->display, $r->kind->value, $r->target->display),
            $this->analyze(self::ROUTES)->references,
        );

        self::assertContains("routes/web.php -closure-> closure:routes/web.php@get('/')", $references);
        self::assertContains("closure:routes/web.php@prefix('admin')/middleware('auth')/group() -closure-> closure:closure:routes/web.php@prefix('admin')/middleware('auth')/group()@get('/users')", $references);
        self::assertContains("closure:closure:routes/web.php@prefix('admin')/middleware('auth')/group()@get('/users') -static_call-> App\\Users::all()", $references);
    }

    public function testAnEditInsideAClosureChangesThatClosureOnly(): void
    {
        $before = self::hashes($this->analyze(self::ROUTES));
        $after = self::hashes($this->analyze(str_replace("return 'welcome';", "return 'welcome back';", self::ROUTES)));

        self::assertSame(["closure:routes/web.php@get('/')"], array_keys(array_diff_assoc($after, $before)));
    }

    public function testAnEditOutsideTheClosuresChangesTheFileOnly(): void
    {
        $before = self::hashes($this->analyze(self::ROUTES));
        $after = self::hashes($this->analyze(str_replace("\$handler = function", "Route::fallback('/');\n\$handler = function", self::ROUTES)));

        self::assertSame(['file:routes/web.php'], array_keys(array_diff_assoc($after, $before)));
    }

    public function testASignatureChangeIsNotABodyChange(): void
    {
        $before = $this->analyze(self::ROUTES)->symbolsByKey()["closure:routes/web.php@['boot']"];
        $after = $this->analyze(str_replace('static fn (int $x): int => $x', 'static fn (int $x, int $y = 0): int => $x', self::ROUTES))->symbolsByKey()["closure:routes/web.php@['boot']"];

        self::assertNotSame($before->signatureHash, $after->signatureHash);
    }

    public function testWithTheFeatureOffNothingChanges(): void
    {
        $off = (new PhpFileAnalyzer())->analyze(self::ROUTES, self::REV, 'routes/web.php');

        self::assertSame([], self::closures($off));
        self::assertSame(['routes/web.php'], array_values(array_unique(array_map(static fn(Reference $r): string => $r->source->display, $off->references))));
        // As in v0.1, an edit inside a top-level closure is a change of the file.
        $edited = (new PhpFileAnalyzer())->analyze(str_replace("return 'welcome';", "return 'welcome back';", self::ROUTES), self::REV, 'routes/web.php');
        self::assertNotSame($off->symbols[0]->tokenHash, $edited->symbols[0]->tokenHash);
    }

    public function testTheExtractorIdNamesTheFeatureOnlyWhenItIsOn(): void
    {
        self::assertSame('php@' . PhpFileAnalyzer::VERSION, (new PhpExtractor())->id());
        self::assertSame('php@' . PhpFileAnalyzer::VERSION . '+closures', (new PhpExtractor(new PhpFiles(), new PhpFileAnalyzer(new PhpAnalysisFeatures(namedClosures: true))))->id());
        self::assertSame('+closures', PhpAnalysisFeatures::merge(new PhpAnalysisFeatures(), new PhpAnalysisFeatures(namedClosures: true))->suffix());
        self::assertSame('', PhpAnalysisFeatures::merge()->suffix());
    }

    private function analyze(string $code, string $path = 'routes/web.php'): FileAnalysis
    {
        return (new PhpFileAnalyzer(new PhpAnalysisFeatures(namedClosures: true)))->analyze($code, self::REV, $path);
    }

    /**
     * @return array<string, array{int, int}> closure name → start and end line
     */
    private static function closures(FileAnalysis $analysis): array
    {
        $closures = array_filter($analysis->symbols, static fn(Symbol $s): bool => SymbolKind::Closure === $s->kind);

        return array_combine(
            array_map(static fn(Symbol $s): string => $s->id->display, $closures),
            array_map(static fn(Symbol $s): array => [$s->startLine, $s->endLine], $closures),
        );
    }

    /**
     * @return array<string, string> symbol key → token hash
     */
    private static function hashes(FileAnalysis $analysis): array
    {
        return array_map(static fn(Symbol $s): string => $s->tokenHash, $analysis->symbolsByKey());
    }
}
