<?php

declare(strict_types=1);

namespace QaImpact\Scenario;

use QaImpact\Adapter\AdapterDescriptor;
use QaImpact\Adapter\EntryPointKind;
use QaImpact\Adapter\KindRegistry;
use QaImpact\Adapter\SelectorSyntax;

/**
 * One `entry_points` item of a scenario: what a change must reach for the scenario to be worth
 * running. `*` in a value matches any characters (also `/` and `\`); matching ignores case.
 *
 * Entry point selectors are the entry point kinds of the adapters' descriptors, each written in its
 * kind's SelectorSyntax. Magento's, for example:
 *
 *   rest: "GET /V1/carts/mine"   or "/V1/carts/*" (any method)   → ep:rest:GET:/V1/carts/mine
 *   soap: 'Acme\Api\CartInterface::save'                         → ep:soap:Acme\Api\CartInterface::save
 *   http: "frontend:checkout/cart/add" or "checkout/cart/*"       → ep:http:frontend:checkout/cart/add
 *   graphql: "Query.products"                                    → ep:graphql:Query.products
 *   cron: "sales_clean_quotes",  consumer: "async.operations.all"
 *
 * The other selectors are the same for every framework:
 *
 *   entry_point: "ep:…"          any entry point id as the JSON result writes it
 *   event: "sales_order_place_after"                             a traced event
 *   symbol: 'Acme\Cart\Model\Adder::add' or 'Acme\Cart\Model\Adder' (the class or any of its members)
 *   view: "posts.show" or "resources/views/posts/show.blade.php"    a view file the trace passes through:
 *                                a name in an adapter's AdapterDescriptor::$viewPaths, or a path
 *   module: "Acme_Cart"          a component the change touches or whose entry point it reaches, in an
 *                                adapter's componentPattern (Magento's Vendor_Module)
 */
