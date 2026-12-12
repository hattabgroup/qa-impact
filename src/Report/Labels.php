<?php

declare(strict_types=1);

namespace QaImpact\Report;

use QaImpact\Adapter\KindRegistry;

/**
 * Human-readable names for ids, shared by the question texts, the Markdown report and the test
 * cases. Entry point labels, name shapes and order come from the adapters' descriptors; a kind no
 * adapter declares keeps its id as its label and sorts last.
 */
final readonly class Labels
{
    public function __construct(private KindRegistry $kinds) {}

    /** Labels for every adapter this tool ships, so a stored report of any framework renders. */
    public static function builtIn(): self
    {
        return new self(KindRegistry::builtIn());
    }

    /**
     * `ep:rest:GET:/V1/x` → ["REST", "GET /V1/x"], `ep:http:frontend:a/b/c` → ["HTTP", "frontend a/b/c"].
     *
     * @return array{string, string} kind label, name
     */
    public function entryPoint(string $id): array
    {
        $parts = explode(':', $id, 3);
        $kind = $parts[1] ?? '';
        $name = $parts[2] ?? $id;
        $declared = $this->kinds->entryPointKind($kind);
        if (null === $declared) {
            return [$kind, $name];
        }
        // "GET:/V1/x" and "frontend:a/b/c": only the first ":" separates; a URL may contain more.
        $colon = strpos($name, ':');
        if ($declared->twoPartName && false !== $colon) {
            $last = substr($name, $colon + 1);
            $name = substr($name, 0, $colon) . ' ' . $last;
            if (isset($declared->specialNames[$last])) {
                $name .= ' (' . $declared->specialNames[$last] . ')';
            }
        } elseif (isset($declared->specialNames[$name])) {
            $name .= ' (' . $declared->specialNames[$name] . ')';
        }

        return [$declared->label, $name];
    }

    /** Position of an entry point kind in the report: by the descriptors' rank, unknown kinds last. */
    public function kindRank(string $kind): int
    {
        $order = array_map(static fn($k): string => $k->id, $this->kinds->entryPointKinds());
        $rank = array_search($kind, $order, true);

        return false === $rank ? \count($order) : $rank;
    }

    public static function kindOf(string $entryPointId): string
    {
        return explode(':', $entryPointId, 3)[1] ?? '';
    }

    /** `Acme\Cart\Model\Adder::add()` → `Adder::add()`; `Acme\Cart\Model\Adder` → `Adder`. */
    public static function shortSymbol(string $display): string
    {
        $member = '';
        $separator = strpos($display, '::');
        if (false !== $separator) {
            $member = substr($display, $separator);
            $display = substr($display, 0, $separator);
        }
        $slash = strrpos($display, '\\');

        return (false === $slash ? $display : substr($display, $slash + 1)) . $member;
    }
}
