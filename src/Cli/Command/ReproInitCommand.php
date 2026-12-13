<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Git\GitRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/**
 * Scaffolds a two-commit repository, Magento-shaped or a Laravel application (v0.2 stage L8.3), to
 * reproduce an inaccurate finding with made-up code.
 */
#[AsCommand(name: 'repro:init', description: 'Create a small two-commit repository to reproduce an inaccurate finding')]
final class ReproInitCommand extends Command
{
    private const string DATE = '2026-01-01T00:00:00Z';

    private const array FRAMEWORKS = ['magento', 'laravel'];

    protected function configure(): void
    {
        $this
            ->addArgument('directory', InputArgument::REQUIRED, 'A new or empty directory')
            ->addOption('framework', 'f', InputOption::VALUE_REQUIRED, 'magento or laravel', 'magento')
            ->addOption('module', 'm', InputOption::VALUE_REQUIRED, 'The module to create, as Vendor_Module (magento)', 'Acme_Repro')
            ->setHelp(<<<'HELP'
                Creates a Git repository with two commits: <info>base</info>, and <info>head</info>, which changes a method body.
                It contains no framework code. Reshape it into the smallest copy of your case, then attach it to the issue.

                  --framework=magento   one Magento-shaped module: an interface, its di.xml preference, and a REST route (the default)
                  --framework=laravel   a Laravel 12 application: an interface bound in AppServiceProvider, and a route whose controller uses it

                  <info>qa-impact repro:init /tmp/repro</info>
                  <info>qa-impact analyze --repo=/tmp/repro --base=base --head=head</info>

                The README.md in the new repository has the steps.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $directory = $input->getArgument('directory');
        $module = $input->getOption('module');
        $framework = $input->getOption('framework');
        \assert(\is_string($directory) && \is_string($module) && \is_string($framework));
        if (!\in_array($framework, self::FRAMEWORKS, true)) {
            throw new InvalidInputException(\sprintf('--framework must be %s, not "%s".', implode(' or ', self::FRAMEWORKS), $framework));
        }
        if ('laravel' === $framework && $input->hasParameterOption(['--module', '-m'], true)) {
            throw new InvalidInputException('--module is for --framework=magento; a Laravel reproducer is one application.');
        }
        if (1 !== preg_match('/^([A-Z][A-Za-z0-9]*)_([A-Z][A-Za-z0-9]*)$/', $module, $name)) {
            throw new InvalidInputException(\sprintf('--module must look like Vendor_Module, not "%s".', $module));
        }
        if (file_exists($directory) && (!is_dir($directory) || [] !== array_diff((array) scandir($directory), ['.', '..']))) {
            throw new InvalidInputException(\sprintf('%s already exists and is not an empty directory.', $directory));
        }
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new InvalidInputException(\sprintf('Cannot create %s.', $directory));
        }
        $root = (string) realpath($directory);
        [, $vendor, $short] = $name;
        $namespace = $vendor . '\\' . $short;
        $path = "app/code/{$vendor}/{$short}";
        [$files, $head, $what] = 'laravel' === $framework
            ? [self::laravelFiles(), ['app/Services/FriendlyGreeter.php' => self::greeter("return 'Hello, ' . \$name . '!';")], 'a Laravel application']
            : [self::files($module, $namespace, $path, $vendor, $short), ["{$path}/Model/Example.php" => self::example($namespace, "return 'Hello, ' . \$name . '!';")], 'module ' . $module];

        $this->git($root, ['init', '-q']);
        foreach ($files as $file => $content) {
            self::write($root . '/' . $file, $content);
        }
        $this->commit($root, 'base: the code before the change');
        $this->git($root, ['tag', 'base']);

        foreach ($head as $file => $content) {
            self::write($root . '/' . $file, $content);
        }
        $this->commit($root, 'head: the change');
        $this->git($root, ['tag', 'head']);

        $output->writeln(OutputFormatter::escape(\sprintf('Created %s: %s, commits tagged base and head.', $root, $what)));
        $output->writeln(OutputFormatter::escape(\sprintf('Try it:      qa-impact analyze --repo=%s --base=base --head=head', $root)));
        $output->writeln(OutputFormatter::escape(\sprintf('Then reshape it into your case: see %s/README.md', $root)));

        return ExitCode::Complete->value;
    }

