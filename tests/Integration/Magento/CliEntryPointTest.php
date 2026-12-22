<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Magento;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Magento\MagentoAdapter;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Result\JsonWriter;
use QaImpact\Tests\Support\AcmeGreetingFixture;
use QaImpact\Tests\Support\SchemaAssert;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * bin/magento commands are the items of CommandListInterface's "commands" argument in a global
 * di.xml. Before 0.2.4 they were no entry points: a change reached by a command only had its
 * trace climb into Symfony Console and every tool built on it (Composer, PsySH …).
 */
#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class CliEntryPointTest extends TestCase
{
    private const string G = AcmeGreetingFixture::GREETING;

    public function testCommandListItemsAreEntryPointsNamedByTheirClass(): void
    {
        $repo = self::project('Hello');
        $service = self::service($repo);
        $snapshot = $service->build($service->resolve('HEAD'))->snapshot;

        $commands = array_values(array_filter(
            array_map(
                static fn(EntryPoint $ep): string => \sprintf('%s → %s [%s, %s] %s:%d | %s', $ep->id, $ep->target->display, $ep->area, $ep->strength->value, $ep->location->path, $ep->location->startLine, $ep->via),
                $service->reader()->entryPoints($snapshot),
            ),
            static fn(string $row): bool => str_starts_with($row, 'ep:cli:'),
        ));

        self::assertSame([
            'ep:cli:acme:greet → Acme\Greeting\Console\Greet::execute() [global, inferred] ' . self::G . '/etc/di.xml:18 | bin/magento command list item "acme_greet"',
            'ep:cli:acme_nameless → Acme\Greeting\Console\Nameless::execute() [global, inferred] ' . self::G . '/etc/di.xml:19 | bin/magento command list item "acme_nameless"; the class names no command, so the item name stands in',
        ], $commands);
    }

    public function testAChangeACommandRunsReachesTheCommand(): void
    {
        $repo = self::project('Hello');
        $base = trim($repo->git('rev-parse', 'HEAD'));
        $head = $repo->write(self::G . '/Model/Shouter.php', self::shouter('Hey'))->commit('shout');

        $result = (new ImpactAnalyzer(self::service($repo)))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0);
        $json = JsonWriter::encode($result);
        SchemaAssert::valid(SchemaAssert::RESULT, $json);
        $doc = json_decode($json, true);

        self::assertSame('complete', $doc['status']);
        self::assertSame(['ep:cli:acme:greet'], array_column($doc['entry_points'], 'id'));
        self::assertSame('1.2', $doc['schema_version'], 'cli is a kind of schema 1.2 (ADR 0005)');
    }

    private static function project(string $shout): TempGitRepo
    {
        $repo = AcmeGreetingFixture::create();
        $di = $repo->read(self::G . '/etc/di.xml');
        $repo->write(self::G . '/etc/di.xml', str_replace('</config>', <<<'XML'
                <type name="Magento\Framework\Console\CommandListInterface">
                    <arguments>
                        <argument name="commands" xsi:type="array">
                            <item name="acme_greet" xsi:type="object">Acme\Greeting\Console\Greet</item>
                            <item name="acme_nameless" xsi:type="object">Acme\Greeting\Console\Nameless</item>
                        </argument>
                    </arguments>
                </type>
            </config>
            XML, $di));
        $repo->write(self::G . '/Model/Shouter.php', self::shouter($shout));
        $repo->write(self::G . '/Console/Greet.php', <<<'PHP'
            <?php
            namespace Acme\Greeting\Console;

            use Acme\Greeting\Model\Shouter;
            use Symfony\Component\Console\Command\Command;

            class Greet extends Command
            {
                private const NAME = 'acme:greet';

                public function __construct(private Shouter $shouter)
                {
                    parent::__construct();
                }

                protected function configure()
                {
                    $this->setName(self::NAME);
                }

                protected function execute($input, $output): int
                {
                    $output->writeln($this->shouter->shout('world'));

                    return 0;
                }
            }

            PHP);
        $repo->write(self::G . '/Console/Nameless.php', "<?php\nnamespace Acme\\Greeting\\Console;\n\nclass Nameless extends \\Symfony\\Component\\Console\\Command\\Command\n{\n    protected function execute(\$input, \$output): int\n    {\n        return 0;\n    }\n}\n");
        $repo->commit('commands');

        return $repo;
    }

    private static function shouter(string $word): string
    {
        return "<?php\nnamespace Acme\\Greeting\\Model;\n\nclass Shouter\n{\n    public function shout(string \$name): string\n    {\n        return '{$word} ' . strtoupper(\$name);\n    }\n}\n";
    }

    private static function service(TempGitRepo $repo): IndexService
    {
        return new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new MagentoAdapter()]));
    }
}
