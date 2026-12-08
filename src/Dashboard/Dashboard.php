<?php

declare(strict_types=1);

namespace QaImpact\Dashboard;

use QaImpact\Cli\Application;
use QaImpact\Report\HtmlRenderer;
use QaImpact\Result\JsonWriter;
use QaImpact\Store\ReportQuery;
use QaImpact\Store\ReportStore;
use QaImpact\Store\StoredReport;

/**
 * The dashboard's pages: the reports in a store, searchable, and each report with the commits it
 * covers. Read-only: nothing a browser sends changes the store.
 *
 *   /                        the reports, newest first (?q= search, ?project=, ?environment=, ?status=, ?page=)
 *   /r/<project>/<id>        one report
 *   /r/<project>/<id>/<file> qa-impact.json, qa-impact.md, or qa-impact.html (the report as one page)
 */
final class Dashboard
{
    public const int PER_PAGE = 50;
    private const int COMMITS_SHOWN = 200;

    private readonly HtmlRenderer $html;

    public function __construct(private readonly ReportStore $store)
    {
        $this->html = new HtmlRenderer();
    }

    public function handle(string $method, string $uri): Response
    {
        if (!\in_array($method, ['GET', 'HEAD'], true)) {
            return new Response(405, $this->layout('Not allowed', '<p>The dashboard only shows reports.</p>'), headers: ['Allow' => 'GET, HEAD']);
        }
        $path = rawurldecode((string) parse_url($uri, \PHP_URL_PATH));
        parse_str((string) parse_url($uri, \PHP_URL_QUERY), $query);

        if ('/' === $path) {
            return $this->reports($query);
        }
        if ('/style.css' === $path) {
            return new Response(200, HtmlRenderer::css(), 'text/css; charset=utf-8');
        }
        if (1 === preg_match('#^/r/([^/]+)/([^/]+)(?:/(qa-impact\.(?:json|md|html)))?$#', $path, $m)) {
            $report = $this->store->find($m[1], $m[2]);
            if (null !== $report) {
                return isset($m[3]) ? $this->download($report, $m[3]) : $this->report($report);
            }
        }

        return new Response(404, $this->layout('Not found', '<p class="empty">No such page or report. <a href="/">All reports</a></p>'));
    }

    /**
     * @param array<mixed> $query
     */
    private function reports(array $query): Response
    {
        $param = static fn(string $name): string => \is_string($query[$name] ?? null) ? trim($query[$name]) : '';
        $page = max(1, (int) $param('page'));
        $search = new ReportQuery(
            search: $param('q'),
            project: '' === $param('project') ? null : $param('project'),
            environment: '' === $param('environment') ? null : $param('environment'),
            status: '' === $param('status') ? null : $param('status'),
            limit: self::PER_PAGE,
            offset: ($page - 1) * self::PER_PAGE,
        );
        $found = $this->store->search($search);
        $facets = $this->store->facets();

        $select = static function (string $name, string $label, array $values, string $current): string {
            $options = '<option value="">' . self::e($label) . '</option>';
            foreach ($values as $value) {
                $options .= \sprintf('<option value="%s"%s>%s</option>', self::e($value), $value === $current ? ' selected' : '', self::e($value));
            }

            return \sprintf('<select name="%s" aria-label="%s">%s</select>', $name, self::e($label), $options);
        };
        $body = '<h1>Reports</h1>'
            . '<form class="search" method="get" action="/">'
            . \sprintf('<input type="search" name="q" value="%s" placeholder="Commit hash or message, merge request title or !number" aria-label="Search" autofocus>', self::e($param('q')))
            . $select('project', 'All projects', $facets['projects'], $param('project'))
            . $select('environment', 'All environments', $facets['environments'], $param('environment'))
            . $select('status', 'Any status', ['complete', 'partial'], $param('status'))
            . '<button type="submit">Search</button></form>';

        if ([] === $found['reports']) {
            $filtered = '' !== $param('q') || '' !== $param('project') || '' !== $param('environment') || '' !== $param('status');
            $body .= '<p class="empty">' . ($filtered
                ? 'No report matches. <a href="/">All reports</a>'
                : 'No reports yet. <code>qa-impact analyze … --store=' . self::e($this->store->directory) . '</code> adds one.') . '</p>';

            return new Response(200, $this->layout('Reports', $body));
        }

        $rows = '';
        foreach ($found['reports'] as $report) {
            $rows .= \sprintf(
                '<tr><td><a href="%s">%s</a></td><td>%s</td><td>%s</td><td class="mono">%s..%s</td><td>%s</td><td class="num">%d</td><td class="num">%d</td><td class="num">%d</td></tr>',
                self::e(self::url($report)),
                self::e(self::date($report->generatedAt)),
                self::e($report->project),
                self::e($report->environment ?? '–'),
                self::e(substr($report->base, 0, 7)),
                self::e(substr($report->head, 0, 7)),
                self::status($report->status),
                $report->entryPoints,
                $report->scenarios,
                $report->uncovered,
            );
        }
        $body .= \sprintf('<p class="muted">%d report(s)%s</p>', $found['total'], $found['total'] > self::PER_PAGE ? \sprintf(', page %d of %d', $page, (int) ceil($found['total'] / self::PER_PAGE)) : '')
            . '<table><thead><tr><th>Date (UTC)</th><th>Project</th><th>Environment</th><th>Commits</th><th>Status</th><th class="num">Entry points</th><th class="num">Scenarios</th><th class="num">Without scenario</th></tr></thead><tbody>'
            . $rows . '</tbody></table>';

        $links = [];
        $pageUrl = static fn(int $n): string => '/?' . http_build_query(array_filter(['q' => $param('q'), 'project' => $param('project'), 'environment' => $param('environment'), 'status' => $param('status'), 'page' => $n > 1 ? (string) $n : ''], static fn(string $v): bool => '' !== $v));
        if ($page > 1) {
            $links[] = \sprintf('<a href="%s">← Newer</a>', self::e($pageUrl($page - 1)));
        }
        if ($page * self::PER_PAGE < $found['total']) {
            $links[] = \sprintf('<a href="%s">Older →</a>', self::e($pageUrl($page + 1)));
        }
        if ([] !== $links) {
            $body .= '<nav class="pages">' . implode('', $links) . '</nav>';
        }

        return new Response(200, $this->layout('Reports', $body));
    }

