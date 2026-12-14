<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Adapter\Laravel;

use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Laravel\Extractor\BladeExtractor;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Php\Reference;

final class BladeExtractorTest extends TestCase
{
    public function testReadsOnlyBladeTemplates(): void
    {
        $extractor = new BladeExtractor();

        self::assertTrue($extractor->supports('resources/views/welcome.blade.php'));
        self::assertFalse($extractor->supports('resources/views/legacy.php'));
        self::assertFalse($extractor->supports('app/Models/User.php'));
    }

    public function testReadsLayoutsIncludesComponentsAndLivewire(): void
    {
        $facts = self::extract(<<<'BLADE'
            @extends('layouts.app')
            @section('content')
                @include('partials.nav', ['active' => 'home'])
                @includeIf("partials.banner")
                @includeWhen($user->isAdmin(), 'partials.admin', ['user' => $user])
                @includeUnless($hidden, 'partials.footer')
                @includeFirst(['custom.sidebar', 'partials.sidebar'])
                @each('partials.item', $items, 'item', 'partials.empty')
                @each('partials.row', $rows, 'row', 'raw|<p>None</p>')
                @component('legacy.panel') Body @endcomponent
                <x-alert type="error" :message="$message" />
                <x-forms.input name="email"></x-forms.input>
                <x-blog::card />
                <x-slot:title>Title</x-slot>
                <x-slot name="footer">Footer</x-slot>
                @livewire('counter', ['start' => 1])
                <livewire:search-box />
                @livewireStyles
                user@include.example.com
                @@include('escaped')
            @endsection
            BLADE);

        self::assertSame([
            ['layout', '@extends', 'layouts.app', 1],
            ['include', '@include', 'partials.nav', 3],
            ['include', '@includeIf', 'partials.banner', 4],
            ['include', '@includeWhen', 'partials.admin', 5],
            ['include', '@includeUnless', 'partials.footer', 6],
            ['include', '@includeFirst', 'custom.sidebar', 7],
            ['include', '@each', 'partials.item', 8],
            ['include', '@each', 'partials.empty', 8],
            ['include', '@each', 'partials.row', 9],
            ['component_view', '@component', 'legacy.panel', 10],
            ['component', '<x-alert>', 'alert', 11],
            ['component', '<x-forms.input>', 'forms.input', 12],
            ['component', '<x-blog::card>', 'blog::card', 13],
            ['livewire', '@livewire', 'counter', 16],
            ['livewire', '<livewire:search-box>', 'search-box', 17],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->name, $f->value, $f->line], $facts), 'slots, @livewireStyles, an e-mail address and @@ escapes are not views');
        self::assertSame(['candidates' => ['custom.sidebar', 'partials.sidebar']], $facts[5]->data);
    }

    public function testRecordsComputedNamesAndSkipsComments(): void
    {
        $facts = self::extract(<<<'BLADE'
            {{-- @include('commented.out') --}}
            @verbatim
                @include('verbatim.text')
            @endverbatim
            @include($view)
            @include('partials.' . $name)
            <x-dynamic-component :component="$type" />
            <livewire:dynamic-component :is="$name" />
            @includeFirst([$theme, 'partials.default'])
            BLADE);

        self::assertSame([
            ['include', '', 5, '@include($view)'],
            ['include', '', 6, "@include('partials.' . \$name)"],
            ['component', '', 7, '<x-dynamic-component>'],
            ['livewire', '', 8, '<livewire:dynamic-component>'],
            ['include', '', 9, "@includeFirst([\$theme, 'partials.default'])"],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->value, $f->line, $f->data['expression'] ?? null], $facts));
        self::assertSame([null, 'partials.', null, null, null], array_map(static fn(ConfigFact $f): mixed => $f->data['prefix'] ?? null, $facts), 'the literal start of a computed name');
    }

    public function testReadsTheLiteralStartOfAnInterpolatedName(): void
    {
        $facts = self::extract('@includeIf("notifications.{$notification->type}", [\'n\' => $notification])');

        self::assertSame([['include', '', 'notifications.']], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->value, $f->data['prefix'] ?? null], $facts));
    }

    public function testAnalysesThePhpOfATemplateWithTheFileAsSource(): void
    {
        $facts = (new BladeExtractor())->extract(<<<'BLADE'
            <?php

            use App\Services\Pricing;
            use Livewire\Component;

            new class extends Component {
                public function mount(Pricing $pricing): void
                {
                    $this->total = $pricing->total();
                }
            };
            ?>

            <div>{{ $total }}</div>
            @php
                $tax = app(\App\Services\Tax::class)->rate();
            @endphp
            BLADE, 'c0ffee', "resources/views/components/\u{26A1}cart.blade.php");

        self::assertSame([['livewire_sfc', 6]], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->line], $facts->config));
        self::assertSame([], $facts->symbols, 'the anonymous class is part of the file');
        $calls = array_values(array_filter(array_map(static fn(Reference $r): string => $r->source->key . ' → ' . $r->target->display . ' ' . $r->line, $facts->references), static fn(string $r): bool => str_contains($r, '::')));
        self::assertSame([
            "file:resources/views/components/\u{26A1}cart.blade.php → App\Services\Pricing::total() 9",
            "file:resources/views/components/\u{26A1}cart.blade.php → App\Services\Tax::rate() 16",
        ], $calls, '@php blocks keep their lines');
    }

    public function testReadsWhatViteLoads(): void
    {
        $facts = self::extract(<<<'BLADE'
            @viteReactRefresh
            @vite(['resources/css/app.css', 'resources/js/app.js'])
            @vite('resources/js/admin.js')
            @vite($entry)
            BLADE);

        self::assertSame([
            ['vite', 'resources/css/app.css', 2],
            ['vite', 'resources/js/app.js', 2],
            ['vite', 'resources/js/admin.js', 3],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->value, $f->line], $facts), 'a computed entry is skipped');
    }

    public function testAVoltComponentIsASingleFileComponent(): void
    {
        $facts = self::extract(<<<'BLADE'
            <?php
            use function Livewire\Volt\{state};

            state(['count' => 0]);
            ?>
            <div>{{ $count }}</div>
            BLADE);

        self::assertSame(['livewire_sfc'], array_map(static fn(ConfigFact $f): string => $f->subject, $facts));
        self::assertSame([], self::extract("<?php \$x = new class extends Model {}; ?>\n<p>Plain</p>"), 'another anonymous class is not a component');
    }

    public function testReadsTheRoutesItsFormsSendRequestsTo(): void
    {
        $facts = array_values(array_filter(self::extract(<<<'BLADE'
            <form method="POST" action="{{ route('posts.store') }}">
                @csrf
            </form>
            <form action="{{ route('posts.update', $post) }}" method="post">@method('PUT')</form>
            <form action="{{ url('/search') }}" method="get"></form>
            {{-- <form action="{{ route('commented.out') }}"> --}}
            <a href="{{ route('posts.index') }}">Back</a>
            BLADE), static fn(ConfigFact $f): bool => LaravelFacts::REQUEST === $f->type));

        self::assertSame([['form', 'posts.store', 1], ['form', 'posts.update', 4]], array_map(static fn(ConfigFact $f): array => [$f->name, $f->value, $f->line], $facts), 'a form with a URL, a link and a comment are left out');
    }

    /**
     * @return list<ConfigFact>
     */
    private static function extract(string $blade): array
    {
        return (new BladeExtractor())->extract($blade, 'c0ffee', 'resources/views/page.blade.php')->config;
    }
}
