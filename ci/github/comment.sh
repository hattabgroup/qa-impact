#!/usr/bin/env bash
# Posts the pull request comment for the GitHub Action (action.yml, input comment: true; see docs/ci-github.md).
#
# analyze.sh rendered it to QA_IMPACT_ACTION_COMMENT_FILE (report:render --format=comment). Its first
# line is the marker, <!-- qa-impact:KEY result:HASH -->. The pull request's comment with the same KEY
# is updated in place, and left alone when HASH (the result) is unchanged; without one, a comment is
# created. So a rerun never adds a second comment.
# Pull requests from forks are skipped: their token can't write to the base repository.
# It calls the API with gh (on GitHub's runners) and GH_TOKEN; the job needs pull-requests: write.
# A failure is a warning: the report is still in the job summary and the artifact.
set -uo pipefail

skip() { echo "No pull request comment: $1"; exit 0; }
warn() { echo "::warning title=QA Impact::$1"; exit 0; }

pr=${QA_IMPACT_ACTION_PR_NUMBER:-}
[ -n "$pr" ] || skip "this run is not for a pull request."
if [ -n "${QA_IMPACT_ACTION_PR_HEAD_REPO:-}" ] && [ "$QA_IMPACT_ACTION_PR_HEAD_REPO" != "${GITHUB_REPOSITORY:-}" ]; then
  skip "the pull request comes from a fork ($QA_IMPACT_ACTION_PR_HEAD_REPO), whose token can't write comments."
fi
file=${QA_IMPACT_ACTION_COMMENT_FILE:-${RUNNER_TEMP:-/tmp}/qa-impact-comment.md}
[ -s "$file" ] || warn "The pull request comment was not rendered (it is, in mode pr); see the QA Impact step."
marker=$(head -n 1 "$file")
case "$marker" in
  "<!-- qa-impact:"*" result:"*" -->") ;;
  *) warn "$file does not start with a QA Impact marker." ;;
esac
key=${marker%% result:*}

# GitHub Enterprise Server: gh reads the host and that token from these.
host=${GITHUB_SERVER_URL:-https://github.com}
host=${host#https://}
if [ "$host" != github.com ]; then
  export GH_HOST="$host" GH_ENTERPRISE_TOKEN="${GH_TOKEN:-}"
fi

# The body: the rendered comment and a link to the run, which has the full report.
body="${RUNNER_TEMP:-/tmp}/qa-impact-comment-body.md"
run_url="${GITHUB_SERVER_URL:-https://github.com}/${GITHUB_REPOSITORY:-}/actions/runs/${GITHUB_RUN_ID:-}"
{
  cat "$file"
  echo
  if [ -n "${QA_IMPACT_ACTION_ARTIFACT:-}" ]; then
    echo "Full report: the \`$QA_IMPACT_ACTION_ARTIFACT\` artifact of [this workflow run]($run_url)."
  else
    echo "Full report: [this workflow run]($run_url)."
  fi
} > "$body"

# Each comment's id and first line; the first one carrying our key is ours.
comments=$(gh api --paginate "repos/$GITHUB_REPOSITORY/issues/$pr/comments" --jq '.[] | "\(.id) \(.body | split("\n")[0])"') \
  || warn "Could not read the comments of pull request #$pr. The job needs permissions: pull-requests: write."
id=''
previous=''
while read -r cid first; do
  case "$first" in
    "$key result:"*) id=$cid; previous=$first; break ;;
  esac
done <<< "$comments"

if [ -z "$id" ]; then
  gh api -X POST "repos/$GITHUB_REPOSITORY/issues/$pr/comments" -F body=@"$body" > /dev/null \
    || warn "Could not comment on pull request #$pr. The job needs permissions: pull-requests: write."
  echo "Commented on pull request #$pr."
elif [ "$previous" = "$marker" ]; then
  echo "The pull request comment is up to date: the result is the same."
else
  gh api -X PATCH "repos/$GITHUB_REPOSITORY/issues/comments/$id" -F body=@"$body" > /dev/null \
    || warn "Could not update comment $id on pull request #$pr. The job needs permissions: pull-requests: write."
  echo "Updated the pull request comment ($id)."
fi
