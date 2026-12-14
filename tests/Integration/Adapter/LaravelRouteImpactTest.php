<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Adapter;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Laravel\LaravelAdapter;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ConfigChange;
use QaImpact\Impact\Hop;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Impact\ReachedEntryPoint;
use QaImpact\Impact\Seed;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\IndexedEdge;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Result\AnalysisResult;
use QaImpact\Tests\Support\LaravelSkeleton;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * Laravel routes as entry points (v0.2 stage L3.4): what a route and a middleware group target,
 * the FormRequest and route binding edges, and what a change of each reaches.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class LaravelRouteImpactTest extends TestCase
{
    private const string BOOTSTRAP = <<<'PHP'
        <?php

        use Illuminate\Foundation\Application;
        use Illuminate\Foundation\Configuration\Middleware;

        return Application::configure(basePath: dirname(__DIR__))
            ->withRouting(
                web: __DIR__.'/../routes/web.php',
                health: '/up',
            )
            ->withMiddleware(function (Middleware $middleware): void {
                $middleware->alias(['admin' => \App\Http\Middleware\EnsureAdmin::class, 'auth' => \App\Http\Middleware\Authenticate::class]);
                $middleware->web(append: [%s]);
            })
            ->create();

        PHP;

    private const string ROUTES = <<<'PHP'
        <?php

        use App\Http\Controllers\PostController;
        use App\Http\Requests\StorePostRequest;
        use Illuminate\Support\Facades\Route;

        Route::get('/', fn () => view('welcome'));
        Route::middleware('admin')->group(function () {
            Route::get('/posts/{post}', [PostController::class, 'show'])->name('posts.show')%s;
            Route::put('/posts/{post}', [PostController::class, 'update'])->middleware('auth');
        });
        Route::post('/quick', function (StorePostRequest $request) {
            return 'stored';
        });
        Route::any('/hook', fn () => 'ok');
        Route::get('/other/{id}', [PostController::class, 'other']);

        PHP;

    /** @var array<string, string> */
    private const array APP = [
        'app/Http/Controllers/PostController.php' => <<<'PHP'
            <?php

            namespace App\Http\Controllers;

            use App\Http\Requests\UpdatePostRequest;
            use App\Models\Post;

            class PostController extends Controller
            {
                public function show(Post $post)
                {
                    return $post->title;
                }

                public function update(UpdatePostRequest $request, Post $post)
                {
                    return $post->title;
                }

                public function other(Post $post)
                {
                    return $post->title;
                }
            }

            PHP,
        'app/Http/Requests/BaseRequest.php' => <<<'PHP'
            <?php

            namespace App\Http\Requests;

            use Illuminate\Foundation\Http\FormRequest;

            abstract class BaseRequest extends FormRequest
            {
                public function messages(): array
                {
                    return ['required' => 'Please fill in :attribute.'];
                }
            }

            PHP,
        'app/Http/Requests/UpdatePostRequest.php' => <<<'PHP'
            <?php

            namespace App\Http\Requests;

            class UpdatePostRequest extends BaseRequest
            {
                public function authorize(): bool
                {
                    return true;
                }

                public function rules(): array
                {
                    return ['title' => 'required|max:%d'];
                }
            }

            PHP,
        'app/Http/Requests/StorePostRequest.php' => <<<'PHP'
            <?php

            namespace App\Http\Requests;

            use Illuminate\Foundation\Http\FormRequest;

            class StorePostRequest extends FormRequest
            {
                public function rules(): array
                {
                    return ['title' => 'required'];
                }
            }

            PHP,
        'app/Models/Post.php' => <<<'PHP'
            <?php

            namespace App\Models;

            use Illuminate\Database\Eloquent\Model;

            class Post extends Model
            {
                public function getRouteKeyName(): string
                {
                    return '%s';
                }
            }

            PHP,
        'app/Http/Middleware/EnsureAdmin.php' => <<<'PHP'
            <?php

            namespace App\Http\Middleware;

            class EnsureAdmin
            {
                public function handle($request, \Closure $next)
                {
                    return %s;
                }
            }

            PHP,
        'app/Http/Middleware/Authenticate.php' => <<<'PHP'
            <?php

            namespace App\Http\Middleware;

            class Authenticate extends \Illuminate\Auth\Middleware\Authenticate
            {
                protected function redirectTo($request): ?string
                {
                    return '%s';
                }
            }

            PHP,
        'app/Http/Middleware/Locale.php' => <<<'PHP'
            <?php

            namespace App\Http\Middleware;

            class Locale
            {
                public function handle($request, \Closure $next)
                {
                    return $next($request);
                }
            }

            PHP,
    ];

    private const array DEFAULTS = [
        'bootstrap' => '\App\Http\Middleware\Locale::class',
        'routes' => '',
        'app/Http/Requests/UpdatePostRequest.php' => 255,
        'app/Models/Post.php' => 'slug',
        'app/Http/Middleware/EnsureAdmin.php' => '$next($request)',
        'app/Http/Middleware/Authenticate.php' => '/login',
    ];

    public function testRoutesAndGroupsTargetTheirActionsAndMiddleware(): void
    {
        $repo = self::project(self::DEFAULTS);
        $repo->commit('v1');
        [$entryPoints] = self::index($repo);
        $app = array_values(array_filter(array_map(
            static fn(EntryPoint $ep): string => $ep->id . ' → ' . $ep->target->display . ' (' . $ep->strength->value . ')',
            array_filter($entryPoints, static fn(EntryPoint $ep): bool => str_starts_with($ep->kind, 'route')),
        ), static fn(string $line): bool => !str_contains($line, '→ Illuminate\\')));

        self::assertSame([
            'ep:route:ANY:/hook → closure:routes/web.php@any(\'/hook\') (proven)',
            'ep:route:GET:/ → closure:routes/web.php@get(\'/\') (proven)',
            'ep:route:GET:/other/{id} → App\Http\Controllers\PostController::other() (proven)',
            'ep:route:GET:/posts/{post} → App\Http\Controllers\PostController::show() (proven)',
            'ep:route:GET:/posts/{post} → App\Http\Middleware\EnsureAdmin::handle() (proven)',
            'ep:route:POST:/quick → closure:routes/web.php@post(\'/quick\') (proven)',
            'ep:route:PUT:/posts/{post} → App\Http\Controllers\PostController::update() (proven)',
            'ep:route:PUT:/posts/{post} → App\Http\Middleware\Authenticate::redirectTo() (inferred)',
            'ep:route:PUT:/posts/{post} → App\Http\Middleware\EnsureAdmin::handle() (proven)',
            'ep:route_group:web → App\Http\Middleware\Locale::handle() (proven)',
        ], $app, 'an app middleware without handle() is reached through its methods; the health route runs no app code');

        $byId = [];
        foreach ($entryPoints as $ep) {
            $byId[$ep->id] ??= $ep;
        }
        self::assertSame('methods PUT; middleware web, App\Http\Middleware\EnsureAdmin, App\Http\Middleware\Authenticate', $byId['ep:route:PUT:/posts/{post}']->via);
        self::assertSame(['routes/web.php', 10], [$byId['ep:route:PUT:/posts/{post}']->location->path, $byId['ep:route:PUT:/posts/{post}']->location->startLine]);
        self::assertArrayHasKey('ep:route_group:global', $byId);
        self::assertStringEndsWith('Illuminate\Routing\Middleware\SubstituteBindings, App\Http\Middleware\Locale', (string) $byId['ep:route_group:web']->via);
        self::assertSame(['bootstrap/app.php', 13], [$byId['ep:route_group:web']->location->path, $byId['ep:route_group:web']->location->startLine]);
    }

    public function testFormRequestsAndBoundModelsAreEdgesFromTheAction(): void
    {
        $repo = self::project(self::DEFAULTS);
        $repo->commit('v1');
        [, $edges] = self::index($repo);

        self::assertSame([
            'form_request App\Http\Controllers\PostController::update() → App\Http\Requests\BaseRequest::messages()',
            'form_request App\Http\Controllers\PostController::update() → App\Http\Requests\UpdatePostRequest::authorize()',
            'form_request App\Http\Controllers\PostController::update() → App\Http\Requests\UpdatePostRequest::rules()',
            "form_request closure:routes/web.php@post('/quick') → App\\Http\\Requests\\StorePostRequest::rules()",
            'route_binding App\Http\Controllers\PostController::show() → App\Models\Post::getRouteKeyName()',
            'route_binding App\Http\Controllers\PostController::update() → App\Models\Post::getRouteKeyName()',
        ], self::sorted(array_map(static fn(IndexedEdge $e): string => $e->kind . ' ' . $e->source->display . ' → ' . $e->target->display, array_values(array_filter($edges, static fn(IndexedEdge $e): bool => \in_array($e->kind, ['form_request', 'route_binding'], true))))), 'other(Post $post) has no {post} in its URI');
    }

    public function testAChangedMiddlewareFormRequestOrModelReachesItsRoutes(): void
    {
        self::assertSame(['ep:route:GET:/posts/{post}', 'ep:route:PUT:/posts/{post}'], self::reached(['app/Http/Middleware/EnsureAdmin.php' => '$next($request->merge([]))']));
        self::assertSame(['ep:route:PUT:/posts/{post}'], self::reached(['app/Http/Middleware/Authenticate.php' => '/sign-in']));

        $rules = self::analyze(['app/Http/Requests/UpdatePostRequest.php' => 120]);
        self::assertSame(['ep:route:PUT:/posts/{post}'], self::ids($rules));
        self::assertContains('App\Http\Controllers\PostController::update() -form_request-> App\Http\Requests\UpdatePostRequest::rules()', self::hops($rules->reached[0]));

        $binding = self::analyze(['app/Models/Post.php' => 'uuid']);
        self::assertSame(['ep:route:GET:/posts/{post}', 'ep:route:PUT:/posts/{post}'], self::ids($binding), 'not GET /other/{id}');
        self::assertContains('App\Http\Controllers\PostController::show() -route_binding-> App\Models\Post::getRouteKeyName()', self::hops($binding->reached[0]));
    }

    public function testAMiddlewareOnlyChangeMakesTheRouteChanged(): void
    {
        $result = self::analyze(['routes' => "->middleware('verified')"]);

        self::assertSame(['ep:ep:route:GET:/posts/{post}@head entry_point_changed'], array_map(static fn(Seed $s): string => $s->id . ' ' . $s->change, array_values(array_filter($result->seeds, static fn(Seed $s): bool => Seed::ENTRY_POINT === $s->origin))));
        self::assertSame(['ep:route:GET:/posts/{post}'], self::ids($result));
    }

    public function testAGroupChangeMakesTheGroupChangedInsteadOfEachRoute(): void
    {
        // A middleware no route names: EnsureAdmin here would move it into the group of its routes, a change of theirs.
        $result = self::analyze(['bootstrap' => '\App\Http\Middleware\Locale::class, \App\Http\Middleware\Audit::class']);

        self::assertSame(['ep:route_group:web'], self::ids($result));
        // Its definition changed, and the added middleware is a new target: one seed for the group.
        self::assertContains($result->reached[0]->seed->change, ['entry_point_changed', 'entry_point_added']);
        self::assertSame(Seed::ENTRY_POINT, $result->reached[0]->seed->origin);
    }

    public function testARouteThatMovesToAnotherRateLimiterReachesTheRoutesThatShareEither(): void
    {
        $routes = <<<'PHP'
            <?php

            use Illuminate\Support\Facades\Route;

            Route::middleware('throttle:10,1')->group(function () {
                Route::post('/login', fn () => 'in');
                Route::post('/reset', fn () => 'reset');
                %s
            });
            Route::get('/embeds/{id}', fn () => 'embed')->middleware('throttle:60,1,embeds');
            Route::get('/feed', fn () => 'feed')->middleware('throttle:60,1');
            Route::get('/limited', fn () => 'limited')->middleware('throttle:uploads');
            %s

            PHP;
        $repo = LaravelSkeleton::modern()->write('routes/web.php', \sprintf($routes, "Route::get('/share/{id}', fn () => 'share');", ''));
        $base = $repo->commit('v1');
        $repo->write('routes/web.php', \sprintf($routes, '', "Route::get('/share/{id}', fn () => 'share')->middleware('throttle:60,1,embeds');"));
        $head = $repo->commit('v2');
        $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new LaravelAdapter()]));
        $result = (new ImpactAnalyzer($service))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0);

        self::assertSame(['ep:route:GET:/embeds/{id}', 'ep:route:GET:/feed', 'ep:route:GET:/share/{id}', 'ep:route:POST:/login', 'ep:route:POST:/reset'], self::ids($result), "throttle:10,1 and throttle:60,1 count together; not the uploads limiter's route");
        self::assertSame([
            'removed rate_limit:throttle → ep:route:GET:/share/{id} (throttle:10,1)',
            'added rate_limit:throttle:embeds → ep:route:GET:/share/{id} (throttle:60,1,embeds)',
        ], array_map(static fn(ConfigChange $c): string => $c->change . ' ' . $c->source . ' → ' . $c->target . ' (' . $c->via . ')', array_values(array_filter($result->configChanges, static fn(ConfigChange $c): bool => 'rate_limit' === $c->kind))));
    }

    /**
     * @param array<string, int|string> $values
     */
    private static function project(array $values, ?TempGitRepo $repo = null): TempGitRepo
    {
        $repo = LaravelSkeleton::modern($repo)
            ->write('bootstrap/app.php', \sprintf(self::BOOTSTRAP, $values['bootstrap']))
            ->write('routes/web.php', \sprintf(self::ROUTES, $values['routes']))
            ->write('app/Http/Controllers/Controller.php', "<?php\n\nnamespace App\\Http\\Controllers;\n\nabstract class Controller\n{\n}\n");
        foreach (self::APP as $path => $code) {
            $repo->write($path, isset($values[$path]) ? \sprintf($code, $values[$path]) : $code);
        }

        return $repo;
    }

    /**
     * @return array{list<EntryPoint>, list<IndexedEdge>}
     */
    private static function index(TempGitRepo $repo): array
    {
        $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new LaravelAdapter()]));
        $snapshot = $service->snapshotFor($service->resolve('HEAD'));

        return [$service->reader()->entryPoints($snapshot), $service->reader()->derivedEdges($snapshot)];
    }

    /**
     * @param array<string, int|string> $changes values that differ in the head commit
     */
    private static function analyze(array $changes): AnalysisResult
    {
        $repo = self::project(self::DEFAULTS);
        $base = $repo->commit('v1');
        self::project([...self::DEFAULTS, ...$changes], $repo);
        $head = $repo->commit('v2');
        $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new LaravelAdapter()]));

        return (new ImpactAnalyzer($service))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0);
    }

    /**
     * @param array<string, int|string> $changes
     *
     * @return list<string>
     */
    private static function reached(array $changes): array
    {
        return self::ids(self::analyze($changes));
    }

    /**
     * @return list<string>
     */
    private static function ids(AnalysisResult $result): array
    {
        return self::sorted(array_values(array_unique(array_map(static fn(ReachedEntryPoint $r): string => $r->entryPoint->id, $result->reached))));
    }

    /**
     * @return list<string>
     */
    private static function hops(ReachedEntryPoint $reached): array
    {
        return array_map(static fn(Hop $h): string => $h->from->display . ' -' . $h->kind . '-> ' . $h->to->display, $reached->hops);
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private static function sorted(array $lines): array
    {
        sort($lines);

        return $lines;
    }
}
