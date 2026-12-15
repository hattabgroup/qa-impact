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
 * A module moved to another directory and namespace, as when a project module becomes a vendor's
 * package: app/code/Acme/Looks (Acme\Looks, Acme_Looks) → app/code/Vendorco/Looks (Vendorco\Looks,
 * Vendorco_Looks), with one method changed on the way. Only that method is a change; everything
 * else is moved, and the moved observer's subscription is no configuration change.
 */
#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class ModuleMoveTest extends TestCase
{
    public function testOnlyWhatChangedInAMovedModuleIsAChange(): void
    {
        $repo = TempGitRepo::create();
        $repo->write('composer.json', "{}\n");
        self::writeModule($repo, 'Acme', 'return 10;');
        $repo->commit('v1');
        $repo->tag('v1');
        $repo->git('rm', '-r', '-q', 'app/code/Acme/Looks');
        self::writeModule($repo, 'Vendorco', 'return 12;');
        $repo->commit('v2: the module is Vendorco\'s package now');
        $repo->tag('v2');

        [$doc, $json] = self::analyze($repo);

        $changes = [];
        foreach ($doc['changed_symbols'] as $change) {
            $changes[$change['change']][] = $change['symbol'];
        }
        // The constant names the module (in Magento, an ACL resource): renaming the module changes it.
        self::assertSame(['Vendorco\Looks\Model\Look::RESOURCE', 'Vendorco\Looks\Model\Look::price()'], $changes['body_changed'] ?? null);
        self::assertContains('Vendorco\Looks\Model\Look::title()', $changes['moved'] ?? []);
        self::assertContains('Vendorco\Looks\Observer\AssignLook::execute()', $changes['moved'] ?? []);
        // registration.php registers the module under its new name: it has no class to compare.
        self::assertSame(['app/code/Acme/Looks/registration.php'], $changes['removed'] ?? null);

        $symbolSeeds = array_values(array_filter(array_column($doc['seeds'], 'id'), static fn(string $id): bool => str_starts_with($id, 'sym:')));
        // No base-side seed for the moved code, only the module's registration as before.
        self::assertSame([
            'sym:Vendorco\Looks\Model\Look::RESOURCE@head',
            'sym:Vendorco\Looks\Model\Look::price()@head',
            'sym:app/code/Acme/Looks/registration.php@base',
            'sym:app/code/Vendorco/Looks/registration.php@head',
        ], $symbolSeeds);
        self::assertSame([], array_values(array_filter($doc['config_changes'], static fn(array $c): bool => 'event_observer' === $c['kind'])));
        self::assertContains('ep:cron:looks_price', array_column($doc['entry_points'], 'id'));
        // The crons run the moved classes now: changed (their module), not removed and added.
        $entryPointSeeds = array_values(array_filter($doc['seeds'], static fn(array $seed): bool => 'entry_point' === $seed['origin']));
        self::assertSame([['ep:ep:cron:looks_price@head', 'entry_point_changed'], ['ep:ep:cron:looks_title@head', 'entry_point_changed']], array_map(static fn(array $seed): array => [$seed['id'], $seed['change']], $entryPointSeeds));
        SchemaAssert::valid(SchemaAssert::RESULT, $json);
    }

    private static function writeModule(TempGitRepo $repo, string $vendor, string $price): void
    {
        $root = "app/code/{$vendor}/Looks";
        $ns = "{$vendor}\\Looks";
        $repo->write('app/etc/config.php', "<?php\nreturn ['modules' => ['{$vendor}_Looks' => 1]];\n")
            ->write("{$root}/registration.php", AcmeGreetingFixture::registration('MODULE', "{$vendor}_Looks"))
            ->write("{$root}/etc/module.xml", AcmeGreetingFixture::module("{$vendor}_Looks"))
            ->write("{$root}/Model/Look.php", <<<PHP
                <?php

                namespace {$ns}\\Model;

                use {$ns}\\Model\\ResourceModel\\Look as Resource;

                class Look
                {
                    public const RESOURCE = '{$vendor}_Looks::look';

                    public function title(): string
                    {
                        return 'Look ' . Resource::class;
                    }

                    public function price(): int
                    {
                        {$price}
                    }
                }

                PHP)
            ->write("{$root}/Model/ResourceModel/Look.php", "<?php\n\nnamespace {$ns}\\Model\\ResourceModel;\n\nclass Look\n{\n    public function table(): string\n    {\n        return 'looks';\n    }\n}\n")
            ->write("{$root}/Observer/AssignLook.php", "<?php\n\nnamespace {$ns}\\Observer;\n\nclass AssignLook implements \\Magento\\Framework\\Event\\ObserverInterface\n{\n    public function execute(\\Magento\\Framework\\Event\\Observer \$observer): void\n    {\n        (new \\{$ns}\\Model\\Look())->title();\n    }\n}\n")
            ->write("{$root}/etc/events.xml", "<?xml version=\"1.0\"?>\n<config>\n    <event name=\"checkout_cart_product_add_after\">\n        <observer name=\"looks_assign\" instance=\"{$ns}\\Observer\\AssignLook\"/>\n    </event>\n</config>\n");
        foreach (['looks_title' => 'title', 'looks_price' => 'price'] as $job => $method) {
            $class = ucfirst($method);
            $repo->write("{$root}/Cron/{$class}.php", "<?php\n\nnamespace {$ns}\\Cron;\n\nclass {$class}\n{\n    public function __construct(private \\{$ns}\\Model\\Look \$look)\n    {\n    }\n\n    public function execute(): void\n    {\n        \$this->look->{$method}();\n    }\n}\n");
        }
        $repo->write("{$root}/etc/crontab.xml", "<?xml version=\"1.0\"?>\n<config>\n    <group id=\"default\">\n        <job name=\"looks_title\" instance=\"{$ns}\\Cron\\Title\" method=\"execute\"><schedule>* * * * *</schedule></job>\n        <job name=\"looks_price\" instance=\"{$ns}\\Cron\\Price\" method=\"execute\"><schedule>* * * * *</schedule></job>\n    </group>\n</config>\n");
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
