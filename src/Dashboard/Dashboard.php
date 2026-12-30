<?php

declare(strict_types=1);

namespace QaImpact\Dashboard;

use QaImpact\Cli\Application;
use QaImpact\Exception\QaImpactException;
use QaImpact\Report\HtmlRenderer;
use QaImpact\Result\JsonWriter;
use QaImpact\Store\ReportQuery;
use QaImpact\Store\ReportStore;
use QaImpact\Store\RunKind;
use QaImpact\Store\StoredReport;
use QaImpact\TestCases\Settings;

/**
 * The dashboard's pages: the reports in a store, searchable, and each report with the commits it
 * covers. Read-only, except for two forms, each behind the same password: one starts writing test
 * cases for a report (docs/test-cases.md), the other runs a report for a branch, one commit
 * or a range (docs/dashboard.md, "Run a report").
 *
 *   /                             the reports, newest first (?q= search, ?project=, ?environment=, ?status=, ?page=)
 *   /r/<project>/<id>             one report, with its test cases
 *   /r/<project>/<id>/<file>      qa-impact.json, qa-impact.md, qa-impact.html (the report as one page),
 *                                 test-cases.json, test-cases.md or test-cases.csv
 *   POST /r/<project>/<id>/test-cases  generate the test cases (password, replace=1 to replace them)
 *   /run                          the form that runs a report (?project=, ?compare=branch, commit or range)
 *   POST /run                     run it (project, compare, password; regenerate=1 when one exists), with
 *                                 branch and target, commit, or from, to and include_from=1; when from
 *                                 came in with a merge, keep_from=1 runs it anyway and use_from=<commit>
 *                                 starts there instead
 *   /run/<project>/<run id>       a run: running, failed, or done (then the report)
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
    private readonly RunSettings $runs;
    /** @var \Closure(string, string): void */
    private readonly \Closure $startRun;

    /**
     * @param Settings|null                          $testCases null: generating test cases is off
     * @param (\Closure(StoredReport): void)|null     $launch    starts the generation in the background; null: reports:test-cases
     * @param RunSettings|null                       $runs      null: running reports is off
     * @param (\Closure(string, string): void)|null   $startRun  starts a run (project, run id) in the background; null: reports:run
     */
    public function __construct(
        private readonly ReportStore $store,
        ?Settings $testCases = null,
        ?\Closure $launch = null,
        ?RunSettings $runs = null,
        ?\Closure $startRun = null,
    ) {
        $this->html = new HtmlRenderer();
        $this->testCases = $testCases ?? new Settings();
        $this->launch = $launch ?? $this->runCommand(...);
        $this->runs = $runs ?? new RunSettings();
        $this->startRun = $startRun ?? $this->runReportCommand(...);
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

        $allowed = match (true) {
            'test-cases' === ($route[3] ?? null) => ['POST'],
            '/run' === $path => ['GET', 'HEAD', 'POST'],
            default => ['GET', 'HEAD'],
        };
        if (!\in_array($method, $allowed, true)) {
            return new Response(405, $this->layout('Not allowed', '<p>Not allowed. <a href="/">All reports</a></p>'), headers: ['Allow' => implode(', ', $allowed)]);
        }
        if ('/' === $path) {
            return $this->reports($query);
        }
        if ('/run' === $path) {
            return 'POST' === $method ? $this->requestRun($form, $headers) : $this->runForm(\is_string($query['project'] ?? null) ? $query['project'] : null, self::kind($query));
        }
        if (1 === preg_match('#^/run/([^/]+)/([^/]+)$#', $path, $run)) {
            return $this->run($run[1], $run[2]);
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
        $body = '<div class="title"><h1>Reports</h1>' . (null === $this->runs->problem() ? '<a class="button" href="/run">Run a report</a>' : '') . '</div>'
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
                self::e($report->environment ?? $this->store->runInfo($report)['label'] ?? '–'),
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
        $run = $this->store->runInfo($report);
        $compared = $run['label'] ?? null;
        $title = $report->project . ' · ' . ($report->environment ?? $compared ?? $report->mode) . ' · ' . substr($report->base, 0, 7) . '..' . substr($report->head, 0, 7);

        $facts = [
            'Status' => self::status($report->status),
            'Generated' => self::e(self::date($report->generatedAt)) . ' UTC',
            'Project' => self::e($report->project),
            'Environment' => self::e($report->environment ?? '–'),
            'Mode' => self::e($report->mode),
            ...(null === $run ? [] : [(RunKind::Branch === $run['kind'] ? 'Branches' : 'Compared') => self::e($run['label']) . ' <span class="muted">(run from this dashboard)</span>']),
            'Base' => '<span class="mono">' . self::e($report->base) . '</span>',
            'Head' => '<span class="mono">' . self::e($report->head) . '</span>',
            'Report id' => '<span class="mono">' . self::e($report->id) . '</span>',
        ];
        $body = '<p><a href="/">← All reports</a></p><h1>' . self::e($title) . '</h1><dl class="facts">';
        foreach ($facts as $label => $value) {
            $body .= '<dt>' . self::e($label) . '</dt><dd>' . $value . '</dd>';
        }
        $body .= '</dl>' . (true === ($run['diverged'] ?? null) ? self::divergedNotice() : '') . '<ul class="downloads">';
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

    /**
     * The form that runs a report: the project (links, when there are several), what to compare
     * (links), the fields of that choice, and the password.
     *
     * @param array<string, string> $values the form's last values, after an error
     */
    private function runForm(?string $project, RunKind $kind = RunKind::Branch, ?string $notice = null, int $status = 200, array $values = []): Response
    {
        if (null !== $this->runs->problem()) {
            return new Response(403, $this->layout('Run a report', '<p><a href="/">← All reports</a></p><h1>Run a report</h1><p class="empty">Running reports is not enabled on this dashboard. See docs/dashboard.md, "Run a report".</p>'));
        }
        $projects = array_keys($this->runs->repositories);
        $project = null !== $project && \in_array($project, $projects, true) ? $project : $projects[0];

        $body = '<p><a href="/">← All reports</a></p><h1>Run a report</h1>';
        if (null !== $notice) {
            $body .= '<p class="notice failed">' . $notice . '</p>';
        }
        if (\count($projects) > 1) {
            $links = array_map(static fn(string $p): string => $p === $project
                ? '<strong>' . self::e($p) . '</strong>'
                : \sprintf('<a href="%s">%s</a>', self::e(self::runUrl($p, $kind)), self::e($p)), $projects);
            $body .= '<p>Project: ' . implode(' · ', $links) . '</p>';
        }
        $choices = array_map(static fn(RunKind $choice): string => $choice === $kind
            ? '<strong>' . self::e(self::choice($choice)) . '</strong>'
            : \sprintf('<a href="%s">%s</a>', self::e(self::runUrl($project, $choice)), self::e(self::choice($choice))), RunKind::cases());
        [$fields, $help] = $this->runFields($project, $kind, $values);
        $body .= '<p>Compare: ' . implode(' · ', $choices) . '</p>'
            . '<form class="run" method="post" action="/run">'
            . \sprintf('<input type="hidden" name="project" value="%s">', self::e($project))
            . \sprintf('<input type="hidden" name="compare" value="%s">', $kind->value)
            . $fields
            . '<input type="password" name="password" placeholder="Password" aria-label="Password" autocomplete="current-password" required>'
            . '<button type="submit">Run the report</button></form>'
            . \sprintf('<p class="muted">%s The report is kept here under %s. If a report of the same commits exists, you can open it instead.</p>', $help, self::e($project));

        return new Response($status, $this->layout('Run a report', $body));
    }

    /**
     * The fields of one choice, and what it reports.
     *
     * @param array<string, string> $values
     *
     * @return array{string, string} HTML
     */
    private function runFields(string $project, RunKind $kind, array $values): array
    {
        $input = static fn(string $label, string $name, string $placeholder, bool $focus = true): string => \sprintf(
            '<label>%s <input type="text" name="%s" value="%s" placeholder="%s" aria-label="%1$s" required%5$s></label>',
            self::e($label),
            $name,
            self::e($values[$name] ?? ''),
            self::e($placeholder),
            $focus ? ' autofocus' : '',
        );
        if (RunKind::Commit === $kind) {
            return [
                $input('Commit', 'commit', 'e.g. c1bcf97'),
                'Reports what one commit changed. For a merge commit, that is everything the merge brought in. Enter the full hash, or at least its first 7 characters.',
            ];
        }
        if (RunKind::Range === $kind) {
            return [
                $input('From', 'from', 'e.g. v1.2.0') . $input('To', 'to', 'e.g. main', false)
                    . \sprintf('<label><input type="checkbox" name="include_from" value="1"%s> Include the first commit\'s own changes</label>', '1' === ($values['include_from'] ?? '') ? ' checked' : ''),
                'Reports what changed from one point to a later one. Each is a commit hash, a branch or a tag. From is the starting point, so its own changes are left out unless you include them.',
            ];
        }

        $targets = (new Branches((string) $this->runs->repository($project)))->targets($this->runs->targets);
        $target = $values['target'] ?? ($targets[0] ?? $this->runs->targets[0]);
        $targetField = [] === $targets
            ? \sprintf('<input type="text" name="target" value="%s" aria-label="Target branch" required>', self::e($target))
            : '<select name="target" aria-label="Target branch">' . implode('', array_map(static fn(string $t): string => \sprintf('<option value="%s"%s>%s</option>', self::e($t), $t === $target ? ' selected' : '', self::e($t)), $targets)) . '</select>';

        return [
            $input('Branch', 'branch', 'e.g. ZNB-551') . '<label>compared with ' . $targetField . '</label>',
            'Fetches both branches from origin, then reports what the branch changes since it left the target branch, as for a merge request.',
        ];
    }

    private static function choice(RunKind $kind): string
    {
        return match ($kind) {
            RunKind::Branch => 'Branch',
            RunKind::Commit => 'One commit',
            RunKind::Range => 'From … to …',
        };
    }

    /**
     * @param array<mixed> $fields the query or the form
     */
    private static function kind(array $fields): RunKind
    {
        return RunKind::tryFrom(\is_string($fields['compare'] ?? null) ? $fields['compare'] : '') ?? RunKind::Branch;
    }

    private static function runUrl(string $project, RunKind $kind): string
    {
        return '/run?project=' . rawurlencode($project) . (RunKind::Branch === $kind ? '' : '&compare=' . $kind->value);
    }

    private static function divergedNotice(): string
    {
        return '<p class="notice">The starting point is not part of the history of the end point. The two versions are compared directly, so changes made only in the starting point show up as undone.</p>';
    }

    /**
     * Fetches what the form names, then opens the report of the same commits when one exists (unless
     * regenerate=1), or starts a run and sends the browser to it.
     *
     * @param array<mixed>          $form
     * @param array<string, string> $headers
     */
    private function requestRun(array $form, array $headers): Response
    {
        $field = static fn(string $name): string => \is_string($form[$name] ?? null) ? trim($form[$name]) : '';
        $project = $field('project');
        $kind = self::kind($form);
        $values = [];
        foreach (match ($kind) {
            RunKind::Branch => ['branch', 'target'],
            RunKind::Commit => ['commit'],
            RunKind::Range => ['from', 'to', 'include_from', 'keep_from'],
        } as $name) {
            $values[$name] = $field($name);
        }
        if (RunKind::Range === $kind && '' !== $field('use_from')) {
            $values = ['from' => $field('use_from'), 'include_from' => '', 'keep_from' => ''] + $values;
        }
        if (null !== $this->runs->problem()) {
            return $this->runForm(null);
        }
        if (null === $this->runs->repository($project)) {
            return $this->runForm(null, $kind, 'Choose one of the projects below.', 400, $values);
        }
        if (!self::sameOrigin($headers)) {
            return $this->runForm($project, $kind, 'The form must be sent from this dashboard.', 403, $values);
        }
        if (!hash_equals((string) $this->runs->password, $field('password'))) {
            sleep(1); // slows down guessing
            return $this->runForm($project, $kind, 'Wrong password.', 403, $values);
        }
        $invalid = self::invalidValue($kind, $values);
        if (null !== $invalid) {
            return $this->runForm($project, $kind, $invalid, 400, $values);
        }

        $repository = (string) $this->runs->repository($project);
        try {
            $branches = new Branches($repository);
            $request = self::comparison($branches, $kind, $values);
            $start = $request['start'] ?? null;
            unset($request['start']);
            if (null !== $start && true !== ($request['diverged'] ?? null) && '1' !== ($values['keep_from'] ?? '')) {
                $merged = $branches->mergedStart($start, $request['base'], $request['head']);
                if (null !== $merged) {
                    return $this->mergedStart($project, $values, $start, $merged);
                }
            }
        } catch (QaImpactException $e) {
            return $this->runForm($project, $kind, self::e($e->getMessage()), 400, $values);
        }

        $existing = $this->store->findRange($project, $kind->mode()->value, $request['base'], $request['head']);
        if (null !== $existing && '1' !== ($form['regenerate'] ?? null)) {
            $hidden = '';
            foreach (['project' => $project, 'compare' => $kind->value, ...$values, 'regenerate' => '1'] as $name => $value) {
                $hidden .= \sprintf('<input type="hidden" name="%s" value="%s">', $name, self::e($value));
            }
            $body = '<p><a href="' . self::e(self::runUrl($project, $kind)) . '">← Run a report</a></p><h1>The report already exists</h1>'
                . \sprintf(
                    '<p class="notice">A report for <strong>%s</strong> (%s..%s) already exists: <a href="%s">open it</a> (%s UTC, %s, %d entry point(s)).</p>',
                    self::e($request['label']),
                    self::e(substr($request['base'], 0, 7)),
                    self::e(substr($request['head'], 0, 7)),
                    self::e(self::url($existing)),
                    self::e(self::date($existing->generatedAt)),
                    self::e($existing->status),
                    $existing->entryPoints,
                )
                . '<p>Do you want to re-generate it? The new report is kept next to the old one.</p>'
                . '<form class="run" method="post" action="/run">' . $hidden
                . '<input type="password" name="password" placeholder="Password" aria-label="Password" autocomplete="current-password" required>'
                . '<button type="submit">Re-generate</button></form>';

            return new Response(200, $this->layout('The report already exists', $body));
        }

        $id = $this->store->startRun($project, ['repository' => $repository] + $request);
        if (null === $id) {
            $current = (string) $this->store->currentRun($project);

            return $this->runForm($project, $kind, \sprintf('A report is running for %s already: <a href="/run/%s/%s">follow it</a>, then try again.', self::e($project), self::e(rawurlencode($project)), self::e(rawurlencode($current))), 409, $values);
        }
        try {
            ($this->startRun)($project, $id);
        } catch (\Throwable $e) {
            $this->store->failRun($project, $id, 'The dashboard could not start the run: ' . $e->getMessage());
        }

        return new Response(303, '', headers: ['Location' => '/run/' . rawurlencode($project) . '/' . rawurlencode($id)]);
    }

    /**
     * Asks before running a range whose start came in with a merge (Branches::mergedStart()): start
     * just before the merge, or run it anyway.
     *
     * @param array<string, string>                                                                             $values
     * @param array{merge: string, subject: string, before: string, earlier: int, commits: int, suggested: int} $merged
     */
    private function mergedStart(string $project, array $values, string $start, array $merged): Response
    {
        $hidden = '';
        foreach (['project' => $project, 'compare' => RunKind::Range->value, 'from' => $values['from'], 'to' => $values['to'], 'include_from' => $values['include_from']] as $name => $value) {
            $hidden .= \sprintf('<input type="hidden" name="%s" value="%s">', $name, self::e($value));
        }
        $from = substr($start, 0, 7) === substr($values['from'], 0, 7) ? substr($start, 0, 7) : \sprintf('%s (%s)', $values['from'], substr($start, 0, 7));
        $before = substr($merged['before'], 0, 7);
        $body = '<p><a href="' . self::e(self::runUrl($project, RunKind::Range)) . '">← Run a report</a></p><h1>Check the starting point</h1>'
            . \sprintf(
                '<p class="notice failed"><strong>%s</strong> was made on another branch, and came in with the merge %s (%s). This range therefore also has %d commit(s) that were there before that merge: %d in all.</p>',
                self::e($from),
                self::e(substr($merged['merge'], 0, 7)),
                self::e($merged['subject']),
                $merged['earlier'],
                $merged['commits'],
            )
            . \sprintf('<p>To report only the merged branch and what came after it, start at <strong>%s</strong>, the commit just before the merge: %d commit(s).</p>', self::e($before), $merged['suggested'])
            . '<form class="run" method="post" action="/run">' . $hidden
            . '<input type="password" name="password" placeholder="Password" aria-label="Password" autocomplete="current-password" required>'
            . \sprintf('<button type="submit" name="use_from" value="%s">Start at %s</button>', self::e($merged['before']), self::e($before))
            . '<button type="submit" name="keep_from" value="1">Run it anyway</button></form>';

        return new Response(200, $this->layout('Check the starting point', $body));
    }

    /**
     * What is wrong with the form's values, or null.
     *
     * @param array<string, string> $values
     */
    private static function invalidValue(RunKind $kind, array $values): ?string
    {
        if (RunKind::Commit === $kind) {
            return Branches::isValidCommit($values['commit']) ? null : 'Enter a commit hash: the full hash, or at least its first 7 characters.';
        }
        $names = RunKind::Branch === $kind ? ['branch' => 'branch', 'target' => 'target branch'] : ['from' => 'From', 'to' => 'To'];
        foreach ($names as $name => $label) {
            if (!Branches::isValidName($values[$name])) {
                return RunKind::Branch === $kind
                    ? \sprintf('Enter a %s: letters, digits, ".", "_", "/" and "-".', $label)
                    : \sprintf('Enter a commit hash, a branch or a tag in %s: letters, digits, ".", "_", "/" and "-".', $label);
            }
        }

        return null;
    }

    /**
     * Fetches what the form names, and returns the run to start (ReportStore::startRun()), with the
     * commit a range is counted from ("start").
     *
     * @param array<string, string> $values
     *
     * @return array{kind: RunKind, label: string, head: string, base: string, diverged?: bool, start?: string, branch?: string, target?: string, target_head?: string}
     */
    private static function comparison(Branches $branches, RunKind $kind, array $values): array
    {
        if (RunKind::Commit === $kind) {
            $commits = $branches->fetchCommit($values['commit']);

            return ['kind' => $kind, 'label' => 'commit ' . substr($commits['head'], 0, 7)] + $commits;
        }
        if (RunKind::Range === $kind) {
            $include = '1' === $values['include_from'];
            $short = static fn(string $name): string => 1 === preg_match('/^[0-9a-f]{40,64}$/i', $name) ? substr($name, 0, 7) : $name;

            return ['kind' => $kind, 'label' => $short($values['from']) . ($include ? '^' : '') . '..' . $short($values['to'])]
                + $branches->fetchRange($values['from'], $values['to'], $include);
        }
        $commits = $branches->fetch($values['branch'], $values['target']);

        return [
            'kind' => $kind, 'label' => $values['branch'] . ' → ' . $values['target'],
            'branch' => $values['branch'], 'target' => $values['target'],
            'head' => $commits['head'], 'base' => $commits['base'], 'target_head' => $commits['target'],
        ];
    }

    /** A run: it reloads while it runs, shows why it failed, and sends the browser to the report when done. */
    private function run(string $project, string $id): Response
    {
        $run = $this->store->runStatus($project, $id);
        if (null === $run) {
            return new Response(404, $this->layout('Not found', '<p class="empty">No such run. <a href="/">All reports</a></p>'));
        }
        $report = 'done' === $run['state'] && null !== $run['report'] ? $this->store->find($project, $run['report']) : null;
        if (null !== $report) {
            return new Response(303, '', headers: ['Location' => self::url($report)]);
        }

        $label = $run['label'];
        $body = '<p><a href="/">← All reports</a></p><h1>' . self::e($project . ' · ' . $label) . '</h1>'
            . \sprintf('<p class="muted mono">%s..%s</p>', self::e(substr($run['base'], 0, 7)), self::e(substr($run['head'], 0, 7)))
            . ($run['diverged'] ? self::divergedNotice() : '');
        $head = '';
        if ('running' === $run['state']) {
            $body .= \sprintf('<p class="notice">Running the report since %s UTC. This page reloads every %d seconds and opens the report when it is ready. It usually takes a few minutes.</p>', self::e(substr($run['started_at'], 11, 5)), self::REFRESH_SECONDS);
            $head = \sprintf('<meta http-equiv="refresh" content="%d">', self::REFRESH_SECONDS);
        } else {
            $body .= '<p class="notice failed">The report could not be made: ' . self::e((string) ($run['error'] ?? 'the report is missing from the store.')) . '</p>';
            $log = @file($this->store->runFile($project, $id, 'run.log'), \FILE_IGNORE_NEW_LINES);
            if (\is_array($log) && [] !== $log) {
                $body .= '<details><summary>The end of the log</summary><pre>' . self::e(implode("\n", \array_slice($log, -30))) . '</pre></details>';
            }
            $body .= \sprintf('<p><a href="%s">Try again</a></p>', self::e(self::runUrl($project, $run['kind'])));
        }

        return new Response(200, $this->layout($project . ' · ' . $label, $body, $head));
    }

    /** Runs reports:run detached from the request, logging to the run's folder. */
    private function runReportCommand(string $project, string $id): void
    {
        $command = [\PHP_BINARY, (string) realpath(self::BIN), 'reports:run', '--store=' . $this->store->directory, '--run=' . $project . '/' . $id];
        exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' > ' . escapeshellarg($this->store->runFile($project, $id, 'run.log')) . ' 2>&1 &', result_code: $code);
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
