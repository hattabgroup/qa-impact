<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Impact;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Magento\MagentoAdapter;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Result\JsonWriter;
use QaImpact\Tests\Support\AcmeGreetingFixture;
use QaImpact\Tests\Support\SchemaAssert;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * A new class inherits the plugins declared on the types it implements: Magento's plugins on
 * ActionInterface reach every new controller. The plugin declaration did not change, so neither did
 * the configuration; the new class's own code is what changed.
 */
#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class InheritedPluginTest extends TestCase
{
    private const string G = AcmeGreetingFixture::GREETING;

    public function testANewClassInheritingAPluginIsNoConfigurationChange(): void
    {
        $repo = AcmeGreetingFixture::create();
        $base = trim($repo->git('rev-parse', 'HEAD'));
        $head = $repo->write(self::G . '/Model/LoudGreeter.php', self::loudGreeter())->commit('loud greeter');

        $doc = self::analyze($repo, $base, $head);

        self::assertSame([], $doc['config_changes'], 'acme_logging on GreeterInterface (etc/di.xml, unchanged) now also intercepts LoudGreeter::greet()');
        self::assertSame([], array_values(array_filter(array_column($doc['seeds'], 'id'), static fn(string $id): bool => str_starts_with($id, 'cfg:'))));
        self::assertContains('sym:Acme\Greeting\Model\LoudGreeter::greet()@head', array_column($doc['seeds'], 'id'), 'the new code is what is traced');
    }

    public function testAPluginTheRangeDeclaresOnANewClassStaysAChange(): void
    {
        $repo = AcmeGreetingFixture::create();
        $base = trim($repo->git('rev-parse', 'HEAD'));
        $di = $repo->read(self::G . '/etc/di.xml');
        $head = $repo->write(self::G . '/Model/LoudGreeter.php', self::loudGreeter())
            ->write(self::G . '/etc/di.xml', str_replace('</config>', "    <type name=\"Acme\\Greeting\\Model\\LoudGreeter\">\n        <plugin name=\"acme_loud_audit\" type=\"Acme\\Greeting\\Plugin\\LoggingPlugin\"/>\n    </type>\n</config>", $di))
            ->commit('loud greeter, audited');

        $doc = self::analyze($repo, $base, $head);

        self::assertNotSame([], $doc['config_changes'], 'etc/di.xml changed: its plugins, the inherited one included, are changes of this range');
        self::assertSame(['added'], array_values(array_unique(array_column($doc['config_changes'], 'change'))));
    }

    private static function loudGreeter(): string
    {
        return "<?php\n\nnamespace Acme\\Greeting\\Model;\n\nuse Acme\\Greeting\\Api\\GreeterInterface;\n\nclass LoudGreeter implements GreeterInterface\n{\n    public function greet(string \$name): string\n    {\n        return strtoupper('Hello ' . \$name);\n    }\n}\n";
    }

    /**
     * @return array<string, mixed>
     */
    private static function analyze(TempGitRepo $repo, string $base, string $head): array
    {
        $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new MagentoAdapter()]));
        $json = JsonWriter::encode((new ImpactAnalyzer($service))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0));
        SchemaAssert::valid(SchemaAssert::RESULT, $json);
        $doc = json_decode($json, true);
        \assert(\is_array($doc));

        return $doc;
    }
}
