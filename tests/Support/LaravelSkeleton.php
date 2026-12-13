<?php

declare(strict_types=1);

namespace QaImpact\Tests\Support;

/**
 * Minimal Laravel projects for the adapter's tests (v0.2 stage L8.2), written for these tests: no
 * code is copied from public apps. `modern()` has the structure of Laravel 11 and later
 * (bootstrap/app.php configures routing and middleware); `classic()` the structure of 10 and
 * earlier (HTTP and Console Kernels, RouteServiceProvider). Each writes into a repository without
 * committing, so a test adds its own files first.
 */
final class LaravelSkeleton
{
    public static function modern(?TempGitRepo $repo = null, string $framework = 'v12.3.0'): TempGitRepo
    {
        $repo ??= TempGitRepo::create();

        return self::common($repo, '^' . self::major($framework) . '.0', $framework)
            ->write('bootstrap/app.php', <<<'PHP'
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

                PHP)
            ->write('routes/console.php', <<<'PHP'
                <?php

                use Illuminate\Support\Facades\Artisan;

                Artisan::command('shop:about', function () {
                    $this->info('A test shop.');
                });

                PHP);
    }

    public static function classic(?TempGitRepo $repo = null, string $framework = 'v10.48.0'): TempGitRepo
    {
        $repo ??= TempGitRepo::create();

        return self::common($repo, '^' . self::major($framework) . '.0', $framework)
            ->write('bootstrap/app.php', <<<'PHP'
                <?php

                $app = new Illuminate\Foundation\Application(
                    $_ENV['APP_BASE_PATH'] ?? dirname(__DIR__)
                );

                $app->singleton(Illuminate\Contracts\Http\Kernel::class, App\Http\Kernel::class);
                $app->singleton(Illuminate\Contracts\Console\Kernel::class, App\Console\Kernel::class);

                return $app;

                PHP)
            ->write('app/Http/Kernel.php', <<<'PHP'
                <?php

                namespace App\Http;

                use Illuminate\Foundation\Http\Kernel as HttpKernel;

                class Kernel extends HttpKernel
                {
                    protected $middleware = [
                        \Illuminate\Http\Middleware\HandleCors::class,
                    ];

                    protected $middlewareGroups = [
                        'web' => [
                            \Illuminate\Session\Middleware\StartSession::class,
                        ],
                        'api' => [
                            \Illuminate\Routing\Middleware\SubstituteBindings::class,
                        ],
                    ];

                    protected $middlewareAliases = [
                        'auth' => \App\Http\Middleware\Authenticate::class,
                    ];
                }

                PHP)
            ->write('app/Providers/RouteServiceProvider.php', <<<'PHP'
                <?php

                namespace App\Providers;

                use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
                use Illuminate\Support\Facades\Route;

                class RouteServiceProvider extends ServiceProvider
                {
                    public function boot(): void
                    {
                        $this->routes(function () {
                            Route::middleware('api')->prefix('api')->group(base_path('routes/api.php'));
                            Route::middleware('web')->group(base_path('routes/web.php'));
                        });
                    }
                }

                PHP)
            ->write('app/Console/Kernel.php', <<<'PHP'
                <?php

                namespace App\Console;

                use Illuminate\Console\Scheduling\Schedule;
                use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

                class Kernel extends ConsoleKernel
                {
                    protected function schedule(Schedule $schedule): void
                    {
                    }
                }

                PHP)
            ->write('routes/api.php', "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n");
    }

    private static function common(TempGitRepo $repo, string $constraint, string $installed): TempGitRepo
    {
        $manifest = [
            'name' => 'acme/shop',
            'type' => 'project',
            'require' => ['php' => '^8.2', 'laravel/framework' => $constraint],
            'require-dev' => ['phpunit/phpunit' => '^11.5'],
            'autoload' => ['psr-4' => ['App\\' => 'app/', 'Database\\Factories\\' => 'database/factories/']],
            'autoload-dev' => ['psr-4' => ['Tests\\' => 'tests/']],
        ];
        $lock = [
            'packages' => [['name' => 'laravel/framework', 'version' => $installed]],
            'packages-dev' => [['name' => 'phpunit/phpunit', 'version' => '11.5.2']],
        ];

        return $repo
            ->write('composer.json', json_encode($manifest, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR) . "\n")
            ->write('composer.lock', json_encode($lock, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR) . "\n")
            ->write('artisan', "#!/usr/bin/env php\n<?php\n\n// Runs the console application of this test shop.\n")
            ->write('app/Http/Controllers/Controller.php', "<?php\n\nnamespace App\\Http\\Controllers;\n\nabstract class Controller\n{\n}\n")
            ->write('app/Providers/AppServiceProvider.php', "<?php\n\nnamespace App\\Providers;\n\nuse Illuminate\\Support\\ServiceProvider;\n\nclass AppServiceProvider extends ServiceProvider\n{\n    public function register(): void\n    {\n    }\n}\n")
            ->write('routes/web.php', "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/', function () {\n    return view('welcome');\n});\n")
            ->write('resources/views/welcome.blade.php', "<h1>{{ config('app.name') }}</h1>\n@if (\$user)\n    <p>Hello {{ \$user->name }}</p>\n@endif\n")
            ->write('storage/logs/laravel.log', "[2026-12-13] local.INFO: started\n");
    }

    private static function major(string $version): int
    {
        return (int) ltrim($version, 'v');
    }
}
