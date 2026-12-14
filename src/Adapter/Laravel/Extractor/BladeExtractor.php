<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Extractor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\Extraction\FileExtractor;
use QaImpact\Index\Extraction\FileFacts;
use QaImpact\Php\PhpAnalysisFeatures;
use QaImpact\Php\PhpFileAnalyzer;

/**
 * What a Blade template uses (v0.2 stage L6.1), as LaravelFacts::BLADE facts: its layout
 * (`@extends`), the views it includes (`@include`, `@includeIf`, `@includeWhen`, `@includeUnless`,
 * `@includeFirst`, `@each`, `@component`), its component tags (`<x-alert>`, `<x-forms.input>`,
 * `<x-blog::card>`), Livewire components (`@livewire('counter')`, `<livewire:counter />`) and the
 * scripts and styles it loads with `@vite` (L6.3). Also the routes its forms and scripts send
 * requests to (`<form action="{{ route('posts.store') }}">`; PageRequests, LaravelFacts::REQUEST).
 *
 * The arguments of a directive are read as PHP; only literal names count. A computed name
 * (`@include($view)`, `<x-dynamic-component>`) is recorded with data.dynamic, and with data.prefix
 * when it starts with literal text (`@include('auth.form-' . $method)`). Comments and `@verbatim`
 * blocks are skipped.
 *
 * Its PHP (`<?php … ?>`, `@php … @endphp`) is analysed like a PHP file's (v0.2 stage L6.2), with
 * the template's `file:` node as the source of its references: a Livewire single-file component
 * (`<?php new class extends Component { … } ?>`) or a template that calls a service reaches what
 * it calls. Such a component is marked with a `livewire_sfc` fact.
 */
final class BladeExtractor implements FileExtractor
{
    /** Directive → [kind, position of the name argument] */
    private const array DIRECTIVES = [
        'extends' => ['layout', 0],
        'include' => ['include', 0],
        'includeif' => ['include', 0],
        'includewhen' => ['include', 1],
        'includeunless' => ['include', 1],
        'includefirst' => ['include', 0],
        'each' => ['include', 0],
        'component' => ['component_view', 0],
        'livewire' => ['livewire', 0],
        'vite' => ['vite', 0],
    ];
    private const array DYNAMIC_TAGS = ['x-dynamic-component', 'livewire:dynamic-component', 'livewire:is'];

    private ?Parser $parser = null;

    public function __construct(
        private readonly PhpFileAnalyzer $analyzer = new PhpFileAnalyzer(new PhpAnalysisFeatures(containerResolution: true)),
    ) {}

    public function id(): string
    {
        return 'laravel-blade@1.' . PhpFileAnalyzer::VERSION;
    }

    public function supports(string $path): bool
    {
        return str_ends_with(strtolower($path), '.blade.php');
    }

    public function extract(string $content, string $commit, string $path): FileFacts
    {
        $code = self::blankIgnored($content);
        $facts = [];
        preg_match_all('/(?<![\w@])@(extends|include(?:If|When|Unless|First)?|each|component|livewire|vite)\s*\(/i', $code, $matches, \PREG_OFFSET_CAPTURE | \PREG_SET_ORDER);
        foreach ($matches as $match) {
            $directive = $match[1][0];
            $arguments = self::balanced($code, $match[0][1] + \strlen($match[0][0]));
            $facts = [...$facts, ...$this->directive($directive, $arguments, self::line($code, $match[0][1]))];
        }
        preg_match_all('/<((?:x-|livewire:)[\w\-.:]+)/', $code, $matches, \PREG_OFFSET_CAPTURE | \PREG_SET_ORDER);
        foreach ($matches as $match) {
            $tag = $match[1][0];
            $line = self::line($code, $match[0][1]);
            $livewire = str_starts_with($tag, 'livewire:');
            $name = $livewire ? substr($tag, \strlen('livewire:')) : substr($tag, 2);
            if ('slot' === $name || str_starts_with($name, 'slot:') || ($livewire && 'styles' === $name) || ($livewire && 'scripts' === $name)) {
                continue;
            }
            $kind = $livewire ? 'livewire' : 'component';
            $facts[] = \in_array(strtolower($tag), self::DYNAMIC_TAGS, true)
                ? new ConfigFact(LaravelFacts::BLADE, '*', $kind, '<' . $tag . '>', '', ['dynamic' => true, 'expression' => '<' . $tag . '>'], $line)
                : new ConfigFact(LaravelFacts::BLADE, '*', $kind, '<' . $tag . '>', $name, [], $line);
        }
        $php = self::php($code);
        if (null !== $php && 1 === preg_match('#\bnew\s+class\b[^{;]*\bextends\s+[\w\\\\]*\bComponent\b|\buse\s+function\s+[\\\\]?Livewire[\\\\]Volt[\\\\]#i', $php, $m, \PREG_OFFSET_CAPTURE)) {
            $facts[] = new ConfigFact(LaravelFacts::BLADE, '*', 'livewire_sfc', '', '', [], self::line($php, $m[0][1]));
        }
        $facts = [...$facts, ...PageRequests::facts($code)];
        usort($facts, static fn(ConfigFact $a, ConfigFact $b): int => $a->line <=> $b->line);
        if (null === $php) {
            return new FileFacts(config: $facts);
        }
        // Closures and an anonymous class's methods belong to the file, so its references start at file:<path>.
        $analysis = $this->analyzer->analyze($php, $commit, $path);

        return new FileFacts(references: $analysis->references, unresolved: $analysis->unresolved, config: $facts);
    }

