<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Cli;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Cli\ExitCode;
use QaImpact\Tests\Support\AcmeGreetingFixture;
use QaImpact\Tests\Support\TempDirectory;
use Symfony\Component\Process\Process;

#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class MagentoCommandsTest extends TestCase
{
    private const string BIN = __DIR__ . '/../../../bin/qa-impact';

    /** @var list<string> */
    private static array $common = [];

    public static function setUpBeforeClass(): void
    {
        $repo = AcmeGreetingFixture::create();
        self::$common = ['--repo=' . $repo->path, '--cache-dir=' . TempDirectory::create(), '--rev=v1'];
    }

    public function testBuildSummarisesTheAdapter(): void
    {
        $build = $this->cli(['index:build', ...self::$common]);

        self::assertMatchesRegularExpression(
            '/^magento: 4 modules \(1 disabled, 3 enabled\), 1 theme; relations: 7 di_preference, 1 generated, 1 observer, \d+ plugin, 1 virtual_type; entry points: 1 consumer, 1 cron, 1 graphql, 3 http, 1 rest, 1 soap; 0 issue\(s\)/m',
            $build->getOutput(),
        );
    }

    public function testBindingsShowThePreferenceOfEveryArea(): void
    {
        $output = $this->cli(['magento:bindings', 'Acme\Greeting\Api\GreeterInterface', ...self::$common])->getOutput();
        $g = AcmeGreetingFixture::GREETING;
        $f = AcmeGreetingFixture::FRIENDLY;

        self::assertStringContainsString(<<<TEXT
            Preference per area:
              global       → Acme\\Greeting\\Model\\DefaultGreeter  {$g}/etc/di.xml:4
              frontend     → Acme\\GreetingFriendly\\Model\\FriendlyGreeter  {$f}/etc/frontend/di.xml:4
              adminhtml    → Acme\\Greeting\\Model\\DefaultGreeter  {$g}/etc/di.xml:4  (inherited from global configuration)
              webapi_rest  → Acme\\Greeting\\Model\\DefaultGreeter  {$g}/etc/di.xml:4  (inherited from global configuration)
            TEXT, $output);
        self::assertStringContainsString("Plugins on this type:\n  Acme\\Greeting\\Plugin\\LoggingPlugin  (acme_logging)  [global, frontend, webapi_rest, webapi_soap, graphql, crontab]  {$g}/etc/di.xml:6", $output);
        self::assertStringContainsString('ep:rest:GET:/V1/acme/greeting → Acme\Greeting\Api\GreeterInterface::greet()', $output);

        $json = json_decode($this->cli(['magento:bindings', 'Acme\Greeting\Api\GreeterInterface', '--area=adminhtml', '--format=json', ...self::$common])->getOutput(), true);
        self::assertSame(['adminhtml'], array_keys($json['preferences']));
        self::assertSame('Acme\Greeting\Model\DefaultGreeter', $json['preferences']['adminhtml']['type']);
        self::assertSame([], $json['plugins'], 'the plugin is disabled in adminhtml');
    }

    public function testModulesOwnershipEntryPointsAndIssues(): void
    {
        $modules = $this->cli(['magento:modules', ...self::$common])->getOutput();
        self::assertStringContainsString('Magento modules at v1', $modules);
        self::assertMatchesRegularExpression('/3  disabled  Acme_Legacy\s+app\/code\/Acme\/Legacy/', $modules);

        $disabled = json_decode($this->cli(['magento:modules', '--status=disabled', '--format=json', ...self::$common])->getOutput(), true);
        self::assertSame(['Acme_Legacy'], array_column($disabled['modules'], 'name'));

        self::assertSame(
            "vendor/acme/module-audit/Observer/LogGreeting.php: module Acme_Audit (enabled, vendor/acme/module-audit)\n",
            $this->cli(['magento:modules', '--owner=vendor/acme/module-audit/Observer/LogGreeting.php', ...self::$common])->getOutput(),
        );
        self::assertStringContainsString('no component owns it', $this->cli(['magento:modules', '--owner=composer.json', ...self::$common])->getOutput());

        $cron = $this->cli(['magento:entry-points', '--kind=cron', ...self::$common])->getOutput();
        self::assertStringStartsWith("1 entry point(s) at v1", $cron);
        self::assertStringContainsString('ep:cron:acme_greeting_cleanup', $cron);

        self::assertStringStartsWith('0 issue(s), 0 parse error(s)', $this->cli(['index:issues', ...self::$common])->getOutput());
        self::assertStringContainsString('[frontend]', $this->cli(['index:callers', 'Acme\GreetingFriendly\Model\FriendlyGreeter', ...self::$common])->getOutput());
        self::assertStringContainsString('observer', $this->cli(['index:callers', 'Acme\Audit\Observer\LogGreeting::execute()', ...self::$common])->getOutput());
    }

    public function testEntryPointsGroupsByKindWithTheAdaptersLabels(): void
    {
        $all = $this->cli(['entry-points', ...self::$common])->getOutput();
        self::assertStringStartsWith('8 entry point(s) at v1', $all);
        preg_match_all('/^(\S.*) \((\d+)\)$/m', $all, $groups);
        self::assertSame(['REST', 'SOAP', 'GraphQL', 'HTTP', 'consumer', 'cron'], $groups[1], 'report order and the descriptor labels');
        self::assertSame(['1', '1', '1', '3', '1', '1'], $groups[2]);
        self::assertStringContainsString('ep:rest:GET:/V1/acme/greeting', $all);

        $cron = $this->cli(['entry-points', '--kind=cron', ...self::$common])->getOutput();
        self::assertStringStartsWith('1 entry point(s) at v1', $cron);
        self::assertStringContainsString("\ncron (1)\n  ep:cron:acme_greeting_cleanup", $cron);

        $json = json_decode($this->cli(['entry-points', '--component=Acme_Greeting', '--format=json', ...self::$common])->getOutput(), true);
        self::assertSame(['Acme_Greeting'], array_values(array_unique(array_column($json['entry_points'], 'module'))));
        self::assertCount(8, $json['entry_points']);
        self::assertStringStartsWith('0 entry point(s) at v1', $this->cli(['entry-points', '--component=Acme_Audit', ...self::$common])->getOutput());
        self::assertSame(['id' => 'rest', 'label' => 'REST'], $json['kinds'][0]);

        $unknown = $this->cli(['entry-points', '--kind=route', ...self::$common], ExitCode::InvalidInput->value);
        self::assertStringContainsString('Unknown --kind "route". The adapters in use (magento) declare: rest, soap, graphql, http, layout, consumer, cron, cli.', $unknown->getErrorOutput());
    }

    public function testInvalidOptionsExit2(): void
    {
        foreach ([
            ['magento:bindings', 'A\B', '--area=storefront'],
            ['magento:modules', '--status=on'],
            ['magento:entry-points', '--format=xml'],
        ] as $args) {
            $process = $this->cli([...$args, ...self::$common], ExitCode::InvalidInput->value);
            self::assertStringContainsString('[ERROR]', $process->getErrorOutput());
        }
    }

    /**
     * @param list<string> $args
     */
    private function cli(array $args, int $expectedExit = 0): Process
    {
        $process = new Process([\PHP_BINARY, self::BIN, ...$args]);
        $process->run();
        self::assertSame($expectedExit, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        return $process;
    }
}
