# Security policy

## Reporting a vulnerability

**Please do not open a public issue.** Report it privately through GitHub:

**[Report a vulnerability](https://github.com/hattabgroup/qa-impact/security/advisories/new)** (the Security tab → "Report a vulnerability").

Include the affected version (`qa-impact --version`), the steps to reproduce, and what an attacker could achieve. Use a synthetic repository to show the problem, never proprietary code.

What happens next:
- We acknowledge the report within 5 working days.
- We confirm or reject it, and agree on a disclosure date with you.
- We fix it, publish a release, and credit you in the advisory, unless you'd rather not be named.

## Supported versions

QA Impact is in early development (0.x). Only the latest release gets security fixes.

## What counts as a vulnerability

QA Impact reads repositories that may come from untrusted contributors, for example merge requests in CI. It must only read them and never execute their code. For example:
- running code from the analysed repository (PHP, Git hooks, Composer scripts);
- reading or writing files outside the analysed repository, the report directory, the cache directory or the state file;
- XML external entities or entity expansion in the XML files it parses;
- running unintended commands through repository content (branch names, file paths, commit messages, configuration values);
- the GitLab CI template ([ci/gitlab/qa-impact.gitlab-ci.yml](ci/gitlab/qa-impact.gitlab-ci.yml)) or the Docker image exposing secrets or the host.

A wrong or incomplete report is not a security issue. Please file it as an [inaccurate finding](https://github.com/hattabgroup/qa-impact/issues/new?template=inaccurate-finding.yml).
