#!/usr/bin/env bash
set -euo pipefail
umask 077

fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
mode=${1:-}
sha=${2:-}
digest=${3:-}
bundle=${4:-}
target=${5:-}
[[ "$target" =~ ^(production|staging)$ ]] || fail 'Unknown deployment target.'
[[ "$mode" =~ ^(dry-run|prepare-migration|release)$ && "$sha" =~ ^[0-9a-f]{40}$ && "$digest" =~ ^[0-9a-f]{64}$ ]] || fail 'Invalid operation or SHA.'
home=$(realpath -e "$HOME")
[[ "$home" =~ ^/[a-zA-Z0-9_./-]+$ && "$bundle" == "$home"/.crm-upload.*/bundle.tar.gz
    && -f "$bundle" && "$(realpath -e "$bundle")" == "$bundle" ]] || fail 'Invalid upload location.'
private_file() { [[ -f "$1" && ! -L "$1" && -O "$1" && "$(stat -c '%a' "$1")" =~ ^(400|600)$ ]]; }
if [[ "$target" == staging ]]; then
    for production_path in "$home/domains/crm.julia-vit-repetitor.ru" "$home/.crm-deploy/production" "$home/.config/julia-vit-crm/deploy.production.conf"; do
        [[ ! -e "$production_path" && ! -L "$production_path" ]] || fail 'Staging requires a hosting account without production files.'
    done
fi
config="$home/.config/julia-vit-crm/deploy.$target.conf"
private_file "$config" || fail 'Missing private deploy.conf (mode 600 or 400).'
# Trusted account-owned configuration. It contains paths, not passwords.
source "$config" >/dev/null 2>&1 || fail 'Could not load deploy.conf.'
[[ "${CRM_TARGET:-}" == "$target" ]] || fail 'Configuration target does not match the request.'
case "$target" in
    production)
        domain=crm.julia-vit-repetitor.ru
        database=kozer1234_julia_crm
        ;;
    staging)
        domain=kozer1234.xsph.ru
        database=kozer1234_julia_crm_test
        ;;
    *) fail 'Set CRM_TARGET to production or staging.' ;;
esac
live="$home/domains/$domain/crm_app/julia_vit_crm"
origin="https://$domain"
printf 'Commit: %s\nMode: %s\nURL: %s\n' "$sha" "$mode" "$origin"
[[ "${CRM_LAYOUT_VERIFIED:-}" == yes ]] || fail 'Confirm the symlink and web/PHP layout on staging first.'
for tool in realpath stat flock sha256sum tar gzip mysql mysqldump curl cmp; do
    command -v "$tool" >/dev/null || fail "Missing tool: $tool."
done

base="$home/.crm-deploy/$CRM_TARGET"
releases="$base/releases"
shared="$base/shared"
backups="$home/crm_backups/julia-vit-$CRM_TARGET"
safe_dir() { [[ -d "$1" && -O "$1" && "$(realpath -e "$1")" == "$1" ]]; }
for dir in "$base" "$releases" "$shared" "$backups" "$shared/writable"; do
    safe_dir "$dir" || fail 'Missing or unsafe release, shared, or backup directory.'
done
[[ "$(stat -c '%a' "$base")" == 700 && "$(stat -c '%a' "$backups")" == 700 ]] || fail 'Deployment root and backup directory must be mode 700.'
# Restrict the remote release workflow to the expected target, even if a key points to staging.
if [[ "$mode" == release || "$mode" == prepare-migration ]]; then
    [[ "${CRM_WRITES_ENABLED:-}" == yes ]] || fail 'Write operations are disabled on this account.'
fi
[[ -L "$live" && "$(realpath -e "$(dirname "$live")")" == "$(dirname "$live")" ]] || fail 'Live path is not a verified symlink.'
previous=$(realpath -e "$live")
[[ "$(dirname "$previous")" == "$releases" ]] || fail 'Live symlink points outside its release directory.'
private_file "$shared/.env" || fail 'The shared .env must be private.'
[[ "$(realpath -e "$previous/.env")" == "$shared/.env" && "$(realpath -e "$previous/writable")" == "$shared/writable" ]] || fail 'Active version does not use this target’s shared data.'
cnf="$shared/backup.cnf"
php_bin=${CRM_PHP:-/usr/bin/php84}
composer=${CRM_COMPOSER_PHAR:-}
private_file "$cnf" || fail 'Missing private backup.cnf.'
[[ -x "$php_bin" && "$composer" == "$home/"* && -r "$composer" ]] || fail 'PHP or Composer is unavailable.'
"$php_bin" -r 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 4 ? 0 : 1);' 2>/dev/null || fail 'PHP 8.4 is required.'

