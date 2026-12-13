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
use QaImpact\Tests\Support\LaravelSkeleton;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * Livewire components as entry points, embedded in templates and as full pages (v0.2 stage L6.2).
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class LaravelLivewireImpactTest extends TestCase
{
    private const array DEFAULTS = ['price' => '10', 'step' => '1', 'likeView' => 'Like', 'poll' => 'Vote', 'create' => 'New post', 'home' => 'Welcome'];

    private const array APP = [
        'app/Services/Pricing.php' => <<<'PHP'
            <?php

            namespace App\Services;

            class Pricing
            {
                public function total(): int
                {
                    return %price%;
                }
            }

            PHP,
        'app/Livewire/Counter.php' => <<<'PHP'
            <?php

            namespace App\Livewire;

            use Livewire\Component;

            class Counter extends Component
            {
                public int $count = 0;

                public function increment(): void
                {
                    $this->count += %step%;
                }

                public static function make(): self
                {
                    return new self();
                }

                public function render()
                {
                    return view('livewire.counter');
                }
            }

            PHP,
        'resources/views/livewire/counter.blade.php' => <<<'BLADE'
            <button wire:click="increment">{{ $count }}</button>

            BLADE,
        'app/Livewire/LikeButton.php' => <<<'PHP'
            <?php

            namespace App\Livewire;

            use Livewire\Component;

            class LikeButton extends Component
            {
                public bool $liked = false;

                public function like(): void
                {
                    $this->liked = true;
                }
            }

            PHP,
        'resources/views/livewire/like-button.blade.php' => <<<'BLADE'
            <button wire:click="like">%likeView%</button>

            BLADE,
        "resources/views/components/\u{26A1}cart.blade.php" => <<<'BLADE'
            <?php

            use App\Services\Pricing;
            use Livewire\Component;

            new class extends Component {
                public int $total = 0;

                public function mount(Pricing $pricing): void
                {
                    $this->total = $pricing->total();
                }
            };
            ?>

            <div>{{ $total }}</div>

            BLADE,
        "resources/views/components/\u{26A1}poll/poll.php" => <<<'PHP'
            <?php

            use Livewire\Component;

            new class extends Component {
                public int $votes = 0;
            };

            PHP,
        "resources/views/components/\u{26A1}poll/poll.blade.php" => <<<'BLADE'
            <div>%poll% {{ $votes }}</div>

            BLADE,
        "resources/views/pages/post/\u{26A1}create.blade.php" => <<<'BLADE'
            <?php

            use Livewire\Component;

            new class extends Component {
                public string $title = '';
            };
            ?>

            <form>%create%</form>

            BLADE,
        'resources/views/home.blade.php' => <<<'BLADE'
            @php
                $price = app(\App\Services\Pricing::class)->total();
            @endphp
            <h1>%home% {{ $price }}</h1>
            <livewire:counter />
            <livewire:like-button :liked="false" />
            <livewire:cart />
            @livewire('poll')
            <livewire:dynamic-component :is="$widget" />
            <livewire:missing-widget />

            BLADE,
        'routes/web.php' => <<<'PHP'
            <?php

            use App\Livewire\Counter;
            use Illuminate\Support\Facades\Route;

            Route::view('/', 'home');
            Route::get('/counter', Counter::class);
            Route::livewire('/posts/create', 'pages::post.create');

            PHP,
    ];

    public function testComponentsAndWhatEmbedsThem(): void
    {
        $repo = self::project(self::DEFAULTS);
        $repo->commit('v1');
        $service = self::service($repo);
        $snapshot = $service->snapshotFor($service->resolve('HEAD'));
        $cart = "resources/views/components/\u{26A1}cart.blade.php";
        $poll = "resources/views/components/\u{26A1}poll/poll";

        self::assertSame([
            "livewire_component resources/views/home.blade.php → App\\Livewire\\Counter::__invoke() (<livewire:counter>)",
            "livewire_component resources/views/home.blade.php → App\\Livewire\\LikeButton::__invoke() (<livewire:like-button>)",
            "livewire_component resources/views/home.blade.php → {$cart} (<livewire:cart>)",
            "livewire_component resources/views/home.blade.php → {$poll}.php (@livewire('poll'))",
            'livewire_method App\Livewire\Counter::__invoke() → App\Livewire\Counter::increment() (public method)',
            'livewire_method App\Livewire\Counter::__invoke() → App\Livewire\Counter::render() (render())',
            'livewire_method App\Livewire\LikeButton::__invoke() → App\Livewire\LikeButton::like() (public method)',
            'livewire_method App\Livewire\LikeButton::__invoke() → App\Livewire\LikeButton::render() (render())',
            "view App\\Livewire\\Counter::render() → resources/views/livewire/counter.blade.php (view('livewire.counter'))",
            "view App\\Livewire\\LikeButton::render() → resources/views/livewire/like-button.blade.php (default view 'livewire.like-button')",
            "view {$poll}.php → {$poll}.blade.php (multi-file component)",
        ], array_map(static fn(IndexedEdge $e): string => $e->kind . ' ' . $e->source->display . ' → ' . $e->target->display . ' (' . $e->via . ')', $service->reader()->derivedEdges($snapshot, ['livewire_component', 'livewire_method', 'view'])), 'the static make() is not a request');

        $entryPoints = [];
        foreach ($service->reader()->entryPoints($snapshot, 'livewire') as $ep) {
            $entryPoints[] = $ep->id . ' → ' . $ep->target->display;
        }
        self::assertSame([
            'ep:livewire:cart → ' . $cart,
            'ep:livewire:counter → App\Livewire\Counter::__invoke()',
            'ep:livewire:like-button → App\Livewire\LikeButton::__invoke()',
            "ep:livewire:pages::post.create → resources/views/pages/post/\u{26A1}create.blade.php",
            'ep:livewire:poll → ' . $poll . '.php',
        ], $entryPoints);

        $issues = array_map(static fn(Issue $i): string => $i->code . ' ' . $i->subject . ' ' . $i->message, array_merge(...array_map(static fn(string $code): array => $service->reader()->issues($snapshot, $code), ['dynamic_view_name', 'livewire_component_unresolved', 'view_not_found'])));
        self::assertSame([
            'dynamic_view_name file:resources/views/home.blade.php <livewire:dynamic-component>',
            'livewire_component_unresolved file:resources/views/home.blade.php No Livewire component in the index is named missing-widget, first used at resources/views/home.blade.php:10; a package may register it.',
        ], $issues);
    }

    public function testAChangeReachesTheComponentAndThePagesAroundIt(): void
    {
        self::assertSame(['ep:livewire:cart', 'ep:route:GET:/'], self::reached(['price' => '12']), "a service called from a single-file component's PHP block and from a template's @php");
        self::assertSame(['ep:livewire:counter', 'ep:route:GET:/', 'ep:route:GET:/counter'], self::reached(['step' => '2']), 'an action of a class component, embedded and a full page');
        self::assertSame(['ep:livewire:like-button', 'ep:route:GET:/'], self::reached(['likeView' => 'Liked']), 'the default view of a component without render()');
        self::assertSame(['ep:livewire:poll', 'ep:route:GET:/'], self::reached(['poll' => 'Poll']), "a multi-file component's template");
        self::assertSame(['ep:livewire:pages::post.create', 'ep:route:GET:/posts/create'], self::reached(['create' => 'Write']), 'a Route::livewire page');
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
     *
     * @return list<string>
     */
    private static function reached(array $changes): array
    {
        $repo = self::project(self::DEFAULTS);
        $base = $repo->commit('v1');
        self::project([...self::DEFAULTS, ...$changes], $repo);
        $head = $repo->commit('v2');

        return self::ids((new ImpactAnalyzer(self::service($repo)))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0));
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
