<?php

declare(strict_types=1);

namespace QaImpact\Report;

/**
 * Human-readable names for ids, shared by the question texts and the Markdown report.
 */
final class Labels
{
    private const array KINDS = ['rest' => 'REST', 'soap' => 'SOAP', 'graphql' => 'GraphQL', 'http' => 'HTTP', 'layout' => 'page layout', 'consumer' => 'consumer', 'cron' => 'cron'];

    /** Report order of entry point kinds: APIs, pages, then background work. */
    public const array KIND_ORDER = ['rest', 'soap', 'graphql', 'http', 'layout', 'consumer', 'cron'];

    /** Layout handles whose pages are not named by the handle itself. */
    private const array HANDLES = ['default' => 'every page'];

    /**
     * `ep:rest:GET:/V1/x` → ["REST", "GET /V1/x"], `ep:http:frontend:a/b/c` → ["HTTP", "frontend a/b/c"].
     *
     * @return array{string, string} kind label, name
     */
    public static function entryPoint(string $id): array
    {
        $parts = explode(':', $id, 3);
        $kind = $parts[1] ?? '';
        $rest = $parts[2] ?? $id;
        // "GET:/V1/x" and "frontend:a/b/c": only the first ":" separates; a URL may contain more.
        $colon = strpos($rest, ':');
        $name = \in_array($kind, ['rest', 'http', 'layout'], true) && false !== $colon ? substr($rest, 0, $colon) . ' ' . substr($rest, $colon + 1) : $rest;
        if ('layout' === $kind && false !== $colon && isset(self::HANDLES[substr($rest, $colon + 1)])) {
            $name .= ' (' . self::HANDLES[substr($rest, $colon + 1)] . ')';
        }

        return [self::KINDS[$kind] ?? $kind, $name];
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
