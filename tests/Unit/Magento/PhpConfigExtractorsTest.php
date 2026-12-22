<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Magento;

use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Magento\Derivation\ModuleDiscovery;
use QaImpact\Adapter\Magento\Extractor\ConsoleCommandExtractor;
use QaImpact\Adapter\Magento\Extractor\GraphqlSchemaExtractor;
use QaImpact\Adapter\Magento\Extractor\ModuleConfigExtractor;
use QaImpact\Adapter\Magento\Extractor\PhpJsLayoutExtractor;
use QaImpact\Adapter\Magento\Extractor\PhpTemplateExtractor;
use QaImpact\Adapter\Magento\Extractor\PhtmlBlockExtractor;
use QaImpact\Adapter\Magento\Extractor\RegistrationExtractor;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\Extraction\ProjectCodeExtractor;

final class PhpConfigExtractorsTest extends TestCase
{
    private const string REV = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testRegistrationVariants(): void
    {
        $extract = fn(string $code, string $path = 'app/code/A/B/registration.php'): array => array_map(
            static fn(ConfigFact $f): array => [$f->subject, $f->value, $f->data['root'] ?? null, $f->line],
            (new RegistrationExtractor())->extract($code, self::REV, $path)->config,
        );

        self::assertSame([['A_B', 'module', 'app/code/A/B', 3]], $extract("<?php\nuse Magento\\Framework\\Component\\ComponentRegistrar;\nComponentRegistrar::register(ComponentRegistrar::MODULE, 'A_B', __DIR__);\n"));
        self::assertSame([['A_B', 'module', 'vendor/a/b', 2]], $extract("<?php\n\\Magento\\Framework\\Component\\ComponentRegistrar::register(\n  \\Magento\\Framework\\Component\\ComponentRegistrar::MODULE, 'A_B', __DIR__\n);\n", 'vendor/a/b/registration.php'));
        self::assertSame([['frontend/A/theme', 'theme', 'vendor/a/theme/src', 2]], $extract("<?php\nMagento\\Framework\\Component\\ComponentRegistrar::register('theme', 'frontend/A/theme', __DIR__ . '/src');\n", 'vendor/a/theme/registration.php'));
        self::assertSame([['A_B', 'module', null, 2]], $extract("<?php\n\\Magento\\Framework\\Component\\ComponentRegistrar::register('module', 'A_B', BP . '/x');\n"));
        self::assertSame([], $extract("<?php\n\\Other\\Registrar::register('module', 'A_B', __DIR__);\n"));
        self::assertSame([], $extract("<?php\nthis is not php"));

        self::assertTrue((new RegistrationExtractor())->supports('vendor/a/b/registration.php'));
        self::assertFalse((new RegistrationExtractor())->supports('vendor/a/b/Registration.php.dist'));
    }

    public function testConsoleCommandNames(): void
    {
        $extract = static fn(string $code): array => array_map(
            static fn(ConfigFact $f): string => \sprintf('%s|%s|%s|%d', $f->subject, $f->value, $f->data['source'], $f->line),
            (new ConsoleCommandExtractor())->extract($code, self::REV, 'app/code/A/B/Console/X.php')->config,
        );

        self::assertSame([
            'A\B\Console\Literal|a:literal|method|11',
            'A\B\Console\Constant|a:constant|method|23',
            'A\B\Console\Property|a:property|property|28',
            'A\B\Console\Attribute|a:attribute|attribute|31',
        ], $extract(<<<'PHP'
            <?php
            namespace A\B\Console;

            use Symfony\Component\Console\Attribute\AsCommand;
            use Symfony\Component\Console\Command\Command;

            class Literal extends Command
            {
                protected function configure()
                {
                    $this->setName('a:literal')->setDescription('x');
                }

                protected function execute($input, $output)
                {
                    $row->setName('not the command');
                }
            }

            class Constant extends Command
            {
                private const NAME = 'a:constant';
                protected function configure() { $this->setName(self::NAME); }
            }

            class Property extends Command
            {
                protected static $defaultName = 'a:property|alias';
            }

            #[AsCommand(name: 'a:attribute')]
            class Attribute extends Command
            {
            }

            class Dynamic extends Command
            {
                protected function configure() { $this->setName($this->commandName); }
            }
            PHP));
        self::assertSame([], $extract("<?php\nclass Product { public function setName(\$n) { \$this->data['name'] = \$n; } }\n"));
    }

