<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Extractor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Php\Ast\ScopeTracker;

/**
 * Views PHP code renders, view namespaces and Blade component registrations (v0.2 stage L6.1).
 * See LaravelFacts::VIEW, VIEW_NAMESPACE, BLADE_COMPONENT, LIVEWIRE_COMPONENT and INERTIA.
 *
 * Views: `view('posts.show')`, `view()->make|first()`, `View::make|first()`,
 * `response()->view()`, `new Content(view: …, markdown: …)` in a mailable, and `->view()`,
 * `->markdown()`, `->text()` on anything else (mailables, mail messages), recorded as loose: those
 * count only when the view exists. A computed name is recorded with data.dynamic (and data.prefix,
 * its literal start), except on a loose call.
 *
 * Inertia pages (L6.3): `Inertia::render('Users/Show')`, `inertia('Users/Show')` and
 * `inertia()->render()`, a computed name likewise.
 *
 * @internal
 */
final class ViewCollector extends NodeVisitorAbstract
{
    private const array LOOSE_METHODS = ['view', 'markdown', 'text'];
    private const array CONTENT_ARGUMENTS = ['view', 'html', 'text', 'markdown'];

    /** @var list<ConfigFact> */
    public array $facts = [];

    public function __construct(private readonly string $path, private readonly ScopeTracker $scope) {}

    public function enterNode(Node $node): null
    {
        if ($node instanceof Expr\New_ && $node->class instanceof Node\Name && 'content' === strtolower($node->class->getLast())) {
            $this->content($node);
        }
        if (!$node instanceof Expr\CallLike || $node->isFirstClassCallable()) {
            return null;
        }
        $args = Values::args($node);
        $method = ($node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall) && $node->name instanceof Node\Identifier ? $node->name->toLowerString() : null;
        $class = $node instanceof Expr\StaticCall && $node->class instanceof Node\Name ? strtolower($node->class->getLast()) : null;
        $onFunction = $node instanceof Expr\MethodCall && $node->var instanceof Expr\FuncCall && $node->var->name instanceof Node\Name ? strtolower($node->var->name->getLast()) : null;

        match (true) {
            $node instanceof Expr\FuncCall && $node->name instanceof Node\Name && 'view' === strtolower($node->name->getLast()) && [] !== $args => $this->view('view()', $args[0]->value, $node),
            ('view' === $class || 'view' === $onFunction) && \in_array($method, ['make', 'first'], true) => $this->view('view' === $class ? 'View::' . $method : 'view()->' . $method, $args[0]->value ?? null, $node),
            ('response' === $class || 'response' === $onFunction) && 'view' === $method => $this->view('response()->view', $args[0]->value ?? null, $node),
            'loadviewsfrom' === $method => $this->viewNamespace($args[1]->value ?? null, $args[0]->value ?? null, $node),
            'addnamespace' === $method => $this->viewNamespace($args[0]->value ?? null, $args[1]->value ?? null, $node),
            'blade' === $class && \in_array($method, ['component', 'components', 'componentnamespace', 'anonymouscomponentpath'], true) => $this->component((string) $method, $args, $node),
            'livewire' === $class && 'component' === $method => $this->livewire($args, $node),
            $node instanceof Expr\FuncCall && $node->name instanceof Node\Name && 'inertia' === strtolower($node->name->getLast()) && [] !== $args => $this->inertia('inertia()', $args, $node),
            ('inertia' === $class || 'inertia' === $onFunction) && 'render' === $method => $this->inertia('inertia' === $class ? 'Inertia::render' : 'inertia()->render', $args, $node),
            $node instanceof Expr\MethodCall && \in_array($method, self::LOOSE_METHODS, true) && null !== Values::string($args[0]->value ?? null) => $this->view('->' . $method, $args[0]->value ?? null, $node, true),
            default => null,
        };

        return null;
    }

    private function view(string $how, ?Node $name, Node $call, bool $loose = false): void
    {
        $names = $name instanceof Expr\Array_ ? array_map(static fn(Node\ArrayItem $i): ?string => Values::string($i->value), $name->items) : [Values::string($name)];
        $first = $names[0] ?? null;
        $data = $loose ? ['loose' => true] : [];
        if (null === $first || '' === $first || \in_array(null, $names, true)) {
            if (!$loose && null !== $name) {
                $prefix = Values::prefix($name);
                $this->facts[] = new ConfigFact(LaravelFacts::VIEW, '*', $this->scope->symbol()->display, $how, '', ['dynamic' => true, 'expression' => self::render($call), ...(null === $prefix ? [] : ['prefix' => $prefix])], $call->getStartLine());
            }

            return;
        }
        if (\count($names) > 1) {
            $data['candidates'] = $names;
        }
        $this->facts[] = new ConfigFact(LaravelFacts::VIEW, '*', $this->scope->symbol()->display, $how, $first, $data, $call->getStartLine());
    }