final readonly class Selector
{
    private function __construct(
        public string $kind,
        public string $value,
        public int $line,
        /** Regular expression over entry point ids, symbol display names, view file paths or module names */
        public string $pattern,
        /** The normalised value with `*` wildcards: an entry point id, symbol or module name; for a view, its path globs joined by `|` */
        public string $glob,
    ) {}

    /**
     * @throws \InvalidArgumentException with a message for the catalog author
     */
    public static function parse(string $kind, string $value, int $line, ?KindRegistry $kinds = null): self
    {
        $kinds ??= KindRegistry::builtIn();
        $value = trim($value);
        if ('' === $value) {
            throw new \InvalidArgumentException(\sprintf('selector "%s" has an empty value', $kind));
        }
        if ('view' === $kind) {
            $globs = self::view($kinds, $value);

            return new self($kind, $value, $line, '/^(?:' . implode('|', array_map(static fn(string $g): string => substr(self::regex($g), 2, -3), $globs)) . ')$/i', implode('|', $globs));
        }
        $entryPointKind = $kinds->entryPointKind($kind);
        $glob = null !== $entryPointKind ? self::entryPoint($entryPointKind, $value) : match ($kind) {
            'entry_point' => str_starts_with($value, 'ep:') ? $value : throw new \InvalidArgumentException(\sprintf('entry_point "%s" must be an entry point id starting with "ep:"', $value)),
            'event' => 'event:' . self::name($kind, $value),
            'symbol' => self::symbolText($value),
            'module' => self::component($kinds, $value),
            default => throw new \InvalidArgumentException(\sprintf('unknown selector "%s"; use one of: %s', $kind, implode(', ', self::kinds($kinds)))),
        };
        $regex = self::regex($glob);
        if ('symbol' === $kind && !str_contains($glob, '::') && !str_ends_with($glob, '*')) {
            // A class stands for itself and every member.
            $regex = substr($regex, 0, -3) . '(::.*)?$/i';
        }

        return new self($kind, $value, $line, $regex, $glob);
    }

    /**
     * @return list<string> every selector key: the entry point kinds in report order, then the others
     */
    public static function kinds(?KindRegistry $kinds = null): array
    {
        return [...array_map(static fn(EntryPointKind $k): string => $k->id, ($kinds ?? KindRegistry::builtIn())->entryPointKinds()), ...AdapterDescriptor::RESERVED_KINDS];
    }

    public function text(): string
    {
        return $this->kind . ': ' . $this->value;
    }

    public function selectsEntryPoints(): bool
    {
        // Only these make an entry point "covered".
        return 'entry_point' === $this->kind || !\in_array($this->kind, AdapterDescriptor::RESERVED_KINDS, true);
    }

    /** Matches an entry point id, a symbol display name (`Acme\X::m()`, `event:name`, a file's path) or a module name. */
    public function matches(string $subject): bool
    {
        return 1 === preg_match($this->pattern, $subject);
    }

    /** A component name in the form of one of the adapters' componentPattern, e.g. Magento's Acme_Cart. */
    private static function component(KindRegistry $kinds, string $value): string
    {
        foreach ($kinds->descriptors as $descriptor) {
            if (1 === preg_match('/' . $descriptor->componentPattern . '/', $value)) {
                return $value;
            }
        }
        if ([] === $kinds->descriptors) {
            return $value;
        }
        $forms = array_map(static fn(AdapterDescriptor $d): string => \sprintf('a %s name such as %s', $d->componentNoun, $d->componentExample), $kinds->descriptors);

        throw new \InvalidArgumentException(\sprintf('module "%s" must be %s', $value, implode(' or ', $forms)));
    }

    /**
     * The path globs of a view: the value itself when it is a path (a `/`, and a `.` in its last
     * segment), else the name in each adapter's viewPaths.
     *
     * @return non-empty-list<string>
     */
    private static function view(KindRegistry $kinds, string $value): array
    {
        self::name('view', $value);
        $last = substr($value, (int) strrpos($value, '/'));
        if (str_contains($value, '/') && str_contains($last, '.')) {
            return [ltrim($value, '/')];
        }
        [$namespace, $name] = str_contains($value, '::') ? explode('::', $value, 2) : [null, $value];
        $globs = [];
        foreach ($kinds->descriptors as $descriptor) {
            foreach ($descriptor->viewPaths as $template) {
                if ((null !== $namespace) === str_contains($template, '{namespace}')) {
                    $globs[] = strtr($template, ['{name}' => str_replace('.', '/', trim((string) $name, './')), '{namespace}' => (string) $namespace]);
                }
            }
        }
        if ([] === $globs) {
            throw new \InvalidArgumentException(\sprintf('view "%s" must be a file path, e.g. %s', $value, null === $namespace ? 'app/code/Acme/Cart/view/frontend/templates/cart.phtml' : 'resources/views/vendor/blog/post.blade.php'));
        }

        return array_values(array_unique($globs));
    }

    private static function entryPoint(EntryPointKind $kind, string $value): string
    {
        return 'ep:' . $kind->id . ':' . match ($kind->selector) {
            // Operation ids name the operation without "()": ep:soap:Acme\Api\CartInterface::save
            SelectorSyntax::Operation => preg_replace('/\(\)$/', '', self::symbolText($value)),
            SelectorSyntax::Name => self::name($kind->id, $value),
            SelectorSyntax::MethodPath => self::twoPart($kind, $value, '#^(?:([A-Za-z*]+)\s+)?(/\S*)$#'),
            SelectorSyntax::AreaPath => self::twoPart($kind, $value, '#^(?:([a-z*]+):)?([^\s:/]+(?:/[^\s:/]+)*)$#i'),
            SelectorSyntax::AreaHandle => self::twoPart($kind, $value, '#^(?:([a-z*]+):)?([A-Za-z0-9_.*-]+)$#i'),
        };
    }

    /** "GET /V1/x" → "GET:/V1/x", "frontend:a/b/c" as is; an omitted method or area matches any. */
    private static function twoPart(EntryPointKind $kind, string $value, string $pattern): string
    {
        if (1 !== preg_match($pattern, $value, $m)) {
            throw new \InvalidArgumentException(\sprintf('%s "%s" must be %s', $kind->id, $value, $kind->selectorExample));
        }
        $first = SelectorSyntax::MethodPath === $kind->selector ? strtoupper($m[1]) : $m[1];

        return ('' === $first ? '*' : $first) . ':' . $m[2];
    }

    private static function name(string $kind, string $value): string
    {
        if (1 === preg_match('/\s/', $value)) {
            throw new \InvalidArgumentException(\sprintf('%s "%s" must not contain spaces', $kind, $value));
        }

        return $value;
    }

    /** `\Acme\X::m()` → `Acme\X::m()`; a method written without `()` gets them. */
    private static function symbolText(string $value): string
    {
        $value = ltrim($value, '\\');
        if (1 !== preg_match('/^[A-Za-z_\\\\*][A-Za-z0-9_\\\\*]*(::[A-Za-z_*][A-Za-z0-9_*]*(\(\))?)?$/', $value)) {
            throw new \InvalidArgumentException(\sprintf('"%s" must be a class or Class::method, e.g. Acme\Cart\Model\Adder::add', $value));
        }
        if (str_contains($value, '::') && !str_ends_with($value, '()') && !str_ends_with($value, '*')) {
            $value .= '()';
        }

        return $value;
    }

    private static function regex(string $glob): string
    {
        return '/^' . implode('.*', array_map(static fn(string $part): string => preg_quote($part, '/'), explode('*', $glob))) . '$/i';
    }
}
