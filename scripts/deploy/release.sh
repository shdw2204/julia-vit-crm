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
[[ "$mode" =~ ^(dry-run|prepare-migration|release|initialize-staging)$ && "$sha" =~ ^[0-9a-f]{40}$ && "$digest" =~ ^[0-9a-f]{64}$ ]] || fail 'Invalid operation or SHA.'
home=$(realpath -e "$HOME")
[[ "$home" =~ ^/[a-zA-Z0-9_./-]+$ && "$bundle" == "$home"/.crm-upload.*/bundle.tar.gz
    && -f "$bundle" && "$(realpath -e "$bundle")" == "$bundle" ]] || fail 'Invalid upload location.'
private_file() {
    [[ -f "$1" && ! -L "$1" && -O "$1" && "$(stat -c '%a:%h' "$1")" =~ ^(400|600):1$ ]]
}
initializing=0
if [[ "$mode" == initialize-staging ]]; then
    [[ "$target" == staging ]] || fail 'Initial layout conversion is available only for staging.'
    initializing=1
fi
config="$home/.config/julia-vit-crm/deploy.$target.conf"
[[ "$(realpath -e "$(dirname "$config")")" == "$(dirname "$config")" ]] &&
    private_file "$config" || fail 'Missing private deploy.conf (mode 600 or 400).'
if [[ "$target" == staging ]]; then
    # Staging settings are data. Never execute shell from the account configuration.
    unset CRM_TARGET CRM_LAYOUT_VERIFIED CRM_WRITES_ENABLED CRM_PHP CRM_COMPOSER_PHAR \
        CRM_STAGING_MYSQL_UUID CRM_STAGING_MAINTENANCE_CONFIRMED
    while IFS= read -r line || [[ -n "$line" ]]; do
        [[ -z "$line" || "$line" == '#'* ]] && continue
        [[ "$line" =~ ^([A-Z_]+)=([a-zA-Z0-9_./-]+)$ ]] || fail 'Invalid staging config line.'
        key=${BASH_REMATCH[1]} value=${BASH_REMATCH[2]}
        case "$key" in
            CRM_TARGET|CRM_LAYOUT_VERIFIED|CRM_WRITES_ENABLED|CRM_PHP|CRM_COMPOSER_PHAR|CRM_STAGING_MYSQL_UUID|CRM_STAGING_MAINTENANCE_CONFIRMED)
                [[ ! -v "$key" ]] || fail 'Duplicate staging config key.'
                printf -v "$key" '%s' "$value"
                ;;
            *) fail 'Unknown staging config key.' ;;
        esac
    done < "$config"
    [[ "${CRM_STAGING_MYSQL_UUID:-}" =~ ^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$ ]] ||
        fail 'Pin the staging MySQL server UUID in deploy.staging.conf.'
else
    source "$config" >/dev/null 2>&1 || fail 'Could not load deploy.conf.'
fi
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
case "$target" in
    staging)
        scheme=http
        ;;
    production)
        scheme=https
        ;;
esac
origin="$scheme://$domain"
printf 'Commit: %s\nMode: %s\nURL: %s\n' "$sha" "$mode" "$origin"
[[ "${CRM_LAYOUT_VERIFIED:-}" == yes ]] || fail 'Confirm the symlink and web/PHP layout on staging first.'
for tool in realpath stat flock sha256sum tar gzip mysql mysqldump curl cmp diff; do
    command -v "$tool" >/dev/null || fail "Missing tool: $tool."
done

base="$home/.crm-deploy/$target"
releases="$base/releases"
shared="$base/shared"
backups="$home/crm_backups/julia-vit-$target"
safe_dir() { [[ -d "$1" && -O "$1" && "$(realpath -e "$1")" == "$1" ]]; }
safe_tree() {
    local invalid
    invalid=$(find "$1" ! -type d ! -type f -print -quit) && [[ -z "$invalid" ]] &&
        invalid=$(find "$1" -type f -links +1 -print -quit) && [[ -z "$invalid" ]]
}
for dir in "$base" "$releases" "$shared" "$backups" "$(dirname "$live")"; do
    safe_dir "$dir" || fail 'Missing or unsafe live parent, release, shared, or backup directory.'
