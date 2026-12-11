<?php

declare(strict_types=1);

namespace QaImpact\Dashboard;

use QaImpact\Cli\Application;
use QaImpact\Report\HtmlRenderer;
use QaImpact\Result\JsonWriter;
use QaImpact\Store\ReportQuery;
use QaImpact\Store\ReportStore;
use QaImpact\Store\StoredReport;
use QaImpact\TestCases\Settings;

/**
 * The dashboard's pages: the reports in a store, searchable, and each report with the commits it
 * covers. Read-only, except for one form: with a password, it starts writing test cases for a
 * report (docs/test-cases.md).
 *
 *   /                             the reports, newest first (?q= search, ?project=, ?environment=, ?status=, ?page=)
 *   /r/<project>/<id>             one report, with its test cases
 *   /r/<project>/<id>/<file>      qa-impact.json, qa-impact.md, qa-impact.html (the report as one page),
 *                                 test-cases.json, test-cases.md or test-cases.csv
 *   POST /r/<project>/<id>/test-cases  generate the test cases (password, replace=1 to replace them)
 */
final class Dashboard
{
    public const int PER_PAGE = 50;
    private const int COMMITS_SHOWN = 200;
    private const int REFRESH_SECONDS = 10;
    private const string BIN = __DIR__ . '/../../bin/qa-impact';

    private readonly HtmlRenderer $html;
    private readonly Settings $testCases;
    /** @var \Closure(StoredReport): void */
    private readonly \Closure $launch;

    /**
     * @param Settings|null                      $testCases null: generating test cases is off
     * @param (\Closure(StoredReport): void)|null $launch    starts the generation in the background; null: reports:test-cases
     */
    public function __construct(
        private readonly ReportStore $store,
        ?Settings $testCases = null,
        ?\Closure $launch = null,
    ) {
        $this->html = new HtmlRenderer();
        $this->testCases = $testCases ?? new Settings();
        $this->launch = $launch ?? $this->runCommand(...);
    }

    /**
     * @param array<mixed>          $form    the POST fields
     * @param array<string, string> $headers request headers, lower-case names: host, origin, sec-fetch-site
     */
    public function handle(string $method, string $uri, array $form = [], array $headers = []): Response
    {
        $path = rawurldecode((string) parse_url($uri, \PHP_URL_PATH));
        parse_str((string) parse_url($uri, \PHP_URL_QUERY), $query);
        $route = 1 === preg_match('#^/r/([^/]+)/([^/]+)(?:/(qa-impact\.(?:json|md|html)|test-cases(?:\.(?:json|md|csv))?))?$#', $path, $m) ? $m : null;

        $allowed = 'test-cases' === ($route[3] ?? null) ? ['POST'] : ['GET', 'HEAD'];
        if (!\in_array($method, $allowed, true)) {
            return new Response(405, $this->layout('Not allowed', '<p>Not allowed. <a href="/">All reports</a></p>'), headers: ['Allow' => implode(', ', $allowed)]);
        }
        if ('/' === $path) {
            return $this->reports($query);
        }
        if ('/style.css' === $path) {
            return new Response(200, HtmlRenderer::css(), 'text/css; charset=utf-8');
        }
        $report = null === $route ? null : $this->store->find($route[1], $route[2]);
        if (null !== $report) {
            return match ($route[3] ?? null) {
                null => $this->report($report),
                'test-cases' => $this->generate($report, $form, $headers),
                default => $this->download($report, $route[3]),
            };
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
                '<tr><td><a href="%s">%s</a></td><td>%s</td><td>%s</td><td class="mono">%s..%s</td><td>%s</td><td class="num">%d</td><td class="num">%d</td><td class="num">%d</td><td>%s</td></tr>',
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
                $report->hasTestCases ? \sprintf('<a href="%s#test-cases">Yes</a>', self::e(self::url($report))) : '',
            );
        }
        $body .= \sprintf('<p class="muted">%d report(s)%s</p>', $found['total'], $found['total'] > self::PER_PAGE ? \sprintf(', page %d of %d', $page, (int) ceil($found['total'] / self::PER_PAGE)) : '')
            . '<table><thead><tr><th>Date (UTC)</th><th>Project</th><th>Environment</th><th>Commits</th><th>Status</th><th class="num">Entry points</th><th class="num">Scenarios</th><th class="num">Without scenario</th><th>Test cases</th></tr></thead><tbody>'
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

