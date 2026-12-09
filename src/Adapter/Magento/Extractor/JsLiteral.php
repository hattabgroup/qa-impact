<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

/**
 * Reads JavaScript object and array literals (requirejs-config.js, x-magento-init JSON,
 * data-mage-init attributes) without evaluating anything: strings, identifiers, numbers,
 * `{}`, `[]`, `:` and `,`, with comments and trailing commas. A value that is not a literal (a
 * function, a call, an expression) is skipped and read as a JsNode of type "other".
 *
 * A token is [type, text, line], type being str, ident, num or punct.
 *
 * @phpstan-type Token array{0: string, 1: string, 2: int}
 */
final class JsLiteral
{
    /**
     * @return list<Token>
     */
    public static function tokenize(string $source, int $firstLine = 1): array
    {
        $tokens = [];
        $line = $firstLine;
        $length = \strlen($source);
        for ($i = 0; $i < $length;) {
            $c = $source[$i];
            if ("\n" === $c) {
                ++$line;
                ++$i;
            } elseif (ctype_space($c)) {
                ++$i;
            } elseif ('/' === $c && '/' === ($source[$i + 1] ?? '')) {
                $end = strpos($source, "\n", $i);
                $i = false === $end ? $length : $end;
            } elseif ('/' === $c && '*' === ($source[$i + 1] ?? '')) {
                $end = strpos($source, '*/', $i + 2);
                $end = false === $end ? $length : $end + 2;
                $line += substr_count($source, "\n", $i, $end - $i);
                $i = $end;
            } elseif ('"' === $c || "'" === $c || '`' === $c) {
                $start = $line;
                $value = '';
                for (++$i; $i < $length && $source[$i] !== $c; ++$i) {
                    if ('\\' === $source[$i] && $i + 1 < $length) {
                        ++$i;
                        $value .= match ($source[$i]) {
                            'n' => "\n",
                            't' => "\t",
                            default => $source[$i],
                        };
                    } else {
                        $value .= $source[$i];
                    }
                    if ("\n" === $source[$i]) {
                        ++$line;
                    }
                }
                ++$i;
                $tokens[] = ['str', $value, $start];
            } elseif (1 === preg_match('/\G[A-Za-z_$][A-Za-z0-9_$]*/', $source, $m, 0, $i)) {
                $tokens[] = ['ident', $m[0], $line];
                $i += \strlen($m[0]);
            } elseif (1 === preg_match('/\G-?[0-9][0-9.eExXa-fA-F]*/', $source, $m, 0, $i)) {
                $tokens[] = ['num', $m[0], $line];
                $i += \strlen($m[0]);
            } else {
                $tokens[] = ['punct', $c, $line];
                ++$i;
            }
        }

        return $tokens;
    }

    /**
     * The value starting at token $i; $i ends after it.
     *
     * @param list<Token> $tokens
     *
     */
    public static function parse(array $tokens, int &$i): JsNode
    {
        $token = $tokens[$i] ?? null;
        if (null === $token) {
            return JsNode::other();
        }
        [$type, $text, $line] = $token;
        if ('punct' === $type && '{' === $text) {
            ++$i;
            $entries = [];
            while (isset($tokens[$i]) && !self::is($tokens[$i], '}')) {
                $key = $tokens[$i];
                if (\in_array($key[0], ['str', 'ident', 'num'], true) && self::is($tokens[$i + 1] ?? null, ':')) {
                    $i += 2;
                    $entries[] = ['key' => $key[1], 'value' => self::parse($tokens, $i), 'line' => $key[2]];
                } else {
                    self::skip($tokens, $i); // a method, a spread, a computed key …
                }
                if (self::is($tokens[$i] ?? null, ',')) {
                    ++$i;
                }
            }
            ++$i;

            return new JsNode('object', $line, entries: $entries);
        }
        if ('punct' === $type && '[' === $text) {
            ++$i;
            $items = [];
            while (isset($tokens[$i]) && !self::is($tokens[$i], ']')) {
                $items[] = self::parse($tokens, $i);
                if (self::is($tokens[$i] ?? null, ',')) {
                    ++$i;
                }
            }
            ++$i;

            return new JsNode('array', $line, items: $items);
        }
        $next = $tokens[$i + 1] ?? null;
        $ends = null === $next || self::is($next, ',') || self::is($next, '}') || self::is($next, ']') || self::is($next, ';') || self::is($next, ')');
        if ('str' === $type && $ends) {
            ++$i;

            return new JsNode('string', $line, $text);
        }
        if ('ident' === $type && $ends && \in_array($text, ['true', 'false'], true)) {
            ++$i;

            return new JsNode('bool', $line, 'true' === $text);
        }
        self::skip($tokens, $i);

        return JsNode::other($line);
    }

    /**
     * Index of the `{` that starts the object literal assigned to `config` (`var config = {…}`) or
     * passed to `require.config({…})` / `requirejs.config({…})`, or null.
     *
     * @param list<Token> $tokens
     */
    public static function configStart(array $tokens): ?int
    {
        foreach ($tokens as $i => $token) {
            if ('ident' !== $token[0] || 'config' !== $token[1]) {
                continue;
            }
            $next = $tokens[$i + 1] ?? null;
            if (self::is($next, '=') && self::is($tokens[$i + 2] ?? null, '{')) {
                return $i + 2;
            }
            $before = $tokens[$i - 2] ?? null;
            if (self::is($next, '(') && self::is($tokens[$i + 2] ?? null, '{') && self::is($tokens[$i - 1] ?? null, '.')
                && null !== $before && \in_array($before[1], ['require', 'requirejs'], true)) {
                return $i + 2;
            }
        }

        return null;
    }

    /** Whether a string can be a RequireJS module id (not a URL, not a selector or a sentence). */
    public static function isModuleId(string $id): bool
    {
        return 1 === preg_match('#^(?:[a-z]+!)?[A-Za-z0-9_.$-]+(?:/[A-Za-z0-9_.$-]+)*$#', $id) && !str_contains($id, '://');
    }

    /**
     * Skips one value: up to the next `,`, `}`, `]` or `;` outside brackets.
     *
     * @param list<Token> $tokens
     */
    private static function skip(array $tokens, int &$i): void
    {
        $depth = 0;
        $start = $i;
        for ($n = \count($tokens); $i < $n; ++$i) {
            $token = $tokens[$i];
            if ('punct' === $token[0]) {
                if (\in_array($token[1], ['{', '[', '('], true)) {
                    ++$depth;
                } elseif (\in_array($token[1], ['}', ']', ')'], true)) {
                    if (0 === $depth) {
                        break;
                    }
                    --$depth;
                } elseif (0 === $depth && (',' === $token[1] || ';' === $token[1])) {
                    break;
                }
            }
        }
        if ($i === $start) {
            ++$i; // never stand still on a stray token
        }
    }

    /**
     * @param array{0: string, 1: string, 2: int}|null $token
     */
    private static function is(?array $token, string $punct): bool
    {
        return null !== $token && 'punct' === $token[0] && $punct === $token[1];
    }
}