done
[[ "$(stat -c '%a' "$base")" == 700 && "$(stat -c '%a' "$backups")" == 700 ]] || fail 'Deployment root and backup directory must be mode 700.'
if [[ "$target" == staging ]]; then
    # Also reject links in the opposite direction: production must not depend on staging storage.
    production_domain="$home/domains/crm.julia-vit-repetitor.ru"
    production_live="$production_domain/crm_app/julia_vit_crm"
    for path in "$production_domain" "$production_live" "$production_live/public" "$production_live/.env" "$production_live/writable" \
        "$home/.crm-deploy/production" "$home/.crm-deploy/production/releases" "$home/.crm-deploy/production/shared" \
        "$home/.crm-deploy/production/shared/.env" "$home/.crm-deploy/production/shared/writable" "$home/crm_backups/julia-vit-production"; do
        resolved=$(realpath -m -- "$path") || fail 'Could not verify production path separation.'
        case "$resolved/" in
            "$(dirname "$live")/"*|"$base/"*|"$backups/"*) fail 'A production path resolves into staging storage.' ;;
        esac
    done
fi
if [[ "$mode" != dry-run ]]; then
    [[ "${CRM_WRITES_ENABLED:-}" == yes ]] || fail 'Write operations are disabled on this target.'
fi
lock="$base/deploy.lock"
if [[ -e "$lock" || -L "$lock" ]]; then private_file "$lock" || fail 'Unsafe deployment lock.'; fi
exec 9>>"$lock"
flock -n 9 || fail 'Another deployment holds the server lock.'
if (( initializing )); then
    [[ "${CRM_STAGING_MAINTENANCE_CONFIRMED:-}" == yes ]] || fail 'Stop staging writes and confirm staging maintenance.'
    safe_dir "$live" && safe_dir "$live/writable" && safe_tree "$live" ||
        fail 'Initial staging directory must contain only directories and unlinked regular files.'
    [[ "$(stat -c '%d' "$live")" == "$(stat -c '%d' "$releases")" ]] || fail 'Initial staging and releases must share a filesystem.'
    for path in "$shared/.env" "$shared/writable"; do
        [[ ! -e "$path" && ! -L "$path" ]] || fail 'Shared staging data already exists. Review the initial layout.'
    done
    previous="$live"
    env_file="$live/.env"
else
    [[ -L "$live" ]] || fail 'Live path is not a verified symlink. For first staging release use initialize-staging.'
    previous=$(realpath -e "$live")
    [[ "$(dirname "$previous")" == "$releases" ]] || fail 'Live symlink points outside its release directory.'
    safe_dir "$shared/writable" || fail 'Missing or unsafe shared writable directory.'
    [[ "$(realpath -e "$previous/.env")" == "$shared/.env" && "$(realpath -e "$previous/writable")" == "$shared/writable" ]] || fail 'Active version does not use this target’s shared data.'
    if [[ "$target" == staging ]]; then
        safe_tree "$shared/writable" || fail 'Unsafe links or special files in shared staging writable.'
    fi
    env_file="$shared/.env"