    private function report(StoredReport $report): Response
    {
        $markdown = @file_get_contents($this->store->file($report, JsonWriter::MARKDOWN_FILE));
        $title = $report->project . ' · ' . ($report->environment ?? $report->mode) . ' · ' . substr($report->base, 0, 7) . '..' . substr($report->head, 0, 7);

        $facts = [
            'Status' => self::status($report->status),
            'Generated' => self::e(self::date($report->generatedAt)) . ' UTC',
            'Project' => self::e($report->project),
            'Environment' => self::e($report->environment ?? '–'),
            'Mode' => self::e($report->mode),
            'Base' => '<span class="mono">' . self::e($report->base) . '</span>',
            'Head' => '<span class="mono">' . self::e($report->head) . '</span>',
            'Report id' => '<span class="mono">' . self::e($report->id) . '</span>',
        ];
        $body = '<p><a href="/">← All reports</a></p><h1>' . self::e($title) . '</h1><dl class="facts">';
        foreach ($facts as $label => $value) {
            $body .= '<dt>' . self::e($label) . '</dt><dd>' . $value . '</dd>';
        }
        $body .= '</dl><ul class="downloads">';
        foreach ([JsonWriter::JSON_FILE => 'JSON', JsonWriter::MARKDOWN_FILE => 'Markdown', 'qa-impact.html' => 'HTML page'] as $file => $label) {
            $body .= \sprintf('<li><a href="%s/%s">%s</a></li>', self::e(self::url($report)), $file, $label);
        }
        $body .= '</ul>' . $this->commits($report);
        $body .= '<div class="report">' . (false === $markdown ? '<p class="empty">The report file is missing from the store.</p>' : $this->html->fragment($markdown)) . '</div>';

        return new Response(200, $this->layout($title, $body));
    }

    private function commits(StoredReport $report): string
    {
        if ([] === $report->commits) {
            return '';
        }
        $hasMergeRequests = [] !== array_filter($report->commits, static fn(array $c): bool => null !== $c['merge_request'] || null !== $c['title']);
        $rows = '';
        foreach (\array_slice($report->commits, 0, self::COMMITS_SHOWN) as $commit) {
            $rows .= \sprintf(
                '<tr><td class="mono" title="%s">%s</td><td>%s</td>%s</tr>',
                self::e($commit['sha']),
                self::e(substr($commit['sha'], 0, 10)),
                '' === $commit['subject'] ? '<span class="muted">–</span>' : self::e($commit['subject']),
                $hasMergeRequests ? '<td>' . self::e(trim(($commit['merge_request'] ?? '') . ' ' . ($commit['title'] ?? ''))) . '</td>' : '',
            );
        }
        $more = \count($report->commits) - self::COMMITS_SHOWN;

        return \sprintf(
            '<details><summary>%d commit(s)</summary><table><thead><tr><th>Commit</th><th>Message</th>%s</tr></thead><tbody>%s</tbody></table>%s</details>',
            \count($report->commits),
            $hasMergeRequests ? '<th>Merge request</th>' : '',
            $rows,
            $more > 0 ? \sprintf('<p class="muted">and %d more</p>', $more) : '',
        );
    }

    private function download(StoredReport $report, string $file): Response
    {
        if ('qa-impact.html' === $file) {
            $markdown = @file_get_contents($this->store->file($report, JsonWriter::MARKDOWN_FILE));

            return false === $markdown
                ? new Response(404, $this->layout('Not found', '<p class="empty">The report file is missing from the store.</p>'))
                : new Response(200, $this->html->page($markdown), headers: ['Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'"]);
        }
        $content = @file_get_contents($this->store->file($report, $file));
        if (false === $content) {
            return new Response(404, $this->layout('Not found', '<p class="empty">The report file is missing from the store.</p>'));
        }

        return new Response(200, $content, str_ends_with($file, '.json') ? 'application/json' : 'text/markdown; charset=utf-8', [
            'Content-Disposition' => \sprintf('inline; filename="%s-%s-%s"', $report->project, $report->id, $file),
        ]);
    }

    private function layout(string $title, string $body): string
    {
        return HtmlRenderer::document(
            $title . ' · QA Impact',
            '<link rel="stylesheet" href="/style.css">',
            '<header class="top"><div><a class="brand" href="/">QA Impact</a><span>' . self::e(Application::VERSION) . '</span></div></header><main>' . $body . '</main>',
        );
    }

    private static function url(StoredReport $report): string
    {
        return '/r/' . rawurlencode($report->project) . '/' . rawurlencode($report->id);
    }

    private static function status(string $status): string
    {
        return \sprintf('<span class="badge %s">%s</span>', 'partial' === $status ? 'partial' : 'complete', self::e($status));
    }

    private static function date(string $iso): string
    {
        return str_replace(['T', 'Z'], [' ', ''], substr($iso, 0, 16));
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE);
    }
}