    /**
     * @return array<string, string> path => content
     */
    private static function files(string $module, string $namespace, string $path, string $vendor, string $short): array
    {
        $route = '/V1/' . strtolower($vendor) . '/' . strtolower($short) . '/greeting';
        $json = static fn(string $s): string => substr(json_encode($s, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR), 1, -1);

        return [
            'README.md' => self::readme(
                <<<MD
                    A Magento-shaped repository with made-up code, to show an inaccurate finding of [QA Impact](https://github.com/hattabgroup/qa-impact). It has two commits, tagged `base` and `head`:

                    - `base`: the module `{$module}` with `ExampleInterface`, its di.xml preference `Example`, and the REST route `GET {$route}`;
                    - `head`: a change to the body of `Example::greet()`.
                    MD,
                <<<'MD'
                    2. Add or edit files so they have the same shape as the classes, XML and calls of your case:
                       interfaces, di.xml, plugins, routes, and the calls between them. Add modules to `app/etc/config.php`.
                    MD,
            ),
            'composer.json' => "{\n    \"name\": \"{$json(strtolower($vendor . '/' . $short))}-repro\",\n    \"description\": \"A QA Impact reproducer\"\n}\n",
            'vendor/autoload.php' => "<?php\n",
            'app/etc/config.php' => "<?php\nreturn [\n    'modules' => [\n        '{$module}' => 1,\n    ],\n];\n",
            "{$path}/registration.php" => <<<PHP
                <?php

                use Magento\\Framework\\Component\\ComponentRegistrar;

                ComponentRegistrar::register(ComponentRegistrar::MODULE, '{$module}', __DIR__);

                PHP,
            "{$path}/etc/module.xml" => <<<XML
                <?xml version="1.0"?>
                <config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:framework:Module/etc/module.xsd">
                    <module name="{$module}"/>
                </config>

                XML,
            "{$path}/etc/di.xml" => <<<XML
                <?xml version="1.0"?>
                <config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:framework:ObjectManager/etc/config.xsd">
                    <preference for="{$namespace}\\Api\\ExampleInterface" type="{$namespace}\\Model\\Example"/>
                </config>

                XML,
            "{$path}/etc/webapi.xml" => <<<XML
                <?xml version="1.0"?>
                <routes xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:module:Magento_Webapi:etc/webapi.xsd">
                    <route url="{$route}/:name" method="GET">
                        <service class="{$namespace}\\Api\\ExampleInterface" method="greet"/>
                        <resources>
                            <resource ref="anonymous"/>
                        </resources>
                    </route>
                </routes>

                XML,
            "{$path}/Api/ExampleInterface.php" => <<<PHP
                <?php

                namespace {$namespace}\\Api;

                interface ExampleInterface
                {
                    public function greet(string \$name): string;
                }

                PHP,
            "{$path}/Model/Example.php" => self::example($namespace, "return 'Hello ' . \$name;"),
        ];
    }

    /**
     * @return array<string, string> path => content
     */
    private static function laravelFiles(): array
    {
        return [
            'README.md' => self::readme(
                <<<'MD'
                    A Laravel application with made-up code, to show an inaccurate finding of [QA Impact](https://github.com/hattabgroup/qa-impact). It has no Laravel code and no `vendor/`. It has two commits, tagged `base` and `head`:

                    - `base`: the interface `App\Contracts\Greeter`, bound to `App\Services\FriendlyGreeter` in `AppServiceProvider`, and the route `GET /greeting/{name}`, whose `GreetingController` uses it;
                    - `head`: a change to the body of `FriendlyGreeter::greet()`.
                    MD,
                <<<'MD'
                    2. Add or edit files so they have the same shape as the classes, routes and calls of your case:
                       routes, controllers, providers and bindings, commands and `routes/console.php`, jobs, events and listeners,
                       Blade templates, Livewire components, Inertia pages. Set the Laravel version of your case in
                       `composer.json` and `composer.lock`, and add the packages it uses (Livewire, Inertia, Filament) to both.
                       For Laravel 10 or earlier, replace `bootstrap/app.php` with the HTTP and Console Kernels.
                    MD,
            ),
            'composer.json' => <<<'JSON'
                {
                    "name": "acme/repro",
                    "description": "A QA Impact reproducer",
                    "type": "project",
                    "require": {
                        "php": "^8.2",
                        "laravel/framework": "^12.0"
                    },
                    "autoload": {
                        "psr-4": {
                            "App\\": "app/"
                        }
                    }
                }

                JSON,
            'composer.lock' => <<<'JSON'
                {
                    "packages": [
                        { "name": "laravel/framework", "version": "v12.0.0" }
                    ],
                    "packages-dev": []
                }

                JSON,
            'bootstrap/app.php' => <<<'PHP'
                <?php

                use Illuminate\Foundation\Application;
                use Illuminate\Foundation\Configuration\Exceptions;
                use Illuminate\Foundation\Configuration\Middleware;

                return Application::configure(basePath: dirname(__DIR__))
                    ->withRouting(
                        web: __DIR__.'/../routes/web.php',
                        commands: __DIR__.'/../routes/console.php',
                        health: '/up',
                    )
                    ->withMiddleware(function (Middleware $middleware): void {
                        //
                    })
                    ->withExceptions(function (Exceptions $exceptions): void {
                        //
                    })->create();

                PHP,
            'bootstrap/providers.php' => "<?php\n\nreturn [\n    App\\Providers\\AppServiceProvider::class,\n];\n",
            'routes/web.php' => <<<'PHP'
                <?php

                use App\Http\Controllers\GreetingController;
                use Illuminate\Support\Facades\Route;

                Route::get('/greeting/{name}', [GreetingController::class, 'show']);

                PHP,
            'routes/console.php' => "<?php\n\n// Artisan::command() closures and Schedule:: tasks go here.\n",
            'app/Providers/AppServiceProvider.php' => <<<'PHP'
                <?php

                namespace App\Providers;

                use App\Contracts\Greeter;
                use App\Services\FriendlyGreeter;
                use Illuminate\Support\ServiceProvider;

                class AppServiceProvider extends ServiceProvider
                {
                    public function register(): void
                    {
                        $this->app->bind(Greeter::class, FriendlyGreeter::class);
                    }
                }

                PHP,
            'app/Contracts/Greeter.php' => <<<'PHP'
                <?php

                namespace App\Contracts;

                interface Greeter
                {
                    public function greet(string $name): string;
                }

                PHP,
            'app/Services/FriendlyGreeter.php' => self::greeter("return 'Hello ' . \$name;"),
            'app/Http/Controllers/Controller.php' => "<?php\n\nnamespace App\\Http\\Controllers;\n\nabstract class Controller\n{\n}\n",
            'app/Http/Controllers/GreetingController.php' => <<<'PHP'
                <?php

                namespace App\Http\Controllers;

                use App\Contracts\Greeter;

                class GreetingController extends Controller
                {
                    public function show(string $name, Greeter $greeter): string
                    {
                        return $greeter->greet($name);
                    }
                }

                PHP,
        ];
    }

    private static function greeter(string $body): string
    {
        return <<<PHP
            <?php

            namespace App\\Services;

            use App\\Contracts\\Greeter;

            class FriendlyGreeter implements Greeter
            {
                public function greet(string \$name): string
                {
                    {$body}
                }
            }

            PHP;
    }

    /** The README: what the reproducer has, then the steps to reshape it, with the framework's step 2. */
    private static function readme(string $about, string $shape): string
    {
        return <<<MD
            # QA Impact reproducer

            {$about}

            ```
            qa-impact analyze --repo=. --base=base --head=head
            ```

            ## Reproducing your case

            Keep it as small as you can, and use made-up names, not your project's code.

            1. Go back to the code before the change:
               ```
               git reset -q --hard base
               ```
            {$shape}
            3. Save it as the new `base`:
               ```
               git add -A && git commit -q --amend -m "base: the code before the change" && git tag -f base
               ```
            4. Make the change, and save it as the new `head`:
               ```
               git add -A && git commit -q -m "head: the change" && git tag -f head
               ```
            5. Check that `qa-impact analyze --repo=. --base=base --head=head` shows the same problem.
            6. Pack the folder, `.git` included, and attach it to the issue:
               ```
               tar -czf ../qa-impact-repro.tar.gz .
               ```

            MD;
    }

    private static function example(string $namespace, string $body): string
    {
        return <<<PHP
            <?php

            namespace {$namespace}\\Model;

            use {$namespace}\\Api\\ExampleInterface;

            class Example implements ExampleInterface
            {
                public function greet(string \$name): string
                {
                    {$body}
                }
            }

            PHP;
    }

    private static function write(string $file, string $content): void
    {
        $directory = \dirname($file);
        if ((!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) || false === @file_put_contents($file, $content)) {
            throw new InvalidInputException(\sprintf('Cannot write %s.', $file));
        }
    }

    private function commit(string $root, string $message): void
    {
        $this->git($root, ['add', '-A']);
        $this->git($root, ['commit', '-q', '-m', $message]);
    }

    /**
     * Runs git with a fixed identity and date, so it works without a Git identity configured.
     *
     * @param list<string> $args
     */
    private function git(string $root, array $args): void
    {
        $process = new Process(
            ['git', '-C', $root, '-c', 'init.defaultBranch=main', '-c', 'commit.gpgSign=false', '-c', 'tag.gpgSign=false', '-c', 'core.autocrlf=false', ...$args],
            env: [
                ...GitRunner::environment(),
                'GIT_AUTHOR_NAME' => 'QA Impact reproducer', 'GIT_AUTHOR_EMAIL' => 'repro@example.com', 'GIT_AUTHOR_DATE' => self::DATE,
                'GIT_COMMITTER_NAME' => 'QA Impact reproducer', 'GIT_COMMITTER_EMAIL' => 'repro@example.com', 'GIT_COMMITTER_DATE' => self::DATE,
            ],
        );
        $process->run();
        if (!$process->isSuccessful()) {
            throw new InvalidInputException(\sprintf('git %s failed: %s', implode(' ', $args), trim($process->getErrorOutput())));
        }
    }
}