fi
private_file "$env_file" || fail 'The staging or shared .env must be private and unlinked.'
cnf="$shared/backup.cnf"
php_bin=${CRM_PHP:-/usr/bin/php84}
composer=${CRM_COMPOSER_PHAR:-}
private_file "$cnf" || fail 'Missing private backup.cnf.'
[[ -x "$php_bin" && "$composer" == "$home/"* && -r "$composer" ]] || fail 'PHP or Composer is unavailable.'
if [[ "$target" == staging ]]; then
    # Do not let a client option file inherit credentials or commands from this Unix account.
    awk '
        /^[[:space:]]*($|[#;])/ { next }
        /^[[:space:]]*\[client\][[:space:]]*$/ && !section++ { next }
        section == 1 && /^[[:space:]]*(host|port|user|password|socket|protocol)[[:space:]]*=/ {
            split($0, pair, "="); gsub(/[[:space:]]/, "", pair[1])
            if (seen[pair[1]]++) bad=1
            next
        }
        { bad=1 }
        END { exit bad || !seen["user"] || !seen["password"] }
    ' "$cnf" || fail 'Staging backup.cnf must contain only explicit staging client options.'
    composer_real=$(realpath -e "$composer")
    php_real=$(realpath -e "$php_bin")
    [[ "$composer_real" == "$composer" && ( "$composer" == "$home/composer.phar" || "$composer" == "$home/bin/composer.phar" )
        && "$php_real" != "$home/domains/"* && "$php_real" != "$home/.crm-deploy/"* ]] ||
        fail 'Stage tooling must be outside application and release directories.'
fi
"$php_bin" -r 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 4 ? 0 : 1);' 2>/dev/null || fail 'PHP 8.4 is required.'
[[ "$(sha256sum < "$bundle")" == "$digest  -" ]] || fail 'Bundle checksum mismatch.'
candidate=''
backup_tmp=''
backup_id=''
switch_attempted=0
link_tmp=''
keep=0
original=''
shared_created=0
stage=$(mktemp -d "$base/.work.XXXXXXXX")
switch_to() {
    # The temporary symlink lives on the same filesystem as the live link.
    link_tmp="$(dirname "$live")/.crm-switch.${stage##*.}"
    ln -s -- "$1" "$link_tmp" && mv -Tf -- "$link_tmp" "$live"
}
finish() {
    local rc=$?
    # A second disconnect or cancellation must not interrupt an in-progress rollback.
    trap '' HUP INT TERM
    trap - EXIT
    set +e
    if (( switch_attempted && ! keep )); then
        rm -f -- "$link_tmp"
        if (( initializing )) && [[ -n "$original" && -d "$original" ]]; then
            if [[ -L "$live" && "$(realpath -e "$live")" == "$candidate" ]]; then rm -- "$live"; fi
            if [[ ! -e "$live" && ! -L "$live" ]] && mv -T -- "$original" "$live"; then
                printf 'Rollback: original staging directory restored.\n' >&2
            else
                printf 'Rollback failed. Use backup %s and the retained original staging directory.\n' "$backup_id" >&2
                keep=1
            fi
        elif [[ "$(realpath -e "$live")" == "$candidate" ]]; then
            if switch_to "$previous"; then
                printf 'Rollback: previous code restored. Database recovery requires a separate decision.\n' >&2
            else
                printf 'Rollback failed. Restore the previous release symlink using backup %s.\n' "$backup_id" >&2
                keep=1
            fi
        fi
    fi
    if (( shared_created && ! keep )); then
        # The candidate may have written sessions or uploads before the failure. Preserve that copy.
        local recovery="$base/recovery-$backup_id" state_file
        if mkdir -- "$recovery"; then
            for state_file in .env writable; do
                if [[ -e "$shared/$state_file" || -L "$shared/$state_file" ]]; then
                    mv -T -- "$shared/$state_file" "$recovery/$state_file" ||
                        printf 'Recovery could not move shared/%s. Leave the staging copy in place.\n' "$state_file" >&2
                fi
            done
            printf 'Rollback data retained in staging recovery-%s.\n' "$backup_id" >&2
        else
            printf 'Recovery directory unavailable. Shared staging data was left in place.\n' >&2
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
client_options=(--defaults-file="$cnf")
if [[ "$target" == staging ]]; then
    # MySQL 8.0 still reads login paths with --defaults-file. Use an absent file in the private work directory.
    export MYSQL_TEST_LOGIN_FILE="$stage/no-login-path.cnf"
    unset MYSQL_PWD
fi
backup_mysql() { mysql "${client_options[@]}" "$@"; }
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

# Inspect archive entry types before extraction, including against a compromised upload.
tar -tvzf "$bundle" | awk 'substr($0,1,1) !~ /^[-d]$/ {bad=1} END {exit bad}' ||
    fail 'Bundle contains links or special files.'
tar -xzf "$bundle" -C "$candidate" --no-same-owner --no-same-permissions || fail 'Bundle could not be extracted.'
[[ -d "$candidate/app" && -f "$candidate/public/index.php" && -f "$candidate/composer.lock" && -f "$candidate/spark" ]] || fail 'Bundle is incomplete.'
[[ ! -e "$candidate/vendor" && ! -e "$candidate/.env" && ! -e "$candidate/writable" ]] || fail 'Bundle includes local state.'
if [[ "$target" == staging ]]; then
    mkdir -p "$stage/writable"/{cache,debugbar,logs,session,uploads}
    ln -s -- "$env_file" "$candidate/.env"
    ln -s -- "$stage/writable" "$candidate/writable"
else
    ln -s -- "$env_file" "$candidate/.env"
    ln -s -- "$shared/writable" "$candidate/writable"
fi

lock_before=$(sha256sum < "$candidate/composer.lock")
run_private 'Composer production dependencies' php_from "$candidate" "$composer" install \
    --no-dev --no-interaction --no-progress --prefer-dist --no-plugins --no-scripts
[[ "$(sha256sum < "$candidate/composer.lock")" == "$lock_before" ]] || fail 'Composer changed the lock file.'
run_private 'Composer platform requirements' php_from "$candidate" "$composer" check-platform-reqs --no-dev
run_private 'PHP lint' bash -o pipefail -c 'find "$1/app" "$1/public" "$1/scripts" -name "*.php" -print0 | xargs -0 -r -n1 "$2" -l && "$2" -l "$1/spark"' _ "$candidate" "$php_bin"
run_private 'Read-only database and schema checks' php_from "$candidate" scripts/deploy/preflight.php "$database" "$target" "${CRM_STAGING_MYSQL_UUID:-}"
cp "$stage/command.log" "$stage/schema"
run_private 'CodeIgniter console and autoload' php_from "$candidate" spark list
run_private 'MySQLi UTC session' php_from "$candidate" spark crm:db-session-check
uuid=$(sed -n 's/^server_uuid=//p' "$stage/schema")
[[ "$uuid" =~ ^[0-9a-f-]{36}$ ]] || fail 'Missing database identity.'
if [[ "$target" == staging ]]; then
    [[ "$uuid" == "$CRM_STAGING_MYSQL_UUID" ]] || fail 'Application server UUID does not match the staging pin.'
fi
mysql_identity=$(backup_mysql --batch --skip-column-names --database="$database" \
    -e 'SELECT CONCAT(DATABASE(), ":", @@server_uuid)' 2>/dev/null) || fail 'Backup account cannot read the expected database.'
[[ "$mysql_identity" == "$database:$uuid" ]] || fail 'Backup server does not match the application database.'
if [[ "$target" == staging ]]; then
    if ! backup_mysql --batch --raw --skip-column-names --database="$database" \
        -e 'SHOW GRANTS FOR CURRENT_USER' 2>"$stage/backup-grants.log" |
        "$php_bin" "$candidate/scripts/deploy/staging-grants.php" "$database"; then
        fail 'Backup account privileges are not isolated to the staging database.'
    fi
    visible_schemas=$(backup_mysql --batch --skip-column-names -e 'SHOW DATABASES' 2>"$stage/backup-schemas.log") ||
        fail 'Could not inspect databases visible to the staging backup account.'
    while IFS= read -r schema_name; do
        case "$schema_name" in
            information_schema|performance_schema|mysql|sys|"$database") ;;
            '') ;;
            *) fail 'Staging backup account can see an unexpected database.' ;;
        esac
    done <<< "$visible_schemas"
    if backup_mysql --batch --skip-column-names -e 'SHOW TABLES FROM `kozer1234_julia_crm`' \
        >"$stage/production-access.log" 2>&1; then
        fail 'Staging backup account can access the production database.'
    fi
    grep -Eq 'ERROR 1044|ERROR 1142' "$stage/production-access.log" ||
        fail 'Production access probe failed for a reason other than an expected permission denial.'
    echo 'OK: staging grants are constrained and production access is denied'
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
    # Check PHP dispatch as well as symlink resolution. The release ID distinguishes redeploys of the same SHA.
    printf '%s\n%s\n' "$sha" "${candidate##*/}" > "$stage/release-marker"
    cat > "$candidate/public/_crm_release.php" <<PHP
