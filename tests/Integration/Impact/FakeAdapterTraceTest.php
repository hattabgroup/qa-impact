<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Impact;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\KindRegistry;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\Hop;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Impact\ReachedEntryPoint;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Report\MarkdownRenderer;
use QaImpact\Result\JsonWriter;
use QaImpact\Tests\Support\FakeAdapter;
use QaImpact\Tests\Support\SchemaAssert;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * A framework the core has never heard of, end to end (ADR 0002): a changed method reaches a
 * queued task only through the adapter's container binding, and the report names the job with the
 * adapter's label.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class FakeAdapterTraceTest extends TestCase
{
    public function testAChangeReachesAnUnknownKindThroughABindingAndRendersWithItsLabel(): void
    {
        $repo = FakeAdapter::writeProject(TempGitRepo::create());
        $base = $repo->commit('v1');
        $head = $repo->write('app/SmtpMailer.php', FakeAdapter::smtpMailer('Welcome'))->commit('v2');
        $adapter = FakeAdapter::reference();
        $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [$adapter]));

        $result = (new ImpactAnalyzer($service))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0);

        $reached = array_values(array_filter($result->reached, static fn(ReachedEntryPoint $r): bool => 'ep:task:SendWelcome' === $r->entryPoint->id));
        self::assertNotEmpty($reached);
        self::assertContains('fake_binding', array_map(static fn(Hop $h): string => $h->kind, $reached[0]->hops), 'only the binding links SmtpMailer to Mailer');

        $json = JsonWriter::encode($result);
        self::assertSame('1.2', $result->schemaVersion(), 'job is not a 1.1 kind');
        SchemaAssert::valid(SchemaAssert::RESULT, $json);
        $markdown = (new MarkdownRenderer(KindRegistry::of([$adapter])))->render(json_decode($json, true));
        self::assertStringContainsString('### queued task (1)', $markdown);
    }
}
