# The report dashboard

A CI job's report is a job artifact, and artifacts expire. The dashboard keeps every report in one place, so QA can answer "what did that deploy touch?" weeks later. It lists the reports newest first, and finds one by:
- a commit hash: the head, the base or any commit in the range;
- a commit message;
- a merge request title or number (`!42`).

Each report opens with the commits it covers and the full report. It can also be downloaded as JSON, Markdown or one HTML page.

With a password and an AI provider set, a QA team member can also generate test cases for a report. They are saved in the report, to read on its page or download. See [test-cases.md](test-cases.md).

With the same password and the projects' folders, a QA team member can also **run a report**: for a branch before it is merged, such as `ZNB-551` against `main`, for one commit, or from any commit, branch or tag to another. See [Run a report](#3-run-a-report).

There are two parts:
1. **A report store.** A directory that `analyze --store` adds every report to.
2. **`qa-impact dashboard`.** A small website that reads the store. Nothing a browser sends changes a report. There are two exceptions, both optional and both behind a password: the **Generate test cases** button, which adds test cases next to a report, and the **Run a report** page, which adds a report.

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
  ghcr.io/hattabgroup/qa-impact:0.2 qa-impact dashboard --store=/srv/qa-impact --listen=0.0.0.0:5555
```

`--init` lets `docker stop` stop it at once. It also cleans up after the background process that writes test cases.

To turn on **Generate test cases**, add `-e QA_IMPACT_GENERATE_PASSWORD=…` and the provider's variables, such as `-e ANTHROPIC_API_KEY=…`. See [test-cases.md](test-cases.md#turn-it-on).

It runs PHP's built-in web server with 4 workers (`--workers`), which is enough for a team.

<a id="3-run-a-report-for-a-branch"></a>

## 3. Run a report

The home page's **Run a report** button opens a form. Choose the project (a link per project, when there are several) and what to compare:

| Compare | You enter | The report shows |
|---|---|---|
| **Branch** | A branch, such as `ZNB-551`, and the target branch | What the branch changes since it left the target branch, as its merge request would show |
| **One commit** | A commit hash: the full one, or at least its first 7 characters | What the commit changed. For a merge commit, everything the merge brought in |
| **From … to …** | Two points, each a commit hash, a branch or a tag | What changed from the first point to the second |

Some ranges: `a6ca210` to `c1bcf97`, `v1.2.0` to `v1.3.0`, or `v1.3.0` to `main` for everything since the last release.

**The target branch** is `main` by default. The list has the branches of `main, master, dev, develop, staging, stage, uat, preprod, production` that origin has. Set `QA_IMPACT_DASHBOARD_TARGETS=main,dev` to choose others; the first one that exists is the default.

**In a range, From is the starting point,** so its own changes are not in the report, as in Git. Tick **Include the first commit's own changes** to start one commit earlier.
- From must be the older one. Otherwise the form asks you to swap them.
- Choose a From that is on the same branch as To. When it was made on another branch and merged later, the range also has everything that was there before the merge. The page then says how many commits that is, and offers to start just before the merge, or to run it anyway.
- When From is not part of To's history, such as two release branches, the two versions are compared directly. Changes made only in From then show up as undone, and the report's page says so.

**The password** is the same one as for **Generate test cases** (`QA_IMPACT_GENERATE_PASSWORD`).

When the form is sent:
1. The dashboard fetches what you named from origin into the project's folder: the branches, the tag, or, for a commit the folder doesn't have yet, all branches. Only `refs/remotes/origin/` and `refs/qa-impact/tags/` change, never the checked-out files or the folder's own branches and tags.
2. It works out the two commits to compare.
3. **If a report of the same commits exists,** it says so and links it, and asks "Do you want to re-generate it?". For a branch, that is a report run from here or by CI for the merge request. For a commit or a range, it is one run from here or stored with `analyze --base --head --store`. Re-generating keeps the old report too.
4. Otherwise it runs `analyze` in the background (`qa-impact reports:run`), and the run's page reloads every 10 seconds until the report is ready, then opens it. If the run fails, the page shows why and the end of its log.

One report runs at a time per project. The report is filed under the project's name, next to its CI reports. The list and the report's page show what was compared, such as `ZNB-551 → main`, `commit c1bcf97` or `v1.2.0..v1.3.0`. A `^`, as in `c1bcf97^..main`, means that the first commit's own changes are included.

**Old commits and your own packages.** A run reads the `vendor/` installed in the project's folder. When a commit or a range upgrades one of your Composer packages, the report needs both versions, from the package archive or the package's Git clone ([vendor-packages.md](vendor-packages.md#where-the-other-version-comes-from)). Without them the report is partial and says so. That is likelier the further back you go.

**Turn it on** with environment variables:

| Variable | Value |
|---|---|
| `QA_IMPACT_GENERATE_PASSWORD` | The password, shared with **Generate test cases**. |
| `QA_IMPACT_DASHBOARD_REPOS` | The projects, as `name=folder` pairs separated by commas: `hero-zgn=/var/www/hero-zgn,hero-tff=/var/www/hero-tff`. Each folder is a Git work tree with an `origin` remote. For Magento, use the site's folder with `vendor/` installed, as the deploy job does. |
| `QA_IMPACT_DASHBOARD_TARGETS` | Optional: the target branches to offer, the default first. |

The dashboard prints `Run a report: on, for hero-zgn, hero-tff.` when it starts, or why it is off.

**With Docker,** the container needs more than the store:
- the project folders, mounted **writable** at the same paths, because `git fetch` writes to their `.git`;
- the user's `~/.ssh`, read-only and at the same path, with `/etc/passwd` and `/etc/group`: `ssh` then uses that user's own config, keys and known hosts. Without `/etc/passwd` it refuses to run for a user id it cannot name, and without `/etc/group` it refuses a `~/.ssh/config` that its group may write (`664`);
- the same index cache as your CI jobs, so a run starts with a warm index;
- the same settings as your CI jobs, such as `QA_IMPACT_VENDOR_DIFF_PACKAGES`;
- on a server whose projects install your own packages from develop branches, `QA_IMPACT_VENDOR_USE_INSTALLED`, so those packages are indexed at the installed version rather than left out ([vendor-packages.md](vendor-packages.md#use-the-installed-develop-branch-vendoruse_installed)).

Run it as the user that deploys the sites, so it owns their `.git`:

```
docker run -d --init --restart=unless-stopped --name qa-impact-dashboard \
  -u "$(id -u):$(id -g)" -p 5555:5555 \
  --env-file ~/.config/qa-impact/ai.env \
  -e QA_IMPACT_DASHBOARD_REPOS="hero-zgn=/var/www/hero-zgn,hero-tff=/var/www/hero-tff" \
  -e QA_IMPACT_VENDOR_DIFF_PACKAGES='revton/*' -e QA_IMPACT_VENDOR_USE_INSTALLED='revton/*' \
  -v /etc/passwd:/etc/passwd:ro -v /etc/group:/etc/group:ro -v "$HOME/.ssh:$HOME/.ssh:ro" \
  -v /var/www/hero-zgn:/var/www/hero-zgn -v /var/www/hero-tff:/var/www/hero-tff \
  -v "$HOME/.qa-impact/reports:$HOME/.qa-impact/reports" \
  -v "$HOME/.cache/qa-impact:/tmp/.cache/qa-impact" \
  ghcr.io/hattabgroup/qa-impact:0.2 qa-impact dashboard --store="$HOME/.qa-impact/reports" --listen=0.0.0.0:5555