    public function testComponentsAndKnockoutTemplatesNamedInPhp(): void
    {
        $extractor = new PhpJsLayoutExtractor();
        self::assertTrue($extractor->supports('app/code/A/B/Block/Look.php'));
        self::assertInstanceOf(ProjectCodeExtractor::class, $extractor, 'other vendor classes name vendor scripts (IndexSettingsTest)');

        $facts = $extractor->extract(<<<'PHP'
            <?php
            namespace A\B\Block;

            class Look
            {
                public function getJsLayout(): array
                {
                    return [
                        'component' => 'A_B/js/view/look',
                        'config' => ['template' => 'A_B/look', 'label' => 'A_B/js/not-named'],
                        'block' => ['template' => 'A_B::look.phtml', 'component' => 'uiComponent'],
                    ];
                }
            }
            PHP, self::REV, 'app/code/A/B/Block/Look.php')->config;

        self::assertSame(
            ['js_component|A\B\Block\Look|component|A_B/js/view/look|9', 'ko_template|A\B\Block\Look|template|A_B/look|10'],
            array_map(static fn(ConfigFact $f): string => \sprintf('%s|%s|%s|%s|%d', $f->type, $f->subject, $f->name, $f->value, $f->line), $facts),
            'a phtml template and a bare alias are not module scripts',
        );
    }

    public function testTemplatesSetInPhp(): void
    {
        $extract = static fn(string $code): array => array_map(
            static fn(ConfigFact $f): string => \sprintf('%s|%s|%s|%s|%s', $f->subject, $f->name, $f->value, json_encode($f->data), $f->line),
            (new PhpTemplateExtractor())->extract($code, self::REV, 'app/code/A/B/Block/X.php')->config,
        );

        self::assertSame([
            'A\B\Block\X||A_B::x.phtml|{"kind":"property"}|6',
            'A\B\Block\X|_prepareLayout|y.phtml|{"kind":"method","this":true}|10',
            'A\B\Block\X|_prepareLayout|A_B::child.phtml|{"kind":"method","this":false}|12',
            'A\B\Block\X|other|z.phtml|{"kind":"method","this":true}|19',
            'A\B\Block\Y|||{"kind":"property"}|25',
        ], $extract(<<<'PHP'
            <?php
            namespace A\B\Block;

            class X extends \Magento\Framework\View\Element\Template
            {
                protected $_template = 'A_B::x.phtml';

                protected function _prepareLayout()
                {
                    $this->setTemplate('y.phtml');
                    $child = new class { public function setTemplate($t) {} protected $_template = 'ignored'; };
                    $child->setTemplate('A_B::child.phtml');
                    $this->setTemplate($this->computed());
                    $this->setTemplate(self::TEMPLATE);
                }

                public function other()
                {
                    $this->_template = 'z.phtml';
                }
            }

            class Y extends X
            {
                protected $_template;
            }
            PHP));
        self::assertSame([], $extract("<?php\nclass Plain { public function a() {} }\n"), 'files without _template or setTemplate are not parsed');
        self::assertSame([], $extract("<?php\nclass Broken { protected \$_template = 'x' "), 'parse errors are the PHP extractor\'s');
        self::assertSame([], $extract("<?php\n\$block->setTemplate('A_B::x.phtml');\n"), 'outside a class method');
    }

