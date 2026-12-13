<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Php;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QaImpact\Php\Ast\Literal;
use QaImpact\Php\Ast\PhpAst;
use QaImpact\Php\Ast\ScopeTracker;
use QaImpact\Php\PhpAnalysisFeatures;
use QaImpact\Php\PhpFileAnalyzer;
use QaImpact\Php\Reference;
use QaImpact\Php\Symbol;
use QaImpact\Php\SymbolKind;
use QaImpact\Php\UnresolvedReference;

/**
 * The extractor AST API (v0.2 stage L2.3): one parse per file, shared by the PHP extractor and the
 * adapters' extractors, which agree on symbol names.
 */
#[CoversClass(PhpAst::class)]
#[CoversClass(ScopeTracker::class)]
#[CoversClass(Literal::class)]
final class PhpAstTest extends TestCase
{
    private const string REV = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const string CODE = <<<'PHP'
        <?php
        namespace App;

        use App\Jobs\Notify;
        use Illuminate\Support\Facades\Route;

        Route::get('/', fn () => Page::render());

        Route::middleware(['auth', 'verified'])->group(function () {
            Route::post('/orders', [OrderController::class, 'store']);
            Notify::dispatch();
        });

        function helper(): void
        {
            new Notify();
        }

        class Report
        {
            public function rows(): array
            {
                $writer = new class {
                    public function write(): void
                    {
                        Page::render();
                    }
                };

                return array_map(function ($row) {
                    return Page::format($row);
                }, []);
            }
        }
        PHP;

    public function testAFileIsParsedOncePerContentAndPath(): void
    {
        $ast = PhpAst::parse(self::CODE, 'routes/web.php');

        self::assertSame($ast, PhpAst::parse(self::CODE, 'routes/web.php'));
        self::assertNotSame($ast, PhpAst::parse(self::CODE, 'routes/api.php'));
        self::assertTrue($ast->ok());
    }

    public function testAFileWithErrorsHasNoTree(): void
    {
        $syntax = PhpAst::parse("<?php\nfunction (\n", 'broken.php');
        self::assertFalse($syntax->ok());
        self::assertSame([], $syntax->stmts);
        self::assertNotEmpty($syntax->errors);

        $imports = PhpAst::parse("<?php\nuse A\\X;\nuse B\\X;\n", 'imports.php');
        self::assertFalse($imports->ok(), 'conflicting imports are a name error');
    }

    public function testTheScopeOfEachCallIsTheSourceThePhpExtractorRecords(): void
    {
        $analysis = (new PhpFileAnalyzer(new PhpAnalysisFeatures(namedClosures: true)))->analyze(self::CODE, self::REV, 'routes/web.php');
        $sources = [];
        foreach ($analysis->references as $reference) {
            if (\in_array($reference->kind->value, ['call', 'static_call', 'new', 'function_call'], true)) {
                $sources[$reference->line][] = $reference->source->display;
            }
        }
        foreach ($analysis->unresolved as $unresolved) {
            $sources[$unresolved->line][] = $unresolved->source->display;
        }

        $scopes = [];
        PhpAst::parse(self::CODE, 'routes/web.php')->walk(static function (Node $node, ScopeTracker $scope) use (&$scopes): void {
            if ($node instanceof Expr\StaticCall || $node instanceof Expr\New_ || $node instanceof Expr\FuncCall || $node instanceof Expr\MethodCall) {
                $scopes[$node->getStartLine()][] = $scope->symbol()->display;
            }
        });

        self::assertNotEmpty($sources);
        foreach ($sources as $line => $displays) {
            self::assertContains($displays[0], $scopes[$line] ?? [], 'line ' . $line);
        }
        self::assertSame("closure:routes/web.php@middleware(['auth', 'verified'])/group()", $scopes[11][0] ?? null, 'a call inside the group closure');
        self::assertSame('App\Report::rows()', $scopes[26][0] ?? null, 'code of an anonymous class belongs to the method around it');
    }

    public function testClosureNamesAreTheClosureSymbolsOfThePhpExtractor(): void
    {
        $analysis = (new PhpFileAnalyzer(new PhpAnalysisFeatures(namedClosures: true)))->analyze(self::CODE, self::REV, 'routes/web.php');
        $symbols = array_values(array_map(static fn(Symbol $s): string => $s->id->display, array_filter($analysis->symbols, static fn(Symbol $s): bool => SymbolKind::Closure === $s->kind)));

        $ast = PhpAst::parse(self::CODE, 'routes/web.php');
        $closures = array_map(static fn(Node $c): ?string => PhpAst::closureName($c)?->display, [...$ast->find(Expr\Closure::class), ...$ast->find(Expr\ArrowFunction::class)]);

        sort($symbols);
        sort($closures);
        self::assertSame($symbols, $closures);
        self::assertContains("closure:routes/web.php@get('/')", $closures);
    }

    public function testLiterals(): void
    {
        $ast = PhpAst::parse(self::CODE, 'routes/web.php');
        $calls = [];
        foreach ($ast->find(Expr\StaticCall::class) as $call) {
            if ($call->name instanceof Node\Identifier) {
                $calls[$call->name->toString()] = $call->getArgs();
            }
        }

        self::assertSame('/', Literal::string($calls['get'][0]->value));
        self::assertSame(['auth', 'verified'], Literal::strings($calls['middleware'][0]->value));
        $action = $calls['post'][1]->value;
        self::assertInstanceOf(Expr\Array_::class, $action);
        self::assertSame('App\OrderController', Literal::className($action->items[0]->value));
        self::assertNull(Literal::strings($action), 'not every item is a string');
        self::assertSame("'/orders'", Literal::render($calls['post'][0]->value));
        self::assertNull(Literal::string($action));
        self::assertSame("[OrderController::class, 'store']", Literal::render($action));
        self::assertSame("['auth', 'verified']", Literal::render($calls['middleware'][0]->value));
    }

    public function testAnalysingTheSameFileTwiceGivesTheSameResult(): void
    {
        $code = "<?php\nclass Boot\n{\n    public function run(\$id): void\n    {\n        app(\$id)->handle();\n    }\n}\n";
        $analyzer = new PhpFileAnalyzer(new PhpAnalysisFeatures(containerResolution: true));

        $first = $analyzer->analyze($code, self::REV, 'Boot.php');
        $second = $analyzer->analyze($code, self::REV, 'Boot.php');

        self::assertEquals($first, $second, 'the shared tree is not changed by an analysis');
        self::assertSame(['container_resolution'], array_map(static fn(UnresolvedReference $u): string => $u->reason->value, $second->unresolved));
        self::assertSame([], array_values(array_filter($second->references, static fn(Reference $r): bool => 'call' === $r->kind->value)));
    }
}
