#!/usr/bin/env bash
# Runs `qa-impact analyze` for the GitHub Action (action.yml at the repository root; see docs/ci-github.md).
#
# Modes (QA_IMPACT_ACTION_MODE; empty: pr on pull_request events, push otherwise):
#   pr        what the pull request changes: --mr --target=origin/<base branch> --head=<the PR's head commit>.
#             The checkout needs the base branch and the history: actions/checkout with fetch-depth: 0.
#   push      the pushed range: --base=<the commit before the push> --head=<the pushed commit>.
#   deployed  the last deployed commit (QA_IMPACT_STATE_FILE, which action.yml keeps with actions/cache;
#             on the first run, the commit before the push) against the deployed one, split by pull request.
#
# The tool runs as `qa-impact` when it is on the PATH, otherwise as `docker run $QA_IMPACT_ACTION_IMAGE`.
# Every QA_IMPACT_* variable reaches it, so any configuration key can be set in the workflow's env.
# Writes exit-code, status and report-dir to $GITHUB_OUTPUT, and exits with the tool's exit code:
# 0 complete · 3 partial (the report is written) · 2 bad input · 4 Git history missing · 5 index lock timeout · 1 bug.
set -uo pipefail

fail() { # fail <message>: bad input, exit code 2
  echo "::error title=QA Impact::$1"
  echo "exit-code=2" >> "${GITHUB_OUTPUT:-/dev/null}"
  echo "status=failed" >> "${GITHUB_OUTPUT:-/dev/null}"
  exit 2
}
zero='0000000000000000000000000000000000000000'

repo=$(pwd)
out="$repo/${QA_IMPACT_ACTION_OUT:-qa-impact-out}"
image=${QA_IMPACT_ACTION_IMAGE:-ghcr.io/hattabgroup/qa-impact:0.2}
mode=${QA_IMPACT_ACTION_MODE:-}
if [ -z "$mode" ]; then
  case "${GITHUB_EVENT_NAME:-}" in
    pull_request|pull_request_target) mode=pr ;;
    *) mode=push ;;
  esac
fi
: "${QA_IMPACT_CACHE_DIR:=${RUNNER_TEMP:-/tmp}/qa-impact-cache}"
export QA_IMPACT_CACHE_DIR
if [ -n "${QA_IMPACT_ACTION_CATALOGS:-}" ]; then
  export QA_IMPACT_SCENARIOS_CATALOGS="$QA_IMPACT_ACTION_CATALOGS"
fi
mkdir -p "$QA_IMPACT_CACHE_DIR" "$out"

head=${GITHUB_SHA:-HEAD}
case "$mode" in
  pr)
    [ -n "${GITHUB_BASE_REF:-}" ] || fail "mode pr runs on pull_request events: GITHUB_BASE_REF is not set. Use mode push or deployed for other events."
    head=${QA_IMPACT_ACTION_PR_HEAD:-$head}
    target="origin/$GITHUB_BASE_REF"
    git rev-parse --verify --quiet "$target^{commit}" >/dev/null \
      || fail "$target is not in the checkout. Check out with actions/checkout and fetch-depth: 0."
    args=(--mr --target="$target" --head="$head")
    ;;
  push|deployed)
    base=${QA_IMPACT_ACTION_BASE:-${QA_IMPACT_ACTION_BEFORE:-}}
    if [ -z "$base" ] || [ "$base" = "$zero" ]; then
      # A new branch has no "before": compare with the pushed commit's parent.
      base=$(git rev-parse --verify --quiet "$head^" || true)
    fi
    [ -n "$base" ] || fail "No base commit to compare $head with: set the base input."
    if [ "$mode" = push ]; then
      args=(--base="$base" --head="$head")
    else
      state=${QA_IMPACT_ACTION_STATE_FILE:-${RUNNER_TEMP:-/tmp}/qa-impact-state/${QA_IMPACT_ACTION_ENVIRONMENT:-dev}}
      mkdir -p "$(dirname "$state")"
      args=(--deployed --environment="${QA_IMPACT_ACTION_ENVIRONMENT:-dev}" --state-file="$state" --base="$base" --head="$head")
    fi
    ;;
  *)
    fail "mode must be pr, push or deployed, not \"$mode\"."
    ;;
esac

# Same commit, same report: the report's date is the analysed commit's date.
SOURCE_DATE_EPOCH=$(git log -1 --format=%ct "$head" 2>/dev/null || date +%s)
export SOURCE_DATE_EPOCH

qa_impact() {
  if command -v qa-impact >/dev/null 2>&1; then
    qa-impact "$@"
    return
  fi
  # The image, with every path the run uses mounted at the same place.
  local mounts=(-v "$repo:$repo" -v "$QA_IMPACT_CACHE_DIR:$QA_IMPACT_CACHE_DIR")
  if [ -n "${state:-}" ]; then mounts+=(-v "$(dirname "$state"):$(dirname "$state")"); fi
  local envs=(-e HOME=/tmp -e SOURCE_DATE_EPOCH)
  while IFS='=' read -r name _; do
    case "$name" in QA_IMPACT_ACTION_*) ;; QA_IMPACT_*) envs+=(-e "$name") ;; esac
  done < <(env)
  docker run --rm -u "$(id -u):$(id -g)" "${envs[@]}" "${mounts[@]}" -w "$repo" "$image" qa-impact "$@"
}

echo "Reproduce locally: qa-impact analyze --repo=. ${args[*]} --out=${QA_IMPACT_ACTION_OUT:-qa-impact-out}"
status=0
qa_impact analyze --repo="$repo" "${args[@]}" --out="$out" || status=$?

case "$status" in
  0) result=complete ;;
  3) result=partial ;;
  *) result=failed ;;
esac
{
  echo "exit-code=$status"
  echo "status=$result"
  echo "report-dir=$out"
} >> "${GITHUB_OUTPUT:-/dev/null}"
exit "$status"