    private function report(StoredReport $report, ?string $notice = null, int $status = 200): Response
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
        [$testCases, $generating] = $this->testCases($report, $notice);
        $body .= '</ul>' . $this->commits($report) . $testCases;
        $body .= '<div class="report">' . (false === $markdown ? '<p class="empty">The report file is missing from the store.</p>' : $this->html->fragment($markdown)) . '</div>';

        // A page without script follows a running generation by reloading itself.
        $head = $generating ? \sprintf('<meta http-equiv="refresh" content="%d">', self::REFRESH_SECONDS) : '';

        return new Response($status, $this->layout($title, $body, $head));
    }

    /**
     * The report's test cases: the running or failed generation, the saved test cases, and the form
     * that starts a generation.
     *
     * @return array{string, bool} the section, and whether a generation runs
     */
    private function testCases(StoredReport $report, ?string $notice): array
    {
        $status = $this->store->testCaseStatus($report);
        $generating = 'generating' === ($status['state'] ?? null);
        $enabled = null === $this->testCases->problem();
        $saved = $report->hasTestCases ? json_decode((string) @file_get_contents($this->store->file($report, ReportStore::TEST_CASES_JSON)), true) : null;
        $saved = \is_array($saved) ? $saved : null;
        if (null === $saved && null === $status && !$enabled && null === $notice) {
            return ['', false];
        }

        $body = '<section id="test-cases"><h2>Test cases</h2>';
        if (null !== $notice) {
            $body .= '<p class="notice">' . self::e($notice) . '</p>';
        }
        if ($generating) {
            $body .= \sprintf('<p class="notice">Writing the test cases since %s UTC. This page reloads every %d seconds until they are ready; it usually takes a few minutes.</p>', self::e(substr($status['started_at'] ?? '', 11, 5)), self::REFRESH_SECONDS);
        } elseif ('failed' === ($status['state'] ?? null)) {
            $body .= '<p class="notice failed">The last attempt to write test cases failed: ' . self::e((string) $status['error']) . '</p>';
        }

        $count = 0;
        if (null !== $saved) {
            $count = \is_array($saved['test_cases'] ?? null) ? \count($saved['test_cases']) : 0;
            $generator = \is_array($saved['generator'] ?? null) ? $saved['generator'] : [];
            $markdown = @file_get_contents($this->store->file($report, ReportStore::TEST_CASES_MARKDOWN));
            $body .= \sprintf(
                '<p>%d test case(s), written by %s on %s UTC. An AI model wrote them from the report: check them before you rely on them.</p><ul class="downloads">',
                $count,
                self::e(\is_string($generator['model'] ?? null) ? $generator['model'] : '?'),
                self::e(self::date(\is_string($generator['generated_at'] ?? null) ? $generator['generated_at'] : '')),
            );
            foreach ([ReportStore::TEST_CASES_JSON => 'JSON', ReportStore::TEST_CASES_MARKDOWN => 'Markdown', ReportStore::TEST_CASES_CSV => 'CSV (spreadsheet)'] as $file => $label) {
                $body .= \sprintf('<li><a href="%s/%s">%s</a></li>', self::e(self::url($report)), $file, $label);
            }
            $body .= '</ul>';
            if (false !== $markdown) {
                $body .= '<details open><summary>The test cases</summary><div class="test-cases">' . $this->html->fragment($markdown) . '</div></details>';
            }
        }

        if ($enabled && !$generating) {
            $body .= \sprintf('<form class="generate" method="post" action="%s/test-cases">', self::e(self::url($report)))
                . '<input type="password" name="password" placeholder="Password" aria-label="Password" autocomplete="current-password" required>'
                . (null === $saved ? '' : \sprintf('<label><input type="checkbox" name="replace" value="1" required> Replace the %d saved test case(s)</label>', $count))
                . \sprintf('<button type="submit">%s</button></form>', null === $saved ? 'Generate test cases' : 'Regenerate test cases')
                . \sprintf(
                    '<p class="muted">Sends the report&#39;s file names, classes, commit messages and merge request titles, not the source code, to %s (model %s).</p>',
                    self::e($this->testCases->destination()),
                    self::e($this->testCases->modelName()),
                );
        }

        return [$body . '</section>', $generating];
    }

    /**
     * Starts writing the report's test cases in the background, and sends the browser back to the
     * report, which follows the generation.
     *
     * @param array<mixed>          $form
     * @param array<string, string> $headers
     */
    private function generate(StoredReport $report, array $form, array $headers): Response
    {
        if (null !== $this->testCases->problem()) {
            return $this->report($report, 'Generating test cases is not enabled on this dashboard.', 403);
        }
        if (!self::sameOrigin($headers)) {
            return $this->report($report, 'The form must be sent from this dashboard.', 403);
        }
        $password = \is_string($form['password'] ?? null) ? $form['password'] : '';
        if (!hash_equals((string) $this->testCases->password, $password)) {
            sleep(1); // slows down guessing
            return $this->report($report, 'Wrong password.', 403);
        }
        if ($report->hasTestCases && '1' !== ($form['replace'] ?? null)) {
            return $this->report($report, 'Tick "Replace" to write new test cases in place of the saved ones.', 409);
        }
        if (!$this->store->startTestCases($report)) {
            return $this->report($report, 'The test cases are being written already.', 409);
        }
        try {
            ($this->launch)($report);
        } catch (\Throwable $e) {
            $this->store->failTestCases($report, 'The dashboard could not start the generation: ' . $e->getMessage());
        }

        return new Response(303, '', headers: ['Location' => self::url($report) . '#test-cases']);
    }

    /**
     * A browser sends a form from another site with that site's origin: that request is refused,
     * so no other page can start a generation with a password the browser filled in.
     *
     * @param array<string, string> $headers
     */
    private static function sameOrigin(array $headers): bool
    {
        if (isset($headers['sec-fetch-site'])) {
            return 'same-origin' === $headers['sec-fetch-site'];
        }
        if (!isset($headers['origin'])) {
            return true; // not a browser: curl and scripts send no origin
        }

        return 1 === preg_match('#^https?://(.+)$#', $headers['origin'], $m) && strtolower($m[1]) === strtolower($headers['host'] ?? '');
    }

    /** Runs reports:test-cases detached from the request, logging to the report's folder. */
    private function runCommand(StoredReport $report): void
    {
        $command = [\PHP_BINARY, (string) realpath(self::BIN), 'reports:test-cases', '--store=' . $this->store->directory, '--report=' . $report->project . '/' . $report->id, '--claimed'];
        exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' > ' . escapeshellarg($this->store->file($report, 'test-cases.log')) . ' 2>&1 &', result_code: $code);
        if (0 !== $code) {
            throw new \RuntimeException(\sprintf('the command exited with %d', $code));
        }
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

        $csv = str_ends_with($file, '.csv');

        return new Response(200, $content, match (true) {
            str_ends_with($file, '.json') => 'application/json',
            $csv => 'text/csv; charset=utf-8',
            default => 'text/markdown; charset=utf-8',
        }, [
            'Content-Disposition' => \sprintf('%s; filename="%s-%s-%s"', $csv ? 'attachment' : 'inline', $report->project, $report->id, $file),
        ]);
    }

    private function layout(string $title, string $body, string $head = ''): string
    {
        return HtmlRenderer::document(
            $title . ' · QA Impact',
            '<link rel="stylesheet" href="/style.css">' . $head,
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