exec 9>"$base/deploy.lock"
flock -n 9 || fail 'Another deployment holds the server lock.'
[[ "$(realpath -e "$live")" == "$previous" ]] || fail 'Active release changed before lock acquisition.'
[[ "$(sha256sum < "$bundle")" == "$digest  -" ]] || fail 'Bundle checksum mismatch.'
candidate=''
backup_tmp=''
backup_id=''
switch_attempted=0
link_tmp=''
keep=0
stage=$(mktemp -d "$base/.work.XXXXXXXX")
switch_to() {
    # The temporary symlink lives on the same filesystem as the live link.
    link_tmp="$(dirname "$live")/.crm-switch.${stage##*.}"
    ln -s -- "$1" "$link_tmp" && mv -Tf -- "$link_tmp" "$live"
}
finish() {
    local rc=$?
    trap - EXIT
    set +e
    if (( switch_attempted && ! keep )); then
        rm -f -- "$link_tmp"
        if [[ "$(realpath -e "$live")" == "$candidate" ]]; then
            if switch_to "$previous"; then
                printf 'Rollback: previous code restored. Database recovery requires a separate decision.\n' >&2
            else
                printf 'Rollback failed. Restore the previous release symlink using backup %s.\n' "$backup_id" >&2
                keep=1
            fi
        fi
    fi
    if [[ -n "$link_tmp" ]]; then rm -f -- "$link_tmp"; fi
    if [[ -n "$candidate" && "$keep" == 0 ]]; then rm -rf -- "$candidate"; fi
    if [[ -n "$backup_tmp" ]]; then rm -rf -- "$backup_tmp"; fi
    rm -rf -- "$stage"
    exit "$rc"
}
trap finish EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

candidate=$(mktemp -d "$releases/${sha}.XXXXXXXX")
backup_mysql() { mysql --defaults-file="$cnf" "$@"; }
run_private() {
    local label=$1
    shift
    "$@" > "$stage/command.log" 2>&1 || fail "$label failed. Inspect locally on the host without exposing credentials."
    printf 'OK: %s\n' "$label"
}
php_from() {
    local dir=$1
    shift
    (cd "$dir" && "$php_bin" "$@")
}

tar -xzf "$bundle" -C "$candidate" --no-same-owner --no-same-permissions || fail 'Bundle could not be extracted.'
[[ -d "$candidate/app" && -f "$candidate/public/index.php" && -f "$candidate/composer.lock" && -f "$candidate/spark" ]] || fail 'Bundle is incomplete.'
[[ ! -e "$candidate/vendor" && ! -e "$candidate/.env" && ! -e "$candidate/writable" ]] || fail 'Bundle includes local state.'
ln -s -- "$shared/.env" "$candidate/.env"
ln -s -- "$shared/writable" "$candidate/writable"

lock_before=$(sha256sum < "$candidate/composer.lock")
run_private 'Composer production dependencies' php_from "$candidate" "$composer" install \
    --no-dev --no-interaction --no-progress --prefer-dist --no-plugins --no-scripts
[[ "$(sha256sum < "$candidate/composer.lock")" == "$lock_before" ]] || fail 'Composer changed the lock file.'
run_private 'Composer platform requirements' php_from "$candidate" "$composer" check-platform-reqs --no-dev
run_private 'PHP lint' bash -o pipefail -c 'find "$1/app" "$1/public" "$1/scripts" -name "*.php" -print0 | xargs -0 -r -n1 "$2" -l && "$2" -l "$1/spark"' _ "$candidate" "$php_bin"
run_private 'Read-only database and schema checks' php_from "$candidate" scripts/deploy/preflight.php "$database" "$target"
cp "$stage/command.log" "$stage/schema"
run_private 'CodeIgniter console and autoload' php_from "$candidate" spark list
run_private 'MySQLi UTC session' php_from "$candidate" spark crm:db-session-check
uuid=$(sed -n 's/^server_uuid=//p' "$stage/schema")
[[ "$uuid" =~ ^[0-9a-f-]{36}$ ]] || fail 'Missing database identity.'
mysql_identity=$(backup_mysql --batch --skip-column-names --database="$database" \
    -e 'SELECT CONCAT(DATABASE(), ":", @@server_uuid)' 2>/dev/null) || fail 'Backup account cannot read the expected database.'
[[ "$mysql_identity" == "$database:$uuid" ]] || fail 'Backup server does not match the application database.'
if [[ "$target" == staging ]]; then
    if ! backup_mysql --batch --raw --skip-column-names --database="$database" \
        -e 'SHOW GRANTS FOR CURRENT_USER' 2>"$stage/backup-grants.log" |
        "$php_bin" "$candidate/scripts/deploy/staging-grants.php" "$database"; then
        fail 'Backup account privileges are not isolated to the staging database.'
    fi
    echo 'OK: staging application and backup database grants are isolated'
