<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Adapter;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Laravel\LaravelAdapter;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Impact\Note;
use QaImpact\Impact\ReachedEntryPoint;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\IndexedEdge;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Result\AnalysisResult;
use QaImpact\Result\PartialReason;
use QaImpact\Scenario\Catalog;
use QaImpact\Scenario\CatalogLoader;
use QaImpact\Tests\Support\LaravelSkeleton;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * Blade templates traced to the routes that render them (v0.2 stage L6.1).
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class LaravelViewImpactTest extends TestCase
{
    private const array DEFAULTS = ['layout' => 'Shop', 'author' => 'by', 'alert' => 'Note', 'input' => 'text', 'card' => 'Card', 'cardClass' => "'member'", 'about' => 'About us', 'mail' => 'Welcome', 'override' => 'Our blog', 'package' => 'Blog', 'orphan' => 'Unused', 'dynamic' => "'posts.show'", 'notFound' => 'Not here'];

    private const array APP = [
        'resources/views/layouts/app.blade.php' => <<<'BLADE'
            <html>
                <title>%layout%</title>
                <body>@yield('content')</body>
            </html>

            BLADE,
        'resources/views/posts/show.blade.php' => <<<'BLADE'
            @extends('layouts.app')

            {{-- @include('posts.commented-out') --}}
            @section('content')
                @include('posts.partials.meta', ['post' => $post])
                <x-alert type="info">{{ $post->title }}</x-alert>
                <x-forms.input name="comment" />
                <x-user-card :user="$post->author" />
                @include($post->template)
            @endsection

            BLADE,
        'resources/views/posts/partials/meta.blade.php' => <<<'BLADE'
            <div>@include('posts.partials.author')</div>

            BLADE,
        'resources/views/posts/partials/author.blade.php' => <<<'BLADE'
            <span>%author% {{ $post->author->name }}</span>

            BLADE,
        'resources/views/components/alert.blade.php' => <<<'BLADE'
            <div class="alert">%alert% {{ $slot }}</div>

            BLADE,
        'resources/views/components/forms/input.blade.php' => <<<'BLADE'
            <input type="%input%" {{ $attributes }}>

            BLADE,
        'resources/views/components/user-card.blade.php' => <<<'BLADE'
            <div>%card% {{ $label }}</div>

            BLADE,
        'app/View/Components/UserCard.php' => <<<'PHP'
            <?php

            namespace App\View\Components;

            use Illuminate\View\Component;

            class UserCard extends Component
            {
                public string $label;

                public function __construct(public $user)
                {
                    $this->label = %cardClass%;
                }

                public function render()
                {
                    return view('components.user-card');
                }
            }

            PHP,
        'resources/views/pages/about.blade.php' => <<<'BLADE'
            @extends('layouts.app')
            @section('content') %about% @endsection

            BLADE,
        'resources/views/mail/welcome.blade.php' => <<<'BLADE'
            <p>%mail%</p>

            BLADE,
        'app/Mail/Welcome.php' => <<<'PHP'
            <?php

            namespace App\Mail;

            use Illuminate\Mail\Mailable;
            use Illuminate\Mail\Mailables\Content;

            class Welcome extends Mailable
            {
                public function content(): Content
                {
                    return new Content(view: 'mail.welcome');
                }
            }

            PHP,
        'packages/blog/resources/views/post.blade.php' => <<<'BLADE'
            <h1>%package%</h1>

            BLADE,
        'resources/views/vendor/blog/post.blade.php' => <<<'BLADE'
            <h1>%override%</h1>

            BLADE,
        'resources/views/errors/404.blade.php' => <<<'BLADE'
            <h1>%notFound%</h1>

            BLADE,
        'resources/views/orphan.blade.php' => <<<'BLADE'
            <p>%orphan%</p>

            BLADE,
        'app/Providers/AppServiceProvider.php' => <<<'PHP'
            <?php

            namespace App\Providers;

            use Illuminate\Support\ServiceProvider;

            class AppServiceProvider extends ServiceProvider
            {
                public function boot(): void
                {
                    $this->loadViewsFrom(__DIR__ . '/../../packages/blog/resources/views', 'blog');
                }
            }

            PHP,
        'app/Http/Controllers/PostController.php' => <<<'PHP'
            <?php

            namespace App\Http\Controllers;

            use App\Mail\Welcome;
            use Illuminate\Support\Facades\Mail;

            class PostController
            {
                public function show(string $post)
                {
                    return view('posts.show', ['post' => $post]);
                }

                public function blog()
                {
                    return view('blog::post');
                }

                public function signup()
                {
                    Mail::to('new@example.com')->send(new Welcome());
                }

                public function dynamic(string $page)
                {
                    $default = %dynamic%;

                    return view($page ?: $default);
                }

                public function missing()
                {
                    return view('posts.missing');
                }

                public function page(string $page)
                {
                    return view('pages.' . $page);
                }
            }

            PHP,
        'routes/web.php' => <<<'PHP'
            <?php

            use App\Http\Controllers\PostController;
            use Illuminate\Support\Facades\Route;

            Route::get('/posts/{post}', [PostController::class, 'show']);
            Route::get('/blog', [PostController::class, 'blog']);
            Route::post('/signup', [PostController::class, 'signup']);
            Route::get('/pages/{page}', [PostController::class, 'dynamic']);
            Route::get('/missing', [PostController::class, 'missing']);
            Route::get('/p/{page}', [PostController::class, 'page']);
            Route::view('/about', 'pages.about');

            PHP,
    ];

    public function testTemplatesAreLinkedToWhatRendersThem(): void
    {
        $repo = self::project(self::DEFAULTS);
        $repo->commit('v1');
        $service = self::service($repo);
        $snapshot = $service->snapshotFor($service->resolve('HEAD'));
        $kinds = ['view', 'view_layout', 'view_include', 'view_component', 'view_class'];

        self::assertSame([
            "view App\\Http\\Controllers\\PostController::blog() → resources/views/vendor/blog/post.blade.php (view('blog::post'))",
            "view App\\Http\\Controllers\\PostController::page() → resources/views/pages/about.blade.php (view('pages.' . \$page)) inferred",
            "view App\\Http\\Controllers\\PostController::show() → resources/views/posts/show.blade.php (view('posts.show'))",
            "view App\\Mail\\Welcome::content() → resources/views/mail/welcome.blade.php (new Content('mail.welcome'))",
            "view App\\View\\Components\\UserCard::render() → resources/views/components/user-card.blade.php (view('components.user-card'))",
            'view_class resources/views/posts/show.blade.php → App\View\Components\UserCard::__construct() (<x-user-card>)',
            'view_class resources/views/posts/show.blade.php → App\View\Components\UserCard::render() (<x-user-card>)',
            'view_component resources/views/posts/show.blade.php → resources/views/components/alert.blade.php (<x-alert>)',
            'view_component resources/views/posts/show.blade.php → resources/views/components/forms/input.blade.php (<x-forms.input>)',
            "view_include resources/views/posts/partials/meta.blade.php → resources/views/posts/partials/author.blade.php (@include('posts.partials.author'))",
            "view_include resources/views/posts/show.blade.php → resources/views/posts/partials/meta.blade.php (@include('posts.partials.meta'))",
            "view_layout resources/views/pages/about.blade.php → resources/views/layouts/app.blade.php (@extends('layouts.app'))",
            "view_layout resources/views/posts/show.blade.php → resources/views/layouts/app.blade.php (@extends('layouts.app'))",
        ], array_map(static fn(IndexedEdge $e): string => $e->kind . ' ' . $e->source->display . ' → ' . $e->target->display . ' (' . $e->via . ')' . ('inferred' === $e->strength->value ? ' inferred' : ''), $service->reader()->derivedEdges($snapshot, $kinds)), 'the commented-out @include is skipped; the package view is overridden; a computed name links the views it may be');
        $issues = array_map(static fn(Issue $i): string => $i->code . ' ' . $i->subject . ' ' . $i->message, array_merge(...array_map(static fn(string $code): array => $service->reader()->issues($snapshot, $code), ['dynamic_view_name', 'view_not_found'])));
        self::assertSame([
            'dynamic_view_name app\http\controllers\postcontroller::dynamic() view($page ?: $default)',
            'dynamic_view_name file:resources/views/posts/show.blade.php @include($post->template)',
            "view_not_found app\\http\\controllers\\postcontroller::missing() No file renders the view 'posts.missing' used at app/Http/Controllers/PostController.php:34.",
        ], $issues);
    }

    public function testAChangedTemplateListsTheRoutesThatRenderIt(): void
    {
        self::assertSame(['ep:route:GET:/about', 'ep:route:GET:/p/{page}', 'ep:route:GET:/posts/{post}'], self::reached(['layout' => 'Store']), 'a layout reaches every page that extends it');
        self::assertSame(['ep:route:GET:/posts/{post}'], self::reached(['author' => 'written by']), 'through an include of an include');
        self::assertSame(['ep:route:GET:/posts/{post}'], self::reached(['alert' => 'Tip']), 'an anonymous component');
        self::assertSame(['ep:route:GET:/posts/{post}'], self::reached(['input' => 'email']), 'a component in a subdirectory');
        self::assertSame(['ep:route:GET:/posts/{post}'], self::reached(['card' => 'Member']), "a class component's template");
        self::assertSame(['ep:route:GET:/posts/{post}'], self::reached(['cardClass' => "'guest'"]), "a class component's class");
        self::assertSame(['ep:route:GET:/about', 'ep:route:GET:/p/{page}'], self::reached(['about' => 'About']), "Route::view, and view('pages.' . \$page)");
        self::assertSame(['ep:route:POST:/signup'], self::reached(['mail' => 'Hello']), "a mailable's view");
        self::assertSame(['ep:route:GET:/blog'], self::reached(['override' => 'News']), "the app's override of a package view");
    }

    public function testAViewNothingRendersIsReportedNotDropped(): void
    {
        foreach (['orphan' => 'resources/views/orphan.blade.php', 'package' => 'packages/blog/resources/views/post.blade.php', 'notFound' => 'resources/views/errors/404.blade.php'] as $key => $path) {
            $result = self::analyze([$key => 'Changed']);
            self::assertSame([], self::ids($result), $path);
            self::assertSame(['view'], array_column(array_filter($result->files, static fn(array $f): bool => $path === $f['path']), 'kind'));
            $untraced = array_values(array_filter($result->partialReasons, static fn(PartialReason $r): bool => PartialReason::UNTRACED_VIEW_FILE === $r->code));
            self::assertSame([$path], array_map(static fn(PartialReason $r): string => (string) $r->path, $untraced), $path . ': the package view is overridden by the app');
            self::assertStringContainsString('notFound' === $key ? 'Laravel renders it for HTTP 404 errors' : 'no route, controller, mailable, component or other view', $untraced[0]->message);
        }
    }

    public function testADynamicViewNameInATracedMethodIsNoted(): void
    {
        $result = self::analyze(['dynamic' => "'posts.index'"]);

        self::assertSame(['ep:route:GET:/pages/{page}'], self::ids($result));
        self::assertSame(['App\Http\Controllers\PostController::dynamic(): view($page ?: $default)'], array_map(static fn(Note $n): string => $n->symbol . ': ' . $n->detail, array_values(array_filter($result->notes, static fn(Note $n): bool => 'dynamic_view_name' === $n->reason))));
    }

    public function testAViewSelectorMatchesTheTemplatesAChangePassesThrough(): void
    {
        $dir = TempDirectory::create();
        file_put_contents($dir . '/views.yml', <<<'YAML'
            version: 1
            scenarios:
              - id: LAYOUT-001
                title: Every page
                priority: high
                entry_points:
                  - view: layouts.app
              - id: POST-PARTS-001
                title: Post details
                priority: medium
                entry_points:
                  - view: posts.partials.*
              - id: ABOUT-001
                title: About page
                priority: low
                entry_points:
                  - view: resources/views/pages/about.blade.php
              - id: BLOG-001
                title: Blog post
                priority: low
                entry_points:
                  - view: blog::post
            YAML);
        $catalog = (new CatalogLoader($dir))->load([$dir . '/views.yml']);

        self::assertSame(['scn:LAYOUT-001', 'scn:ABOUT-001'], self::scenarios(['layout' => 'Store'], $catalog), 'the changed layout, and a page that extends it');
        self::assertSame(['scn:POST-PARTS-001'], self::scenarios(['author' => 'written by'], $catalog), 'an include of an include; the layout is not on the way');
        self::assertSame(['scn:BLOG-001'], self::scenarios(['override' => 'News'], $catalog), "the app's override of a package view");
        self::assertSame([], self::scenarios(['alert' => 'Tip'], $catalog));
    }

    public function testConfigurationMigrationsAndTranslationsAreUntracedFiles(): void
    {
        $repo = self::project(self::DEFAULTS);
        $base = $repo->commit('v1');
        $repo->write('config/services.php', "<?php\n\nreturn ['stripe' => ['key' => env('STRIPE_KEY')]];\n");
        $repo->write('config/billing/plans.php', "<?php\n\nreturn ['basic' => 10];\n");
        $repo->write('database/migrations/2026_01_01_000000_create_posts_table.php', "<?php\n\nreturn new class extends Illuminate\\Database\\Migrations\\Migration {\n    public function up(): void {}\n};\n");
        $repo->write('lang/en/auth.php', "<?php\n\nreturn ['failed' => 'No match.'];\n");
        $repo->write('lang/fr.json', "{\"Hello\": \"Bonjour\"}\n");
        $repo->write('resources/lang/vendor/blog/de/post.php', "<?php\n\nreturn ['title' => 'Titel'];\n");
        $repo->write('database/seeders/PostSeeder.php', "<?php\n\nclass PostSeeder {}\n");
        $head = $repo->commit('v2');
        $result = (new ImpactAnalyzer(self::service($repo)))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0);

        $untraced = array_values(array_filter($result->partialReasons, static fn(PartialReason $r): bool => PartialReason::UNTRACED_FILE === $r->code));
        self::assertSame([
            ['config/billing/plans.php', "config('billing.plans.…')"],
            ['config/services.php', "config('services.…')"],
            ['database/migrations/2026_01_01_000000_create_posts_table.php', 'php artisan migrate'],
            ['lang/en/auth.php', "'auth.…' in the 'en' locale"],
            ['lang/fr.json', "in the 'fr' locale"],
            ['resources/lang/vendor/blog/de/post.php', "'blog::post.…' in the 'de' locale"],
        ], array_map(static function (PartialReason $r): array {
            preg_match("/config\('[^']+'\)|php artisan migrate|'[^']+' in the '[a-z]+' locale|in the '[a-z]+' locale/", $r->message, $m);

            return [(string) $r->path, $m[0] ?? $r->message];
        }, $untraced), 'a seeder is code');
    }

    /**
     * @param array<string, string> $changes
     *
     * @return list<string>
     */
    private static function scenarios(array $changes, Catalog $catalog): array
    {
        $repo = self::project(self::DEFAULTS);
        $base = $repo->commit('v1');
        self::project([...self::DEFAULTS, ...$changes], $repo);
        $head = $repo->commit('v2');
        $result = (new ImpactAnalyzer(self::service($repo)))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0, catalog: $catalog);

        return array_column($result->scenarios, 'id');
    }

    /**
     * @param array<string, string> $values
     */
    private static function project(array $values, ?TempGitRepo $repo = null): TempGitRepo
    {
        $repo ??= LaravelSkeleton::modern();
        $placeholders = array_combine(array_map(static fn(string $k): string => '%' . $k . '%', array_keys($values)), array_values($values));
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
     * @param array<string, string> $changes values that differ in the head commit
     */
    private static function analyze(array $changes): AnalysisResult
    {
        $repo = self::project(self::DEFAULTS);
        $base = $repo->commit('v1');
        self::project([...self::DEFAULTS, ...$changes], $repo);
        $head = $repo->commit('v2');

        return (new ImpactAnalyzer(self::service($repo)))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0);
    }

    /**
     * @param array<string, string> $changes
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
        $ids = array_values(array_unique(array_map(static fn(ReachedEntryPoint $r): string => $r->entryPoint->id, $result->reached)));
        sort($ids);

        return $ids;
    }
}
