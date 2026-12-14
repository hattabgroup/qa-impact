#!/usr/bin/env bash
# Runs `qa-impact analyze` for the GitHub Action (action.yml at the repository root; see docs/ci-github.md).
#
# Modes (QA_IMPACT_ACTION_MODE; empty: pr on pull_request events, push otherwise):
#   pr        what the pull request changes: --mr --target=origin/<base branch> --head=<the PR's head commit>.
#             A checkout without the base branch fetches it; fetch-depth: 0 saves the extra fetches.
#             QA_IMPACT_ACTION_BASE (input base) replaces the target.
#   push      the pushed range: --base=<the commit before the push> --head=<the pushed commit>.
#   deployed  the last deployed commit (QA_IMPACT_STATE_FILE, which action.yml keeps with actions/cache;
#             on the first run, the commit before the push) against the deployed one, split by pull request.
#
# QA_IMPACT_ACTION_HEAD (input head) replaces the analysed commit in every mode.
# The tool runs as `qa-impact` when it is on the PATH, otherwise as `docker run $QA_IMPACT_ACTION_IMAGE`.
# Every QA_IMPACT_* variable reaches it, so any configuration key can be set in the workflow's env.
# Exit codes: 3 (partial: the report is written) is a warning and the step passes; 4 (Git history
# missing) fetches all of it and runs again, once; 5 (another process was writing the index) runs again
# after QA_IMPACT_ACTION_RETRY_DELAY seconds (default 10), up to twice. Otherwise the step exits with
# the tool's code: 2 bad input, 1 bug. With QA_IMPACT_ACTION_SAVE_INDEX=true (the default branch, whose
# index action.yml saves in the Actions cache), old snapshots are deleted first: index:gc --keep=10.
# Writes exit-code (the tool's), status (complete, partial, failed) and report-dir to $GITHUB_OUTPUT.
# With a report, its short form (report:render --format=summary) goes to $GITHUB_STEP_SUMMARY, and in mode
# pr with QA_IMPACT_ACTION_COMMENT=true, the pull request comment (--format=comment, its marker keyed on
# QA_IMPACT_ACTION_COMMENT_KEY) to QA_IMPACT_ACTION_COMMENT_FILE, which comment.sh posts.
set -uo pipefail

fail() { # fail <message>: bad input, exit code 2
  echo "::error title=QA Impact::$1"
  if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then printf '## QA Impact failed\n\n%s\n' "$1" >> "$GITHUB_STEP_SUMMARY"; fi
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

head=${QA_IMPACT_ACTION_HEAD:-${GITHUB_SHA:-HEAD}}
case "$mode" in
  pr)
    head=${QA_IMPACT_ACTION_HEAD:-${QA_IMPACT_ACTION_PR_HEAD:-$head}}
    if [ -n "${QA_IMPACT_ACTION_BASE:-}" ]; then
      target=$QA_IMPACT_ACTION_BASE
    else
      [ -n "${GITHUB_BASE_REF:-}" ] || fail "mode pr runs on pull_request events: GITHUB_BASE_REF is not set. Set the base input, or use mode push or deployed for other events."
      target="origin/$GITHUB_BASE_REF"
    fi
    if [ -z "${QA_IMPACT_ACTION_BASE:-}" ] && ! git rev-parse --verify --quiet "$target^{commit}" >/dev/null; then
      echo "Fetching $target, which the checkout doesn't have (actions/checkout with fetch-depth: 0 includes it)."
      git fetch --quiet --no-tags origin "+refs/heads/$GITHUB_BASE_REF:refs/remotes/$target" \
        || fail "Could not fetch $target. Check out with actions/checkout and fetch-depth: 0."
    fi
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

# One run; exit code 4 (history missing) fetches all of it and runs again, once.
analyze() {
  local status=0
  # Same commit, same report: the report's date is the analysed commit's date.
  SOURCE_DATE_EPOCH=$(git log -1 --format=%ct "$head" 2>/dev/null || date +%s)
  export SOURCE_DATE_EPOCH
  qa_impact analyze --repo="$repo" "${args[@]}" --out="$out" || status=$?
  if [ "$status" -eq 4 ]; then
    echo "Git history is missing; fetching all of it and running again."
    if [ "$(git rev-parse --is-shallow-repository)" = true ]; then
      git fetch --quiet --unshallow origin || true
    else
      git fetch --quiet origin || true
    fi
    SOURCE_DATE_EPOCH=$(git log -1 --format=%ct "$head" 2>/dev/null || date +%s)
    status=0
    qa_impact analyze --repo="$repo" "${args[@]}" --out="$out" || status=$?
  fi
  return "$status"
}

echo "Reproduce locally: qa-impact analyze --repo=. ${args[*]} --out=${QA_IMPACT_ACTION_OUT:-qa-impact-out}"
status=0
analyze || status=$?
# Exit code 5: another process was writing the index.
for attempt in 1 2; do
  [ "$status" -eq 5 ] || break
  echo "Another process was writing the index; running again in ${QA_IMPACT_ACTION_RETRY_DELAY:-10}s (retry $attempt of 2)."
  sleep "${QA_IMPACT_ACTION_RETRY_DELAY:-10}"
  status=0
  analyze || status=$?
done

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

case "$status" in
  0|3)
    if [ "$status" -eq 3 ]; then
      echo "::warning title=QA Impact::The result is partial: some changes could not be followed to the end. The report is written and lists why (partial reasons in ${QA_IMPACT_ACTION_OUT:-qa-impact-out}/qa-impact.md)."
    fi
    if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
      qa_impact report:render "$out/qa-impact.json" --format=summary >> "$GITHUB_STEP_SUMMARY" \
        || echo "::warning title=QA Impact::The job summary could not be written; the report is in ${QA_IMPACT_ACTION_OUT:-qa-impact-out}."
    fi
    if [ "${QA_IMPACT_ACTION_COMMENT:-false}" = true ] && [ "$mode" = pr ]; then
      # The marker's key: letters, digits and ._/:- only (report:render --marker).
      key=$(printf '%s' "${QA_IMPACT_ACTION_COMMENT_KEY:-.}" | tr -c 'A-Za-z0-9._/:-' '_')
      comment=${QA_IMPACT_ACTION_COMMENT_FILE:-${RUNNER_TEMP:-/tmp}/qa-impact-comment.md}
      qa_impact report:render "$out/qa-impact.json" --format=comment --marker="${key:0:100}" > "$comment" \
        || { rm -f "$comment"; echo "::warning title=QA Impact::The pull request comment could not be rendered."; }
    fi
    if [ "${QA_IMPACT_ACTION_SAVE_INDEX:-false}" = true ]; then
      qa_impact index:gc --repo="$repo" --keep=10 || echo "::warning title=QA Impact::index:gc failed; the index is saved as it is."
    fi
    exit 0
    ;;
  2) message="Bad input (exit code 2): see the message above." ;;
  4) message="Git history is missing (exit code 4), even after fetching all of it." ;;
  5) message="Another process kept the index locked (exit code 5) after 2 retries." ;;
  *) message="QA Impact failed with exit code $status. This is a bug: please report it." ;;
esac
echo "::error title=QA Impact::$message"
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
  printf '## QA Impact failed\n\n%s The step log has the details.\n' "$message" >> "$GITHUB_STEP_SUMMARY"
fi
exit "$status"
