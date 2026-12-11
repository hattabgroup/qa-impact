# The report dashboard

A CI job's report is a job artifact, and artifacts expire. The dashboard keeps every report in one place, so QA can answer "what did that deploy touch?" weeks later. It lists the reports newest first, and finds one by:
- a commit hash: the head, the base or any commit in the range;
- a commit message;
- a merge request title or number (`!42`).

Each report opens with the commits it covers and the full report. It can also be downloaded as JSON, Markdown or one HTML page.

With a password and an AI provider set, a QA team member can also generate test cases for a report. They are saved in the report, to read on its page or download. See [test-cases.md](test-cases.md).

There are two parts:
1. **A report store.** A directory that `analyze --store` adds every report to.
2. **`qa-impact dashboard`.** A small website that reads the store. Nothing a browser sends changes a report. The one exception is the optional **Generate test cases** button, which needs a password and adds test cases next to a report.

## 1. Keep the reports in a store

**From the command line:**

```
qa-impact analyze --repo=. --base=v1.2.0 --head=v1.3.0 --out=qa-impact-out --store=/srv/qa-impact --project=shop
```

- `--store` is created if missing.
- `--project` is the name the report is filed under. It defaults to the repository's directory name. Use letters, digits, `.`, `_` and `-`.
- The report goes into the store exactly as `analyze` wrote it, with the commit messages of its range, read from Git.
- If the store can't be written, `analyze` prints a warning. The report itself is still written, and the exit code doesn't change.

**From the GitLab CI template** ([docs/ci.md](ci.md)): set `QA_IMPACT_STORE` to a directory on the runner's machine. Every merge request job and deployed job then adds its report, filed under `CI_PROJECT_PATH_SLUG`. This needs a shell runner, or a Docker runner with that directory mounted as a volume, so the store outlives the job.

**Reports you already have,** such as downloaded artifacts:

```
qa-impact reports:add artifacts/*/qa-impact.json --store=/srv/qa-impact --project=shop --repo=/path/to/shop
```

With `--repo`, the commit messages are stored too. Without it, a report is found only by commit hash and merge request title.

**Search from the terminal:**

```
qa-impact reports:list --store=/srv/qa-impact --search="cart totals" --environment=dev
qa-impact reports:list --store=/srv/qa-impact --search=44b6088 --format=json
```

## 2. Start the dashboard

```
qa-impact dashboard --store=/srv/qa-impact                         # http://127.0.0.1:5555/, this machine only
qa-impact dashboard --store=/srv/qa-impact --listen=0.0.0.0:5555   # the whole network
```

**With Docker,** as the same user that writes the store:

```
docker run -d --init --restart=unless-stopped --name qa-impact-dashboard \
  -u "$(id -u):$(id -g)" -p 5555:5555 -v /srv/qa-impact:/srv/qa-impact \
  ghcr.io/hattabgroup/qa-impact:0.1 qa-impact dashboard --store=/srv/qa-impact --listen=0.0.0.0:5555
```

`--init` lets `docker stop` stop it at once. It also cleans up after the background process that writes test cases.

To turn on **Generate test cases**, add `-e QA_IMPACT_GENERATE_PASSWORD=…` and the provider's variables, such as `-e ANTHROPIC_API_KEY=…`. See [test-cases.md](test-cases.md#turn-it-on).

It runs PHP's built-in web server with 4 workers (`--workers`), which is enough for a team.

## Security

- **There is no login.** Anyone who can reach the port can read every report. Reports name your files, classes and merge requests, not your source code.
- **Keep it private.** Serve it on an internal network only, or put it behind a reverse proxy that asks for a login, such as nginx with `auth_basic` or your company's single sign-on.
- **The default address is `127.0.0.1`,** so it is not on the network until you say so.
- **Pages run no script.** The Content Security Policy forbids it. Text from Git, such as commit messages and merge request titles, is escaped.
- **Generating test cases is off unless you set a password.** With it on, the button sends the report's details to the AI provider you chose. See [test-cases.md](test-cases.md#security).

## The store

```
/srv/qa-impact/
├── index.sqlite                                    # the reports and their commits, to search
└── reports/<project>/<report id>/
    ├── qa-impact.json
    ├── qa-impact.md
    └── test-cases.json, .md, .csv                  # once generated (test-cases.md)
```

- **The report id** is the report's time and the first 12 characters of the head commit, such as `20261208T091500Z-44b6088ba0da`.
- **The time is the report's `run.generated_at`.** The GitLab template sets it to the analysed commit's date, so a rerun gives the same report. Adding the same report twice keeps one copy.
- **Several CI jobs can add reports while the dashboard reads.** SQLite runs in WAL mode. The CI jobs and the dashboard need write access to the store directory, so run them as the same user.
- **Back up the directory as a whole.**
- **Every report is kept.** No command removes reports yet. Each one takes about the size of its two files.
