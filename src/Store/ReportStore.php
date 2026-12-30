<?php

declare(strict_types=1);

namespace QaImpact\Store;

use QaImpact\Exception\InvalidInputException;
use QaImpact\Result\AnalysisResult;
use QaImpact\Result\JsonWriter;

/**
 * Every report kept, for the dashboard: `<dir>/reports/<project>/<id>/` holds the report's
 * qa-impact.json and qa-impact.md as analyze wrote them, and `<dir>/index.sqlite` lists the
 * reports and the commits each one covers, to search them.
 *
 * Several processes may use one store (CI jobs adding reports, the dashboard reading): SQLite in
 * WAL mode lets readers work while a report is added, and a writer waits for another one.
 */
final class ReportStore
{
    public const string DATABASE = 'index.sqlite';
    public const int SCHEMA_VERSION = 1;
    public const string PROJECT_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/';
    public const string ID_PATTERN = '/^\d{8}T\d{6}Z-[0-9a-f]{12}(-\d+)?$/';
    public const string TEST_CASES_JSON = 'test-cases.json';
    public const string TEST_CASES_MARKDOWN = 'test-cases.md';
    public const string TEST_CASES_CSV = 'test-cases.csv';
    /** Seconds after which a test case generation that has not finished counts as failed. */
    public const int GENERATION_TIMEOUT = 900;
    private const string TEST_CASES_STATUS = 'test-cases.status.json';
    /** What a report from the dashboard's "Run a report" compared, in the report's folder. */
    public const string RUN_INFO = 'run.json';
    /** Seconds after which a report run from the dashboard that has not finished counts as failed. */
    public const int RUN_TIMEOUT = 3600;
    public const string RUN_ID_PATTERN = '/^\d{8}T\d{6}Z-[0-9a-f]{12}$/';
    private const string RUN_STATUS = 'status.json';
    private const int BUSY_TIMEOUT_MS = 30_000;

    private function __construct(
        public readonly string $directory,
        private readonly \PDO $db,
    ) {}

