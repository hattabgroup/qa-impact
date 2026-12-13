<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Cli;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Cli\ExitCode;
use QaImpact\Tests\Support\TempDirectory;
use Symfony\Component\Process\Process;

#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class ReproInitCommandTest extends TestCase
{
    private const string BIN = __DIR__ . '/../../../bin/qa-impact';

    public function testTheReproducerIsAnalysableAndItsCommitsAreStable(): void
    {
        $first = TempDirectory::create() . '/repro';
        $second = TempDirectory::create() . '/repro';
        self::assertStringContainsString('commits tagged base and head', $this->cli(['repro:init', $first])->getOutput());
        $this->cli(['repro:init', $second]);

        self::assertSame(self::git($first, 'rev-parse', 'head'), self::git($second, 'rev-parse', 'head'), 'the same commits on every machine');
        self::assertSame(['app/code/Acme/Repro/Model/Example.php'], self::lines(self::git($first, 'diff', '--name-only', 'base', 'head')));

        $json = $this->analyze($first);
        self::assertSame('complete', $json['status']);
        self::assertSame(['ep:rest:GET:/V1/acme/repro/greeting/:name', 'ep:soap:Acme\Repro\Api\ExampleInterface::greet'], array_column($json['entry_points'], 'id'));
    }

    public function testTheReadmeStepsReshapeIt(): void
    {
        $repo = TempDirectory::create() . '/repro';
        $this->cli(['repro:init', $repo, '--module=Shop_Thing']);
        self::assertFileExists($repo . '/app/code/Shop/Thing/Model/Example.php');

        // Steps 1 to 4 of its README: a cron job is added to base, and head changes the class it calls.
        $readme = (string) file_get_contents($repo . '/README.md');
        foreach (['git reset -q --hard base', 'git add -A && git commit -q --amend -m "base: the code before the change" && git tag -f base', 'git add -A && git commit -q -m "head: the change" && git tag -f head'] as $step) {
            self::assertStringContainsString($step, $readme);
        }
        self::shell($repo, 'git reset -q --hard base');
        mkdir($repo . '/app/code/Shop/Thing/Cron');
        file_put_contents($repo . '/app/code/Shop/Thing/Cron/Clean.php', "<?php\n\nnamespace Shop\\Thing\\Cron;\n\nuse Shop\\Thing\\Model\\Cleaner;\n\nclass Clean\n{\n    public function __construct(private Cleaner \$cleaner)\n    {\n    }\n\n    public function execute(): void\n    {\n        \$this->cleaner->clean();\n    }\n}\n");
        file_put_contents($repo . '/app/code/Shop/Thing/Model/Cleaner.php', "<?php\n\nnamespace Shop\\Thing\\Model;\n\nclass Cleaner\n{\n    public function clean(): int\n    {\n        return 0;\n    }\n}\n");
        file_put_contents($repo . '/app/code/Shop/Thing/etc/crontab.xml', "<?xml version=\"1.0\"?>\n<config>\n    <group id=\"default\">\n        <job name=\"shop_thing_clean\" instance=\"Shop\\Thing\\Cron\\Clean\" method=\"execute\">\n            <schedule>0 * * * *</schedule>\n        </job>\n    </group>\n</config>\n");
        self::shell($repo, 'git add -A && git commit -q --amend -m "base: the code before the change" && git tag -f base');
        file_put_contents($repo . '/app/code/Shop/Thing/Model/Cleaner.php', str_replace('return 0;', 'return 1;', (string) file_get_contents($repo . '/app/code/Shop/Thing/Model/Cleaner.php')));
        self::shell($repo, 'git add -A && git commit -q -m "head: the change" && git tag -f head');

        self::assertSame(['ep:cron:shop_thing_clean'], array_column($this->analyze($repo)['entry_points'], 'id'));
    }

    public function testTheLaravelReproducerIsAnalysableAndItsCommitsAreStable(): void
    {
        $first = TempDirectory::create() . '/repro';
        $second = TempDirectory::create() . '/repro';
        self::assertStringContainsString('a Laravel application, commits tagged base and head', $this->cli(['repro:init', $first, '--framework=laravel'])->getOutput());
        $this->cli(['repro:init', $second, '-f', 'laravel']);

        self::assertSame(self::git($first, 'rev-parse', 'head'), self::git($second, 'rev-parse', 'head'), 'the same commits on every machine');
        self::assertSame(['app/Services/FriendlyGreeter.php'], self::lines(self::git($first, 'diff', '--name-only', 'base', 'head')));

        $json = $this->analyze($first);
        self::assertSame(['complete', ['laravel' => '1']], [$json['status'], \is_array($json['tool']) ? $json['tool']['adapters'] : null]);
        self::assertSame(['ep:route:GET:/greeting/{name}'], array_column($json['entry_points'], 'id'), 'through the binding in AppServiceProvider');
    }

    public function testTheLaravelReadmeStepsReshapeIt(): void
    {
        $repo = TempDirectory::create() . '/repro';
        $this->cli(['repro:init', $repo, '--framework=laravel']);
        self::assertStringContainsString('For Laravel 10 or earlier, replace `bootstrap/app.php` with the HTTP and Console Kernels.', (string) file_get_contents($repo . '/README.md'));

        // Steps 1 to 4: a command that uses the greeter is added to base, and head changes the greeter.
        self::shell($repo, 'git reset -q --hard base');
        mkdir($repo . '/app/Console/Commands', 0o777, true);
        file_put_contents($repo . '/app/Console/Commands/Greet.php', "<?php\n\nnamespace App\\Console\\Commands;\n\nuse App\\Contracts\\Greeter;\nuse Illuminate\\Console\\Command;\n\nclass Greet extends Command\n{\n    protected \$signature = 'greet {name}';\n\n    public function handle(Greeter \$greeter): void\n    {\n        \$this->info(\$greeter->greet(\$this->argument('name')));\n    }\n}\n");
        self::shell($repo, 'git add -A && git commit -q --amend -m "base: the code before the change" && git tag -f base');
        file_put_contents($repo . '/app/Services/FriendlyGreeter.php', str_replace("'Hello '", "'Hi '", (string) file_get_contents($repo . '/app/Services/FriendlyGreeter.php')));
        self::shell($repo, 'git add -A && git commit -q -m "head: the change" && git tag -f head');

        $ids = array_column($this->analyze($repo)['entry_points'], 'id');
        sort($ids);
        self::assertSame(['ep:command:greet', 'ep:route:GET:/greeting/{name}'], $ids);
    }

    public function testInvalidInputExits2(): void
    {
        $repo = TempDirectory::create() . '/repro';
        $this->cli(['repro:init', $repo]);
        self::assertStringContainsString('is not an empty directory', $this->cli(['repro:init', $repo], ExitCode::InvalidInput->value)->getErrorOutput());
        self::assertStringContainsString('--module must look like Vendor_Module', $this->cli(['repro:init', TempDirectory::create() . '/x', '--module=acme'], ExitCode::InvalidInput->value)->getErrorOutput());
        self::assertStringContainsString('--framework must be magento or laravel, not "symfony"', $this->cli(['repro:init', TempDirectory::create() . '/x', '--framework=symfony'], ExitCode::InvalidInput->value)->getErrorOutput());
        self::assertStringContainsString('--module is for --framework=magento', $this->cli(['repro:init', TempDirectory::create() . '/x', '--framework=laravel', '--module=Shop_Thing'], ExitCode::InvalidInput->value)->getErrorOutput());
    }

    /**
     * @return array<string, mixed>
     */
    private function analyze(string $repo): array
    {
        $output = $this->cli(['analyze', '--repo=' . $repo, '--cache-dir=' . TempDirectory::create(), '--base=base', '--head=head', '--format=json'])->getOutput();
        $json = json_decode($output, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);

        /** @var array<string, mixed> $json */
        return $json;
    }

    private static function git(string $repo, string ...$args): string
    {
        return (new Process(['git', '-C', $repo, ...$args]))->mustRun()->getOutput();
    }

    private static function shell(string $repo, string $command): void
    {
        (new Process(['bash', '-c', $command], $repo, ['GIT_AUTHOR_NAME' => 'T', 'GIT_AUTHOR_EMAIL' => 't@example.com', 'GIT_COMMITTER_NAME' => 'T', 'GIT_COMMITTER_EMAIL' => 't@example.com']))->mustRun();
    }

    /**
     * @return list<string>
     */
    private static function lines(string $text): array
    {
        return array_values(array_filter(explode("\n", $text)));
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
