#!/usr/bin/env bash
# Guard the private GitHub Free deployment path without relying on paid Environments.
set -euo pipefail
root=$(cd "$(dirname "$0")/../.." && pwd)
workflow="$root/.github/workflows/deploy.yml"
guide="$root/docs/operations/CI_CD.md"

grep -Fq 'confirmation:' "$workflow"
grep -Fq 'CONFIRMATION: ${{ inputs.confirmation }}' "$workflow"
grep -Fq 'expected="${TARGET}:${MODE}"' "$workflow"
grep -Fq '[[ "$armed" == yes ]]' "$workflow"
grep -Fq '[[ "$GITHUB_REF" == refs/heads/main' "$workflow"
grep -Fq 'actions/workflows/ci.yml/runs' "$workflow"
grep -Fq 'git/ref/heads/main' "$workflow"
grep -Fq 'secrets.CRM_STAGING_SSH_KEY' "$workflow"
grep -Fq 'secrets.CRM_STAGING_SSH_KNOWN_HOSTS' "$workflow"
grep -Fq 'vars.CRM_STAGING_SSH_HOST' "$workflow"
grep -Fq 'vars.CRM_STAGING_SSH_USER' "$workflow"
grep -Fq 'vars.CRM_STAGING_SSH_PORT' "$workflow"
if grep -Eq '^[[:space:]]+environment:|/environments/|/approvals' "$workflow"; then
  echo 'Paid GitHub Environment protection must not be required by this private Free workflow.' >&2
  exit 1
fi
grep -Fq 'Repository secrets' "$guide"
grep -Fq 'TARGET:MODE' "$guide"
grep -Fq 'GitHub Free' "$guide"
echo 'OK: private GitHub Free deploy is manually confirmed, explicitly armed, SHA/CI checked, and does not depend on paid Environments.'