<?php
require __DIR__ . '/../vendor/autoload.php';
header('Content-Type: text/plain; charset=UTF-8');
header('Cache-Control: no-store');
echo "$sha\n${candidate##*/}\n";
PHP
    run_private 'Release probe PHP syntax' "$php_bin" -l "$candidate/public/_crm_release.php"
    # The owner must have validated these permissions and symlink traversal from the HTTP and PHP handlers.
    find "$candidate" -type d -exec chmod 755 {} +
    find "$candidate" -type f -exec chmod a+r {} +
fi

backup_tmp=$(mktemp -d "$backups/.pending.XXXXXXXX")
backup_id="$(date -u +%Y%m%dT%H%M%SZ)-${sha:0:12}-${backup_tmp##*.}"
excludes=(--exclude='./.env' --exclude='./writable')
if (( initializing )); then
    safe_tree "$live" || fail 'Initial staging directory changed before backup.'
    excludes=()
fi
run_private 'Back up current files' tar -czf "$backup_tmp/code.tar.gz" "${excludes[@]}" -C "$previous" .
run_private 'Validate file archive' tar -tzf "$backup_tmp/code.tar.gz"
grep -qx './spark' "$stage/command.log" || fail 'Code archive is incomplete.'
if (( initializing )); then
    grep -qx './.env' "$stage/command.log" && grep -qx './writable/' "$stage/command.log" ||
        fail 'Initial backup is missing staging user data.'
fi
if ! mysqldump "${client_options[@]}" --single-transaction --no-tablespaces --routines --triggers --events \
    --set-gtid-purged=OFF "$database" 2>"$stage/dump.log" | gzip -n > "$backup_tmp/database.sql.gz"; then
    fail 'MySQL dump failed. Check grants, client compatibility and storage space.'
