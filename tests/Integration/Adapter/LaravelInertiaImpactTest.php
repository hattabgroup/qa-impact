<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Adapter;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Laravel\LaravelAdapter;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Impact\ReachedEntryPoint;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\IndexedEdge;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Result\AnalysisResult;
use QaImpact\Result\PartialReason;
use QaImpact\Tests\Support\LaravelSkeleton;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * Inertia pages, and the scripts and styles they import, traced to their routes (v0.2 stage L6.3).
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class LaravelInertiaImpactTest extends TestCase
{
    private const array DEFAULTS = ['row' => 'Row', 'avatar' => 'Avatar', 'layout' => 'App', 'sales' => 'Sales', 'about' => 'About', 'root' => 'Shop', 'bootstrap' => 'axios', 'table' => 'red', 'unused' => 'Unused', 'edit' => 'Edit user'];

    private const array APP = [
        'app/Http/Controllers/UserController.php' => <<<'PHP'
            <?php

            namespace App\Http\Controllers;

            use Inertia\Inertia;

            class UserController
            {
                public function index()
                {
                    return Inertia::render('Users/Index', ['users' => []]);
                }

                public function show(int $user)
                {
                    return inertia('Users/Show', ['user' => $user]);
                }

                public function report(string $type)
                {
                    return Inertia::render('Reports/' . $type);
                }

                public function any(string $page)
                {
                    return Inertia::render($page);
                }

                public function missing()
                {
                    return Inertia::render(component: 'Users/Missing');
                }

                public function edit(int $user)
                {
                    return Inertia::render('Users/Edit', ['user' => $user]);
                }

                public function update(int $user): void
                {
                }

                public function destroy(int $user): void
                {
                }

                public function import(): void
                {
                }
            }

            PHP,
        'resources/js/Pages/Users/Index.vue' => <<<'VUE'
            <script setup>
            import AppLayout from '@/Layouts/AppLayout.vue';
            import UserRow from '../../Components/UserRow.vue';
            // import Unused from '@/Components/Unused.vue';
            </script>

            <template>
                <AppLayout><UserRow /></AppLayout>
            </template>

            VUE,
        'resources/js/Pages/Users/Show.tsx' => <<<'TSX'
            import Avatar from '@/Components/Avatar';

            export default function Show() {
                return <Avatar />;
            }

            TSX,
        'resources/js/Pages/Users/Edit.vue' => <<<'VUE'
            <script setup>
            import { Link, useForm } from '@inertiajs/vue3';

            const props = defineProps({ user: Object });
            const form = useForm({ name: '' });
            const save = () => form.put(route('users.update', props.user.id));
            const upload = () => axios.post('/users/import?source=edit');
            </script>

            <template>
                <h1>%edit%</h1>
                <Link :href="route('users.index')">Back</Link>
                <Link method="delete" :href="route('users.destroy', user.id)" as="button">Delete</Link>
            </template>

            VUE,
        'resources/js/Pages/Reports/Sales.vue' => <<<'VUE'
            <template><h1>%sales%</h1></template>

            VUE,
        'resources/js/Pages/About.svelte' => <<<'SVELTE'
            <h1>%about%</h1>

            SVELTE,
        'resources/js/Layouts/AppLayout.vue' => <<<'VUE'
            <template><main>%layout% <slot /></main></template>

            VUE,
        'resources/js/Components/UserRow.vue' => <<<'VUE'
            <template><tr>%row%</tr></template>

            VUE,
        'resources/js/Components/Avatar.tsx' => <<<'TSX'
            export default function Avatar() {
                return <img alt="%avatar%" />;
            }

            TSX,
        'resources/js/Components/Unused.vue' => <<<'VUE'
            <template><p>%unused%</p></template>

            VUE,
        'resources/js/app.js' => <<<'JS'
            import './bootstrap';
            import { createInertiaApp } from '@inertiajs/vue3';

            createInertiaApp({
                resolve: (name) => resolvePageComponent(`./Pages/${name}.vue`, import.meta.glob('./Pages/**/*.vue')),
            });

            JS,
        'resources/js/bootstrap.js' => <<<'JS'
            import %bootstrap% from 'axios';

            JS,
        'resources/css/app.css' => <<<'CSS'
            @import 'tailwindcss';
            @import './table.css';

            CSS,
        'resources/css/table.css' => <<<'CSS'
            table { color: %table%; }

            CSS,
        'resources/views/app.blade.php' => <<<'BLADE'
            <html>
                <head>
                    <title>%root%</title>
                    @vite(['resources/css/app.css', 'resources/js/app.js'])
                </head>
                <body>@inertia</body>
            </html>

            BLADE,
        'routes/web.php' => <<<'PHP'
            <?php

            use App\Http\Controllers\UserController;
            use Illuminate\Support\Facades\Route;

            Route::get('/users', [UserController::class, 'index']);
            Route::get('/users/{user}', [UserController::class, 'show']);
            Route::get('/reports/{type}', [UserController::class, 'report']);
            Route::get('/pages/{page}', [UserController::class, 'any']);
            Route::get('/missing', [UserController::class, 'missing']);
            Route::inertia('/about', 'About');
            Route::inertia('/gone', 'Gone');
            Route::get('/users/{user}/edit', [UserController::class, 'edit']);
            Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
            Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
            Route::post('/users/import', [UserController::class, 'import']);

            PHP,
    ];

    /** Every page, and the requests the edit page sends: it loads the root view's scripts too. */
    private const array EVERY_PAGE = ['ep:route:DELETE:/users/{user}', 'ep:route:GET:/about', 'ep:route:GET:/reports/{type}', 'ep:route:GET:/users', 'ep:route:GET:/users/{user}', 'ep:route:GET:/users/{user}/edit', 'ep:route:POST:/users/import', 'ep:route:PUT:/users/{user}'];

    public function testPagesAndImportsAreLinked(): void
    {
        $repo = self::project(self::DEFAULTS);
        $repo->commit('v1');
        $service = self::service($repo);
        $snapshot = $service->snapshotFor($service->resolve('HEAD'));

        self::assertSame([
            "inertia_page App\\Http\\Controllers\\UserController::edit() → resources/js/Pages/Users/Edit.vue (Inertia::render('Users/Edit'))",
            "inertia_page App\\Http\\Controllers\\UserController::index() → resources/js/Pages/Users/Index.vue (Inertia::render('Users/Index'))",
            "inertia_page App\\Http\\Controllers\\UserController::report() → resources/js/Pages/Reports/Sales.vue (\\Inertia\\Inertia::render('Reports/' . \$type)) inferred",
            "inertia_page App\\Http\\Controllers\\UserController::show() → resources/js/Pages/Users/Show.tsx (inertia('Users/Show'))",
            'inertia_page resources/js/Pages/About.svelte → resources/views/app.blade.php (root view)',
            'inertia_page resources/js/Pages/Reports/Sales.vue → resources/views/app.blade.php (root view)',
            'inertia_page resources/js/Pages/Users/Edit.vue → resources/views/app.blade.php (root view)',
            'inertia_page resources/js/Pages/Users/Index.vue → resources/views/app.blade.php (root view)',
            'inertia_page resources/js/Pages/Users/Show.tsx → resources/views/app.blade.php (root view)',
            "script_import resources/css/app.css → resources/css/table.css (@import './table.css')",
            "script_import resources/js/Pages/Users/Index.vue → resources/js/Components/UserRow.vue (import '../../Components/UserRow.vue')",
            "script_import resources/js/Pages/Users/Index.vue → resources/js/Layouts/AppLayout.vue (import '@/Layouts/AppLayout.vue')",
            "script_import resources/js/Pages/Users/Show.tsx → resources/js/Components/Avatar.tsx (import '@/Components/Avatar')",
            "script_import resources/js/app.js → resources/js/bootstrap.js (import './bootstrap')",
            "script_import resources/views/app.blade.php → resources/css/app.css (@vite('resources/css/app.css'))",
            "script_import resources/views/app.blade.php → resources/js/app.js (@vite('resources/js/app.js'))",
        ], array_map(static fn(IndexedEdge $e): string => $e->kind . ' ' . $e->source->display . ' → ' . $e->target->display . ' (' . $e->via . ')' . ('inferred' === $e->strength->value ? ' inferred' : ''), $service->reader()->derivedEdges($snapshot, ['inertia_page', 'script_import'])), 'a commented-out import, a package and import.meta.glob() are not followed');

        $issues = array_map(static fn(Issue $i): string => $i->code . ' ' . $i->subject . ' ' . $i->message, array_merge(...array_map(static fn(string $code): array => $service->reader()->issues($snapshot, $code), ['dynamic_view_name', 'inertia_page_not_found', 'view_not_found'])));
        self::assertSame([
            'dynamic_view_name app\http\controllers\usercontroller::any() \\Inertia\\Inertia::render($page)',
            "inertia_page_not_found app\\http\\controllers\\usercontroller::missing() No file renders the Inertia page 'Users/Missing' used at app/Http/Controllers/UserController.php:31 (looked in resources/js/Pages and resources/js/pages).",
            "inertia_page_not_found routes/web.php:12 No file renders the Inertia page 'Gone' used at routes/web.php:12 (looked in resources/js/Pages and resources/js/pages).",
        ], $issues);
    }

    public function testAChangedPageOrImportListsItsRoutes(): void
    {
        self::assertSame(['ep:route:GET:/users'], self::reached(['row' => 'Line']), 'a component a page imports');
        self::assertSame(['ep:route:GET:/users'], self::reached(['layout' => 'Store']), 'a layout through the @/ alias');
        self::assertSame(['ep:route:GET:/users/{user}'], self::reached(['avatar' => 'Photo']), 'an import without its extension');
        self::assertSame(['ep:route:GET:/reports/{type}'], self::reached(['sales' => 'Revenue']), 'a computed page name');
        self::assertSame(['ep:route:GET:/about'], self::reached(['about' => 'Team']), 'Route::inertia');
        self::assertSame(['ep:route:DELETE:/users/{user}', 'ep:route:GET:/users/{user}/edit', 'ep:route:POST:/users/import', 'ep:route:PUT:/users/{user}'], self::reached(['edit' => 'Change user']), "the routes the page sends requests to: route('users.update'), a delete link, a literal URL; not the link back");
        self::assertSame(self::EVERY_PAGE, self::reached(['root' => 'Store']), 'the root view');
        self::assertSame(self::EVERY_PAGE, self::reached(['bootstrap' => 'http']), 'a script the root view loads, through app.js');
        self::assertSame(self::EVERY_PAGE, self::reached(['table' => 'blue']), 'a style app.css imports');
    }

    public function testAFrontEndFileNothingImportsIsReported(): void
    {
        $result = self::analyze(['unused' => 'Spare']);

        self::assertSame([], self::ids($result));
        self::assertSame([['resources/js/Components/Unused.vue', 'view']], array_map(static fn(array $f): array => [$f['path'], $f['kind']], $result->files));
        $untraced = array_values(array_filter($result->partialReasons, static fn(PartialReason $r): bool => PartialReason::UNTRACED_VIEW_FILE === $r->code));
        self::assertCount(1, $untraced);
        self::assertStringContainsString('no Inertia page or template the index knows imports it', $untraced[0]->message);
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
