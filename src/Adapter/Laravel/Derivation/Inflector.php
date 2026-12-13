<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

/**
 * English singulars for resource route parameters (`photos` → `{photo}`), as Laravel's
 * Str::singular() gives them for the words routes use. The usual rules, not all of Doctrine's
 * inflector: `laravel:routes --compare` shows where they differ.
 */
final class Inflector
{
    private const array UNCOUNTABLE = ['audio', 'equipment', 'feedback', 'information', 'media', 'money', 'news', 'rice', 'series', 'sheep', 'species', 'fish', 'data', 'staff', 'metadata', 'settings'];

    private const array IRREGULAR = ['people' => 'person', 'men' => 'man', 'women' => 'woman', 'children' => 'child', 'teeth' => 'tooth', 'feet' => 'foot', 'geese' => 'goose', 'mice' => 'mouse', 'oxen' => 'ox', 'criteria' => 'criterion', 'phenomena' => 'phenomenon'];

    /** @var array<string, string> pattern → replacement, the first match wins */
    private const array RULES = [
        '/(quiz)zes$/i' => '$1',
        '/(matr)ices$/i' => '$1ix',
        '/(vert|ind)ices$/i' => '$1ex',
        '/(alias|status|campus|bus)(es)?$/i' => '$1',
        '/(octop|vir)(i|uses)$/i' => '$1us',
        '/(cris|ax|test)es$/i' => '$1is',
        '/(shoe)s$/i' => '$1',
        '/(o)es$/i' => '$1',
        '/(x|ch|ss|sh|zz)es$/i' => '$1',
        '/(m)ovies$/i' => '$1ovie',
        '/([^aeiouy]|qu)ies$/i' => '$1y',
        // Only these: `drives`, `curves` and `archives` just lose their s.
        '/(wol|hal|shel|cal|sel|thie|lea|loa)ves$/i' => '$1f',
        '/(kni|wi|li)ves$/i' => '$1fe',
        '/(analy|ba|diagno|parenthe|progno|synop|the)ses$/i' => '$1sis',
        '/(ss|us|is)$/i' => '$1',
        '/s$/i' => '',
    ];

    public static function singular(string $word): string
    {
        // A compound (`blog-posts`, `blog_posts`) changes its last word only.
        if (1 === preg_match('/^(.*[-_])([^-_]+)$/', $word, $m)) {
            return $m[1] . self::singular($m[2]);
        }
        $lower = strtolower($word);
        if (\in_array($lower, self::UNCOUNTABLE, true)) {
            return $word;
        }
        if (isset(self::IRREGULAR[$lower])) {
            return self::IRREGULAR[$lower];
        }
        foreach (self::RULES as $pattern => $replacement) {
            if (1 === preg_match($pattern, $word)) {
                return (string) preg_replace($pattern, $replacement, $word);
            }
        }

        return $word;
    }
}
