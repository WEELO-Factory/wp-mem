#!/usr/bin/env bash
set -euo pipefail

scan_error() {
    echo "Gitleaks scan error: $1" >&2
    exit 2
}

# New refs, missing force-push bases and manual runs scan all reachable history.
range=HEAD
if [[ "${BASE_SHA:-}" =~ ^[0-9a-f]{40}$ ]] && git cat-file -e "$BASE_SHA^{commit}" 2>/dev/null; then
    range="$BASE_SHA..HEAD"
fi

# Gitleaks 8.30.1 can return a clean report after git log fails. Record the
# actual patch producer's exit status, even if it failed after writing data.
bin=$(mktemp -d "$RUNNER_TEMP/scan.XXXXXXXX")
SCAN_GIT=$(command -v git) || scan_error "Git is unavailable."
export SCAN_GIT
export SCAN_STATUS="$bin/history-status"
cat > "$bin/git" <<'GIT'
#!/bin/sh
if [ "$1" = -C ] && [ "$3" = log ] && [ "$4" = -p ]; then
    status=0
    "$SCAN_GIT" "$@" || status=$?
    printf '%s\n' "$status" >> "$SCAN_STATUS"
    exit "$status"
fi
exec "$SCAN_GIT" "$@"
GIT
chmod 700 "$bin/git"

# Force text patches even for paths whose attributes suppress or convert diffs.
# Exit 10 identifies findings. Only print validated metadata after both Git
# and the JSON parser have succeeded, even if a partial report looked valid.
status=0
summary=$(
    PATH="$bin:$PATH" "$RUNNER_TEMP/gitleaks" git \
        --log-opts="--full-history --diff-merges=first-parent --text --no-textconv --no-ext-diff $range" \
        --redact=100 --no-banner --no-color --log-level=error --exit-code=10 \
        --ignore-gitleaks-allow --gitleaks-ignore-path="$RUNNER_TEMP" \
        --report-format=json --report-path=- . 2>/dev/null |
    jq -acs '
        if length != 1 or (.[0] | type) != "array" then error("invalid report") else .[0][] end
        | if (.Commit | test("^[0-9a-f]{40}$")) and
             (.File | type == "string" and length > 0) and
             (.StartLine | type == "number" and . > 0 and . == floor) and
             (.RuleID | type == "string" and length > 0)
          then {commit: .Commit[:12], file: .File, line: .StartLine, rule: .RuleID}
          else error("invalid finding") end
    ' 2>/dev/null
) || status=$?

if [[ ! -f "$SCAN_STATUS" || "$(<"$SCAN_STATUS")" != 0 ]]; then
    scan_error "Git history read did not complete successfully."
fi
if [[ $status == 10 && -n "$summary" ]]; then
    printf '%s\n' "$summary"
    exit 1
fi
if [[ $status != 0 || -n "$summary" ]]; then
    scan_error "Scanner failed or returned an invalid report."
fi