    public function testBlocksCreatedInTemplates(): void
    {
        $extract = static fn(string $code): array => array_map(
            static fn(ConfigFact $f): string => \sprintf('%s|%s|%s', $f->subject, $f->value, $f->line),
            (new PhtmlBlockExtractor())->extract($code, self::REV, 'app/code/A/B/view/frontend/templates/form.phtml')->config,
        );

        self::assertSame([
            'A\B\Block\Widget\Dob||3',
            'A\B\Block\Widget\Name||5',
            'Magento\Framework\View\Element\Template|A_B::note.phtml|7',
            'A\B\Block\Widget\Gender||8',
            'A\B\Block\Widget\Taxvat||10',
        ], $extract(<<<'PHTML'
            <?php use A\B\Block\Widget\Gender; ?>
            <form>
                <?= $block->getLayout()->createBlock(\A\B\Block\Widget\Dob::class)->setDate($block->getDob())->toHtml() ?>
                <?php $name = $block->getLayout()
                    ->createBlock('\A\B\Block\Widget\Name'); ?>
                <?= $block->getLayout()
                    ->createBlock(\Magento\Framework\View\Element\Template::class)->setTemplate('A_B::note.phtml')->toHtml() ?>
                <?= $block->getLayout()->createBlock(Gender::class)->toHtml() ?>
                <?php $x = $block->getLayout()->createBlock($block->getWidgetClass()); ?>
                <?php $x = $block->getLayout()->createBlock("A\\B\\Block\\Widget\\Taxvat"); $x->setTemplate('ignored.phtml'); ?>
            </form>
            PHTML));
        self::assertSame([], $extract("<p><?= \$block->getChildHtml() ?></p>\n"), 'templates without createBlock are not parsed');
        self::assertSame([], $extract("<?= \$block->getLayout()->createBlock(\\A\\B\\X::class "), 'a template PHP cannot parse yields nothing');
        self::assertSame([], $extract("<?= \$block->getLayout()->createBlock('not a class')->toHtml() ?>"));
    }

    public function testModuleConfig(): void
    {
        $facts = (new ModuleConfigExtractor())->extract(<<<'PHP'
            <?php
            return [
                'scopes' => [],
                'modules' => [
                    'Magento_Store' => 1,
                    'Magento_TwoFactorAuth' => 0,
                    'A_B' => true,
                ],
            ];
            PHP, self::REV, ModuleConfigExtractor::PATH)->config;

        self::assertSame([
            ['module_config', 'app/etc/config.php', 'ok', []],
            ['module_status', 'Magento_Store', '1', ['position' => 0]],
            ['module_status', 'Magento_TwoFactorAuth', '0', ['position' => 1]],
            ['module_status', 'A_B', '1', ['position' => 2]],
        ], array_map(static fn(ConfigFact $f): array => [$f->type, $f->subject, $f->value, $f->data], $facts));

        $unreadable = (new ModuleConfigExtractor())->extract("<?php\nreturn include 'other.php';\n", self::REV, ModuleConfigExtractor::PATH)->config;
        self::assertSame('unreadable', $unreadable[0]->value);
        self::assertTrue((new ModuleConfigExtractor())->supports('app/etc/config.php'));
        self::assertFalse((new ModuleConfigExtractor())->supports('vendor/a/app/etc/config.php'));
    }

    public function testGraphqlResolvers(): void
    {
        $schema = <<<'GRAPHQL'
            # comment with @resolver(class: "Not\\Me")
            """
            Block description mentioning type Fake { x: Int @resolver(class: "Not\\Me") }
            """
            type Query {
                products (
                    search: String @doc(description: "Text")
                    filter: ProductAttributeFilterInput
                ): Products @resolver(class: "Magento\\CatalogGraphQl\\Model\\Resolver\\Products") @cache(cacheIdentity: "X")
                plain: String
            }

            extend type Mutation {
                addToCart(input: AddInput!): AddOutput @resolver(class: "\\A\\Resolver\\AddToCart")
            }

            interface ProductInterface @typeResolver(class: "A\\TypeResolver") {
                price_range: PriceRange! @resolver(class: "A\\Resolver\\PriceRange")
            }
            GRAPHQL;

        self::assertSame([
            ['Query', 'products', 'Magento\CatalogGraphQl\Model\Resolver\Products', 9],
            ['Mutation', 'addToCart', 'A\Resolver\AddToCart', 14],
            ['ProductInterface', 'price_range', 'A\Resolver\PriceRange', 18],
        ], GraphqlSchemaExtractor::resolvers($schema));
        self::assertTrue((new GraphqlSchemaExtractor())->supports('app/code/A/B/etc/schema.graphqls'));
    }

    public function testModulesWithoutConfigAreOrderedBySequence(): void
    {
        self::assertSame(
            ['A_Base', 'C_Lib', 'B_Feature', 'D_Cycle2', 'D_Cycle1'],
            ModuleDiscovery::sortBySequence(['B_Feature', 'D_Cycle2', 'A_Base', 'D_Cycle1', 'C_Lib'], [
                'B_Feature' => ['C_Lib', 'A_Base', 'Not_Registered'],
                'D_Cycle1' => ['D_Cycle2'],
                'D_Cycle2' => ['D_Cycle1'],
            ]),
        );
    }
}
