<?php

declare(strict_types=1);

namespace QaImpact\Tests\Support;

/**
 * The precision fixture: module Acme_Shapes with a class hierarchy (Shape, Square, Circle), a plugin
 * and cron jobs that reach each method.
 *
 * Tag: v1.
 */
final class ShapesFixture
{
    public const string MODULE = 'app/code/Acme/Shapes';

    /**
     * Acme_Shapes: Shape (area(), describe() calling $this->area(), a constructor), Square
     * overriding area() and the constructor, Circle overriding nothing; Report (build(), title())
     * with a plugin on build(). Each cron job calls one of them.
     */
    public static function create(): TempGitRepo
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
}
