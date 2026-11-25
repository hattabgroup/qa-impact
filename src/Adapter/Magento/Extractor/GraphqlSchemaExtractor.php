<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use QaImpact\Adapter\Magento\Area;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\Extraction\FileExtractor;
use QaImpact\Index\Extraction\FileFacts;

/**
 * etc/schema.graphqls: fields with a `@resolver(class: "…")` directive, found by a small scanner
 * (not a full GraphQL parser): the enclosing type, the field name and the resolver class.
 */
final class GraphqlSchemaExtractor implements FileExtractor
{
    public function id(): string
    {
        return 'magento-graphqls@1';
    }

    public function supports(string $path): bool
    {
        return null !== Area::ofConfigFile($path, 'schema.graphqls', false);
    }

    public function extract(string $content, string $commit, string $path): FileFacts
    {
        $facts = [];
        foreach (self::resolvers($content) as [$type, $field, $class, $line]) {
            $facts[] = new ConfigFact('graphql_resolver', 'graphql', $type . '.' . $field, '', $class, [], $line);
        }

        return new FileFacts(config: $facts);
    }

    /**
     * @return list<array{string, string, string, int}> type, field, resolver class, line
     */
    public static function resolvers(string $schema): array
    {
        $tokens = self::tokenize($schema);
        $found = [];
        $type = null;
        $braces = 0;
        $parens = 0;
        $field = null;
        $count = \count($tokens);

        for ($i = 0; $i < $count; ++$i) {
            [$token, $line] = $tokens[$i];
            if ('{' === $token) {
                ++$braces;
                continue;
            }
            if ('}' === $token) {
                $braces = max(0, $braces - 1);
                if (0 === $braces) {
                    $type = null;
                }
                $field = null;
                continue;
            }
            if ('(' === $token) {
                ++$parens;
                continue;
            }
            if (')' === $token) {
                $parens = max(0, $parens - 1);
                continue;
            }
            if (0 === $braces) {
                // "type Query", "extend type Query", "interface ProductInterface", "input X"
                if (\in_array($token, ['type', 'interface', 'input'], true) && isset($tokens[$i + 1]) && self::isName($tokens[$i + 1][0])) {
                    $type = $tokens[$i + 1][0];
                    ++$i;
                }
                continue;
            }
            if (1 === $braces && 0 === $parens && self::isName($token) && isset($tokens[$i + 1]) && \in_array($tokens[$i + 1][0], ['(', ':'], true)) {
                $field = $token;
                continue;
            }
            if ('@resolver' === $token && null !== $type && null !== $field && 1 === $braces) {
                // @resolver ( class : "Vendor\\Module\\Resolver" )
                for ($j = $i + 1; $j < min($count, $i + 8); ++$j) {
                    if (str_starts_with($tokens[$j][0], '"')) {
                        $class = ltrim(str_replace('\\\\', '\\', trim($tokens[$j][0], '"')), '\\');
                        $found[] = [$type, $field, $class, $line];
                        break;
                    }
                }
            }
        }

        return $found;
    }

    /**
     * @return list<array{string, int}> tokens with their line: names, directives, strings, punctuation
     */
    private static function tokenize(string $schema): array
    {
        preg_match_all('/"""[\s\S]*?"""|"(?:[^"\\\\]|\\\\.)*"|#[^\n]*|@?[A-Za-z_][A-Za-z0-9_]*|[{}():]|\n/', $schema, $matches, \PREG_SET_ORDER);
        $tokens = [];
        $line = 1;
        foreach ($matches as [$token]) {
            if ("\n" === $token) {
                ++$line;
                continue;
            }
            $newlines = substr_count($token, "\n");
            if (!str_starts_with($token, '#') && !str_starts_with($token, '"""')) {
                $tokens[] = [$token, $line];
            }
            $line += $newlines;
        }

        return $tokens;
    }

    private static function isName(string $token): bool
    {
        return 1 === preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $token);
    }
}
