<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Impact;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Magento\MagentoAdapter;
use QaImpact\Config\ConfigSchema;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Result\JsonWriter;
use QaImpact\Tests\Support\AcmeGreetingFixture;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * Over-approximations found on a real Magento code base, each pinned by a small fixture:
 * walking down to sibling subclasses after lifting a method to its parent, lifting constructors,
 * `$this->m()` inside a parent class, a plugin's class-level binding, and comparing configuration
 * when only one revision has vendor code indexed.
 */
#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class ImpactPrecisionTest extends TestCase
{
    private const string MODULE = 'app/code/Acme/Shapes';

    public function testHierarchyLiftsReachOnlyCodeThatCanRunTheChange(): void
    {
        $repo = self::shapes();
        $square = self::MODULE . '/Model/Square.php';
        $repo->write($square, str_replace(['return 1.0;', '$this->sides = 4;'], ['return 2.0;', '$this->sides = 4 * 1;'], $repo->read($square)));
        $repo->commit('square: area and constructor');
        $repo->tag('v2');

        $doc = self::analyze($repo, 'v1', 'v2');

        self::assertSame([
            'ep:cron:new_square',      // new Square() runs the changed constructor
            'ep:cron:shape_area',      // a Shape may be a Square: Square::area() through Shape::area()
            'ep:cron:square_area',     // direct
            'ep:cron:square_describe', // Square inherits describe(), whose $this->area() is Square's
        ], array_column($doc['entry_points'], 'id'));
        // Not reached: circle_area and circle_describe (a Circle runs Shape's area(), not Square's),
        // new_shape (new Shape() never runs Square's constructor).

        $describe = array_values(array_filter($doc['entry_points'], static fn(array $ep): bool => 'ep:cron:square_describe' === $ep['id']))[0];
        $via = array_column($describe['paths'][0]['steps'], 'via');
        self::assertContains('$this is a Acme\Shapes\Model\Square, which inherits describe() from Acme\Shapes\Model\Shape', $via);
    }

    public function testPluginClassChangeFollowsOnlyTheInterceptedMethods(): void
    {
        $repo = self::shapes();
        $logger = self::MODULE . '/Plugin/ReportLogger.php';
        $repo->write($logger, str_replace("'report: '", "'Report: '", $repo->read($logger)));
        $repo->commit('plugin property');
        $repo->tag('v2');

        $doc = self::analyze($repo, 'v1', 'v2');

        // A property seeds its whole class: every method of the plugin, and the class itself.
        self::assertSame(['Acme\Shapes\Plugin\ReportLogger'], array_column($doc['seeds'], 'symbol'));
        // The plugin intercepts build() only; title() does not run it.
        self::assertSame(['ep:cron:report_build'], array_column($doc['entry_points'], 'id'));
    }

    public function testConfigurationIsComparedWithoutVendorWhenOnlyOneSideHasIt(): void
    {
        $repo = self::shapes();
        $repo->write('composer.lock', "{\"packages\": [\"acme/module-vendored\"]}\n")
            ->write('.gitignore', "/vendor/\n");
        $repo->commit('composer.lock');
        $repo->tag('v2');
        // The installed vendor/ matches v3's composer.lock: vendor is indexed at v3 only.
        $repo->write('composer.lock', "{\"packages\": [\"acme/module-vendored\", \"acme/other\"]}\n")
            ->write(self::MODULE . '/etc/di.xml', str_replace('</config>', "    <preference for=\"Acme\\Shapes\\Model\\Shape\" type=\"Acme\\Shapes\\Model\\Square\"/>\n</config>", $repo->read(self::MODULE . '/etc/di.xml')));
        $repo->commit('new preference, lock bump');
        $repo->tag('v3');
        $vendored = 'vendor/acme/module-vendored';
        $repo->write("{$vendored}/registration.php", AcmeGreetingFixture::registration('MODULE', 'Acme_Vendored'))
            ->write("{$vendored}/etc/module.xml", AcmeGreetingFixture::module('Acme_Vendored'))
            ->write("{$vendored}/etc/di.xml", <<<'XML'
                <?xml version="1.0"?>
                <config>
                    <preference for="Acme\Vendored\Api\ThingInterface" type="Acme\Vendored\Model\Thing"/>
                    <type name="Acme\Shapes\Model\Report"><plugin name="vendored" type="Acme\Vendored\Plugin\Watch"/></type>
                </config>

                XML);

        $doc = self::analyze($repo, 'v2', 'v3');

        self::assertSame(['unavailable', 'indexed'], [$doc['coverage']['vendor']['base'], $doc['coverage']['vendor']['head']]);
        self::assertSame('without_vendor', $doc['coverage']['configuration_compared']);
        // Only the change made in the repository, not every vendor declaration.
        self::assertSame(
            [['added', 'di_preference', 'Acme\Shapes\Model\Shape', 'Acme\Shapes\Model\Square']],
            array_map(static fn(array $c): array => [$c['change'], $c['kind'], $c['source'], $c['target']], $doc['config_changes']),
        );
        self::assertContains('vendor_side_unavailable', array_column($doc['partial_reasons'], 'code'));
    }

    /**
     * Acme_Shapes: Shape (area(), describe() calling $this->area(), a constructor), Square
     * overriding area() and the constructor, Circle overriding nothing; Report (build(), title())
     * with a plugin on build(). Each cron job calls one of them.
     */
    private static function shapes(): TempGitRepo
    {
        $m = self::MODULE;
        $jobs = [
            'square_area' => ['Square', '$this->shape->area();'],
            'shape_area' => ['Shape', '$this->shape->area();'],
            'circle_area' => ['Circle', '$this->shape->area();'],
            'square_describe' => ['Square', '$this->shape->describe();'],
            'circle_describe' => ['Circle', '$this->shape->describe();'],
            'new_square' => [null, 'new \Acme\Shapes\Model\Square();'],
            'new_shape' => [null, 'new \Acme\Shapes\Model\Shape();'],
            'report_build' => ['Report', '$this->shape->build();'],
            'report_title' => ['Report', '$this->shape->title();'],
        ];
        $repo = TempGitRepo::create();
        $repo->write('app/etc/config.php', "<?php\nreturn ['modules' => ['Acme_Shapes' => 1, 'Acme_Vendored' => 1]];\n")
            ->write('composer.json', "{}\n")
            ->write("{$m}/registration.php", AcmeGreetingFixture::registration('MODULE', 'Acme_Shapes'))
            ->write("{$m}/etc/module.xml", AcmeGreetingFixture::module('Acme_Shapes'))
            ->write("{$m}/etc/di.xml", <<<'XML'
                <?xml version="1.0"?>
                <config>
                    <type name="Acme\Shapes\Model\Report"><plugin name="log" type="Acme\Shapes\Plugin\ReportLogger"/></type>
                </config>

                XML)
            ->write("{$m}/Model/Shape.php", <<<'PHP'
                <?php

                namespace Acme\Shapes\Model;

                class Shape
                {
                    protected int $sides = 0;

                    public function __construct()
                    {
                        $this->sides = 0;
                    }

                    public function area(): float
                    {
                        return 0.0;
                    }

                    public function describe(): string
                    {
                        return 'area ' . $this->area();
                    }
                }

                PHP)
            ->write("{$m}/Model/Square.php", <<<'PHP'
                <?php

                namespace Acme\Shapes\Model;

                class Square extends Shape
                {
                    public function __construct()
                    {
                        $this->sides = 4;
                    }

                    public function area(): float
                    {
                        return 1.0;
                    }
                }

                PHP)
            ->write("{$m}/Model/Circle.php", "<?php\n\nnamespace Acme\\Shapes\\Model;\n\nclass Circle extends Shape\n{\n}\n")
            ->write("{$m}/Model/Report.php", <<<'PHP'
                <?php

                namespace Acme\Shapes\Model;

                class Report
                {
                    public function build(): array
                    {
                        return [];
                    }

                    public function title(): string
                    {
                        return 'Report';
                    }
                }

                PHP)
            ->write("{$m}/Plugin/ReportLogger.php", <<<'PHP'
                <?php

                namespace Acme\Shapes\Plugin;

                class ReportLogger
                {
                    private string $prefix = 'report: ';

                    public function beforeBuild($subject): void
                    {
                    }
                }

                PHP);

        $crontab = '';
        foreach ($jobs as $job => [$type, $statement]) {
            $class = str_replace(' ', '', ucwords(str_replace('_', ' ', $job)));
            $property = null === $type ? '' : "    public function __construct(private \\Acme\\Shapes\\Model\\{$type} \$shape)\n    {\n    }\n\n";
            $repo->write("{$m}/Cron/{$class}.php", "<?php\n\nnamespace Acme\\Shapes\\Cron;\n\nclass {$class}\n{\n{$property}    public function execute(): void\n    {\n        {$statement}\n    }\n}\n");
            $crontab .= "        <job name=\"{$job}\" instance=\"Acme\\Shapes\\Cron\\{$class}\" method=\"execute\"><schedule>* * * * *</schedule></job>\n";
        }
        $repo->write("{$m}/etc/crontab.xml", "<?xml version=\"1.0\"?>\n<config>\n    <group id=\"default\">\n{$crontab}    </group>\n</config>\n");
        $repo->commit('v1');
        $repo->tag('v1');

        return $repo;
    }

    /**
     * @return array<string, mixed>
     */
    private static function analyze(TempGitRepo $repo, string $base, string $head): array
    {
        $defaults = ConfigSchema::definitions()['index.exclude']['default'];
        \assert(\is_array($defaults));
        $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(array_values(array_map('strval', $defaults)), 'all', 1024 * 1024, [new MagentoAdapter()]));
        $result = (new ImpactAnalyzer($service))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0);
        $doc = json_decode(JsonWriter::encode($result), true);
        \assert(\is_array($doc));

        return $doc;
    }
}
