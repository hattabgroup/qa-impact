<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Php;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QaImpact\Index\Extraction\PhpExtractor;
use QaImpact\Php\FileAnalysis;
use QaImpact\Php\Internal\ReferenceCollector;
use QaImpact\Php\PhpAnalysisFeatures;
use QaImpact\Php\PhpFileAnalyzer;
use QaImpact\Php\PhpFiles;
use QaImpact\Php\Reference;
use QaImpact\Php\ReferenceKind;
use QaImpact\Php\UnresolvedReference;

/**
 * Container resolution (v0.2 stage L2.2): a service resolved by its class evaluates to that class,
 * a computed id is unresolved (`container_resolution`), and with the feature off nothing changes.
 */
#[CoversClass(ReferenceCollector::class)]
#[CoversClass(PhpAnalysisFeatures::class)]
final class ContainerResolutionTest extends TestCase
{
    private const string REV = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const string PROVIDER = <<<'PHP'
        <?php
        namespace App\Providers;

        use App\Billing\Gateway;
        use App\Mail\Mailer;
        use Illuminate\Support\Facades\App;

        class Boot
        {
            public function run(string $id): void
            {
                app(Mailer::class)->send();
                resolve(Gateway::class)->charge();
                app()->make(Mailer::class)->queue();
                App::make(Gateway::class)->refund();
                $this->app->make('App\Billing\Gateway')->void();

                $mailer = app(Mailer::class);
                $mailer->later();

                app($id)->handle();
                $this->app->make($id);
                app('cache')->forget();
            }
        }
        PHP;

    public function testAResolutionByClassEvaluatesToThatClass(): void
    {
        $calls = array_map(
            static fn(Reference $r): string => $r->target->display . ' ' . $r->strength->value . ' ' . $r->via,
            array_values(array_filter($this->analyze(self::PROVIDER)->references, static fn(Reference $r): bool => ReferenceKind::Call === $r->kind)),
        );

        self::assertSame([
            'App\Mail\Mailer::send() inferred container resolution',
            'App\Billing\Gateway::charge() inferred container resolution',
            'App\Mail\Mailer::queue() inferred container resolution',
            'App\Billing\Gateway::refund() inferred container resolution',
            'App\Billing\Gateway::void() inferred container resolution',
            'App\Mail\Mailer::later() inferred variable $mailer',
        ], $calls);
    }

    public function testAComputedIdIsUnresolvedOnceAndMakeIsNotAnUnknownCall(): void
    {
        $unresolved = array_map(
            static fn(UnresolvedReference $u): string => $u->reason->value . ' ' . $u->expression . ' ' . ($u->member ?? '-'),
            $this->analyze(self::PROVIDER)->unresolved,
        );

        self::assertSame([
            'container_resolution app($id)->handle() handle',
            'container_resolution $this->app->make($id) -',
            "container_resolution app('cache')->forget() forget",
        ], $unresolved);
    }

    public function testWithTheFeatureOffNothingChanges(): void
    {
        $off = (new PhpFileAnalyzer())->analyze(self::PROVIDER, self::REV, 'app/Providers/Boot.php');

        self::assertSame([], array_values(array_filter($off->references, static fn(Reference $r): bool => ReferenceKind::Call === $r->kind)));
        self::assertNotContains('container_resolution', array_map(static fn(UnresolvedReference $u): string => $u->reason->value, $off->unresolved));
    }

    public function testTheExtractorIdNamesTheFeature(): void
    {
        $both = new PhpAnalysisFeatures(namedClosures: true, containerResolution: true);

        self::assertSame('php@' . PhpFileAnalyzer::VERSION . '+container', (new PhpExtractor(new PhpFiles(), new PhpFileAnalyzer(new PhpAnalysisFeatures(containerResolution: true))))->id());
        self::assertSame('+closures+container', $both->suffix());
        self::assertSame('+closures+container', PhpAnalysisFeatures::merge(new PhpAnalysisFeatures(namedClosures: true), new PhpAnalysisFeatures(containerResolution: true))->suffix());
    }

    private function analyze(string $code): FileAnalysis
    {
        return (new PhpFileAnalyzer(new PhpAnalysisFeatures(containerResolution: true)))->analyze($code, self::REV, 'app/Providers/Boot.php');
    }
}
