<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Extractor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitorAbstract;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Php\Ast\ScopeTracker;

/**
 * Filament panels (v0.2 stage L7.1): what a `panel(Panel $panel)` method configures on its panel,
 * through any chain of calls on the parameter. See LaravelFacts::FILAMENT_PANEL.
 *
 *   $panel->id('admin')->path('admin')
 *       ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
 *       ->pages([Dashboard::class])->widgets([…])->middleware([…])->authMiddleware([…])
 *       ->login(Login::class)->tenantRegistration(RegisterTeam::class);
 *
 * And what a resource's static `getPages()`, `getRelations()` and `getWidgets()` return (stage L7.2),
 * see LaravelFacts::FILAMENT_RESOURCE:
 *
 *   return ['index' => ListOrders::route('/'), 'edit' => EditOrder::route('/{record}/edit')];
 *   return [ItemsRelationManager::class, RelationGroup::make('Notes', [NotesRelationManager::class])];
 *
 * Whether the class is a PanelProvider or a resource is the derivation's to decide (FilamentPanels).
 *
 * @internal
 */
final class FilamentCollector extends NodeVisitorAbstract
{
    /** Discovery methods → the kind of class they discover */
    private const array DISCOVER = ['discoverresources' => 'resources', 'discoverpages' => 'pages', 'discoverwidgets' => 'widgets', 'discoverclusters' => 'clusters'];

    /** Methods that list classes → the kind */
    private const array LISTS = ['resources' => 'resources', 'pages' => 'pages', 'widgets' => 'widgets'];

    /** Methods that register one page of the panel, optionally with the app's class */
    private const array PAGE_METHODS = ['login', 'registration', 'passwordreset', 'emailverification', 'emailchangeverification', 'profile', 'tenantregistration', 'tenantprofile'];

    /** Methods that list middleware → the data key */
    private const array MIDDLEWARE = ['middleware' => 'middleware', 'authmiddleware' => 'auth_middleware'];

    /** A resource's methods → the data key */
    private const array RESOURCE_METHODS = ['getpages' => 'pages', 'getrelations' => 'relations', 'getwidgets' => 'widgets'];

    /** @var list<ConfigFact> */
    public array $facts = [];

    public function __construct(private readonly string $path, private readonly ScopeTracker $scope) {}

    public function enterNode(Node $node): null
    {
        if (!$node instanceof Stmt\ClassMethod || null === $node->stmts) {
            return null;
        }
        if ($node->isStatic() && isset(self::RESOURCE_METHODS[$node->name->toLowerString()])) {
            $this->resourceMethod($node, self::RESOURCE_METHODS[$node->name->toLowerString()]);

            return null;
        }
        if ('panel' !== $node->name->toLowerString()) {
            return null;
        }
        $parameter = $node->params[0]->var ?? null;
        if (!$parameter instanceof Expr\Variable || !\is_string($parameter->name)) {
            return null;
        }
        $id = null;
        $path = null;
        $data = ['default' => false, 'discover' => [], 'resources' => [], 'pages' => [], 'widgets' => [], 'page_methods' => [], 'middleware' => [], 'auth_middleware' => []];
        /** @var list<Expr\MethodCall> $calls */
        $calls = (new NodeFinder())->findInstanceOf($node->stmts, Expr\MethodCall::class);
        // Inner calls first: the chain's order.
        usort($calls, static fn(Expr\MethodCall $a, Expr\MethodCall $b): int => [$a->getStartFilePos(), $a->getEndFilePos()] <=> [$b->getStartFilePos(), $b->getEndFilePos()]);
        foreach ($calls as $call) {
            if (!$call->name instanceof Node\Identifier || $call->isFirstClassCallable() || !self::onVariable($call, $parameter->name)) {
                continue;
            }
            $method = $call->name->toLowerString();
            $args = Values::args($call);
            match (true) {
                'id' === $method => $id = Values::string(Values::arg($args, 0, 'id')?->value) ?? '',
                'path' === $method => $path = Values::string(Values::arg($args, 0, 'path')?->value) ?? '',
                'default' === $method => $data['default'] = !self::isFalse(Values::arg($args, 0, 'condition')?->value),
                isset(self::DISCOVER[$method]) => $data['discover'][] = ['kind' => self::DISCOVER[$method], 'in' => Values::path(Values::arg($args, 0, 'in')?->value, $this->path) ?? '', 'for' => trim(Values::string(Values::arg($args, 1, 'for')?->value) ?? '', '\\')],
                isset(self::LISTS[$method]) => $data[self::LISTS[$method]] = [...$data[self::LISTS[$method]], ...self::classes(Values::arg($args, 0, $method)?->value)],
                \in_array($method, self::PAGE_METHODS, true) => $data['page_methods'][] = ['method' => $call->name->toString(), 'class' => self::pageClass($args[0]->value ?? null)],
                isset(self::MIDDLEWARE[$method]) => $data[self::MIDDLEWARE[$method]] = [...$data[self::MIDDLEWARE[$method]], ...self::classes(Values::arg($args, 0, 'middleware')?->value)],
                default => null,
            };
        }
        if (null !== $id) {
            $this->facts[] = new ConfigFact(LaravelFacts::FILAMENT_PANEL, '*', $this->scope->symbol()->display, $id, $path ?? '', $data, $node->getStartLine());
        }

        return null;
    }