    /**
     * The template as PHP when it has any (`<?php`, `@php … @endphp`): the Blade text is inline
     * HTML, and `@php` blocks become `<?php … ?>` on the same lines. Null without PHP.
     */
    private static function php(string $code): ?string
    {
        $code = (string) preg_replace('/(?<![\w@])@php\b(?!\s*\()(.*?)@endphp\b/s', '<?php $1 ?>', $code);

        return str_contains($code, '<?php') ? $code : null;
    }

    /**
     * @return list<ConfigFact>
     */
    private function directive(string $directive, ?string $arguments, int $line): array
    {
        [$kind, $position] = self::DIRECTIVES[strtolower($directive)];
        $written = '@' . $directive;
        $args = null === $arguments ? null : $this->arguments($arguments);
        $arg = $args[$position] ?? null;
        /** @param array<string, mixed> $data */
        $fact = static fn(string $name, array $data = []): ConfigFact => new ConfigFact(LaravelFacts::BLADE, '*', $kind, $written, $name, $data, $line);
        if ('vite' === strtolower($directive)) {
            // @vite('resources/js/app.js') or @vite(['resources/css/app.css', 'resources/js/app.js'])
            $files = $arg instanceof Expr\Array_ ? array_map(static fn(Node\ArrayItem $i): ?string => Values::string($i->value), $arg->items) : [Values::string($arg)];

            return array_values(array_map(static fn(string $f): ConfigFact => $fact($f), array_filter($files, static fn(?string $f): bool => null !== $f && '' !== $f)));
        }
        if ('includefirst' === strtolower($directive)) {
            $names = $arg instanceof Expr\Array_ ? array_map(static fn(Node\ArrayItem $i): ?string => Values::string($i->value), $arg->items) : [];
            $names = array_values(array_filter($names, static fn(?string $n): bool => null !== $n && '' !== $n));

            return [] === $names || \count($names) !== \count($arg instanceof Expr\Array_ ? $arg->items : [])
                ? [$fact('', ['dynamic' => true, 'expression' => $written . '(' . $arguments . ')'])]
                : [$fact($names[0], ['candidates' => $names])];
        }
        $name = Values::string($arg);
        $prefix = Values::prefix($arg);
        $facts = [null === $name || '' === $name ? $fact('', ['dynamic' => true, 'expression' => $written . '(' . $arguments . ')', ...(null === $prefix ? [] : ['prefix' => $prefix])]) : $fact($name)];
        // @each('view', $items, 'item', 'empty-view'); 'raw|…' is text, not a view.
        $empty = 'each' === strtolower($directive) ? Values::string($args[3] ?? null) : null;
        if (null !== $empty && '' !== $empty && !str_starts_with($empty, 'raw|')) {
            $facts[] = $fact($empty);
        }

        return $facts;
    }

    /**
     * A directive's arguments as PHP expressions, by position; [] when they don't parse.
     *
     * @return list<?Expr>
     */
    private function arguments(string $arguments): array
    {
        $this->parser ??= (new ParserFactory())->createForNewestSupportedVersion();
        try {
            $stmts = $this->parser->parse('<?php f(' . $arguments . ');');
        } catch (\PhpParser\Error) {
            return [];
        }
        $call = ($stmts[0] ?? null) instanceof Stmt\Expression ? $stmts[0]->expr : null;
        if (!$call instanceof Expr\FuncCall || $call->isFirstClassCallable()) {
            return [];
        }

        return array_values(array_map(static fn(Node $a): ?Expr => $a instanceof Node\Arg ? $a->value : null, $call->args));
    }

    /** The text up to the parenthesis that closes the one before `$offset`; null when unbalanced. */
    private static function balanced(string $code, int $offset): ?string
    {
        $depth = 1;
        $quote = null;
        for ($i = $offset, $n = \strlen($code); $i < $n; ++$i) {
            $c = $code[$i];
            if (null !== $quote) {
                if ('\\' === $c) {
                    ++$i;
                } elseif ($c === $quote) {
                    $quote = null;
                }
            } elseif ('"' === $c || "'" === $c) {
                $quote = $c;
            } elseif ('(' === $c || '[' === $c) {
                ++$depth;
            } elseif (')' === $c || ']' === $c) {
                if (0 === --$depth) {
                    return substr($code, $offset, $i - $offset);
                }
            }
        }

        return null;
    }

    /** Blade comments and `@verbatim` blocks blanked out, keeping line numbers. */
    private static function blankIgnored(string $content): string
    {
        return (string) preg_replace_callback(
            '/\{\{--.*?--\}\}|@verbatim\b.*?@endverbatim\b/s',
            static fn(array $m): string => (string) preg_replace('/[^\n]/', ' ', $m[0]),
            $content,
        );
    }

    private static function line(string $code, int $offset): int
    {
        return substr_count($code, "\n", 0, $offset) + 1;
    }
}
