<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Dashboard;

use PHPUnit\Framework\TestCase;
use QaImpact\Dashboard\Branches;
use QaImpact\Dashboard\RunSettings;
use QaImpact\Tests\Support\TempGitRepo;

final class RunSettingsTest extends TestCase
{
    public function testTheProjectsAndThePasswordComeFromTheEnvironment(): void
    {
        $shop = TempGitRepo::create()->path;
        $blog = TempGitRepo::create()->path;
        $settings = RunSettings::fromEnvironment([
            'QA_IMPACT_GENERATE_PASSWORD' => ' secret ',
            'QA_IMPACT_DASHBOARD_REPOS' => "shop={$shop}/, blog = {$blog}\n",
        ]);

        self::assertSame('secret', $settings->password);
        self::assertSame(['shop' => $shop, 'blog' => $blog], $settings->repositories);
        self::assertSame($shop, $settings->repository('shop'));
        self::assertNull($settings->repository('other'));
        self::assertSame(RunSettings::DEFAULT_TARGETS, $settings->targets);
        self::assertNull($settings->problem());
    }

    public function testTheTargetBranchesCanBeChosen(): void
    {
        $settings = RunSettings::fromEnvironment(['QA_IMPACT_DASHBOARD_TARGETS' => 'dev, main, ../bad, dev']);

        self::assertSame(['dev', 'main'], $settings->targets);
    }

    public function testEachMissingOrWrongSettingSaysWhyRunningIsOff(): void
    {
        $repo = TempGitRepo::create()->path;
        $cases = [
            'QA_IMPACT_GENERATE_PASSWORD is not set.' => ['QA_IMPACT_DASHBOARD_REPOS' => 'shop=' . $repo],
            'QA_IMPACT_DASHBOARD_REPOS is not set.' => ['QA_IMPACT_GENERATE_PASSWORD' => 'secret'],
            'QA_IMPACT_DASHBOARD_REPOS: "shop" is not name=/absolute/folder' => ['QA_IMPACT_GENERATE_PASSWORD' => 'secret', 'QA_IMPACT_DASHBOARD_REPOS' => 'shop'],
            'QA_IMPACT_DASHBOARD_REPOS: "shop=relative/folder" is not name=/absolute/folder' => ['QA_IMPACT_GENERATE_PASSWORD' => 'secret', 'QA_IMPACT_DASHBOARD_REPOS' => 'shop=relative/folder'],
            'QA_IMPACT_DASHBOARD_REPOS: "../x=/tmp" is not' => ['QA_IMPACT_GENERATE_PASSWORD' => 'secret', 'QA_IMPACT_DASHBOARD_REPOS' => '../x=/tmp'],
            'QA_IMPACT_DASHBOARD_REPOS names the project shop twice.' => ['QA_IMPACT_GENERATE_PASSWORD' => 'secret', 'QA_IMPACT_DASHBOARD_REPOS' => "shop={$repo},shop={$repo}"],
            'is not a Git work tree, or is not mounted.' => ['QA_IMPACT_GENERATE_PASSWORD' => 'secret', 'QA_IMPACT_DASHBOARD_REPOS' => 'shop=/nonexistent/folder'],
        ];
        foreach ($cases as $problem => $env) {
            self::assertStringContainsString($problem, (string) RunSettings::fromEnvironment($env)->problem(), $problem);
        }
        self::assertNotNull((new RunSettings())->problem(), 'off by default');
    }

    public function testBranchNamesAreAStrictSubsetOfGitsRules(): void
    {
        foreach (['main', 'ZNB-551', 'feature/ZNB-551_cart.v2', 'release/1.2'] as $name) {
            self::assertTrue(Branches::isValidName($name), $name);
        }
        foreach (['', '-x', '.hidden', '/x', 'x/', 'x.', 'a..b', 'a//b', 'x.lock', 'a.lock/b', 'a b', 'a;b', 'a@{1}', 'a~1', 'a^', 'a:b', "a\nb", str_repeat('a', 201)] as $name) {
            self::assertFalse(Branches::isValidName($name), $name);
        }
    }
}
