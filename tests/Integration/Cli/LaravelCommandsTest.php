<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Cli;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Cli\ExitCode;
use QaImpact\Tests\Support\LaravelSkeleton;
use QaImpact\Tests\Support\TempDirectory;
use Symfony\Component\Process\Process;

/**
 * `laravel:routes`, alone and with --compare against a route:list baseline (v0.2 stage L3.6).
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class LaravelCommandsTest extends TestCase
{
    private const string BIN = __DIR__ . '/../../../bin/qa-impact';

    /** @var list<string> */
    private static array $common = [];

    private static string $baseline = '';

    public static function setUpBeforeClass(): void
    {
        $repo = LaravelSkeleton::modern()
            ->write('routes/web.php', <<<'PHP'
                <?php

                use App\Http\Controllers\UserController;
                use Illuminate\Support\Facades\Route;

                Route::get('/', fn () => 'home');
                Route::get('/users/{user}', [UserController::class, 'show'])->name('users.show')->middleware('auth');
                Route::get('/about', fn () => 'about');
                Route::get($computed, fn () => 'computed');

                PHP)
            ->write('app/Http/Controllers/UserController.php', <<<'PHP'
                <?php

                namespace App\Http\Controllers;

                class UserController
                {
                    public function show(string $user) {}

                    public function secret() {}
                }

                PHP);
        $repo->commit('v1');
        self::$common = ['--repo=' . $repo->path, '--cache-dir=' . TempDirectory::create()];

        $route = static fn(string $method, string $uri, ?string $name, string $action, array $middleware, ?string $path = null): array => ['domain' => null, 'method' => $method, 'uri' => $uri, 'name' => $name, 'action' => $action, 'middleware' => $middleware, 'path' => $path];
        self::$baseline = TempDirectory::create() . '/routes.json';
        file_put_contents(self::$baseline, json_encode([
            $route('GET|HEAD', '/', 'home', 'Closure', ['web'], 'routes/web.php:6'),
            $route('GET|HEAD', '_debugbar/open', 'debugbar.openhandler', 'Fruitcake\LaravelDebugbar\Controllers\OpenHandlerController@handle', ['Fruitcake\LaravelDebugbar\Middleware\DebugbarEnabled']),
            $route('GET|HEAD', 'livewire/livewire.js', null, 'Closure', [], 'vendor/livewire/livewire/src/Mechanisms/FrontendAssets/FrontendAssets.php:40'),
            $route('GET|HEAD', 'secret', null, 'App\Http\Controllers\UserController@secret', ['web']),
            $route('GET|HEAD', 'up', null, 'Closure', []),
            $route('GET|HEAD', 'users/{user}', 'users.show', 'App\Http\Controllers\UserController@show', ['web', 'Illuminate\Auth\Middleware\Authenticate']),
        ], \JSON_THROW_ON_ERROR));
    }

    public function testListsTheRoutesAndTheirIssues(): void
    {
        $output = $this->cli(['laravel:routes', ...self::$common])->getOutput();

        self::assertStringContainsString(<<<'TEXT'
              GET|HEAD  /  Closure  [web]  routes/web.php:6
              GET|HEAD  users/{user}  (users.show)  App\Http\Controllers\UserController@show  [web, auth]  routes/web.php:7
              GET|HEAD  about  Closure  [web]  routes/web.php:8
              GET|HEAD  ?  Closure  [web]  routes/web.php:9  {uri_dynamic}
            TEXT, $output);
        self::assertMatchesRegularExpression('/^5 route\(s\) at HEAD \([0-9a-f]{7}\)$/m', $output, 'the four above and the health check');
        self::assertStringContainsString("1 issue(s):\n  route_uri_dynamic ", $output);

        $json = json_decode($this->cli(['laravel:routes', '--format=json', ...self::$common])->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertCount(5, $json['routes']);
        self::assertSame(['route_uri_dynamic'], array_column($json['issues'], 'code'));
    }

    public function testComparesWithARouteListBaseline(): void
    {
        $output = $this->cli(['laravel:routes', '--compare=' . self::$baseline, ...self::$common])->getOutput();

        self::assertStringContainsString(<<<'TEXT'
              recall 0.500 (3 of 6 found); 3 missed (2 outside the project); 1 not in the baseline; 1 with an unreadable URI
            Missed (in the baseline only):
              GET|HEAD  _debugbar/open  Fruitcake\LaravelDebugbar\Controllers\OpenHandlerController@handle  (outside the project)
              GET|HEAD  livewire/livewire.js  Closure  (outside the project)
              GET|HEAD  secret  App\Http\Controllers\UserController@secret
            Not in the baseline (read statically only):
              GET|HEAD  about  Closure  [web]  routes/web.php:8
            Not compared (URI not readable):
              GET|HEAD  ?  Closure  [web]  routes/web.php:9  {uri_dynamic}
            Differences in found routes:
              GET|HEAD  /  name: baseline "home", read (none)
            TEXT, $output, 'the auth alias matches its class in the baseline; the health check has no middleware');

        $json = json_decode($this->cli(['laravel:routes', '--compare=' . self::$baseline, '--format=json', ...self::$common])->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(0.5, $json['recall']);
        self::assertSame([6, 3, 5], [$json['baseline_routes'], $json['matched'], $json['derived_routes']]);
        self::assertSame([true, true, false], array_column($json['missed'], 'outside_project'));
        self::assertSame([['field' => 'name', 'baseline' => 'home', 'derived' => null]], array_map(static fn(array $d): array => array_diff_key($d, ['route' => true]), $json['differences']));
    }

    public function testRejectsAFileThatIsNotARouteList(): void
    {
        $bad = TempDirectory::create() . '/bad.json';
        file_put_contents($bad, '{"routes": []}');
        $process = $this->cli(['laravel:routes', '--compare=' . $bad, ...self::$common], ExitCode::InvalidInput);

        self::assertStringContainsString('is not the output of `php artisan route:list --json`', $process->getErrorOutput());
    }

    /**
     * @param list<string> $args
     */
    private function cli(array $args, ExitCode $expected = ExitCode::Complete): Process
    {
        $process = new Process([\PHP_BINARY, self::BIN, ...$args]);
        $process->run();
        self::assertSame($expected->value, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        return $process;
    }
}
