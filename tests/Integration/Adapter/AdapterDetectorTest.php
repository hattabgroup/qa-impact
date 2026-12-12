<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Adapter;

use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\AdapterDetector;
use QaImpact\Adapter\AdapterSelection;
use QaImpact\Adapter\RepositoryTree;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Tests\Support\TempGitRepo;

final class AdapterDetectorTest extends TestCase
{
    public function testAMagentoProjectIsDetected(): void
    {
        foreach (['app/etc/config.php' => "<?php return ['modules' => []];\n", 'bin/magento' => "#!/usr/bin/env php\n"] as $path => $content) {
            $repo = TempGitRepo::create();
            $repo->write($path, $content)->commit('project');

            $selection = AdapterDetector::select(['auto'], $repo->path, $repo->head());

            self::assertSame(['magento'], $selection->names(), $path);
            self::assertSame(AdapterSelection::DETECTED, $selection->how);
            self::assertSame([], $selection->warnings);
        }
    }

    public function testAModuleRepositoryIsDetectedByItsRegistration(): void
    {
        $repo = TempGitRepo::create();
        $repo->write('src/registration.php', "<?php\n\\Magento\\Framework\\Component\\ComponentRegistrar::register(\\Magento\\Framework\\Component\\ComponentRegistrar::MODULE, 'Acme_Cart', __DIR__);\n")
            ->commit('module');

        self::assertSame(AdapterSelection::DETECTED, AdapterDetector::select(['auto'], $repo->path, $repo->head())->how);
    }

    public function testNothingDetectedRunsMagentoWithAWarning(): void
    {
        $repo = TempGitRepo::create();
        $repo->write('src/registration.php', "<?php\n// not a Magento registration\n")->write('app/Models/User.php', "<?php\nclass User {}\n");
        $head = $repo->commit('plain PHP');

        $selection = AdapterDetector::select(['auto'], $repo->path, $head);

        self::assertSame(['magento'], $selection->names());
        self::assertSame(AdapterSelection::FALLBACK, $selection->how);
        self::assertSame([\sprintf('adapters: auto detected no framework (at %s); using magento, as v0.1 did. Set "adapters" in qa-impact.yml to choose.', substr($head, 0, 7))], $selection->warnings);
        self::assertStringContainsString('the repository has no commit', AdapterDetector::select(['auto'], $repo->path, null)->warnings[0]);
    }

    public function testDetectionReadsTheGivenCommitNotTheWorkingTree(): void
    {
        $repo = TempGitRepo::create();
        $plain = $repo->write('README.md', "x\n")->commit('plain');
        $repo->write('bin/magento', "#!/usr/bin/env php\n")->commit('magento');
        $repo->write('app/etc/config.php', "<?php return [];\n"); // not committed

        self::assertSame(AdapterSelection::FALLBACK, AdapterDetector::select(['auto'], $repo->path, $plain)->how);
        self::assertSame(AdapterSelection::DETECTED, AdapterDetector::select(['auto'], $repo->path, $repo->head())->how);
        self::assertFalse((new RepositoryTree($repo->path, $repo->head()))->has('app/etc/config.php'));
    }

    public function testAConfiguredListWinsWithoutDetection(): void
    {
        $repo = TempGitRepo::create();
        $repo->write('README.md', "x\n")->commit('plain');

        $selection = AdapterDetector::select(['magento'], $repo->path, $repo->head());

        self::assertSame(['magento'], $selection->names());
        self::assertSame(AdapterSelection::CONFIGURED, $selection->how);
        self::assertSame([], $selection->warnings);
    }

    public function testAutoCannotBeCombinedWithNames(): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('adapters: "auto" detects the framework and cannot be combined with adapter names (auto, magento).');

        AdapterDetector::select(['auto', 'magento'], '/nonexistent', null);
    }
}
