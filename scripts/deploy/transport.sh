#!/usr/bin/env bash
set -euo pipefail
umask 077
mode=${1:?mode required}
sha=${2:?commit required}
target=${3:?target required}
[[ "$target" =~ ^(production|staging)$ ]]
[[ "$mode" =~ ^(dry-run|prepare-migration|release|initialize-staging)$ && "$sha" =~ ^[0-9a-f]{40}$ ]]
[[ "$mode" != initialize-staging || "$target" == staging ]]
[[ "$(git rev-parse HEAD)" == "$sha" ]]
[[ "${CRM_SSH_HOST:-}" =~ ^[a-zA-Z0-9][a-zA-Z0-9.-]*$ && "${CRM_SSH_USER:-}" =~ ^[a-zA-Z0-9_][a-zA-Z0-9_-]*$ ]]
port=${CRM_SSH_PORT:-22}
[[ "$port" =~ ^[0-9]{1,5}$ ]] && (( 10#$port >= 1 && 10#$port <= 65535 ))
tmp=$(mktemp -d)
remote=''
cleanup() {
    if [[ -n "$remote" ]]; then "${ssh_cmd[@]}" "rm -f -- '$remote/bundle.tar.gz'; rmdir -- '$remote'" >/dev/null 2>&1 || true; fi
    rm -rf -- "$tmp"
}
trap cleanup EXIT
printf '%s\n' "${CRM_SSH_KEY:?SSH key missing}" > "$tmp/key"
printf '%s\n' "${CRM_SSH_KNOWN_HOSTS:?Pinned SSH host key missing}" > "$tmp/known_hosts"
unset CRM_SSH_KEY CRM_SSH_KNOWN_HOSTS
ssh_cmd=(ssh -T -F /dev/null -p "$port" -i "$tmp/key" -o BatchMode=yes -o IdentitiesOnly=yes
    -o StrictHostKeyChecking=yes -o GlobalKnownHostsFile=/dev/null -o "UserKnownHostsFile=$tmp/known_hosts"
    -o ConnectTimeout=15 -o ServerAliveInterval=15 -o ServerAliveCountMax=3 "$CRM_SSH_USER@$CRM_SSH_HOST")
paths=(app public resources spark composer.json composer.lock scripts/deploy/{preflight,staging-grants}.php)
# A release must contain regular tracked source only.
git ls-tree -r "$sha" -- "${paths[@]}" | awk '$1 != "100644" && $1 != "100755" { invalid=1 } END { exit invalid }'
git archive --format=tar "$sha" -- "${paths[@]}" | gzip -n > "$tmp/bundle.tar.gz"
git show "$sha:scripts/deploy/release.sh" > "$tmp/release.sh"
read -r digest _ < <(sha256sum "$tmp/bundle.tar.gz")
upload=$("${ssh_cmd[@]}" 'umask 077; mktemp -d "$HOME/.crm-upload.XXXXXXXX"')
[[ "$upload" =~ ^/[a-zA-Z0-9_./-]+/\.crm-upload\.[a-zA-Z0-9]+$ ]]
remote=$upload
"${ssh_cmd[@]}" "cat > '$remote/bundle.tar.gz'" < "$tmp/bundle.tar.gz"
set +e
"${ssh_cmd[@]}" "bash -s -- '$mode' '$sha' '$digest' '$remote/bundle.tar.gz' '$target'" \
    < "$tmp/release.sh" 2>&1 | tee "$tmp/result"
rc=${PIPESTATUS[*]}
set -e
if [[ -n "${GITHUB_STEP_SUMMARY:-}" ]]; then
    {
        printf '### Sprinthost deployment\n\n- Target: `%s`\n- Mode: `%s`\n- Commit: `%s`\n\n' "$target" "$mode" "$sha"
        printf '\x60\x60\x60text\n'
        cat "$tmp/result"
        printf '\x60\x60\x60\n'
    } >> "$GITHUB_STEP_SUMMARY"
fi
[[ "$rc" == '0 0' ]]
