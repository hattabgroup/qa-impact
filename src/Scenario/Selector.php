<?php

declare(strict_types=1);

namespace QaImpact\Scenario;

/**
 * One `entry_points` item of a scenario: what a change must reach for the scenario to be worth
 * running. `*` in a value matches any characters (also `/` and `\`); matching ignores case.
 *
 *   rest: "GET /V1/carts/mine"   or "/V1/carts/*" (any method)   → ep:rest:GET:/V1/carts/mine
 *   soap: 'Acme\Api\CartInterface::save'                         → ep:soap:Acme\Api\CartInterface::save
 *   http: "frontend:checkout/cart/add" or "checkout/cart/*"       → ep:http:frontend:checkout/cart/add
 *   graphql: "Query.products"                                    → ep:graphql:Query.products
 *   cron: "sales_clean_quotes",  consumer: "async.operations.all"
 *   entry_point: "ep:…"          any entry point id as the JSON result writes it
 *   event: "sales_order_place_after"                             a traced event
 *   symbol: 'Acme\Cart\Model\Adder::add' or 'Acme\Cart\Model\Adder' (the class or any of its members)
 *   module: "Acme_Cart"          a module the change touches or whose entry point it reaches
 */
final readonly class Selector
{
    /** Selectors that name entry points: only these make an entry point "covered". */
    public const array ENTRY_POINT_KINDS = ['rest', 'soap', 'http', 'layout', 'graphql', 'cron', 'consumer', 'entry_point'];
    public const array KINDS = [...self::ENTRY_POINT_KINDS, 'event', 'symbol', 'module'];

    private function __construct(
        public string $kind,
        public string $value,
        public int $line,
        /** Regular expression over entry point ids, symbol display names or module names */
        public string $pattern,
        /** The normalised value with `*` wildcards: an entry point id, symbol or module name */
        public string $glob,
    ) {}

    /**
     * @throws \InvalidArgumentException with a message for the catalog author
     */
    public static function parse(string $kind, string $value, int $line): self
    {
        $value = trim($value);
        if ('' === $value) {
            throw new \InvalidArgumentException(\sprintf('selector "%s" has an empty value', $kind));
        }
        $glob = match ($kind) {
            'rest' => self::rest($value),
            // SOAP ids name the operation without "()": ep:soap:Acme\Api\CartInterface::save
            'soap' => 'ep:soap:' . preg_replace('/\(\)$/', '', self::symbolText($value)),
            'http' => self::http($value),
            'layout' => self::layout($value),
            'graphql', 'cron', 'consumer' => 'ep:' . $kind . ':' . self::name($kind, $value),
            'entry_point' => str_starts_with($value, 'ep:') ? $value : throw new \InvalidArgumentException(\sprintf('entry_point "%s" must be an entry point id starting with "ep:"', $value)),
            'event' => 'event:' . self::name($kind, $value),
            'symbol' => self::symbolText($value),
            'module' => 1 === preg_match('/^[A-Za-z0-9*]+_[A-Za-z0-9_*]+$/', $value) ? $value : throw new \InvalidArgumentException(\sprintf('module "%s" must be a module name such as Acme_Cart', $value)),
            default => throw new \InvalidArgumentException(\sprintf('unknown selector "%s"; use one of: %s', $kind, implode(', ', self::KINDS))),
        };
        $regex = self::regex($glob);
        if ('symbol' === $kind && !str_contains($glob, '::') && !str_ends_with($glob, '*')) {
            // A class stands for itself and every member.
            $regex = substr($regex, 0, -3) . '(::.*)?$/i';
        }

        return new self($kind, $value, $line, $regex, $glob);
    }

    public function text(): string
    {
        return $this->kind . ': ' . $this->value;
    }

    public function selectsEntryPoints(): bool
    {
        return \in_array($this->kind, self::ENTRY_POINT_KINDS, true);
    }

    /** Matches an entry point id, a symbol display name (`Acme\X::m()`, `event:name`) or a module name. */
    public function matches(string $subject): bool
    {
        return 1 === preg_match($this->pattern, $subject);
    }

    private static function rest(string $value): string
    {
        if (1 !== preg_match('#^(?:([A-Za-z*]+)\s+)?(/\S*)$#', $value, $m)) {
            throw new \InvalidArgumentException(\sprintf('rest "%s" must be "METHOD /path" or "/path", e.g. "GET /V1/carts/mine"', $value));
        }

        return 'ep:rest:' . ('' === $m[1] ? '*' : strtoupper($m[1])) . ':' . $m[2];
    }

    private static function http(string $value): string
    {
        if (1 !== preg_match('#^(?:([a-z*]+):)?([^\s:/]+(?:/[^\s:/]+)*)$#i', $value, $m)) {
            throw new \InvalidArgumentException(\sprintf('http "%s" must be "[area:]frontName/controller/action", e.g. "frontend:checkout/cart/add"', $value));
        }

        return 'ep:http:' . ('' === $m[1] ? '*' : $m[1]) . ':' . $m[2];
    }

    private static function layout(string $value): string
    {
        if (1 !== preg_match('#^(?:([a-z*]+):)?([A-Za-z0-9_.*-]+)$#i', $value, $m)) {
            throw new \InvalidArgumentException(\sprintf('layout "%s" must be "[area:]handle", e.g. "frontend:catalog_product_view" or "default"', $value));
        }

        return 'ep:layout:' . ('' === $m[1] ? '*' : $m[1]) . ':' . $m[2];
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