```

Check first, as that user, that `git -C /var/www/hero-zgn fetch origin main` works. `~/.config/qa-impact/ai.env` holds the password (and the AI provider's key, for test cases).

**If the run page says "Could not fetch from origin":**
- Test the same fetch from a container: `docker run --rm -u "$(id -u):$(id -g)" -v /etc/passwd:/etc/passwd:ro -v /etc/group:/etc/group:ro -v "$HOME/.ssh:$HOME/.ssh:ro" ghcr.io/hattabgroup/qa-impact:0.2 git ls-remote <your origin URL> refs/heads/main`.
- `Bad owner or permissions on …/.ssh/config`: mount `/etc/group` as above, or `chmod 600 ~/.ssh/config`.
- It hangs: the container may find your Git server through another DNS than the machine, for example when the machine reaches it over a VPN or an internal DNS. Compare `getent hosts gitlab.example.com` on the machine and in a container, and pin the machine's address with `--add-host gitlab.example.com:10.1.2.3`.

## Security

- **There is no login.** Anyone who can reach the port can read every report. Reports name your files, classes and merge requests, not your source code.
- **Keep it private.** Serve it on an internal network only, or put it behind a reverse proxy that asks for a login, such as nginx with `auth_basic` or your company's single sign-on.
- **The default address is `127.0.0.1`,** so it is not on the network until you say so.
- **Pages run no script.** The Content Security Policy forbids it. Text from Git, such as commit messages and merge request titles, is escaped.
- **Generating test cases is off unless you set a password.** With it on, the button sends the report's details to the AI provider you chose. See [test-cases.md](test-cases.md#security).
- **Running reports is off unless you set the password and the projects.** The form asks for the password every time, and only accepts forms sent from the dashboard's own pages. A branch or tag name may only have letters, digits, `.`, `_`, `/` and `-`, a commit only its hash, and each goes to `git` as an argument, never through a shell. The container can fetch from your Git server and write to the projects' `.git`, so keep the dashboard on an internal network.

## The store

```
/srv/qa-impact/
├── index.sqlite                                    # the reports and their commits, to search
├── reports/<project>/<report id>/
│   ├── qa-impact.json
│   ├── qa-impact.md
│   ├── test-cases.json, .md, .csv                  # once generated (test-cases.md)
│   └── run.json                                    # what was compared, for a report run from the dashboard
└── runs/<project>/<run id>/                        # each "Run a report": status.json, run.log, out/
```

- **The report id** is the report's time and the first 12 characters of the head commit, such as `20261208T091500Z-44b6088ba0da`.
- **The time is the report's `run.generated_at`.** The GitLab template sets it to the analysed commit's date, so a rerun gives the same report. Adding the same report twice keeps one copy.
- **Several CI jobs can add reports while the dashboard reads.** SQLite runs in WAL mode. The CI jobs and the dashboard need write access to the store directory, so run them as the same user.
- **Back up the directory as a whole.**
- **Every report is kept.** No command removes reports yet. Each one takes about the size of its two files.