fi
non_transactional=$(backup_mysql --batch --skip-column-names --database="$database" \
    -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE' AND COALESCE(engine,'') <> 'InnoDB'" 2>/dev/null) ||
    fail 'Backup account cannot inspect table engines.'
[[ "$non_transactional" == 0 ]] || fail 'All CRM tables must use InnoDB for a consistent dump.'
run_private 'Migration status' php_from "$candidate" spark migrate:status
grep -E '^(schema=(ready|pending)|pending=[0-9-]+)$' "$stage/schema" || fail 'Schema status unavailable.'
if [[ "$mode" == dry-run ]]; then
    echo 'Dry run complete. Live symlink and database were left untouched.'
    exit 0
fi
if [[ "$mode" == prepare-migration ]]; then
    grep -qx 'schema=pending' "$stage/schema" || fail 'No pending migration to prepare.'
else
    grep -qx 'schema=ready' "$stage/schema" || fail 'Pending migrations. Use separately approved migration preflight first.'
    printf '%s\n' "$sha" > "$candidate/public/_crm_release.txt"
    # The owner must have validated these permissions and symlink traversal from the HTTP and PHP handlers.
    find "$candidate" -type d -exec chmod 755 {} +
    find "$candidate" -type f -exec chmod a+r {} +
fi

backup_tmp=$(mktemp -d "$backups/.pending.XXXXXXXX")
backup_id="$(date -u +%Y%m%dT%H%M%SZ)-${sha:0:12}-${backup_tmp##*.}"
run_private 'Back up current code' tar -czf "$backup_tmp/code.tar.gz" --exclude='./.env' \
    --exclude='./writable' -C "$previous" .
run_private 'Validate code archive' tar -tzf "$backup_tmp/code.tar.gz"
grep -qx './spark' "$stage/command.log" || fail 'Code archive is incomplete.'
if ! mysqldump --defaults-file="$cnf" --single-transaction --no-tablespaces --routines --triggers --events \
    --set-gtid-purged=OFF "$database" 2>"$stage/dump.log" | gzip -n > "$backup_tmp/database.sql.gz"; then
    fail 'MySQL dump failed. Check grants, client compatibility and storage space.'
fi
# gzip is read completely. A nonempty gzip file alone does not prove a usable dump.
gzip -t "$backup_tmp/database.sql.gz" &&
    gzip -dc "$backup_tmp/database.sql.gz" | awk '/^CREATE TABLE / { table=1 } /^-- Dump completed on / { footer=1 } END { exit !(table && footer) }' ||
    fail 'MySQL dump is empty or incomplete.'
printf 'commit=%s\nprevious=%s\ndatabase=%s\n' "$sha" "$previous" "$database" > "$backup_tmp/manifest"
if [[ "$mode" == prepare-migration ]]; then
    printf 'prepared_release=%s\n' "$candidate" >> "$backup_tmp/manifest"
fi
(cd "$backup_tmp" && sha256sum code.tar.gz database.sql.gz manifest > SHA256SUMS && sha256sum -c SHA256SUMS) || fail 'Backup checksums failed.'
[[ ! -e "$backups/$backup_id" ]] || fail 'Backup ID already exists.'
mv -T -- "$backup_tmp" "$backups/$backup_id"
backup_tmp=''
printf 'Backup ID: %s\n' "$backup_id"
if [[ "$mode" == prepare-migration ]]; then
    keep=1
    printf 'Prepared release ID: %s\n' "${candidate##*/}"
    echo 'Migration plan and backup ready. No migration or code switch was performed.'
    exit 0
fi

switch_attempted=1
switch_to "$candidate" || fail 'Atomic symlink switch failed.'
check_http() {
    local status
    status=$(curl --silent --show-error --proto '=https' --max-time 10 --output "$stage/http" --write-out '%{http_code}' \
        --header 'Cache-Control: no-cache' "$origin/$1?revision=$sha" 2>/dev/null) &&
        [[ "$status" == 200 && -s "$stage/http" ]]
}
healthy=0
for attempt in 1 2 3; do
    if check_http _crm_release.txt && cmp -s "$stage/http" "$candidate/public/_crm_release.txt" &&
        check_http auth/login && grep -qi '<form' "$stage/http"; then
        healthy=1
        break
    fi
    sleep 2
done
[[ "$healthy" == 1 ]] || fail 'HTTP health check failed.'
echo 'OK: HTTP marker and login page'
run_private 'Post-switch database diagnostics' php_from "$live" scripts/deploy/preflight.php "$database" "$target"
grep -qx 'schema=ready' "$stage/command.log" &&
    grep -qx "server_uuid=$uuid" "$stage/command.log" || fail 'Post-switch database state changed.'
keep=1
printf 'Release succeeded: %s\n' "$sha"
