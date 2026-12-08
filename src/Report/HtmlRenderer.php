<?php

declare(strict_types=1);

namespace QaImpact\Report;

use League\CommonMark\GithubFlavoredMarkdownConverter;

/**
 * The Markdown report as HTML, for the dashboard and `report:render --format=html`.
 *
 * The Markdown comes from MarkdownRenderer, which already escapes text taken from the project
 * (merge request titles, paths, catalog text) and adds only its own anchors and <details>, so
 * raw HTML is allowed; links to javascript: and similar are dropped.
 */
final class HtmlRenderer
{
    private const string STYLE = __DIR__ . '/../../resources/dashboard/style.css';

    private ?GithubFlavoredMarkdownConverter $converter = null;

    public function fragment(string $markdown): string
    {
        $this->converter ??= new GithubFlavoredMarkdownConverter(['html_input' => 'allow', 'allow_unsafe_links' => false]);

        return (string) $this->converter->convert($markdown);
    }

    /** A complete page that opens offline: the report with the stylesheet inlined. */
    public function page(string $markdown): string
    {
        $title = 1 === preg_match('/^# (.+)$/m', $markdown, $m) ? $m[1] : 'QA Impact report';

        return self::document(strip_tags($title), self::style(), '<main>' . $this->fragment($markdown) . '</main>');
    }

    public static function document(string $title, string $head, string $body): string
    {
        return "<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . '<title>' . htmlspecialchars($title, \ENT_QUOTES) . "</title>\n" . $head . "\n</head>\n<body>\n" . $body . "\n</body>\n</html>\n";
    }

    public static function style(): string
    {
        return "<style>\n" . (string) file_get_contents(self::STYLE) . '</style>';
    }

    public static function css(): string
    {
        return (string) file_get_contents(self::STYLE);
    }
}