    /**
     * The arrays the method returns: pages as {name, class, path, line} from `'edit' => EditOrder::route('/{record}/edit')`;
     * relation managers and widgets as {class, line} for each class named anywhere in the array
     * (`RelationGroup::make()`, `X::make([…])` included). Nothing is recorded for a method that returns no array.
     *
     * @param 'pages'|'relations'|'widgets' $key
     */
    private function resourceMethod(Stmt\ClassMethod $node, string $key): void
    {
        $items = [];
        $arrays = 0;
        /** @var list<Stmt\Return_> $returns */
        $returns = (new NodeFinder())->findInstanceOf((array) $node->stmts, Stmt\Return_::class);
        foreach ($returns as $return) {
            if (!$return->expr instanceof Expr\Array_) {
                continue;
            }
            ++$arrays;
            if ('pages' === $key) {
                foreach ($return->expr->items as $item) {
                    $call = $item->value;
                    if ($call instanceof Expr\StaticCall && $call->class instanceof Node\Name && !$call->class->isSpecialClassName() && $call->name instanceof Node\Identifier && 'route' === $call->name->toLowerString()) {
                        $items[] = ['name' => Values::string($item->key) ?? '', 'class' => $call->class->toString(), 'path' => Values::string(Values::args($call)[0]->value ?? null) ?? '', 'line' => $item->getStartLine()];
                    }
                }
                continue;
            }
            foreach ((new NodeFinder())->find($return->expr, static fn(Node $n): bool => $n instanceof Expr\ClassConstFetch || $n instanceof Expr\StaticCall) as $found) {
                $class = $found instanceof Expr\ClassConstFetch ? Values::className($found) : ($found instanceof Expr\StaticCall && $found->class instanceof Node\Name && !$found->class->isSpecialClassName() ? $found->class->toString() : null);
                if (null !== $class && str_contains($class, '\\') && !isset($items[$class])) {
                    $items[$class] = ['class' => $class, 'line' => $found->getStartLine()];
                }
            }
        }
        if ($arrays > 0) {
            $this->facts[] = new ConfigFact(LaravelFacts::FILAMENT_RESOURCE, '*', $this->scope->symbol()->display, $key, '', ['items' => array_values($items)], $node->getStartLine());
        }
    }

    /** The class given to `->login(Login::class)`; '' for Filament's own page (`->login()`). */
    private static function pageClass(?Node $arg): string
    {
        $class = Values::className($arg);

        return null !== $class && str_contains($class, '\\') ? $class : '';
    }

    private static function isFalse(?Node $expr): bool
    {
        return $expr instanceof Expr\ConstFetch && 'false' === $expr->name->toLowerString();
    }

    /** Whether the call chain starts at the variable (`$panel->a()->b()`). */
    private static function onVariable(Expr\MethodCall $call, string $name): bool
    {
        $root = $call->var;
        while ($root instanceof Expr\MethodCall) {
            $root = $root->var;
        }

        return $root instanceof Expr\Variable && $name === $root->name;
    }

    /**
     * @return list<string> the classes of a `[A::class, B::class]` list; computed items are skipped
     */
    private static function classes(?Node $list): array
    {
        $classes = [];
        foreach ($list instanceof Expr\Array_ ? $list->items : [] as $item) {
            $class = Values::className($item->value);
            if (null !== $class && str_contains($class, '\\')) {
                $classes[] = $class;
            }
        }

        return $classes;
    }
}
