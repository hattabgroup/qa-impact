<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Adapter;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Laravel\Derivation\HintDerivation;
use QaImpact\Adapter\Laravel\LaravelAdapter;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Impact\Note;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Tests\Support\LaravelSkeleton;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * Hints for what Laravel runs in ways the trace cannot follow (v0.2 stage L5.6).
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class LaravelHintImpactTest extends TestCase
{
    private const array DEFAULTS = ['fmt' => "'#'", 'author' => '[]', 'policy' => 'true', 'gate' => 'true', 'boot' => "'Shop'", 'orphan' => "'csv'", 'with' => "['author']", 'casts' => "['title' => 'string']", 'shop' => "'Shop'", 'feed' => "'Posts'"];

    private const array APP = [
        'app/Support/Formatter.php' => <<<'PHP'
            <?php

            namespace App\Support;

            class Formatter
            {
                public static function slug(string $title): string
                {
                    return {fmt} . $title;
                }
            }

            PHP,
        'app/Models/User.php' => <<<'PHP'
            <?php

            namespace App\Models;

            use Illuminate\Foundation\Auth\User as Authenticatable;

            class User extends Authenticatable
            {
                public function posts()
                {
                    return $this->hasMany(Post::class);
                }
            }

            PHP,
        'app/Models/Post.php' => <<<'PHP'
            <?php

            namespace App\Models;

            use App\Support\Formatter;
            use Illuminate\Database\Eloquent\Casts\Attribute;
            use Illuminate\Database\Eloquent\Model;
            use Illuminate\Database\Eloquent\Relations\BelongsTo;

            class Post extends Model
            {
                protected $with = {with};

                protected $perPage = 20;

                protected function casts(): array
                {
                    return {casts};
                }

                public function getSlugAttribute(): string
                {
                    return Formatter::slug($this->title);
                }

                protected function title(): Attribute
                {
                    return Attribute::make(get: fn (string $value) => ucfirst($value));
                }

                public function author(): BelongsTo
                {
                    return $this->belongsTo(User::class)->withDefault({author});
                }

                public static function feedItems(): array
                {
                    return [{feed}];
                }
            }

            PHP,
        'app/Policies/PostPolicy.php' => <<<'PHP'
            <?php

            namespace App\Policies;

            use App\Models\Post;
            use App\Models\User;

            class PostPolicy
            {
                public function update(User $user, Post $post): bool
                {
                    return {policy};
                }
            }

            PHP,
        'app/Auth/Admin.php' => <<<'PHP'
            <?php

            namespace App\Auth;

            use App\Models\User;

            class Admin
            {
                public function check(User $user): bool
                {
                    return {gate};
                }
            }

            PHP,
        'app/Providers/AppServiceProvider.php' => <<<'PHP'
            <?php

            namespace App\Providers;

            use App\Auth\Admin;
            use Illuminate\Support\Facades\Gate;
            use Illuminate\Support\ServiceProvider;

            class AppServiceProvider extends ServiceProvider
            {
                public function boot(): void
                {
                    config(['shop.name' => {boot}]);
                    Gate::define('admin', [Admin::class, 'check']);
                }
            }

            PHP,
        'app/Http/Controllers/Controller.php' => <<<'PHP'
            <?php

            namespace App\Http\Controllers;

            abstract class Controller
            {
            }

            PHP,
        'app/Http/Controllers/PostController.php' => <<<'PHP'
            <?php

            namespace App\Http\Controllers;

            use App\Models\Post;

            class PostController extends Controller
            {
                public function show(Post $post): array
                {
                    return $this->present($post);
                }

                public function present(Post $post): array
                {
                    return [$post->slug];
                }

                public function export(): string
                {
                    return {orphan};
                }
            }

            PHP,
        'app/Application.php' => <<<'PHP'
            <?php

            namespace App;

            class Application extends \Illuminate\Foundation\Application
            {
                public function configPath($path = '')
                {
                    return $this->basePath . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Config' . ($path ? DIRECTORY_SEPARATOR . $path : $path);
                }
            }

            PHP,
        'app/Config/shop.php' => <<<'PHP'
            <?php

            return ['name' => {shop}];

            PHP,
        'app/Config/feed.php' => <<<'PHP'
            <?php

            use App\Models\Post;

            return ['feeds' => ['main' => ['items' => [Post::class, 'feedItems'], 'url' => '/feed']]];

            PHP,
        'routes/web.php' => <<<'PHP'
            <?php

            use App\Http\Controllers\PostController;
            use Illuminate\Support\Facades\Route;

            Route::get('/posts/{post}', [PostController::class, 'show']);

            PHP,
    ];

    public function testHintsAreIssuesOnTheMethodsLaravelCalls(): void
    {
        $repo = self::project(self::DEFAULTS);
        $repo->commit('v1');
        $service = self::service($repo);
        $snapshot = $service->snapshotFor($service->resolve('HEAD'));
        $hints = array_values(array_filter($service->reader()->issues($snapshot), static fn(Issue $i): bool => \in_array($i->code, HintDerivation::CODES, true)));

        self::assertSame([
            "config_callable app\\models\\post::feeditems() config('feed.feeds.main.items') names it: what reads the setting runs it (often a package)",
            "config_file file:app/Config/feed.php config('feed.…'): test the features that use it, and the services it sets up",
            "config_file file:app/Config/shop.php config('shop.…'): test the features that use it, and the services it sets up",
            'eloquent_accessor app\models\post::getslugattribute() $post->slug',
            'eloquent_accessor app\models\post::title() $post->title',
            'eloquent_property app\models\post::$perPage Post::paginate()',
            'eloquent_property app\models\post::$with every query of Post eager-loads these relations',
            'eloquent_property app\models\post::casts() reading and writing the attributes of Post',
            "eloquent_relation app\\models\\post::author() \$post->author, with('author')",
            "eloquent_relation app\\models\\user::posts() \$user->posts, with('posts')",
            "gate_ability app\\auth\\admin::check() can('admin')",
            "policy_ability app\\policies\\postpolicy::update() can('update', App\\Models\\Post)",
            'service_provider app\providers\appserviceprovider::boot() boot() runs on every request and command',
            'unrouted_controller_method app\http\controllers\postcontroller::export() no route reaches it',
        ], array_map(static fn(Issue $i): string => $i->code . ' ' . $i->subject . ' ' . $i->message, $hints), 'present() is called, show() is routed');
    }

    public function testAChangeLaravelRunsIndirectlyIsNoted(): void
    {
        self::assertSame(["policy_ability App\\Policies\\PostPolicy::update(): can('update', App\\Models\\Post)"], self::notes(['policy' => 'false']));
        self::assertSame(["gate_ability App\\Auth\\Admin::check(): can('admin')"], self::notes(['gate' => 'false']));
        self::assertSame(["eloquent_relation App\\Models\\Post::author(): \$post->author, with('author')"], self::notes(['author' => "['name' => 'Guest']"]));
        self::assertSame(['service_provider App\Providers\AppServiceProvider::boot(): boot() runs on every request and command'], self::notes(['boot' => "'Store'"]));
        self::assertSame(['unrouted_controller_method App\Http\Controllers\PostController::export(): no route reaches it'], self::notes(['orphan' => "'xlsx'"]));
    }

    public function testAChangeEloquentOrTheConfigurationReadsIsNoted(): void
    {
        // A property is traced from its class, whose methods are noted too.
        self::assertContains('eloquent_property App\Models\Post::$with: every query of Post eager-loads these relations', self::notes(['with' => '[]']));
        self::assertSame(['eloquent_property App\Models\Post::casts(): reading and writing the attributes of Post'], self::notes(['casts' => "['title' => 'array']"]));
        self::assertSame(["config_file app/Config/shop.php: config('shop.…'): test the features that use it, and the services it sets up"], self::notes(['shop' => "'Store'"]), 'the Application overrides configPath()');
        self::assertSame(["config_callable App\\Models\\Post::feedItems(): config('feed.feeds.main.items') names it: what reads the setting runs it (often a package)"], self::notes(['feed' => "'Threads'"]), 'a package (spatie/laravel-feed) calls it');
    }

    public function testATracePassingAnAccessorNotesIt(): void
    {
        self::assertSame(['eloquent_accessor App\Models\Post::getSlugAttribute(): $post->slug'], self::notes(['fmt' => "'~'"]), 'Formatter::slug() is called only by the accessor');
    }

    /**
     * @param array<string, string> $values
     */
    private static function project(array $values, ?TempGitRepo $repo = null): TempGitRepo
    {
        $repo ??= LaravelSkeleton::modern();
        $placeholders = array_combine(array_map(static fn(string $k): string => '{' . $k . '}', array_keys($values)), array_values($values));
        foreach (self::APP as $path => $code) {
            $repo->write($path, strtr($code, $placeholders));
        }

        return $repo;
    }

    private static function service(TempGitRepo $repo): IndexService
    {
        return new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new LaravelAdapter()]));
    }

    /**
     * The hint notes of the change from DEFAULTS to `$changes`.
     *
     * @param array<string, string> $changes
     *
     * @return list<string>
     */
    private static function notes(array $changes): array
    {
        $repo = self::project(self::DEFAULTS);
        $base = $repo->commit('v1');
        self::project([...self::DEFAULTS, ...$changes], $repo);
        $head = $repo->commit('v2');
        $result = (new ImpactAnalyzer(self::service($repo)))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0);
        $notes = array_values(array_filter($result->notes, static fn(Note $n): bool => \in_array($n->reason, HintDerivation::CODES, true)));

        return array_map(static fn(Note $n): string => $n->reason . ' ' . $n->symbol . ': ' . $n->detail, $notes);
    }
}
