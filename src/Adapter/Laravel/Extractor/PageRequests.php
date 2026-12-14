<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Extractor;

use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Extraction\ConfigFact;

/**
 * The routes a page sends a request to that changes something (v0.2 stage L10.2), as
 * LaravelFacts::REQUEST facts, read from a script, a single-file component or a Blade template:
 *
 * - `form.post(route('users.store'))`, `this.$inertia.delete(this.route('users.destroy', id))`,
 *   `router.put(route('…').url())`, `axios.patch(route('…'))`: a `post`, `put`, `patch` or `delete`
 *   call whose first argument is `route('<name>', …)` (Ziggy's helper);
 * - `form.post('/users')`, `axios.delete('/api/session')`: the same calls with a literal URL;
 * - `<Link method="post" :href="route('logout')">` (also `<inertia-link>`): a link that sends one;
 * - `<form … action="{{ route('posts.store') }}">` in a template.
 *
 * GET requests (`router.get()`, links) only navigate, and are left out. A computed name or URL is
 * not read.
 *
 * @internal
 */
final class PageRequests
{
    private const string ROUTE = '(?:this\.)?route\(\s*(?<q>[\'"])(?<name>[\w.\-:]+)\k<q>';

    /**
     * @return list<ConfigFact>
     */
    public static function facts(string $code): array
    {
        $facts = [];
        preg_match_all('/\.\s*(?<verb>post|put|patch|delete)\s*\(\s*(?:' . self::ROUTE . '|(?<u>[\'"`])(?<url>\/[^\'"`\s$?#]*)(?:[?#][^\'"`$]*)?\k<u>)/i', $code, $matches, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL);
        foreach ($matches as $m) {
            $verb = strtolower((string) $m['verb'][0]);
            $line = self::line($code, $m[0][1]);
            $facts[] = null !== $m['name'][0]
                ? new ConfigFact(LaravelFacts::REQUEST, '*', '', $verb, $m['name'][0], [], $line)
                : new ConfigFact(LaravelFacts::REQUEST, '*', '', $verb, (string) $m['url'][0], ['url' => true], $line);
        }
        preg_match_all('/<(?:Link|inertia-link)\b[^>]*>/', $code, $tags, \PREG_OFFSET_CAPTURE);
        foreach ($tags[0] as [$tag, $offset]) {
            if (1 === preg_match('/\bmethod\s*=\s*([\'"])(?<verb>post|put|patch|delete)\1/i', $tag, $method) && 1 === preg_match('/' . self::ROUTE . '/', $tag, $route)) {
                $facts[] = new ConfigFact(LaravelFacts::REQUEST, '*', '', strtolower($method['verb']), $route['name'], [], self::line($code, $offset));
            }
        }
        preg_match_all('/<form\b[^>]*\baction\s*=\s*"\{\{\s*' . self::ROUTE . '/i', $code, $forms, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE);
        foreach ($forms as $m) {
            $facts[] = new ConfigFact(LaravelFacts::REQUEST, '*', '', 'form', $m['name'][0], [], self::line($code, $m[0][1]));
        }
        usort($facts, static fn(ConfigFact $a, ConfigFact $b): int => [$a->line, $a->value] <=> [$b->line, $b->value]);

        return $facts;
    }

    private static function line(string $code, int $offset): int
    {
        return substr_count($code, "\n", 0, $offset) + 1;
    }
}