    /**
     * @param array<Node\Arg> $args
     */
    private function inertia(string $how, array $args, Node $call): void
    {
        $name = Values::arg($args, 0, 'component')?->value;
        $page = Values::string($name);
        $prefix = Values::prefix($name);
        $data = null === $page || '' === $page ? ['dynamic' => true, 'expression' => self::render($call), ...(null === $prefix ? [] : ['prefix' => $prefix])] : [];
        $this->facts[] = new ConfigFact(LaravelFacts::INERTIA, '*', $this->scope->symbol()->display, $how, $page ?? '', $data, $call->getStartLine());
    }

    /** `new Content(view: 'mail.order', markdown: 'mail.order-text')` */
    private function content(Expr\New_ $new): void
    {
        foreach (Values::args($new) as $position => $arg) {
            $name = null !== $arg->name ? $arg->name->toLowerString() : (self::CONTENT_ARGUMENTS[$position] ?? null);
            if (\in_array($name, self::CONTENT_ARGUMENTS, true)) {
                $this->view('new Content', $arg->value, $new);
            }
        }
    }

    private function viewNamespace(?Node $namespace, ?Node $directories, Node $call): void
    {
        $name = Values::string($namespace);
        if (null === $name) {
            return;
        }
        foreach ($directories instanceof Expr\Array_ ? array_map(static fn(Node\ArrayItem $i): Expr => $i->value, $directories->items) : [$directories] as $directory) {
            $this->facts[] = new ConfigFact(LaravelFacts::VIEW_NAMESPACE, '*', $name, '', Values::path($directory, $this->path) ?? '', [], $call->getStartLine());
        }
    }

    /**
     * `Livewire::component('counter', Counter::class)`: an alias for a class component.
     *
     * @param array<Node\Arg> $args
     */
    private function livewire(array $args, Node $call): void
    {
        $alias = Values::string($args[0]->value ?? null);
        $class = Values::className($args[1]->value ?? null);
        if (null !== $alias && '' !== $alias && null !== $class) {
            $this->facts[] = new ConfigFact(LaravelFacts::LIVEWIRE_COMPONENT, '*', $alias, 'alias', $class, [], $call->getStartLine());
        }
    }

    /**
     * @param array<Node\Arg> $args
     */
    private function component(string $method, array $args, Node $call): void
    {
        $line = $call->getStartLine();
        $fact = static fn(string $kind, string $subject, string $value): ConfigFact => new ConfigFact(LaravelFacts::BLADE_COMPONENT, '*', $subject, $kind, $value, [], $line);
        switch ($method) {
            case 'component':
                // Blade::component(Alert::class, 'alert', 'prefix') or, as older docs have it, ('alert', Alert::class).
                $first = Values::className($args[0]->value ?? null);
                $second = Values::className($args[1]->value ?? null);
                $prefix = Values::string($args[2]->value ?? null) ?? '';
                [$class, $alias] = null !== $second && str_contains($second, '\\') ? [$second, $first] : [$first, $second];
                if (null !== $class && null !== $alias) {
                    $this->facts[] = $fact('alias', ('' === $prefix ? '' : $prefix . '-') . $alias, $class);
                }
                break;
            case 'components':
                $map = $args[0]->value ?? null;
                foreach ($map instanceof Expr\Array_ ? $map->items : [] as $item) {
                    $class = Values::className(null === $item->key ? $item->value : $item->key);
                    $alias = null === $item->key ? null : Values::string($item->value);
                    if (null !== $class && null !== $alias) {
                        $this->facts[] = $fact('alias', $alias, $class);
                    }
                }
                break;
            case 'componentnamespace':
                $namespace = Values::className($args[0]->value ?? null);
                $prefix = Values::string($args[1]->value ?? null);
                if (null !== $namespace && null !== $prefix) {
                    $this->facts[] = $fact('namespace', $prefix, $namespace);
                }
                break;
            default:
                $directory = Values::path($args[0]->value ?? null, $this->path);
                if (null !== $directory) {
                    $this->facts[] = $fact('anonymous_path', Values::string($args[1]->value ?? null) ?? '', $directory);
                }
        }
    }

    private static function render(Node $call): string
    {
        $text = (new Standard())->prettyPrintExpr($call instanceof Expr ? $call : new Expr\ConstFetch(new Node\Name('?')));

        return \strlen($text) > 80 ? substr($text, 0, 77) . '…' : $text;
    }
}