fi
# gzip is read completely. A nonempty gzip file alone does not prove a usable dump.
gzip -t "$backup_tmp/database.sql.gz" &&
    gzip -dc "$backup_tmp/database.sql.gz" | awk '/^CREATE TABLE / { table=1 } /^-- Dump completed on / { footer=1 } END { exit !(table && footer) }' ||
    fail 'MySQL dump is empty or incomplete.'
if (( initializing )); then original="$releases/legacy-$backup_id"; fi
printf 'commit=%s\nprevious=%s\ndatabase=%s\nmode=%s\n' "$sha" "${original:-$previous}" "$database" "$mode" > "$backup_tmp/manifest"
if (( initializing )); then printf 'original_live=%s\n' "$live" >> "$backup_tmp/manifest"; fi
if [[ "$mode" == prepare-migration ]]; then
    printf 'prepared_release=%s\n' "$candidate" >> "$backup_tmp/manifest"
fi
(cd "$backup_tmp" && sha256sum code.tar.gz database.sql.gz manifest > SHA256SUMS && sha256sum -c SHA256SUMS) || fail 'Backup checksums failed.'
[[ ! -e "$backups/$backup_id" ]] || fail 'Backup ID already exists.'
mv -T -- "$backup_tmp" "$backups/$backup_id"
backup_tmp=''
printf 'Backup ID: %s\n' "$backup_id"
if [[ "$mode" == prepare-migration ]]; then
    if [[ "$target" == staging ]]; then
        rm -- "$candidate/.env" "$candidate/writable"
        ln -s -- "$shared/.env" "$candidate/.env"
        ln -s -- "$shared/writable" "$candidate/writable"
    fi
    keep=1
    printf 'Prepared release ID: %s\n' "${candidate##*/}"
    echo 'Migration plan and backup ready. No migration or code switch was performed.'
    exit 0
fi

if (( initializing )); then
    # Restore a verification copy of the exact state backed up before touching the live directory.
    mkdir "$stage/user-data"
    run_private 'Extract verified staging user data' tar -xzf "$backups/$backup_id/code.tar.gz" \
        -C "$stage/user-data" --no-same-owner --same-permissions ./.env ./writable
    private_file "$stage/user-data/.env" && safe_tree "$stage/user-data/writable" &&
        cmp -s "$live/.env" "$stage/user-data/.env" &&
        diff -rq --no-dereference -- "$live/writable" "$stage/user-data/writable" > "$stage/user-data.diff" 2>&1 ||
        fail 'Staging user data changed after the snapshot. Confirm maintenance before retrying.'
    shared_created=1
    mv -T -- "$stage/user-data/.env" "$shared/.env"
    mv -T -- "$stage/user-data/writable" "$shared/writable"
fi
if [[ "$target" == staging ]]; then
    rm -- "$candidate/.env" "$candidate/writable"
    ln -s -- "$shared/.env" "$candidate/.env"
    ln -s -- "$shared/writable" "$candidate/writable"
fi
switch_attempted=1
if (( initializing )); then
    [[ ! -e "$original" && ! -L "$original" ]] && mv -T -- "$live" "$original" ||
        fail 'Could not preserve the original staging directory.'
fi
switch_to "$candidate" || fail 'Atomic symlink switch failed.'
check_http() {
    local status
    status=$(curl --disable --silent --show-error --proto "=$scheme" --max-time 10 --output "$stage/http" --write-out '%{http_code}' \
        --header 'Cache-Control: no-cache' "$origin/$1?revision=$sha" 2>/dev/null) &&
        [[ "$status" == 200 && -s "$stage/http" ]]
}
healthy=0
for attempt in 1 2 3; do
    if check_http _crm_release.php && cmp -s "$stage/http" "$stage/release-marker" &&
        check_http auth/login && grep -qi '<form' "$stage/http"; then
        healthy=1
        break
    fi
    sleep 2
done
[[ "$healthy" == 1 ]] || fail 'HTTP health check failed.'
echo "OK: $scheme PHP release probe and login page"
run_private 'Post-switch database diagnostics' php_from "$live" scripts/deploy/preflight.php "$database" "$target" "${CRM_STAGING_MYSQL_UUID:-}"
grep -qx 'schema=ready' "$stage/command.log" &&
    grep -qx "server_uuid=$uuid" "$stage/command.log" || fail 'Post-switch database state changed.'
# The public PHP probe is temporary: remove it after verification so it cannot
# disclose deployment metadata or become a permanent unauthenticated endpoint.
rm -- "$live/public/_crm_release.php" || fail 'Could not remove the temporary public release probe.'
keep=1
printf 'Release succeeded: %s\n' "$sha"
