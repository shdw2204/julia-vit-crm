#!/usr/bin/env bash
# Execute the workflow's actual run blocks against a local GitHub API fixture.
set -euo pipefail
root=$(cd "$(dirname "$0")/../.." && pwd)
workflow="$root/.github/workflows/deploy.yml"
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
awk '
    /^      - name: Require main,/ {step="verify"}
    /^      - name: Confirm independent target approval/ {step="approval"}
    /^      - / && !/^      - name: (Require main,|Confirm independent target approval)/ {step=""}
    /^        run: \|/ && step {body=step; next}
    /^          / && body && step == body {sub(/^          /,""); print > (dir "/" body); next}
    {body=""}
' dir="$work" "$workflow"
[[ -s "$work/verify" && -s "$work/approval" ]]
cat > "$work/gh" <<'STUB'
#!/usr/bin/env bash
case "$*" in
    *'/actions/workflows/ci.yml/runs'*) printf '{"workflow_runs":[{"head_sha":"%s","conclusion":"success"}]}\n' "$COMMIT" ;;
    *'/environments/staging'*) printf '%s\n' "$REVIEWERS" ;;
    *'/actions/runs/'*'/approvals'*) printf '%s\n' "$APPROVALS" ;;
    *'/git/ref/heads/main'*) printf '{"object":{"sha":"%s"}}\n' "${MAIN_SHA:-$COMMIT}" ;;
    *) exit 20 ;;
esac
STUB
chmod 700 "$work/gh"
export PATH="$work:$PATH"
export GITHUB_REPOSITORY=fixture/crm GITHUB_REF=refs/heads/main GITHUB_RUN_ATTEMPT=1 GITHUB_RUN_ID=1 GITHUB_ACTOR=dispatcher
export COMMIT=0123456789abcdef0123456789abcdef01234567
export GITHUB_SHA="$COMMIT" TARGET=staging MODE=initialize-staging STAGING_ARMED=yes PRODUCTION_ARMED=no
export REVIEWERS='{"protection_rules":[{"type":"required_reviewers","prevent_self_review":true,"reviewers":[{}]}]}'
export APPROVALS='[{"state":"approved","environments":[{"name":"staging"}],"user":{"login":"reviewer"}}]'
pass() { bash "$work/$1" >"$work/log" 2>&1 || { cat "$work/log"; exit 1; }; }
reject() {
    if bash "$work/$1" >"$work/log" 2>&1; then
        echo 'A deployment guard unexpectedly succeeded.' >&2
        exit 1
    fi
}
pass verify
pass approval
MODE=release TARGET=production reject verify
TARGET=production PRODUCTION_ARMED=yes reject verify
STAGING_ARMED=no reject verify
GITHUB_REF=refs/heads/feature reject verify
REVIEWERS='{"protection_rules":[]}' reject verify
APPROVALS="${APPROVALS/staging/production}" reject approval
APPROVALS="${APPROVALS/reviewer/Dispatcher}" reject approval
GITHUB_RUN_ATTEMPT=2 reject approval
MAIN_SHA=1111111111111111111111111111111111111111 reject approval
grep -Fq 'if: inputs.target == '\''staging'\''' "$workflow"
grep -Fq 'transport.sh "$MODE" "$COMMIT" staging' "$workflow"
grep -Fq 'secrets.CRM_STAGING_SSH_KEY' "$workflow"
echo 'OK: independent staging dispatch and approval, production disabled for staging, no cross-target approval.'