    /** Opens the store in $directory, creating it if needed (analyze --store, reports:add). */
    public static function create(string $directory): self
    {
        $directory = rtrim($directory, '/');
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new InvalidInputException(\sprintf('Cannot create the report store %s.', $directory));
        }
        $store = new self($directory, self::connect($directory . '/' . self::DATABASE));
        $store->db->exec('PRAGMA journal_mode = WAL');
        $store->db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT NOT NULL);
            CREATE TABLE IF NOT EXISTS reports (
                project TEXT NOT NULL, id TEXT NOT NULL, environment TEXT, mode TEXT NOT NULL,
                base TEXT NOT NULL, head TEXT NOT NULL, status TEXT NOT NULL, generated_at TEXT NOT NULL,
                entry_points INTEGER NOT NULL, scenarios INTEGER NOT NULL, uncovered INTEGER NOT NULL,
                has_test_cases INTEGER NOT NULL DEFAULT 0, result_sha256 TEXT NOT NULL,
                PRIMARY KEY (project, id)
            );
            CREATE INDEX IF NOT EXISTS reports_by_date ON reports (generated_at);
            CREATE TABLE IF NOT EXISTS commits (
                project TEXT NOT NULL, report_id TEXT NOT NULL, sha TEXT NOT NULL,
                subject TEXT NOT NULL, merge_request TEXT, title TEXT
            );
            CREATE INDEX IF NOT EXISTS commits_by_report ON commits (project, report_id);
            CREATE INDEX IF NOT EXISTS commits_by_sha ON commits (sha);
            SQL);
        $store->db->exec(\sprintf("INSERT OR IGNORE INTO meta (key, value) VALUES ('schema_version', '%d')", self::SCHEMA_VERSION));
        $store->checkVersion();

        return $store;
    }

    /** Opens an existing store (the dashboard, reports:list). */
    public static function open(string $directory): self
    {
        $directory = rtrim($directory, '/');
        if (!is_file($directory . '/' . self::DATABASE)) {
            throw new InvalidInputException(\sprintf('%s is not a report store: it has no %s. analyze --store=%s creates it with the first report.', $directory, self::DATABASE, $directory));
        }
        $store = new self($directory, self::connect($directory . '/' . self::DATABASE));
        $store->checkVersion();

        return $store;
    }

    /** A project name from a directory name: the characters a project name allows. */
    public static function projectName(string $name): string
    {
        $name = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', basename($name)), '-.');

        return '' === $name ? 'project' : substr($name, 0, 100);
    }

    /**
     * Adds a report. Adding the same report again (same project, time, head and content) changes
     * nothing and returns the stored one.
     *
     * @param list<array{sha: string, subject: string}> $commits the commits the report covers (CommitLog::read())
     */
    public function add(string $project, string $json, string $markdown, array $commits = []): StoredReport
    {
        if (1 !== preg_match(self::PROJECT_PATTERN, $project)) {
            throw new InvalidInputException(\sprintf('Invalid project name "%s": use letters, digits, ".", "_" and "-" (at most 100).', $project));
        }
        $document = self::document($json);
        [$base, $head, $mode] = CommitLog::range($document);
        $run = \is_array($document['run'] ?? null) ? $document['run'] : [];
        $generatedAt = \is_string($run['generated_at'] ?? null) ? $run['generated_at'] : '';
        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $generatedAt) || 1 !== preg_match('/^[0-9a-f]{40,64}$/', $head) || '' === $base) {
            throw new InvalidInputException('The result document has no head commit, base commit or run.generated_at.');
        }
        $sha256 = hash('sha256', $json);
        // 2026-12-08T09:15:00Z and head 44b6088ba0da… give 20261208T091500Z-44b6088ba0da; a different
        // report with the same time and head (SOURCE_DATE_EPOCH) gets -2, -3, …
        $id = $firstId = str_replace(['-', ':'], '', $generatedAt) . '-' . substr($head, 0, 12);
        for ($n = 2; null !== ($existing = $this->find($project, $id)); ++$n) {
            if ($existing->resultSha256 === $sha256) {
                return $existing;
            }
            $id = $firstId . '-' . $n;
        }

        $deployment = \is_array($document['deployment'] ?? null) ? $document['deployment'] : null;
        $report = new StoredReport(
            project: $project,
            id: $id,
            environment: \is_string($deployment['environment'] ?? null) ? $deployment['environment'] : null,
            mode: $mode,
            base: $base,
            head: $head,
            status: \is_string($document['status'] ?? null) ? $document['status'] : 'complete',
            generatedAt: $generatedAt,
            entryPoints: \count(array_unique(array_map(static fn(array $e): string => \is_string($e['id'] ?? null) ? $e['id'] : '', self::rows($document['entry_points'] ?? [])))),
            scenarios: \count(self::rows($document['scenarios'] ?? [])),
            uncovered: \is_array($document['uncovered_entry_points'] ?? null) ? \count($document['uncovered_entry_points']) : 0,
            hasTestCases: false,
            resultSha256: $sha256,
        );

        $folder = $this->folder($report);
        $this->writeFolder($folder, [JsonWriter::JSON_FILE => $json, JsonWriter::MARKDOWN_FILE => $markdown]);
        try {
            $this->db->beginTransaction();
            $this->db->prepare(<<<'SQL'
                INSERT INTO reports (project, id, environment, mode, base, head, status, generated_at, entry_points, scenarios, uncovered, result_sha256)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                SQL)->execute([$project, $id, $report->environment, $mode, $base, $head, $report->status, $generatedAt, $report->entryPoints, $report->scenarios, $report->uncovered, $sha256]);
            $insert = $this->db->prepare('INSERT INTO commits (project, report_id, sha, subject, merge_request, title) VALUES (?, ?, ?, ?, ?, ?)');
            foreach (self::mergeCommits($commits, $deployment) as $commit) {
                $insert->execute([$project, $id, $commit['sha'], $commit['subject'], $commit['merge_request'], $commit['title']]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            self::removeFolder($folder);
            throw $e;
        }

        return $report;
    }

    /** A report with the commits it covers, or null. */
    public function find(string $project, string $id): ?StoredReport
    {
        if (1 !== preg_match(self::PROJECT_PATTERN, $project) || 1 !== preg_match(self::ID_PATTERN, $id)) {
            return null;
        }
        $statement = $this->db->prepare('SELECT * FROM reports WHERE project = ? AND id = ?');
        $statement->execute([$project, $id]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        if (!\is_array($row)) {
            return null;
        }
        $statement = $this->db->prepare('SELECT sha, subject, merge_request, title FROM commits WHERE project = ? AND report_id = ? ORDER BY rowid');
        $statement->execute([$project, $id]);
        $commits = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $commit) {
            \assert(\is_array($commit));
            $commits[] = [
                'sha' => (string) $commit['sha'],
                'subject' => (string) $commit['subject'],
                'merge_request' => null === $commit['merge_request'] ? null : (string) $commit['merge_request'],
                'title' => null === $commit['title'] ? null : (string) $commit['title'],
            ];
        }

        return self::report($row, $commits);
    }

    /** The newest report of a project that compares exactly $base with $head in $mode, or null. */
    public function findRange(string $project, string $mode, string $base, string $head): ?StoredReport
    {
        $statement = $this->db->prepare('SELECT id FROM reports WHERE project = ? AND mode = ? AND base = ? AND head = ? ORDER BY generated_at DESC, id DESC LIMIT 1');
        $statement->execute([$project, $mode, $base, $head]);
        $id = $statement->fetchColumn();

        return \is_string($id) ? $this->find($project, $id) : null;
    }

    /**
     * What a report run from the dashboard compared, or null for other reports.
     *
     * @return array{kind: RunKind, label: string, diverged: bool}|null
     */
    public function runInfo(StoredReport $report): ?array
    {
        $info = json_decode((string) @file_get_contents($this->file($report, self::RUN_INFO)), true);

        return \is_array($info) && (\is_string($info['label'] ?? null) || \is_string($info['branch'] ?? null)) ? self::comparison($info) : null;
    }

    /**
     * What a run compares, from its status.json or a report's run.json. Older files name only the
     * branches.
     *
     * @param array<mixed> $data
     *
     * @return array{kind: RunKind, label: string, diverged: bool}
     */
    private static function comparison(array $data): array
    {
        $string = static fn(string $key): string => \is_string($data[$key] ?? null) ? $data[$key] : '';

        return [
            'kind' => RunKind::tryFrom($string('kind')) ?? RunKind::Branch,
            'label' => '' !== $string('label') ? $string('label') : $string('branch') . ' → ' . $string('target'),
            'diverged' => true === ($data['diverged'] ?? null),
        ];
    }

    /**
     * Claims a report run for a project: one runs at a time per project, so two people, or two
     * clicks, start one. Returns the run's id, or null when one runs already.
     *
     * A branch run names its branch, target and target_head. The other kinds have a label instead;
     * "diverged" says that the base of a range is not an ancestor of its head.
     *
     * @param array{repository: string, head: string, base: string, kind?: RunKind, label?: string, diverged?: bool, branch?: string, target?: string, target_head?: string} $request
     */
    public function startRun(string $project, array $request, ?int $now = null): ?string
    {
        if (1 !== preg_match(self::PROJECT_PATTERN, $project)) {
            throw new InvalidInputException(\sprintf('Invalid project name "%s".', $project));
        }
        $folder = $this->directory . '/runs/' . $project;
        if (!is_dir($folder) && !@mkdir($folder, 0o775, true) && !is_dir($folder)) {
            throw new InvalidInputException(\sprintf('Cannot write to the report store %s.', $this->directory));
        }
        $lock = @fopen($folder . '/.lock', 'c');
        if (false === $lock) {
            throw new InvalidInputException(\sprintf('Cannot write to the report store %s.', $this->directory));
        }
        try {
            flock($lock, \LOCK_EX);
            if (null !== $this->currentRun($project, $now)) {
                return null;
            }
            $startedAt = gmdate('Y-m-d\TH:i:s\Z', $now ?? time());
            $id = str_replace(['-', ':'], '', $startedAt) . '-' . substr($request['head'], 0, 12);
            if (!is_dir($folder . '/' . $id) && !@mkdir($folder . '/' . $id, 0o775) && !is_dir($folder . '/' . $id)) {
                throw new InvalidInputException(\sprintf('Cannot write to the report store %s.', $this->directory));
            }
            $this->writeFile($this->runFile($project, $id, self::RUN_STATUS), self::json(['state' => 'running', 'started_at' => $startedAt, 'finished_at' => null, 'report' => null, 'error' => null] + $request));

            return $id;
        } finally {
            flock($lock, \LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * A report run: its request, and its state. A run that has gone on for longer than RUN_TIMEOUT
     * counts as failed: its process ended or hangs.
     *
     * @return array{state: 'running'|'done'|'failed', started_at: string, finished_at: ?string, report: ?string, error: ?string, kind: RunKind, label: string, diverged: bool, repository: string, branch: string, target: string, head: string, base: string, target_head: string}|null
     */
    public function runStatus(string $project, string $id, ?int $now = null): ?array
    {
        if (1 !== preg_match(self::PROJECT_PATTERN, $project) || 1 !== preg_match(self::RUN_ID_PATTERN, $id)) {
            return null;
        }
        $status = json_decode((string) @file_get_contents($this->runFile($project, $id, self::RUN_STATUS)), true);
        if (!\is_array($status) || !\in_array($status['state'] ?? null, ['running', 'done', 'failed'], true) || !\is_string($status['started_at'] ?? null)) {
            return null;
        }
        $string = static fn(string $key): string => \is_string($status[$key] ?? null) ? $status[$key] : '';
        $optional = static fn(string $key): ?string => \is_string($status[$key] ?? null) ? $status[$key] : null;
        $state = $status['state'];
        $error = $optional('error');
        if ('running' === $state && ($now ?? time()) - (int) strtotime($status['started_at']) > self::RUN_TIMEOUT) {
            $state = 'failed';
            $error = \sprintf('The run stopped without finishing: it ran for more than %d minutes, or its process ended.', intdiv(self::RUN_TIMEOUT, 60));
        }

        return [
            'state' => $state, 'started_at' => $status['started_at'], 'finished_at' => $optional('finished_at'), 'report' => $optional('report'), 'error' => $error,
            ...self::comparison($status),
            'repository' => $string('repository'), 'branch' => $string('branch'), 'target' => $string('target'),
            'head' => $string('head'), 'base' => $string('base'), 'target_head' => $string('target_head'),
        ];
    }

    /** Ends a run with the report it stored, and records what it compared in the report's folder. A run that took longer than RUN_TIMEOUT still ends as done. */
    public function finishRun(string $project, string $id, StoredReport $report, ?int $now = null): void
    {
        $status = $this->runStatus($project, $id, $now) ?? throw new InvalidInputException(\sprintf('No run %s/%s in %s.', $project, $id, $this->directory));
        $this->writeFile($this->file($report, self::RUN_INFO), self::json([
            'kind' => $status['kind'], 'label' => $status['label'], 'diverged' => $status['diverged'],
            'branch' => $status['branch'], 'target' => $status['target'], 'run' => $id,
        ]));
        $this->writeFile($this->runFile($project, $id, self::RUN_STATUS), self::json(['state' => 'done', 'finished_at' => gmdate('Y-m-d\TH:i:s\Z', $now ?? time()), 'report' => $report->id, 'error' => null] + $status));
    }

    /** Records why a run failed, for the dashboard to show. */
    public function failRun(string $project, string $id, string $error, ?int $now = null): void
    {
        $status = $this->runStatus($project, $id, $now) ?? throw new InvalidInputException(\sprintf('No run %s/%s in %s.', $project, $id, $this->directory));
        $this->writeFile($this->runFile($project, $id, self::RUN_STATUS), self::json(['state' => 'failed', 'finished_at' => gmdate('Y-m-d\TH:i:s\Z', $now ?? time()), 'error' => $error] + $status));
    }

    /** A file in a run's folder: its log (run.log) and the report it wrote (out/). */
    public function runFile(string $project, string $id, string $name): string
    {
        return $this->directory . '/runs/' . $project . '/' . $id . '/' . $name;
    }

    /** The id of the project's run that is going on, or null. */
    public function currentRun(string $project, ?int $now = null): ?string
    {
        if (1 !== preg_match(self::PROJECT_PATTERN, $project)) {
            return null;
        }
        foreach (glob($this->directory . '/runs/' . $project . '/*/' . self::RUN_STATUS) ?: [] as $file) {
            $id = basename(\dirname($file));
            if ('running' === ($this->runStatus($project, $id, $now)['state'] ?? null)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data): string
    {
        return json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * Reports matching the query, newest first, and how many match in all.
     *
     * @return array{reports: list<StoredReport>, total: int}
     */
    public function search(ReportQuery $query): array
    {
        $where = [];
        $params = [];
        $bind = static function (string $value) use (&$params): string {
            $name = ':p' . \count($params);
            $params[$name] = $value;

            return $name;
        };
        foreach ($query->words() as $word) {
            $like = $bind('%' . addcslashes($word, '%_\\') . '%');
            $text = static fn(string $column): string => \sprintf("%s LIKE %s ESCAPE '\\'", $column, $like);
            $inCommits = [$text('c.subject'), $text('c.title'), $text('c.merge_request')];
            $inReport = [$text('r.project'), $text('r.environment'), $text('r.id')];
            if (1 === preg_match('/^[0-9a-f]{4,64}$/i', $word)) {
                $prefix = $bind(strtolower($word) . '%');
                $inCommits[] = 'c.sha LIKE ' . $prefix;
                $inReport[] = 'r.head LIKE ' . $prefix;
                $inReport[] = 'r.base LIKE ' . $prefix;
            }
            $where[] = '(' . implode(' OR ', $inReport) . ' OR EXISTS (SELECT 1 FROM commits c WHERE c.project = r.project AND c.report_id = r.id AND (' . implode(' OR ', $inCommits) . ')))';
        }
        foreach (['project' => $query->project, 'environment' => $query->environment, 'status' => $query->status] as $column => $value) {
            if (null !== $value && '' !== $value) {
                $where[] = \sprintf('r.%s = %s', $column, $bind($value));
            }
        }
        $sql = ' FROM reports r' . ([] === $where ? '' : ' WHERE ' . implode(' AND ', $where));

        $count = $this->db->prepare('SELECT COUNT(*)' . $sql);
        $count->execute($params);
        $statement = $this->db->prepare(\sprintf(
            'SELECT r.*%s ORDER BY r.generated_at DESC, r.id DESC LIMIT %d OFFSET %d',
            $sql,
            max(1, min(ReportQuery::MAX_LIMIT, $query->limit)),
            max(0, $query->offset),
        ));
        $statement->execute($params);
        $reports = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            \assert(\is_array($row));
            $reports[] = self::report($row);
        }

        return ['reports' => $reports, 'total' => (int) $count->fetchColumn()];
    }

    /**
     * The values to filter by.
     *
     * @return array{projects: list<string>, environments: list<string>}
     */
    public function facets(): array
    {
        $column = fn(string $sql): array => array_values(array_map(strval(...), $this->query($sql)->fetchAll(\PDO::FETCH_COLUMN)));

        return [
            'projects' => $column('SELECT DISTINCT project FROM reports ORDER BY project'),
            'environments' => $column('SELECT DISTINCT environment FROM reports WHERE environment IS NOT NULL ORDER BY environment'),
        ];
    }

    /** A file in the report's folder. */
    public function file(StoredReport $report, string $name): string
    {
        return $this->folder($report) . '/' . $name;
    }

    /**
     * The test case generation that runs or last failed for the report, or null. A generation that
     * has run for longer than GENERATION_TIMEOUT counts as failed: its process ended or hangs.
     *
     * @return array{state: 'generating'|'failed', started_at: string, error: ?string}|null
     */
    public function testCaseStatus(StoredReport $report, ?int $now = null): ?array
    {
        $status = json_decode((string) @file_get_contents($this->file($report, self::TEST_CASES_STATUS)), true);
        if (!\is_array($status) || !\in_array($status['state'] ?? null, ['generating', 'failed'], true) || !\is_string($status['started_at'] ?? null)) {
            return null;
        }
        $state = $status['state'];
        $error = \is_string($status['error'] ?? null) ? $status['error'] : null;
        if ('generating' === $state && ($now ?? time()) - (int) strtotime($status['started_at']) > self::GENERATION_TIMEOUT) {
            $state = 'failed';
            $error = \sprintf('The generation stopped without finishing: it ran for more than %d minutes, or its process ended.', intdiv(self::GENERATION_TIMEOUT, 60));
        }

        return ['state' => $state, 'started_at' => $status['started_at'], 'error' => $error];
    }

    /**
     * Claims the report for one test case generation. False when one already runs: two clicks, or
     * two people, start one generation.
     */
    public function startTestCases(StoredReport $report, ?int $now = null): bool
    {
        $lock = @fopen($this->file($report, '.test-cases.lock'), 'c');
        if (false === $lock) {
            throw new InvalidInputException(\sprintf('Cannot write to the report store %s.', $this->directory));
        }
        try {
            flock($lock, \LOCK_EX);
            if ('generating' === ($this->testCaseStatus($report, $now)['state'] ?? null)) {
                return false;
            }
            $this->writeFile($this->file($report, self::TEST_CASES_STATUS), self::statusJson('generating', gmdate('Y-m-d\TH:i:s\Z', $now ?? time()), null));

            return true;
        } finally {
            flock($lock, \LOCK_UN);
            fclose($lock);
        }
    }

    /** Records why the generation failed, for the dashboard to show. */
    public function failTestCases(StoredReport $report, string $error): void
    {
        $this->writeFile($this->file($report, self::TEST_CASES_STATUS), self::statusJson('failed', $this->testCaseStatus($report)['started_at'] ?? gmdate('Y-m-d\TH:i:s\Z'), $error));
    }

    /** Saves the report's test cases, replacing earlier ones, and ends the generation. */
    public function saveTestCases(StoredReport $report, string $json, string $markdown, string $csv): void
    {
        foreach ([self::TEST_CASES_JSON => $json, self::TEST_CASES_MARKDOWN => $markdown, self::TEST_CASES_CSV => $csv] as $name => $content) {
            $this->writeFile($this->file($report, $name), $content);
        }
        $this->db->prepare('UPDATE reports SET has_test_cases = 1 WHERE project = ? AND id = ?')->execute([$report->project, $report->id]);
        @unlink($this->file($report, self::TEST_CASES_STATUS));
    }

    private static function statusJson(string $state, string $startedAt, ?string $error): string
    {
        return json_encode(['state' => $state, 'started_at' => $startedAt, 'error' => $error], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR) . "\n";
    }

    /** Writes a temporary file renamed into place, so a reader never sees half of it. */
    private function writeFile(string $path, string $content): void
    {
        $temporary = \dirname($path) . '/.tmp-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (false === @file_put_contents($temporary, $content) || !@rename($temporary, $path)) {
            @unlink($temporary);
            throw new InvalidInputException(\sprintf('Cannot write %s.', $path));
        }
    }

    private function folder(StoredReport $report): string
    {
        return $this->directory . '/reports/' . $report->project . '/' . $report->id;
    }

    /**
     * Writes the files into a temporary folder renamed into place, so a reader never sees half a report.
     *
     * @param array<string, string> $files
     */
    private function writeFolder(string $folder, array $files): void
    {
        $parent = \dirname($folder);
        $temporary = $parent . '/.tmp-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if ((!is_dir($parent) && !@mkdir($parent, 0o775, true) && !is_dir($parent)) || !@mkdir($temporary, 0o775)) {
            throw new InvalidInputException(\sprintf('Cannot write to the report store %s.', $this->directory));
        }
        foreach ($files as $name => $content) {
            if (false === @file_put_contents($temporary . '/' . $name, $content)) {
                self::removeFolder($temporary);
                throw new InvalidInputException(\sprintf('Cannot write %s in the report store.', $name));
            }
        }
        if (is_dir($folder)) {
            // Left by an earlier attempt whose database write failed: the database decides what exists.
            self::removeFolder($folder);
        }
        if (!@rename($temporary, $folder)) {
            self::removeFolder($temporary);
            throw new InvalidInputException(\sprintf('Cannot write %s.', $folder));
        }
    }

    private static function removeFolder(string $folder): void
    {
        foreach (glob($folder . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($folder);
    }

    /**
     * The commits from Git, with the merge request each one came in (deployment mode). A commit
     * only the deployment lists (no Git history at hand) is kept without a subject.
     *
     * @param list<array{sha: string, subject: string}> $commits
     * @param array<mixed>|null                         $deployment
     *
     * @return list<array{sha: string, subject: string, merge_request: ?string, title: ?string}>
     */
    private static function mergeCommits(array $commits, ?array $deployment): array
    {
        $delivered = [];
        foreach (self::rows($deployment['deliveries'] ?? []) as $delivery) {
            $mergeRequest = \is_string($delivery['merge_request'] ?? null) ? $delivery['merge_request'] : null;
            $title = \is_string($delivery['title'] ?? null) ? $delivery['title'] : null;
            foreach (\is_array($delivery['commits'] ?? null) ? $delivery['commits'] : [] as $sha) {
                if (\is_string($sha)) {
                    $delivered[$sha] = ['merge_request' => $mergeRequest, 'title' => $title];
                }
            }
        }
        $merged = [];
        foreach ($commits as $commit) {
            $merged[$commit['sha']] = $commit + ($delivered[$commit['sha']] ?? ['merge_request' => null, 'title' => null]);
        }
        foreach ($delivered as $sha => $delivery) {
            $merged[$sha] ??= ['sha' => $sha, 'subject' => ''] + $delivery;
        }

        return array_values($merged);
    }

    /**
     * @return array<mixed>
     */
    private static function document(string $json): array
    {
        try {
            $document = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidInputException('The result document is not valid JSON: ' . $e->getMessage(), $e);
        }
        $major = explode('.', AnalysisResult::SCHEMA_VERSION)[0];
        $version = \is_array($document) ? ($document['schema_version'] ?? null) : null;
        if (!\is_array($document) || !\is_string($version) || explode('.', $version)[0] !== $major) {
            throw new InvalidInputException(\sprintf('Not a QA Impact result of schema version %s.x.', $major));
        }

        return $document;
    }

    /**
     * @return list<array<mixed>>
     */
    private static function rows(mixed $value): array
    {
        return \is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    /**
     * @param array<mixed>                                                                     $row
     * @param list<array{sha: string, subject: string, merge_request: ?string, title: ?string}> $commits
     */
    private static function report(array $row, array $commits = []): StoredReport
    {
        $string = static fn(string $key): string => \is_scalar($row[$key] ?? null) ? (string) $row[$key] : '';

        return new StoredReport(
            project: $string('project'),
            id: $string('id'),
            environment: null === $row['environment'] ? null : $string('environment'),
            mode: $string('mode'),
            base: $string('base'),
            head: $string('head'),
            status: $string('status'),
            generatedAt: $string('generated_at'),
            entryPoints: (int) $string('entry_points'),
            scenarios: (int) $string('scenarios'),
            uncovered: (int) $string('uncovered'),
            hasTestCases: '1' === $string('has_test_cases'),
            resultSha256: $string('result_sha256'),
            commits: $commits,
        );
    }

    private static function connect(string $file): \PDO
    {
        $db = new \PDO('sqlite:' . $file, options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout = ' . self::BUSY_TIMEOUT_MS);

        return $db;
    }

    private function query(string $sql): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute();

        return $statement;
    }

    private function checkVersion(): void
    {
        $version = $this->query("SELECT value FROM meta WHERE key = 'schema_version'")->fetchColumn();
        if (!is_numeric($version) || (int) $version > self::SCHEMA_VERSION) {
            throw new InvalidInputException(\sprintf('The report store %s was written by a newer QA Impact (store version %s); upgrade QA Impact.', $this->directory, \is_scalar($version) ? (string) $version : '?'));
        }
    }
}
