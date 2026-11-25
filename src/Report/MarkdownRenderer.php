<?php

declare(strict_types=1);

namespace QaImpact\Report;

/**
 * Renders the result document (decoded JSON) as Markdown for QA. Minimal in Stage 6: entry points
 * with their evidence path, changed symbols and configuration, affected modules, what may also be
 * reached, and coverage. Every finding carries an `<a id>` anchor with its JSON id.
 */
final class MarkdownRenderer
{
    private const int POSSIBLE_CALLERS_SHOWN = 15;

    /**
     * @param array<string, mixed> $doc
     */
    public function render(array $doc): string
    {
        $input = self::map($doc['input'] ?? []);
        $base = self::map($input['base'] ?? []);
        $head = self::map($input['head'] ?? []);
        $entryPoints = self::list($doc['entry_points'] ?? []);
        $symbols = self::list($doc['changed_symbols'] ?? []);
        $partial = 'partial' === ($doc['status'] ?? null);

        $out = [];
        $out[] = \sprintf('# QA Impact — %s..%s (%s)', self::short($base), self::short($head), self::text($input['mode'] ?? ''));
        $out[] = '';
        $out[] = \sprintf('**Status: %s** · %d entry point(s) · %d changed symbol(s) · %s', $partial ? 'PARTIAL' : 'COMPLETE', \count($entryPoints), \count($symbols), self::text(self::map($doc['tool'] ?? [])['name'] ?? 'qa-impact') . ' ' . self::text(self::map($doc['tool'] ?? [])['version'] ?? ''));
        if ($partial) {
            $out[] = '';
            $out[] = '> **Partial result.** Something the analysis needed could not be read or followed; findings may be missing:';
            foreach (self::list($doc['partial_reasons'] ?? []) as $reason) {
                $out[] = '> - `' . self::text($reason['code'] ?? '') . '` ' . self::text($reason['message'] ?? '') . (isset($reason['path']) ? ' (' . self::code(self::text($reason['path']) . (isset($reason['line']) ? ':' . self::text($reason['line']) : '')) . ')' : '');
            }
        }

        $out[] = '';
        $out[] = \sprintf('## Entry points to check (%d)', \count($entryPoints));
        $out[] = '';
        if ([] === $entryPoints) {
            $out[] = 'No entry point is reached by this change.';
        } else {
            $out[] = '| Entry point | Area | Evidence | Hops | Reached from |';
            $out[] = '|---|---|---|---|---|';
            foreach ($entryPoints as $ep) {
                $first = self::list($ep['paths'] ?? [])[0] ?? [];
                $out[] = \sprintf(
                    '| <a id="%s"></a>%s | %s | %s | %d | %s |',
                    self::attr($ep['id'] ?? ''),
                    self::code($ep['id'] ?? ''),
                    self::cell($ep['area'] ?? ''),
                    self::cell($ep['strength'] ?? ''),
                    (int) ($ep['hops'] ?? 0),
                    self::cell(self::seedLabel(self::text($first['seed'] ?? '')) . ' (' . self::text($first['change'] ?? '') . ', ' . self::text($first['side'] ?? '') . ')'),
                );
            }
            foreach ($entryPoints as $ep) {
                $paths = self::list($ep['paths'] ?? []);
                $out[] = '';
                $out[] = '### ' . self::code($ep['id'] ?? '');
                $out[] = '';
                $out[] = 'Handler ' . self::code($ep['target'] ?? '') . ' in ' . self::text($ep['module'] ?? '') . '. Shortest evidence path:';
                $out[] = '';
                foreach (self::list($paths[0]['steps'] ?? []) as $i => $step) {
                    $out[] = \sprintf(
                        '%d. %s → %s — %s%s, %s — %s%s',
                        $i + 1,
                        self::code($step['from'] ?? ''),
                        self::code($step['to'] ?? ''),
                        self::text($step['kind'] ?? ''),
                        '*' === ($step['area'] ?? '*') ? '' : ' [' . self::text($step['area']) . ']',
                        self::text($step['strength'] ?? ''),
                        self::code(self::text($step['path'] ?? '') . ':' . self::text($step['line'] ?? '')),
                        null === ($step['via'] ?? null) ? '' : ' (' . self::text($step['via']) . ')',
                    );
                }
                if (\count($paths) > 1) {
                    $out[] = '';
                    $out[] = \sprintf('Also reached from %d other change(s): %s.', \count($paths) - 1, implode(', ', array_map(static fn(array $p): string => self::code(self::seedLabel(self::text($p['seed'] ?? ''))), \array_slice($paths, 1))));
                }
            }
        }

        $out[] = '';
        $out[] = \sprintf('## Changed symbols (%d)', \count($symbols));
        $out[] = '';
        if ([] === $symbols) {
            $out[] = 'No PHP symbol changed.';
        } else {
            $out[] = '| Change | Symbol | Location |';
            $out[] = '|---|---|---|';
            foreach ($symbols as $symbol) {
                $location = self::map($symbol['head'] ?? null ?: ($symbol['base'] ?? []));
                $out[] = \sprintf('| %s | <a id="%s"></a>%s | %s |', self::cell($symbol['change'] ?? ''), self::attr($symbol['id'] ?? ''), self::code($symbol['symbol'] ?? ''), self::code(self::text($location['path'] ?? '') . ':' . self::text($location['start_line'] ?? '')));
            }
        }

        $config = self::list($doc['config_changes'] ?? []);
        if ([] !== $config) {
            $out[] = '';
            $out[] = \sprintf('## Configuration changes (%d)', \count($config));
            $out[] = '';
            foreach ($config as $change) {
                $out[] = \sprintf(
                    '- <a id="%s"></a>%s %s %s → %s [%s] — %s%s',
                    self::attr($change['id'] ?? ''),
                    self::text($change['change'] ?? ''),
                    self::text($change['kind'] ?? ''),
                    self::code($change['source'] ?? ''),
                    self::code($change['target'] ?? ''),
                    implode(', ', self::strings($change['areas'] ?? [])),
                    self::code(self::text(self::map($change['location'] ?? [])['path'] ?? '') . ':' . self::text(self::map($change['location'] ?? [])['start_line'] ?? '')),
                    null === ($change['via'] ?? null) ? '' : ' (' . self::text($change['via']) . ')',
                );
            }
        }

        $out[] = '';
        $modules = self::list($doc['affected_modules'] ?? []);
        $out[] = \sprintf('## Affected modules (%d)', \count($modules));
        $out[] = '';
        foreach ($modules as $module) {
            $out[] = '- ' . self::text($module['name'] ?? '') . ' — ' . implode(', ', array_map(static fn(string $r): string => str_replace('_', ' ', $r), self::strings($module['reasons'] ?? [])));
        }

        $unresolved = self::list($doc['unresolved'] ?? []);
        if ([] !== $unresolved) {
            $out[] = '';
            $out[] = \sprintf('## May also reach (%d)', \count($unresolved));
            $out[] = '';
            $out[] = 'The trace passed code it could not follow further. Check these by hand:';
            $out[] = '';
            foreach ($unresolved as $note) {
                $location = self::map($note['location'] ?? []);
                $out[] = \sprintf('- %s %s — %s — %s', self::code($note['symbol'] ?? ''), self::code($note['detail'] ?? ''), self::text($note['reason'] ?? ''), self::code(self::text($location['path'] ?? '') . ':' . self::text($location['start_line'] ?? '')));
            }
        }

        $possible = self::list($doc['possible_callers'] ?? []);
        if ([] !== $possible) {
            $out[] = '';
            $out[] = \sprintf('## Possible callers the index could not prove (%d method name(s))', \count($possible));
            $out[] = '';
            $out[] = 'Calls with an unknown receiver type to a method of the same name as a traced method. Most specific first:';
            $out[] = '';
            foreach (\array_slice($possible, 0, self::POSSIBLE_CALLERS_SHOWN) as $entry) {
                $sample = array_map(static function (array $site): string {
                    $location = self::map($site['location'] ?? []);

                    return self::code(self::text($site['expression'] ?? '')) . ' in ' . self::code(self::text($site['symbol'] ?? '')) . ' ' . self::code(self::text($location['path'] ?? '') . ':' . self::text($location['start_line'] ?? ''));
                }, self::list($entry['sample'] ?? []));
                $out[] = \sprintf('- %s() — %d site(s), e.g. %s', self::code($entry['member'] ?? ''), (int) ($entry['sites'] ?? 0), implode('; ', $sample));
            }
            if (\count($possible) > self::POSSIBLE_CALLERS_SHOWN) {
                $out[] = \sprintf('- … %d more in qa-impact.json', \count($possible) - self::POSSIBLE_CALLERS_SHOWN);
            }
        }

        $truncated = self::list($doc['truncated'] ?? []);
        if ([] !== $truncated) {
            $out[] = '';
            $out[] = \sprintf('## Truncated traces (%d)', \count($truncated));
            $out[] = '';
            foreach ($truncated as $t) {
                $out[] = \sprintf('- %s: %s (%d caller(s), %d followed)', self::code($t['symbol'] ?? ''), self::text($t['reason'] ?? ''), (int) ($t['callers'] ?? 0), (int) ($t['followed'] ?? 0));
            }
        }

        $coverage = self::map($doc['coverage'] ?? []);
        $kinds = self::map($coverage['files_by_kind'] ?? []);
        $vendor = self::map($coverage['vendor'] ?? []);
        $out[] = '';
        $out[] = '## Coverage';
        $out[] = '';
        $out[] = \sprintf(
            'Changed files %d (%s) · seeds %d · unresolved on traced paths %d · possible caller sites %d · vendor: base %s, head %s' . ('without_vendor' === ($coverage['configuration_compared'] ?? null) && ($vendor['base'] ?? null) !== ($vendor['head'] ?? null) ? ' · configuration compared without vendor (only one side has vendor indexed)' : ''),
            (int) ($coverage['changed_files'] ?? 0),
            [] === $kinds ? 'none' : implode(', ', array_map(static fn(string $k, mixed $n): string => self::text($n) . ' ' . str_replace('_', ' ', $k), array_keys($kinds), $kinds)),
            (int) ($coverage['seeds'] ?? 0),
            (int) ($coverage['unresolved_on_paths'] ?? 0),
            (int) ($coverage['possible_caller_sites'] ?? 0),
            self::text($vendor['base'] ?? '?'),
            self::text($vendor['head'] ?? '?'),
        );

        return implode("\n", $out) . "\n";
    }

    private static function seedLabel(string $seed): string
    {
        // "sym:Acme\X::m()@head" → "Acme\X::m()"; configuration seeds keep their description.
        return (string) preg_replace('/^(sym|ep):|@(base|head)$/', '', $seed);
    }

    /**
     * @param array<string, mixed> $location
     */
    private static function short(array $location): string
    {
        return substr(self::text($location['commit'] ?? ''), 0, 7);
    }

    private static function code(mixed $value): string
    {
        $text = self::text($value);
        $fence = str_contains($text, '`') ? '``' : '`';

        return $fence . str_replace('|', '\|', $text) . $fence;
    }

    private static function cell(mixed $value): string
    {
        return str_replace(['|', "\n"], ['\|', ' '], self::text($value));
    }

    private static function attr(mixed $value): string
    {
        return htmlspecialchars(self::text($value), \ENT_QUOTES);
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        return \is_array($value) ? $value : [];
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        return \is_array($value) ? array_values(array_map(self::text(...), array_filter($value, 'is_scalar'))) : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function list(mixed $value): array
    {
        return \is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
