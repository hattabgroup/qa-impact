<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Impact;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Magento\MagentoAdapter;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Impact\ImpactGraph;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Result\JsonWriter;
use QaImpact\Tests\Support\AcmeGreetingFixture;
use QaImpact\Tests\Support\SchemaAssert;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * A module's model overrides a hook of a framework base class that every module extends (Magento's
 * AbstractModel::_afterLoad()). Callers typed against the base class in other modules run their
 * own models, never this one: the trace stays in the model's module and the framework (ADR 0006).
 *
 *   acme/framework  (library)  AbstractModel::load() calls $this->afterLoad(); Loader::loadOne(AbstractModel)
 *   Acme_Catalog               N models extending AbstractModel; cron catalog_load: $model->load() on an
 *                              AbstractModel; cron catalog_loader: Loader::loadOne($product)
 *   Acme_Looks                 Look extends AbstractModel and overrides afterLoad(); cron looks_load:
 *                              $look->load(); cron looks_loader: Loader::loadOne($look)
 */
#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class GenericSupertypeScopeTest extends TestCase
{
    public function testATraceThroughAGenericBaseClassStaysInTheSubclassModule(): void
    {
        [$doc, $json] = self::analyze(self::fixture(ImpactGraph::GENERIC_SUBTYPES));

        // Not reached: catalog_load and catalog_loader call load() on Acme_Catalog's own models.
        self::assertSame(['ep:cron:looks_load', 'ep:cron:looks_loader'], array_column($doc['entry_points'], 'id'));

        $loader = array_values(array_filter($doc['entry_points'], static fn(array $ep): bool => 'ep:cron:looks_loader' === $ep['id']))[0];
        self::assertSame(
            ['Acme\Looks\Cron\LooksLoader::execute()', 'Acme\Framework\Model\Loader::loadOne()', 'Acme\Framework\Model\AbstractModel::load()', 'Acme\Looks\Model\Look::load()', 'Acme\Framework\Model\AbstractModel::afterLoad()', 'Acme\Looks\Model\Look::afterLoad()'],
            array_column($loader['paths'][0]['steps'], 'to'),
        );

        // What was left out is said once per generic method, where it is declared.
        $scoped = array_values(array_filter($doc['unresolved'], static fn(array $n): bool => 'dispatch_scoped' === $n['reason']));
        // AbstractModel::load(): catalog_load's call; Loader::loadOne(): catalog_loader's.
        self::assertSame(['Acme\Framework\Model\AbstractModel::load()', 'Acme\Framework\Model\Loader::loadOne()'], array_column($scoped, 'symbol'));
        self::assertSame('lib/acme-framework/Model/AbstractModel.php', $scoped[0]['location']['path']);
        SchemaAssert::valid(SchemaAssert::RESULT, $json);
    }

    /**
     * The scoped trace reaches framework code that handles the Look (Loader::loadOne()) and climbs
     * through another class hierarchy there: ListWidget::build() lifted to Widget::build(), called
     * as $this->build() in Widget::show(). That call resolves on ListWidget, not on Look: the trace
     * stays scoped, and Acme_Catalog's widget cron (its own widget, its own models) is not reached.
     */
    public function testAScopeSurvivesASelfCallResolvedOnAnotherClass(): void
    {
        [$doc] = self::analyze(self::fixture(ImpactGraph::GENERIC_SUBTYPES, widgets: true));

        self::assertSame(['ep:cron:looks_load', 'ep:cron:looks_loader', 'ep:cron:looks_widget'], array_column($doc['entry_points'], 'id'));
        $widget = array_values(array_filter($doc['entry_points'], static fn(array $ep): bool => 'ep:cron:looks_widget' === $ep['id']))[0];
        self::assertSame(
            ['Acme\Looks\Cron\LooksWidget::execute()', 'Acme\Framework\Model\ListWidget::show()', 'Acme\Framework\Model\Widget::build()', 'Acme\Framework\Model\ListWidget::build()', 'Acme\Framework\Model\Loader::loadOne()', 'Acme\Framework\Model\AbstractModel::load()', 'Acme\Looks\Model\Look::load()', 'Acme\Framework\Model\AbstractModel::afterLoad()', 'Acme\Looks\Model\Look::afterLoad()'],
            array_column($widget['paths'][0]['steps'], 'to'),
        );
        // Where the trace left Acme_Catalog's call out: catalog_widget calls show() on its own ListWidget.
        self::assertContains('Acme\Framework\Model\ListWidget::show()', array_column(array_values(array_filter($doc['unresolved'], static fn(array $n): bool => 'dispatch_scoped' === $n['reason'])), 'symbol'));
    }

    public function testATraceThroughASpecificBaseClassFollowsEveryCaller(): void
    {
        [$doc] = self::analyze(self::fixture(3));

        self::assertSame(['ep:cron:catalog_load', 'ep:cron:catalog_loader', 'ep:cron:looks_load', 'ep:cron:looks_loader'], array_column($doc['entry_points'], 'id'));
        self::assertNotContains('dispatch_scoped', array_column($doc['unresolved'], 'reason'));
    }

    /**
     * The fixture at v1, and v2 changing Look::afterLoad(). With $widgets, the framework also has
     * Widget::show() calling $this->build(), and ListWidget::build() loading the widget's model;
     * crons catalog_widget and looks_widget show one.
     */
    private static function fixture(int $catalogModels, bool $widgets = false): TempGitRepo
    {
        $repo = TempGitRepo::create();
        $framework = 'lib/acme-framework';
        $repo->write('app/etc/config.php', "<?php\nreturn ['modules' => ['Acme_Catalog' => 1, 'Acme_Looks' => 1]];\n")
            ->write('composer.json', "{}\n")
            ->write("{$framework}/registration.php", AcmeGreetingFixture::registration('LIBRARY', 'acme/framework'))
            ->write("{$framework}/Model/AbstractModel.php", self::php('Acme\Framework\Model', <<<'PHP'
                abstract class AbstractModel
                {
                    public function load(int $id): static
                    {
                        $this->afterLoad();

                        return $this;
                    }

                    protected function afterLoad(): void
                    {
                    }
                }
                PHP))
            ->write("{$framework}/Model/Loader.php", self::php('Acme\Framework\Model', <<<'PHP'
                class Loader
                {
                    public function loadOne(AbstractModel $model): void
                    {
                        $model->load(1);
                    }
                }
                PHP));

        foreach (['Acme_Catalog' => 'app/code/Acme/Catalog', 'Acme_Looks' => 'app/code/Acme/Looks'] as $module => $root) {
            $repo->write("{$root}/registration.php", AcmeGreetingFixture::registration('MODULE', $module))
                ->write("{$root}/etc/module.xml", AcmeGreetingFixture::module($module));
        }
        for ($i = 1; $i <= $catalogModels; ++$i) {
            $repo->write("app/code/Acme/Catalog/Model/Thing{$i}.php", self::php('Acme\Catalog\Model', "class Thing{$i} extends \\Acme\\Framework\\Model\\AbstractModel\n{\n}"));
        }
        $repo->write('app/code/Acme/Looks/Model/Look.php', self::php('Acme\Looks\Model', <<<'PHP'
            class Look extends \Acme\Framework\Model\AbstractModel
            {
                public array $products = [];

                protected function afterLoad(): void
                {
                    $this->products = [];
                }
            }
            PHP));
        self::cron($repo, 'Catalog', 'catalog_load', '\Acme\Framework\Model\AbstractModel $model', '$this->model->load(1);');
        self::cron($repo, 'Catalog', 'catalog_loader', '\Acme\Framework\Model\Loader $loader, private \Acme\Catalog\Model\Thing1 $model', '$this->loader->loadOne($this->model);');
        self::cron($repo, 'Looks', 'looks_load', '\Acme\Looks\Model\Look $model', '$this->model->load(1);');
        self::cron($repo, 'Looks', 'looks_loader', '\Acme\Framework\Model\Loader $loader, private \Acme\Looks\Model\Look $model', '$this->loader->loadOne($this->model);');
        if ($widgets) {
            $repo->write("{$framework}/Model/Widget.php", self::php('Acme\Framework\Model', <<<'PHP'
                abstract class Widget
                {
                    public function show(): void
                    {
                        $this->build();
                    }

                    protected function build(): void
                    {
                    }
                }
                PHP))
                ->write("{$framework}/Model/ListWidget.php", self::php('Acme\Framework\Model', <<<'PHP'
                    class ListWidget extends Widget
                    {
                        public function __construct(private Loader $loader, private AbstractModel $model)
                        {
                        }

                        protected function build(): void
                        {
                            $this->loader->loadOne($this->model);
                        }
                    }
                    PHP));
            self::cron($repo, 'Catalog', 'catalog_widget', '\Acme\Framework\Model\ListWidget $widget', '$this->widget->show();');
            self::cron($repo, 'Looks', 'looks_widget', '\Acme\Framework\Model\ListWidget $widget', '$this->widget->show();');
        }
        $repo->commit('v1');
        $repo->tag('v1');

        $look = 'app/code/Acme/Looks/Model/Look.php';
        $repo->write($look, str_replace('$this->products = [];', '$this->products = [1];', $repo->read($look)));
        $repo->commit('look: products after load');
        $repo->tag('v2');

        return $repo;
    }

    private static function cron(TempGitRepo $repo, string $module, string $job, string $parameters, string $statement): void
    {
        $class = str_replace(' ', '', ucwords(str_replace('_', ' ', $job)));
        $root = "app/code/Acme/{$module}";
        $repo->write("{$root}/Cron/{$class}.php", self::php("Acme\\{$module}\\Cron", "class {$class}\n{\n    public function __construct(private {$parameters})\n    {\n    }\n\n    public function execute(): void\n    {\n        {$statement}\n    }\n}"));
        $crontab = is_file("{$repo->path}/{$root}/etc/crontab.xml") ? $repo->read("{$root}/etc/crontab.xml") : "<?xml version=\"1.0\"?>\n<config>\n    <group id=\"default\">\n    </group>\n</config>\n";
        $repo->write("{$root}/etc/crontab.xml", str_replace('    </group>', "        <job name=\"{$job}\" instance=\"Acme\\{$module}\\Cron\\{$class}\" method=\"execute\"><schedule>* * * * *</schedule></job>\n    </group>", $crontab));
    }

    private static function php(string $namespace, string $body): string
    {
        return "<?php\n\nnamespace {$namespace};\n\n{$body}\n";
    }

    /**
     * @return array{array<string, mixed>, string} the result and its JSON
     */
    private static function analyze(TempGitRepo $repo): array
    {
        $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new MagentoAdapter()]));
        $result = (new ImpactAnalyzer($service))->analyze(ChangeDetector::forRepository($repo->path)->explicit('v1', 'v2'), generatedAt: 0);
        $json = JsonWriter::encode($result);
        $doc = json_decode($json, true);
        \assert(\is_array($doc));

        return [$doc, $json];
    }
}
