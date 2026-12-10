#!/usr/bin/env bash
# Exercise the release controller with no external network or database access.
set -euo pipefail
umask 077
script=$(realpath "$(dirname "$0")/release.sh")
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
export HOME="$work/home"
export PATH="$work/bin:$PATH"
export FAKE_UUID=aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee
export FAKE_SHA=abcdef0123456789abcdef0123456789abcdef01
base="$HOME/.crm-deploy/staging"
backup="$HOME/crm_backups/julia-vit-staging"
export FAKE_LIVE="$HOME/domains/kozer1234.xsph.ru/crm_app/julia_vit_crm"
old="$base/releases/original"
mkdir -p "$HOME/.config/julia-vit-crm" "$old/public" "$base/shared/writable" "$backup" \
    "$(dirname "$FAKE_LIVE")" "$work/bin" "$work/source"/{app,public,scripts/deploy} "$HOME/.crm-upload.test"
touch "$base/shared/"{.env,backup.cnf} "$HOME/composer.phar" "$old/spark" "$old/public/index.php"
printf '[client]\nuser=staging\npassword=fixture\n' > "$base/shared/backup.cnf"
production="$HOME/domains/crm.julia-vit-repetitor.ru/crm_app/julia_vit_crm"
mkdir -p "$production/writable"
printf 'production configuration\n' > "$production/.env"
printf 'production upload\n' > "$production/writable/probe"
sha256sum "$production/.env" "$production/writable/probe" > "$work/production"
printf 'preserve\n' > "$base/shared/writable/example"
ln -s "$base/shared/.env" "$old/.env"
ln -s "$base/shared/writable" "$old/writable"
ln -s "$old" "$FAKE_LIVE"
cat > "$HOME/.config/julia-vit-crm/deploy.staging.conf" <<CONFIG
CRM_TARGET=staging
CRM_LAYOUT_VERIFIED=yes
CRM_WRITES_ENABLED=yes
CRM_STAGING_MAINTENANCE_CONFIRMED=yes
CRM_STAGING_MYSQL_UUID=$FAKE_UUID
CRM_PHP=$work/bin/php
CRM_COMPOSER_PHAR=$HOME/composer.phar
CONFIG
touch "$work/source"/{spark,composer.lock,public/index.php,scripts/deploy/preflight.php,scripts/deploy/staging-grants.php}
bundle="$HOME/.crm-upload.test/bundle.tar.gz"
tar -czf "$bundle" -C "$work/source" .
read -r digest _ < <(sha256sum "$bundle")
cat > "$work/bin/php" <<'STUB'
#!/usr/bin/env bash
if [[ "$1" == */staging-grants.php ]]; then
    grep -Fxq 'fixture: staging only'
elif [[ "$1" == scripts/deploy/preflight.php ]]; then
    [[ "$2" == "${FAKE_DB:-kozer1234_julia_crm_test}" ]] || exit 1
    printf 'server_uuid=%s\n' "$FAKE_UUID"
    if [[ "${FAKE_PENDING:-}" == yes ]]; then
        printf 'pending=2026-01-01-000019\nschema=pending\n'
    else
        printf 'schema=ready\n'
    fi
fi
STUB
cat > "$work/bin/mysql" <<'STUB'
#!/usr/bin/env bash
if [[ "$*" == *'SHOW GRANTS'* ]]; then
    printf '%s\n' "${FAKE_GRANTS:-fixture: staging only}"
elif [[ "$*" == *'SHOW DATABASES'* ]]; then
    if [[ -n "${FAKE_VISIBLE_SCHEMAS:-}" ]]; then
        printf '%s\n' "$FAKE_VISIBLE_SCHEMAS"
    else
        printf '%s\n' information_schema performance_schema kozer1234_julia_crm_test
    fi
elif [[ "$*" == *'SHOW TABLES FROM'*kozer1234_julia_crm* ]]; then
    if [[ "${FAKE_PRODUCTION_ACCESS:-}" == yes ]]; then
        printf 'unexpected_table\n'
    else
        echo 'ERROR 1044 (42000): Access denied for production schema' >&2
        exit 1
    fi
elif [[ "$*" == *information_schema.tables* ]]; then
    printf '%s\n' "${FAKE_UNSAFE_ENGINE:-0}"
else
    printf '%s:%s\n' "${FAKE_DB:-kozer1234_julia_crm_test}" "${FAKE_BACKUP_UUID:-$FAKE_UUID}"
fi
STUB
cat > "$work/bin/mysqldump" <<'STUB'
#!/usr/bin/env bash
set -eu
[[ "$*" == *"--single-transaction --no-tablespaces --routines --triggers --events --set-gtid-purged=OFF ${FAKE_DB:-kozer1234_julia_crm_test}" ]]
case "${FAKE_DUMP:-}" in
    broken) exit 1 ;;
    empty) exit 0 ;;
esac
if [[ "${FAKE_CHANGED_DURING_DUMP:-}" == yes ]]; then
    printf 'late write\n' >> "$FAKE_LIVE/writable/example"
fi
printf 'CREATE TABLE `migrations` (id INT);\n-- Dump completed on 2026-01-01\n'
STUB
cat > "$work/bin/curl" <<'STUB'
#!/usr/bin/env bash
[[ "$1" == --disable ]] || exit 1
all_args="$*"
while [[ "$1" != --output ]]; do shift; done
out="$2"
url="${!#}"
scheme="${FAKE_SCHEME:-http}"
[[ "$url" == "$scheme://${FAKE_DOMAIN:-kozer1234.xsph.ru}/"* ]] || exit 1
[[ "$all_args" == *"--proto =$scheme"* ]] || exit 1
if [[ "${FAKE_HTTP_FAIL:-}" == yes ]]; then
    printf 503
elif [[ "$url" == *'/_crm_release.php?'* ]]; then
    marker=$(sed -n 's/^echo "\(.*\)";$/\1/p' "$FAKE_LIVE/public/_crm_release.php")
    if [[ "${FAKE_STALE_PHP:-}" == yes ]]; then marker="$FAKE_SHA\nold-release\n"; fi
    printf '%b' "$marker" > "$out"
    printf 200
else
    printf '<form></form>' > "$out"
    printf 200
fi
STUB
export FAKE_MV_BIN=$(command -p -v mv)
cat > "$work/bin/mv" <<'STUB'
#!/usr/bin/env bash
set -e
"$FAKE_MV_BIN" "$@"
if [[ "${FAKE_INTERRUPT:-}" == yes && "$*" == *'/legacy-'* ]]; then
    # Signal once immediately after moving the original and again while rollback restores it.
    kill -TERM "$PPID"
    printf '%s\n' "$*" >> "$FAKE_SIGNAL_LOG"
fi
STUB
printf '#!/bin/sh\nexit 0\n' > "$work/bin/sleep"
chmod 700 "$work/bin/"*
run() { bash "$script" "$1" "$FAKE_SHA" "$digest" "$bundle" staging > "$work/log" 2>&1; }
unchanged() { [[ "$(realpath "$FAKE_LIVE")" == "$old" ]]; }
rejected() {
    if run "$1"; then cat "$work/log"; echo 'Unexpected success.' >&2; exit 1; fi
    grep -q "$2" "$work/log" || { cat "$work/log"; exit 1; }
    unchanged
}

mv "$FAKE_LIVE" "$FAKE_LIVE.link"
mkdir "$FAKE_LIVE"
if run dry-run; then exit 1; fi
grep -q 'not a verified symlink' "$work/log"
rmdir "$FAKE_LIVE"
mv "$FAKE_LIVE.link" "$FAKE_LIVE"
ln -s "$production/writable/probe" "$base/shared/writable/escape"
rejected dry-run 'Unsafe links or special files'
rm "$base/shared/writable/escape"
mv "$production/writable" "$production/writable.original"
ln -s "$base/shared/writable" "$production/writable"
rejected dry-run 'A production path resolves into staging storage'
rm "$production/writable"
mv "$production/writable.original" "$production/writable"
ln "$production/.env" "$base/shared/writable/shared-inode"
rejected dry-run 'Unsafe links or special files'
rm "$base/shared/writable/shared-inode"
ln -s "$production/.env" "$base/deploy.lock.link"
mv -T "$base/deploy.lock.link" "$base/deploy.lock"
rejected dry-run 'Unsafe deployment lock'
rm "$base/deploy.lock"
printf '!include /tmp/ignored\n' >> "$base/shared/backup.cnf"
rejected dry-run 'must contain only explicit staging client options'
printf '[client]\nuser=staging\npassword=fixture\n' > "$base/shared/backup.cnf"
if bash "$script" initialize-staging "$FAKE_SHA" "$digest" "$bundle" production > "$work/log" 2>&1; then exit 1; fi
grep -q 'available only for staging' "$work/log"
FAKE_GRANTS='fixture: global privileges' rejected dry-run 'Backup account privileges are not isolated'
FAKE_VISIBLE_SCHEMAS=unexpected_schema rejected dry-run 'unexpected database'
FAKE_PRODUCTION_ACCESS=yes rejected dry-run 'can access the production database'
FAKE_DUMP=broken rejected release 'MySQL dump failed'
FAKE_DUMP=empty rejected release 'empty or incomplete'
run dry-run || { cat "$work/log"; exit 1; }
unchanged
[[ -z "$(ls -A "$backup")" ]]
FAKE_PENDING=yes run prepare-migration || { cat "$work/log"; exit 1; }
unchanged
grep -q 'pending=2026-01-01-000019' "$work/log"
prepared=$(sed -n 's/^Prepared release ID: //p' "$work/log")
[[ "$prepared" == "$FAKE_SHA".* && -f "$base/releases/$prepared/spark" ]]
grep -q "^prepared_release=$base/releases/$prepared$" "$backup"/*/manifest
FAKE_HTTP_FAIL=yes rejected release 'previous code restored'
FAKE_STALE_PHP=yes rejected release 'previous code restored'
run release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$FAKE_LIVE")" != "$old" ]]
[[ "$(realpath "$FAKE_LIVE/.env")" == "$base/shared/.env" ]]
[[ "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
shopt -s nullglob
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 4 ]]
for snapshot in "${snapshots[@]}"; do
    (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null)
    tar -tzf "$snapshot/code.tar.gz" > "$work/archive"
    if grep -Eq '^\./(\.env|writable)(/|$)' "$work/archive"; then exit 1; fi
done
# Start a fresh initial conversion from a plain directory after the ordinary deployment cases.
rm "$FAKE_LIVE"
mkdir -p "$FAKE_LIVE/public"
cp -a "$base/shared/.env" "$base/shared/writable" "$FAKE_LIVE/"
cp "$old/spark" "$old/public/index.php" "$FAKE_LIVE/public/"
mv "$FAKE_LIVE/public/spark" "$FAKE_LIVE/spark"
mv "$base/shared/.env" "$work/staged-env"
mv "$base/shared/writable" "$work/staged-writable"
if FAKE_DUMP=broken run initialize-staging; then exit 1; fi
grep -q 'MySQL dump failed' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
if FAKE_CHANGED_DURING_DUMP=yes run initialize-staging; then exit 1; fi
grep -q 'changed after the snapshot' "$work/log"
[[ ! -L "$FAKE_LIVE" && ! -e "$base/shared/writable" ]]
grep -qx 'late write' "$FAKE_LIVE/writable/example"
printf 'preserve\n' > "$FAKE_LIVE/writable/example"
export FAKE_SIGNAL_LOG="$work/signals"
rc=0
FAKE_INTERRUPT=yes run initialize-staging || rc=$?
[[ "$rc" == 143 && "$(wc -l < "$FAKE_SIGNAL_LOG")" == 2 ]]
grep -q 'original staging directory restored' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
[[ ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
recovered=("$base"/recovery-*/writable/example)
[[ "${#recovered[@]}" == 1 && "$(cat "${recovered[0]}")" == preserve ]]
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 6 ]]
for snapshot in "${snapshots[@]}"; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
sha256sum -c "$work/production" >/dev/null
# Exercise the distinct production controller using only the localhost test fixtures and fake clients.
production_base="$HOME/.crm-deploy/production"
production_backup="$HOME/crm_backups/julia-vit-production"
mkdir -p "$production_base"/{releases,shared} "$production_backup"
production_old="$production_base/releases/original"
mv "$production" "$production_old"
mv "$production_old/.env" "$production_old/writable" "$production_base/shared/"
cp "$old/spark" "$production_old/spark"
ln -s "$production_base/shared/.env" "$production_old/.env"
ln -s "$production_base/shared/writable" "$production_old/writable"
ln -s "$production_old" "$production"
touch "$production_base/shared/backup.cnf"
cat > "$HOME/.config/julia-vit-crm/deploy.production.conf" <<CONFIG
CRM_TARGET=production
CRM_LAYOUT_VERIFIED=yes
CRM_WRITES_ENABLED=no
CRM_PHP=$work/bin/php
CRM_COMPOSER_PHAR=$HOME/composer.phar
CONFIG
run_fake_production() {
    FAKE_DB=kozer1234_julia_crm FAKE_LIVE="$production" FAKE_DOMAIN=crm.julia-vit-repetitor.ru FAKE_SCHEME=https \
        bash "$script" "$1" "$FAKE_SHA" "$digest" "$bundle" production > "$work/log" 2>&1
}
run_fake_production dry-run || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" == "$production_old" && -z "$(ls -A "$production_backup")" ]]
if run_fake_production release; then exit 1; fi
grep -q 'Write operations are disabled' "$work/log"
sed -i 's/CRM_WRITES_ENABLED=no/CRM_WRITES_ENABLED=yes/' "$HOME/.config/julia-vit-crm/deploy.production.conf"
if FAKE_HTTP_FAIL=yes run_fake_production release; then exit 1; fi
grep -q 'previous code restored' "$work/log"
[[ "$(realpath "$production")" == "$production_old" ]]
run_fake_production release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" != "$production_old" && -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" ]]
sha256sum -c "$work/production" >/dev/null
for snapshot in "$production_backup"/*; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
echo 'Deploy tests passed: repeated TERM rollback, recovery data, production separation, staging and synthetic production failures and releases.'
information_schema\nperformance_schema\nother_schema' rejected dry-run 'unexpected database'
FAKE_PRODUCTION_ACCESS=yes rejected dry-run 'can access the production database'
FAKE_BACKUP_UUID=wrong rejected dry-run 'Backup server does not match'
FAKE_UNSAFE_ENGINE=1 rejected dry-run 'All CRM tables must use InnoDB'
FAKE_PENDING=yes rejected release 'Pending migrations'
FAKE_DUMP=broken rejected release 'MySQL dump failed'
FAKE_DUMP=empty rejected release 'empty or incomplete'
run dry-run || { cat "$work/log"; exit 1; }
unchanged
[[ -z "$(ls -A "$backup")" ]]
FAKE_PENDING=yes run prepare-migration || { cat "$work/log"; exit 1; }
unchanged
grep -q 'pending=2026-01-01-000019' "$work/log"
prepared=$(sed -n 's/^Prepared release ID: //p' "$work/log")
[[ "$prepared" == "$FAKE_SHA".* && -f "$base/releases/$prepared/spark" ]]
grep -q "^prepared_release=$base/releases/$prepared$" "$backup"/*/manifest
FAKE_HTTP_FAIL=yes rejected release 'previous code restored'
FAKE_STALE_PHP=yes rejected release 'previous code restored'
run release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$FAKE_LIVE")" != "$old" ]]
[[ "$(realpath "$FAKE_LIVE/.env")" == "$base/shared/.env" ]]
[[ "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
shopt -s nullglob
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 4 ]]
for snapshot in "${snapshots[@]}"; do
    (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null)
    tar -tzf "$snapshot/code.tar.gz" > "$work/archive"
    if grep -Eq '^\./(\.env|writable)(/|$)' "$work/archive"; then exit 1; fi
done
# Start a fresh initial conversion from a plain directory after the ordinary deployment cases.
rm "$FAKE_LIVE"
mkdir -p "$FAKE_LIVE/public"
cp -a "$base/shared/.env" "$base/shared/writable" "$FAKE_LIVE/"
cp "$old/spark" "$old/public/index.php" "$FAKE_LIVE/public/"
mv "$FAKE_LIVE/public/spark" "$FAKE_LIVE/spark"
mv "$base/shared/.env" "$work/staged-env"
mv "$base/shared/writable" "$work/staged-writable"
if FAKE_DUMP=broken run initialize-staging; then exit 1; fi
grep -q 'MySQL dump failed' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
if FAKE_CHANGED_DURING_DUMP=yes run initialize-staging; then exit 1; fi
grep -q 'changed after the snapshot' "$work/log"
[[ ! -L "$FAKE_LIVE" && ! -e "$base/shared/writable" ]]
grep -qx 'late write' "$FAKE_LIVE/writable/example"
printf 'preserve\n' > "$FAKE_LIVE/writable/example"
export FAKE_SIGNAL_LOG="$work/signals"
rc=0
FAKE_INTERRUPT=yes run initialize-staging || rc=$?
[[ "$rc" == 143 && "$(wc -l < "$FAKE_SIGNAL_LOG")" == 2 ]]
grep -q 'original staging directory restored' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
[[ ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
recovered=("$base"/recovery-*/writable/example)
[[ "${#recovered[@]}" == 1 && "$(cat "${recovered[0]}")" == preserve ]]
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 6 ]]
for snapshot in "${snapshots[@]}"; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
sha256sum -c "$work/production" >/dev/null
# Exercise the distinct production controller using only the localhost test fixtures and fake clients.
production_base="$HOME/.crm-deploy/production"
production_backup="$HOME/crm_backups/julia-vit-production"
mkdir -p "$production_base"/{releases,shared} "$production_backup"
production_old="$production_base/releases/original"
mv "$production" "$production_old"
mv "$production_old/.env" "$production_old/writable" "$production_base/shared/"
cp "$old/spark" "$production_old/spark"
ln -s "$production_base/shared/.env" "$production_old/.env"
ln -s "$production_base/shared/writable" "$production_old/writable"
ln -s "$production_old" "$production"
touch "$production_base/shared/backup.cnf"
cat > "$HOME/.config/julia-vit-crm/deploy.production.conf" <<CONFIG
CRM_TARGET=production
CRM_LAYOUT_VERIFIED=yes
CRM_WRITES_ENABLED=no
CRM_PHP=$work/bin/php
CRM_COMPOSER_PHAR=$HOME/composer.phar
CONFIG
run_fake_production() {
    FAKE_DB=kozer1234_julia_crm FAKE_LIVE="$production" FAKE_DOMAIN=crm.julia-vit-repetitor.ru FAKE_SCHEME=https \
        bash "$script" "$1" "$FAKE_SHA" "$digest" "$bundle" production > "$work/log" 2>&1
}
run_fake_production dry-run || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" == "$production_old" && -z "$(ls -A "$production_backup")" ]]
if run_fake_production release; then exit 1; fi
grep -q 'Write operations are disabled' "$work/log"
sed -i 's/CRM_WRITES_ENABLED=no/CRM_WRITES_ENABLED=yes/' "$HOME/.config/julia-vit-crm/deploy.production.conf"
if FAKE_HTTP_FAIL=yes run_fake_production release; then exit 1; fi
grep -q 'previous code restored' "$work/log"
[[ "$(realpath "$production")" == "$production_old" ]]
run_fake_production release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" != "$production_old" && -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" ]]
sha256sum -c "$work/production" >/dev/null
for snapshot in "$production_backup"/*; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
echo 'Deploy tests passed: repeated TERM rollback, recovery data, production separation, staging and synthetic production failures and releases.'
information_schema\nperformance_schema\nother_schema' rejected dry-run 'unexpected database'
FAKE_PRODUCTION_ACCESS=yes rejected dry-run 'can access the production database'
FAKE_BACKUP_UUID=wrong rejected dry-run 'Backup server does not match'
FAKE_UNSAFE_ENGINE=1 rejected dry-run 'All CRM tables must use InnoDB'
FAKE_PENDING=yes rejected release 'Pending migrations'
FAKE_DUMP=broken rejected release 'MySQL dump failed'
FAKE_DUMP=empty rejected release 'empty or incomplete'
run dry-run || { cat "$work/log"; exit 1; }
unchanged
[[ -z "$(ls -A "$backup")" ]]
FAKE_PENDING=yes run prepare-migration || { cat "$work/log"; exit 1; }
unchanged
grep -q 'pending=2026-01-01-000019' "$work/log"
prepared=$(sed -n 's/^Prepared release ID: //p' "$work/log")
[[ "$prepared" == "$FAKE_SHA".* && -f "$base/releases/$prepared/spark" ]]
grep -q "^prepared_release=$base/releases/$prepared$" "$backup"/*/manifest
FAKE_HTTP_FAIL=yes rejected release 'previous code restored'
FAKE_STALE_PHP=yes rejected release 'previous code restored'
run release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$FAKE_LIVE")" != "$old" ]]
[[ "$(realpath "$FAKE_LIVE/.env")" == "$base/shared/.env" ]]
[[ "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
shopt -s nullglob
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 4 ]]
for snapshot in "${snapshots[@]}"; do
    (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null)
    tar -tzf "$snapshot/code.tar.gz" > "$work/archive"
    if grep -Eq '^\./(\.env|writable)(/|$)' "$work/archive"; then exit 1; fi
done
# Start a fresh initial conversion from a plain directory after the ordinary deployment cases.
rm "$FAKE_LIVE"
mkdir -p "$FAKE_LIVE/public"
cp -a "$base/shared/.env" "$base/shared/writable" "$FAKE_LIVE/"
cp "$old/spark" "$old/public/index.php" "$FAKE_LIVE/public/"
mv "$FAKE_LIVE/public/spark" "$FAKE_LIVE/spark"
mv "$base/shared/.env" "$work/staged-env"
mv "$base/shared/writable" "$work/staged-writable"
if FAKE_DUMP=broken run initialize-staging; then exit 1; fi
grep -q 'MySQL dump failed' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
if FAKE_CHANGED_DURING_DUMP=yes run initialize-staging; then exit 1; fi
grep -q 'changed after the snapshot' "$work/log"
[[ ! -L "$FAKE_LIVE" && ! -e "$base/shared/writable" ]]
grep -qx 'late write' "$FAKE_LIVE/writable/example"
printf 'preserve\n' > "$FAKE_LIVE/writable/example"
export FAKE_SIGNAL_LOG="$work/signals"
rc=0
FAKE_INTERRUPT=yes run initialize-staging || rc=$?
[[ "$rc" == 143 && "$(wc -l < "$FAKE_SIGNAL_LOG")" == 2 ]]
grep -q 'original staging directory restored' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
[[ ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
recovered=("$base"/recovery-*/writable/example)
[[ "${#recovered[@]}" == 1 && "$(cat "${recovered[0]}")" == preserve ]]
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 6 ]]
for snapshot in "${snapshots[@]}"; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
sha256sum -c "$work/production" >/dev/null
# Exercise the distinct production controller using only the localhost test fixtures and fake clients.
production_base="$HOME/.crm-deploy/production"
production_backup="$HOME/crm_backups/julia-vit-production"
mkdir -p "$production_base"/{releases,shared} "$production_backup"
production_old="$production_base/releases/original"
mv "$production" "$production_old"
mv "$production_old/.env" "$production_old/writable" "$production_base/shared/"
cp "$old/spark" "$production_old/spark"
ln -s "$production_base/shared/.env" "$production_old/.env"
ln -s "$production_base/shared/writable" "$production_old/writable"
ln -s "$production_old" "$production"
touch "$production_base/shared/backup.cnf"
cat > "$HOME/.config/julia-vit-crm/deploy.production.conf" <<CONFIG
CRM_TARGET=production
CRM_LAYOUT_VERIFIED=yes
CRM_WRITES_ENABLED=no
CRM_PHP=$work/bin/php
CRM_COMPOSER_PHAR=$HOME/composer.phar
CONFIG
run_fake_production() {
    FAKE_DB=kozer1234_julia_crm FAKE_LIVE="$production" FAKE_DOMAIN=crm.julia-vit-repetitor.ru FAKE_SCHEME=https \
        bash "$script" "$1" "$FAKE_SHA" "$digest" "$bundle" production > "$work/log" 2>&1
}
run_fake_production dry-run || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" == "$production_old" && -z "$(ls -A "$production_backup")" ]]
if run_fake_production release; then exit 1; fi
grep -q 'Write operations are disabled' "$work/log"
sed -i 's/CRM_WRITES_ENABLED=no/CRM_WRITES_ENABLED=yes/' "$HOME/.config/julia-vit-crm/deploy.production.conf"
if FAKE_HTTP_FAIL=yes run_fake_production release; then exit 1; fi
grep -q 'previous code restored' "$work/log"
[[ "$(realpath "$production")" == "$production_old" ]]
run_fake_production release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" != "$production_old" && -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" ]]
sha256sum -c "$work/production" >/dev/null
for snapshot in "$production_backup"/*; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
echo 'Deploy tests passed: repeated TERM rollback, recovery data, production separation, staging and synthetic production failures and releases.'
information_schema\nperformance_schema\nother_schema' rejected dry-run 'unexpected database'
FAKE_PRODUCTION_ACCESS=yes rejected dry-run 'can access the production database'
FAKE_BACKUP_UUID=wrong rejected dry-run 'Backup server does not match'
FAKE_UNSAFE_ENGINE=1 rejected dry-run 'All CRM tables must use InnoDB'
FAKE_PENDING=yes rejected release 'Pending migrations'
FAKE_DUMP=broken rejected release 'MySQL dump failed'
FAKE_DUMP=empty rejected release 'empty or incomplete'
run dry-run || { cat "$work/log"; exit 1; }
unchanged
[[ -z "$(ls -A "$backup")" ]]
FAKE_PENDING=yes run prepare-migration || { cat "$work/log"; exit 1; }
unchanged
grep -q 'pending=2026-01-01-000019' "$work/log"
prepared=$(sed -n 's/^Prepared release ID: //p' "$work/log")
[[ "$prepared" == "$FAKE_SHA".* && -f "$base/releases/$prepared/spark" ]]
grep -q "^prepared_release=$base/releases/$prepared$" "$backup"/*/manifest
FAKE_HTTP_FAIL=yes rejected release 'previous code restored'
FAKE_STALE_PHP=yes rejected release 'previous code restored'
run release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$FAKE_LIVE")" != "$old" ]]
[[ "$(realpath "$FAKE_LIVE/.env")" == "$base/shared/.env" ]]
[[ "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
shopt -s nullglob
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 4 ]]
for snapshot in "${snapshots[@]}"; do
    (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null)
    tar -tzf "$snapshot/code.tar.gz" > "$work/archive"
    if grep -Eq '^\./(\.env|writable)(/|$)' "$work/archive"; then exit 1; fi
done
# Start a fresh initial conversion from a plain directory after the ordinary deployment cases.
rm "$FAKE_LIVE"
mkdir -p "$FAKE_LIVE/public"
cp -a "$base/shared/.env" "$base/shared/writable" "$FAKE_LIVE/"
cp "$old/spark" "$old/public/index.php" "$FAKE_LIVE/public/"
mv "$FAKE_LIVE/public/spark" "$FAKE_LIVE/spark"
mv "$base/shared/.env" "$work/staged-env"
mv "$base/shared/writable" "$work/staged-writable"
if FAKE_DUMP=broken run initialize-staging; then exit 1; fi
grep -q 'MySQL dump failed' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
if FAKE_CHANGED_DURING_DUMP=yes run initialize-staging; then exit 1; fi
grep -q 'changed after the snapshot' "$work/log"
[[ ! -L "$FAKE_LIVE" && ! -e "$base/shared/writable" ]]
grep -qx 'late write' "$FAKE_LIVE/writable/example"
printf 'preserve\n' > "$FAKE_LIVE/writable/example"
export FAKE_SIGNAL_LOG="$work/signals"
rc=0
FAKE_INTERRUPT=yes run initialize-staging || rc=$?
[[ "$rc" == 143 && "$(wc -l < "$FAKE_SIGNAL_LOG")" == 2 ]]
grep -q 'original staging directory restored' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
[[ ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
recovered=("$base"/recovery-*/writable/example)
[[ "${#recovered[@]}" == 1 && "$(cat "${recovered[0]}")" == preserve ]]
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 6 ]]
for snapshot in "${snapshots[@]}"; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
sha256sum -c "$work/production" >/dev/null
# Exercise the distinct production controller using only the localhost test fixtures and fake clients.
production_base="$HOME/.crm-deploy/production"
production_backup="$HOME/crm_backups/julia-vit-production"
mkdir -p "$production_base"/{releases,shared} "$production_backup"
production_old="$production_base/releases/original"
mv "$production" "$production_old"
mv "$production_old/.env" "$production_old/writable" "$production_base/shared/"
cp "$old/spark" "$production_old/spark"
ln -s "$production_base/shared/.env" "$production_old/.env"
ln -s "$production_base/shared/writable" "$production_old/writable"
ln -s "$production_old" "$production"
touch "$production_base/shared/backup.cnf"
cat > "$HOME/.config/julia-vit-crm/deploy.production.conf" <<CONFIG
CRM_TARGET=production
CRM_LAYOUT_VERIFIED=yes
CRM_WRITES_ENABLED=no
CRM_PHP=$work/bin/php
CRM_COMPOSER_PHAR=$HOME/composer.phar
CONFIG
run_fake_production() {
    FAKE_DB=kozer1234_julia_crm FAKE_LIVE="$production" FAKE_DOMAIN=crm.julia-vit-repetitor.ru FAKE_SCHEME=https \
        bash "$script" "$1" "$FAKE_SHA" "$digest" "$bundle" production > "$work/log" 2>&1
}
run_fake_production dry-run || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" == "$production_old" && -z "$(ls -A "$production_backup")" ]]
if run_fake_production release; then exit 1; fi
grep -q 'Write operations are disabled' "$work/log"
sed -i 's/CRM_WRITES_ENABLED=no/CRM_WRITES_ENABLED=yes/' "$HOME/.config/julia-vit-crm/deploy.production.conf"
if FAKE_HTTP_FAIL=yes run_fake_production release; then exit 1; fi
grep -q 'previous code restored' "$work/log"
[[ "$(realpath "$production")" == "$production_old" ]]
run_fake_production release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" != "$production_old" && -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" ]]
sha256sum -c "$work/production" >/dev/null
for snapshot in "$production_backup"/*; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
echo 'Deploy tests passed: repeated TERM rollback, recovery data, production separation, staging and synthetic production failures and releases.'
information_schema\\nperformance_schema\\nother_schema' rejected dry-run 'unexpected database'
FAKE_PRODUCTION_ACCESS=yes rejected dry-run 'can access the production database'
FAKE_UNSAFE_ENGINE=1 rejected dry-run 'All CRM tables must use InnoDB'
FAKE_PENDING=yes rejected release 'Pending migrations'
FAKE_DUMP=broken rejected release 'MySQL dump failed'
FAKE_DUMP=empty rejected release 'empty or incomplete'
run dry-run || { cat "$work/log"; exit 1; }
unchanged
[[ -z "$(ls -A "$backup")" ]]
FAKE_PENDING=yes run prepare-migration || { cat "$work/log"; exit 1; }
unchanged
grep -q 'pending=2026-01-01-000019' "$work/log"
prepared=$(sed -n 's/^Prepared release ID: //p' "$work/log")
[[ "$prepared" == "$FAKE_SHA".* && -f "$base/releases/$prepared/spark" ]]
grep -q "^prepared_release=$base/releases/$prepared$" "$backup"/*/manifest
FAKE_HTTP_FAIL=yes rejected release 'previous code restored'
FAKE_STALE_PHP=yes rejected release 'previous code restored'
run release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$FAKE_LIVE")" != "$old" ]]
[[ "$(realpath "$FAKE_LIVE/.env")" == "$base/shared/.env" ]]
[[ "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
shopt -s nullglob
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 4 ]]
for snapshot in "${snapshots[@]}"; do
    (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null)
    tar -tzf "$snapshot/code.tar.gz" > "$work/archive"
    if grep -Eq '^\./(\.env|writable)(/|$)' "$work/archive"; then exit 1; fi
done
# Start a fresh initial conversion from a plain directory after the ordinary deployment cases.
rm "$FAKE_LIVE"
mkdir -p "$FAKE_LIVE/public"
cp -a "$base/shared/.env" "$base/shared/writable" "$FAKE_LIVE/"
cp "$old/spark" "$old/public/index.php" "$FAKE_LIVE/public/"
mv "$FAKE_LIVE/public/spark" "$FAKE_LIVE/spark"
mv "$base/shared/.env" "$work/staged-env"
mv "$base/shared/writable" "$work/staged-writable"
if FAKE_DUMP=broken run initialize-staging; then exit 1; fi
grep -q 'MySQL dump failed' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
if FAKE_CHANGED_DURING_DUMP=yes run initialize-staging; then exit 1; fi
grep -q 'changed after the snapshot' "$work/log"
[[ ! -L "$FAKE_LIVE" && ! -e "$base/shared/writable" ]]
grep -qx 'late write' "$FAKE_LIVE/writable/example"
printf 'preserve\n' > "$FAKE_LIVE/writable/example"
export FAKE_SIGNAL_LOG="$work/signals"
rc=0
FAKE_INTERRUPT=yes run initialize-staging || rc=$?
[[ "$rc" == 143 && "$(wc -l < "$FAKE_SIGNAL_LOG")" == 2 ]]
grep -q 'original staging directory restored' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
[[ ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
recovered=("$base"/recovery-*/writable/example)
[[ "${#recovered[@]}" == 1 && "$(cat "${recovered[0]}")" == preserve ]]
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 6 ]]
for snapshot in "${snapshots[@]}"; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
sha256sum -c "$work/production" >/dev/null
# Exercise the distinct production controller using only the localhost test fixtures and fake clients.
production_base="$HOME/.crm-deploy/production"
production_backup="$HOME/crm_backups/julia-vit-production"
mkdir -p "$production_base"/{releases,shared} "$production_backup"
production_old="$production_base/releases/original"
mv "$production" "$production_old"
mv "$production_old/.env" "$production_old/writable" "$production_base/shared/"
cp "$old/spark" "$production_old/spark"
ln -s "$production_base/shared/.env" "$production_old/.env"
ln -s "$production_base/shared/writable" "$production_old/writable"
ln -s "$production_old" "$production"
touch "$production_base/shared/backup.cnf"
cat > "$HOME/.config/julia-vit-crm/deploy.production.conf" <<CONFIG
CRM_TARGET=production
CRM_LAYOUT_VERIFIED=yes
CRM_WRITES_ENABLED=no
CRM_PHP=$work/bin/php
CRM_COMPOSER_PHAR=$HOME/composer.phar
CONFIG
run_fake_production() {
    FAKE_DB=kozer1234_julia_crm FAKE_LIVE="$production" FAKE_DOMAIN=crm.julia-vit-repetitor.ru FAKE_SCHEME=https \
        bash "$script" "$1" "$FAKE_SHA" "$digest" "$bundle" production > "$work/log" 2>&1
}
run_fake_production dry-run || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" == "$production_old" && -z "$(ls -A "$production_backup")" ]]
if run_fake_production release; then exit 1; fi
grep -q 'Write operations are disabled' "$work/log"
sed -i 's/CRM_WRITES_ENABLED=no/CRM_WRITES_ENABLED=yes/' "$HOME/.config/julia-vit-crm/deploy.production.conf"
if FAKE_HTTP_FAIL=yes run_fake_production release; then exit 1; fi
grep -q 'previous code restored' "$work/log"
[[ "$(realpath "$production")" == "$production_old" ]]
run_fake_production release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" != "$production_old" && -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" ]]
sha256sum -c "$work/production" >/dev/null
for snapshot in "$production_backup"/*; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
echo 'Deploy tests passed: repeated TERM rollback, recovery data, production separation, staging and synthetic production failures and releases.'
information_schema\nperformance_schema\nother_schema' rejected dry-run 'unexpected database'
FAKE_PRODUCTION_ACCESS=yes rejected dry-run 'can access the production database'
FAKE_BACKUP_UUID=wrong rejected dry-run 'Backup server does not match'
FAKE_UNSAFE_ENGINE=1 rejected dry-run 'All CRM tables must use InnoDB'
FAKE_PENDING=yes rejected release 'Pending migrations'
FAKE_DUMP=broken rejected release 'MySQL dump failed'
FAKE_DUMP=empty rejected release 'empty or incomplete'
run dry-run || { cat "$work/log"; exit 1; }
unchanged
[[ -z "$(ls -A "$backup")" ]]
FAKE_PENDING=yes run prepare-migration || { cat "$work/log"; exit 1; }
unchanged
grep -q 'pending=2026-01-01-000019' "$work/log"
prepared=$(sed -n 's/^Prepared release ID: //p' "$work/log")
[[ "$prepared" == "$FAKE_SHA".* && -f "$base/releases/$prepared/spark" ]]
grep -q "^prepared_release=$base/releases/$prepared$" "$backup"/*/manifest
FAKE_HTTP_FAIL=yes rejected release 'previous code restored'
FAKE_STALE_PHP=yes rejected release 'previous code restored'
run release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$FAKE_LIVE")" != "$old" ]]
[[ "$(realpath "$FAKE_LIVE/.env")" == "$base/shared/.env" ]]
[[ "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
shopt -s nullglob
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 4 ]]
for snapshot in "${snapshots[@]}"; do
    (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null)
    tar -tzf "$snapshot/code.tar.gz" > "$work/archive"
    if grep -Eq '^\./(\.env|writable)(/|$)' "$work/archive"; then exit 1; fi
done
# Start a fresh initial conversion from a plain directory after the ordinary deployment cases.
rm "$FAKE_LIVE"
mkdir -p "$FAKE_LIVE/public"
cp -a "$base/shared/.env" "$base/shared/writable" "$FAKE_LIVE/"
cp "$old/spark" "$old/public/index.php" "$FAKE_LIVE/public/"
mv "$FAKE_LIVE/public/spark" "$FAKE_LIVE/spark"
mv "$base/shared/.env" "$work/staged-env"
mv "$base/shared/writable" "$work/staged-writable"
if FAKE_DUMP=broken run initialize-staging; then exit 1; fi
grep -q 'MySQL dump failed' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
if FAKE_CHANGED_DURING_DUMP=yes run initialize-staging; then exit 1; fi
grep -q 'changed after the snapshot' "$work/log"
[[ ! -L "$FAKE_LIVE" && ! -e "$base/shared/writable" ]]
grep -qx 'late write' "$FAKE_LIVE/writable/example"
printf 'preserve\n' > "$FAKE_LIVE/writable/example"
export FAKE_SIGNAL_LOG="$work/signals"
rc=0
FAKE_INTERRUPT=yes run initialize-staging || rc=$?
[[ "$rc" == 143 && "$(wc -l < "$FAKE_SIGNAL_LOG")" == 2 ]]
grep -q 'original staging directory restored' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
[[ ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
recovered=("$base"/recovery-*/writable/example)
[[ "${#recovered[@]}" == 1 && "$(cat "${recovered[0]}")" == preserve ]]
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 6 ]]
for snapshot in "${snapshots[@]}"; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
sha256sum -c "$work/production" >/dev/null
# Exercise the distinct production controller using only the localhost test fixtures and fake clients.
production_base="$HOME/.crm-deploy/production"
production_backup="$HOME/crm_backups/julia-vit-production"
mkdir -p "$production_base"/{releases,shared} "$production_backup"
production_old="$production_base/releases/original"
mv "$production" "$production_old"
mv "$production_old/.env" "$production_old/writable" "$production_base/shared/"
cp "$old/spark" "$production_old/spark"
ln -s "$production_base/shared/.env" "$production_old/.env"
ln -s "$production_base/shared/writable" "$production_old/writable"
ln -s "$production_old" "$production"
touch "$production_base/shared/backup.cnf"
cat > "$HOME/.config/julia-vit-crm/deploy.production.conf" <<CONFIG
CRM_TARGET=production
CRM_LAYOUT_VERIFIED=yes
CRM_WRITES_ENABLED=no
CRM_PHP=$work/bin/php
CRM_COMPOSER_PHAR=$HOME/composer.phar
CONFIG
run_fake_production() {
    FAKE_DB=kozer1234_julia_crm FAKE_LIVE="$production" FAKE_DOMAIN=crm.julia-vit-repetitor.ru FAKE_SCHEME=https \
        bash "$script" "$1" "$FAKE_SHA" "$digest" "$bundle" production > "$work/log" 2>&1
}
run_fake_production dry-run || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" == "$production_old" && -z "$(ls -A "$production_backup")" ]]
if run_fake_production release; then exit 1; fi
grep -q 'Write operations are disabled' "$work/log"
sed -i 's/CRM_WRITES_ENABLED=no/CRM_WRITES_ENABLED=yes/' "$HOME/.config/julia-vit-crm/deploy.production.conf"
if FAKE_HTTP_FAIL=yes run_fake_production release; then exit 1; fi
grep -q 'previous code restored' "$work/log"
[[ "$(realpath "$production")" == "$production_old" ]]
run_fake_production release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" != "$production_old" && -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" ]]
sha256sum -c "$work/production" >/dev/null
for snapshot in "$production_backup"/*; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
echo 'Deploy tests passed: repeated TERM rollback, recovery data, production separation, staging and synthetic production failures and releases.'
information_schema\nperformance_schema\nother_schema' rejected dry-run 'unexpected database'
FAKE_PRODUCTION_ACCESS=yes rejected dry-run 'can access the production database'
FAKE_BACKUP_UUID=wrong rejected dry-run 'Backup server does not match'
FAKE_UNSAFE_ENGINE=1 rejected dry-run 'All CRM tables must use InnoDB'
FAKE_PENDING=yes rejected release 'Pending migrations'
FAKE_DUMP=broken rejected release 'MySQL dump failed'
FAKE_DUMP=empty rejected release 'empty or incomplete'
run dry-run || { cat "$work/log"; exit 1; }
unchanged
[[ -z "$(ls -A "$backup")" ]]
FAKE_PENDING=yes run prepare-migration || { cat "$work/log"; exit 1; }
unchanged
grep -q 'pending=2026-01-01-000019' "$work/log"
prepared=$(sed -n 's/^Prepared release ID: //p' "$work/log")
[[ "$prepared" == "$FAKE_SHA".* && -f "$base/releases/$prepared/spark" ]]
grep -q "^prepared_release=$base/releases/$prepared$" "$backup"/*/manifest
FAKE_HTTP_FAIL=yes rejected release 'previous code restored'
FAKE_STALE_PHP=yes rejected release 'previous code restored'
run release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$FAKE_LIVE")" != "$old" ]]
[[ "$(realpath "$FAKE_LIVE/.env")" == "$base/shared/.env" ]]
[[ "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
shopt -s nullglob
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 4 ]]
for snapshot in "${snapshots[@]}"; do
    (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null)
    tar -tzf "$snapshot/code.tar.gz" > "$work/archive"
    if grep -Eq '^\./(\.env|writable)(/|$)' "$work/archive"; then exit 1; fi
done
# Start a fresh initial conversion from a plain directory after the ordinary deployment cases.
rm "$FAKE_LIVE"
mkdir -p "$FAKE_LIVE/public"
cp -a "$base/shared/.env" "$base/shared/writable" "$FAKE_LIVE/"
cp "$old/spark" "$old/public/index.php" "$FAKE_LIVE/public/"
mv "$FAKE_LIVE/public/spark" "$FAKE_LIVE/spark"
mv "$base/shared/.env" "$work/staged-env"
mv "$base/shared/writable" "$work/staged-writable"
if FAKE_DUMP=broken run initialize-staging; then exit 1; fi
grep -q 'MySQL dump failed' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
if FAKE_CHANGED_DURING_DUMP=yes run initialize-staging; then exit 1; fi
grep -q 'changed after the snapshot' "$work/log"
[[ ! -L "$FAKE_LIVE" && ! -e "$base/shared/writable" ]]
grep -qx 'late write' "$FAKE_LIVE/writable/example"
printf 'preserve\n' > "$FAKE_LIVE/writable/example"
export FAKE_SIGNAL_LOG="$work/signals"
rc=0
FAKE_INTERRUPT=yes run initialize-staging || rc=$?
[[ "$rc" == 143 && "$(wc -l < "$FAKE_SIGNAL_LOG")" == 2 ]]
grep -q 'original staging directory restored' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
[[ ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
recovered=("$base"/recovery-*/writable/example)
[[ "${#recovered[@]}" == 1 && "$(cat "${recovered[0]}")" == preserve ]]
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 6 ]]
for snapshot in "${snapshots[@]}"; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
sha256sum -c "$work/production" >/dev/null
# Exercise the distinct production controller using only the localhost test fixtures and fake clients.
production_base="$HOME/.crm-deploy/production"
production_backup="$HOME/crm_backups/julia-vit-production"
mkdir -p "$production_base"/{releases,shared} "$production_backup"
production_old="$production_base/releases/original"
mv "$production" "$production_old"
mv "$production_old/.env" "$production_old/writable" "$production_base/shared/"
cp "$old/spark" "$production_old/spark"
ln -s "$production_base/shared/.env" "$production_old/.env"
ln -s "$production_base/shared/writable" "$production_old/writable"
ln -s "$production_old" "$production"
touch "$production_base/shared/backup.cnf"
cat > "$HOME/.config/julia-vit-crm/deploy.production.conf" <<CONFIG
CRM_TARGET=production
CRM_LAYOUT_VERIFIED=yes
CRM_WRITES_ENABLED=no
CRM_PHP=$work/bin/php
CRM_COMPOSER_PHAR=$HOME/composer.phar
CONFIG
run_fake_production() {
    FAKE_DB=kozer1234_julia_crm FAKE_LIVE="$production" FAKE_DOMAIN=crm.julia-vit-repetitor.ru FAKE_SCHEME=https \
        bash "$script" "$1" "$FAKE_SHA" "$digest" "$bundle" production > "$work/log" 2>&1
}
run_fake_production dry-run || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" == "$production_old" && -z "$(ls -A "$production_backup")" ]]
if run_fake_production release; then exit 1; fi
grep -q 'Write operations are disabled' "$work/log"
sed -i 's/CRM_WRITES_ENABLED=no/CRM_WRITES_ENABLED=yes/' "$HOME/.config/julia-vit-crm/deploy.production.conf"
if FAKE_HTTP_FAIL=yes run_fake_production release; then exit 1; fi
grep -q 'previous code restored' "$work/log"
[[ "$(realpath "$production")" == "$production_old" ]]
run_fake_production release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" != "$production_old" && -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" ]]
sha256sum -c "$work/production" >/dev/null
for snapshot in "$production_backup"/*; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
echo 'Deploy tests passed: repeated TERM rollback, recovery data, production separation, staging and synthetic production failures and releases.'
information_schema\nperformance_schema\nother_schema' rejected dry-run 'unexpected database'
FAKE_PRODUCTION_ACCESS=yes rejected dry-run 'can access the production database'
FAKE_BACKUP_UUID=wrong rejected dry-run 'Backup server does not match'
FAKE_UNSAFE_ENGINE=1 rejected dry-run 'All CRM tables must use InnoDB'
FAKE_PENDING=yes rejected release 'Pending migrations'
FAKE_DUMP=broken rejected release 'MySQL dump failed'
FAKE_DUMP=empty rejected release 'empty or incomplete'
run dry-run || { cat "$work/log"; exit 1; }
unchanged
[[ -z "$(ls -A "$backup")" ]]
FAKE_PENDING=yes run prepare-migration || { cat "$work/log"; exit 1; }
unchanged
grep -q 'pending=2026-01-01-000019' "$work/log"
prepared=$(sed -n 's/^Prepared release ID: //p' "$work/log")
[[ "$prepared" == "$FAKE_SHA".* && -f "$base/releases/$prepared/spark" ]]
grep -q "^prepared_release=$base/releases/$prepared$" "$backup"/*/manifest
FAKE_HTTP_FAIL=yes rejected release 'previous code restored'
FAKE_STALE_PHP=yes rejected release 'previous code restored'
run release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$FAKE_LIVE")" != "$old" ]]
[[ "$(realpath "$FAKE_LIVE/.env")" == "$base/shared/.env" ]]
[[ "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
shopt -s nullglob
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 4 ]]
for snapshot in "${snapshots[@]}"; do
    (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null)
    tar -tzf "$snapshot/code.tar.gz" > "$work/archive"
    if grep -Eq '^\./(\.env|writable)(/|$)' "$work/archive"; then exit 1; fi
done
# Start a fresh initial conversion from a plain directory after the ordinary deployment cases.
rm "$FAKE_LIVE"
mkdir -p "$FAKE_LIVE/public"
cp -a "$base/shared/.env" "$base/shared/writable" "$FAKE_LIVE/"
cp "$old/spark" "$old/public/index.php" "$FAKE_LIVE/public/"
mv "$FAKE_LIVE/public/spark" "$FAKE_LIVE/spark"
mv "$base/shared/.env" "$work/staged-env"
mv "$base/shared/writable" "$work/staged-writable"
if FAKE_DUMP=broken run initialize-staging; then exit 1; fi
grep -q 'MySQL dump failed' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
if FAKE_CHANGED_DURING_DUMP=yes run initialize-staging; then exit 1; fi
grep -q 'changed after the snapshot' "$work/log"
[[ ! -L "$FAKE_LIVE" && ! -e "$base/shared/writable" ]]
grep -qx 'late write' "$FAKE_LIVE/writable/example"
printf 'preserve\n' > "$FAKE_LIVE/writable/example"
export FAKE_SIGNAL_LOG="$work/signals"
rc=0
FAKE_INTERRUPT=yes run initialize-staging || rc=$?
[[ "$rc" == 143 && "$(wc -l < "$FAKE_SIGNAL_LOG")" == 2 ]]
grep -q 'original staging directory restored' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
[[ ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
recovered=("$base"/recovery-*/writable/example)
[[ "${#recovered[@]}" == 1 && "$(cat "${recovered[0]}")" == preserve ]]
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 6 ]]
for snapshot in "${snapshots[@]}"; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
sha256sum -c "$work/production" >/dev/null
# Exercise the distinct production controller using only the localhost test fixtures and fake clients.
production_base="$HOME/.crm-deploy/production"
production_backup="$HOME/crm_backups/julia-vit-production"
mkdir -p "$production_base"/{releases,shared} "$production_backup"
production_old="$production_base/releases/original"
mv "$production" "$production_old"
mv "$production_old/.env" "$production_old/writable" "$production_base/shared/"
cp "$old/spark" "$production_old/spark"
ln -s "$production_base/shared/.env" "$production_old/.env"
ln -s "$production_base/shared/writable" "$production_old/writable"
ln -s "$production_old" "$production"
touch "$production_base/shared/backup.cnf"
cat > "$HOME/.config/julia-vit-crm/deploy.production.conf" <<CONFIG
CRM_TARGET=production
CRM_LAYOUT_VERIFIED=yes
CRM_WRITES_ENABLED=no
CRM_PHP=$work/bin/php
CRM_COMPOSER_PHAR=$HOME/composer.phar
CONFIG
run_fake_production() {
    FAKE_DB=kozer1234_julia_crm FAKE_LIVE="$production" FAKE_DOMAIN=crm.julia-vit-repetitor.ru FAKE_SCHEME=https \
        bash "$script" "$1" "$FAKE_SHA" "$digest" "$bundle" production > "$work/log" 2>&1
}
run_fake_production dry-run || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" == "$production_old" && -z "$(ls -A "$production_backup")" ]]
if run_fake_production release; then exit 1; fi
grep -q 'Write operations are disabled' "$work/log"
sed -i 's/CRM_WRITES_ENABLED=no/CRM_WRITES_ENABLED=yes/' "$HOME/.config/julia-vit-crm/deploy.production.conf"
if FAKE_HTTP_FAIL=yes run_fake_production release; then exit 1; fi
grep -q 'previous code restored' "$work/log"
[[ "$(realpath "$production")" == "$production_old" ]]
run_fake_production release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" != "$production_old" && -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" ]]
sha256sum -c "$work/production" >/dev/null
for snapshot in "$production_backup"/*; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
echo 'Deploy tests passed: repeated TERM rollback, recovery data, production separation, staging and synthetic production failures and releases.'
information_schema\nperformance_schema\nother_schema' rejected dry-run 'unexpected database'
FAKE_PRODUCTION_ACCESS=yes rejected dry-run 'can access the production database'
FAKE_PENDING=yes rejected release 'Pending migrations'
FAKE_DUMP=broken rejected release 'MySQL dump failed'
FAKE_DUMP=empty rejected release 'empty or incomplete'
run dry-run || { cat "$work/log"; exit 1; }
unchanged
[[ -z "$(ls -A "$backup")" ]]
FAKE_PENDING=yes run prepare-migration || { cat "$work/log"; exit 1; }
unchanged
grep -q 'pending=2026-01-01-000019' "$work/log"
prepared=$(sed -n 's/^Prepared release ID: //p' "$work/log")
[[ "$prepared" == "$FAKE_SHA".* && -f "$base/releases/$prepared/spark" ]]
grep -q "^prepared_release=$base/releases/$prepared$" "$backup"/*/manifest
FAKE_HTTP_FAIL=yes rejected release 'previous code restored'
FAKE_STALE_PHP=yes rejected release 'previous code restored'
run release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$FAKE_LIVE")" != "$old" ]]
[[ "$(realpath "$FAKE_LIVE/.env")" == "$base/shared/.env" ]]
[[ "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
shopt -s nullglob
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 4 ]]
for snapshot in "${snapshots[@]}"; do
    (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null)
    tar -tzf "$snapshot/code.tar.gz" > "$work/archive"
    if grep -Eq '^\./(\.env|writable)(/|$)' "$work/archive"; then exit 1; fi
done
# Start a fresh initial conversion from a plain directory after the ordinary deployment cases.
rm "$FAKE_LIVE"
mkdir -p "$FAKE_LIVE/public"
cp -a "$base/shared/.env" "$base/shared/writable" "$FAKE_LIVE/"
cp "$old/spark" "$old/public/index.php" "$FAKE_LIVE/public/"
mv "$FAKE_LIVE/public/spark" "$FAKE_LIVE/spark"
mv "$base/shared/.env" "$work/staged-env"
mv "$base/shared/writable" "$work/staged-writable"
if FAKE_DUMP=broken run initialize-staging; then exit 1; fi
grep -q 'MySQL dump failed' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
if FAKE_CHANGED_DURING_DUMP=yes run initialize-staging; then exit 1; fi
grep -q 'changed after the snapshot' "$work/log"
[[ ! -L "$FAKE_LIVE" && ! -e "$base/shared/writable" ]]
grep -qx 'late write' "$FAKE_LIVE/writable/example"
printf 'preserve\n' > "$FAKE_LIVE/writable/example"
export FAKE_SIGNAL_LOG="$work/signals"
rc=0
FAKE_INTERRUPT=yes run initialize-staging || rc=$?
[[ "$rc" == 143 && "$(wc -l < "$FAKE_SIGNAL_LOG")" == 2 ]]
grep -q 'original staging directory restored' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
[[ ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
recovered=("$base"/recovery-*/writable/example)
[[ "${#recovered[@]}" == 1 && "$(cat "${recovered[0]}")" == preserve ]]
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 6 ]]
for snapshot in "${snapshots[@]}"; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
sha256sum -c "$work/production" >/dev/null
# Exercise the distinct production controller using only the localhost test fixtures and fake clients.
production_base="$HOME/.crm-deploy/production"
production_backup="$HOME/crm_backups/julia-vit-production"
mkdir -p "$production_base"/{releases,shared} "$production_backup"
production_old="$production_base/releases/original"
mv "$production" "$production_old"
mv "$production_old/.env" "$production_old/writable" "$production_base/shared/"
cp "$old/spark" "$production_old/spark"
ln -s "$production_base/shared/.env" "$production_old/.env"
ln -s "$production_base/shared/writable" "$production_old/writable"
ln -s "$production_old" "$production"
touch "$production_base/shared/backup.cnf"
cat > "$HOME/.config/julia-vit-crm/deploy.production.conf" <<CONFIG
CRM_TARGET=production
CRM_LAYOUT_VERIFIED=yes
CRM_WRITES_ENABLED=no
CRM_PHP=$work/bin/php
CRM_COMPOSER_PHAR=$HOME/composer.phar
CONFIG
run_fake_production() {
    FAKE_DB=kozer1234_julia_crm FAKE_LIVE="$production" FAKE_DOMAIN=crm.julia-vit-repetitor.ru FAKE_SCHEME=https \
        bash "$script" "$1" "$FAKE_SHA" "$digest" "$bundle" production > "$work/log" 2>&1
}
run_fake_production dry-run || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" == "$production_old" && -z "$(ls -A "$production_backup")" ]]
if run_fake_production release; then exit 1; fi
grep -q 'Write operations are disabled' "$work/log"
sed -i 's/CRM_WRITES_ENABLED=no/CRM_WRITES_ENABLED=yes/' "$HOME/.config/julia-vit-crm/deploy.production.conf"
if FAKE_HTTP_FAIL=yes run_fake_production release; then exit 1; fi
grep -q 'previous code restored' "$work/log"
[[ "$(realpath "$production")" == "$production_old" ]]
run_fake_production release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" != "$production_old" && -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" ]]
sha256sum -c "$work/production" >/dev/null
for snapshot in "$production_backup"/*; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
echo 'Deploy tests passed: repeated TERM rollback, recovery data, production separation, staging and synthetic production failures and releases.'
information_schema\nperformance_schema\nother_schema' rejected dry-run 'unexpected database'
FAKE_PRODUCTION_ACCESS=yes rejected dry-run 'can access the production database'
FAKE_BACKUP_UUID=wrong rejected dry-run 'Backup server does not match'
FAKE_UNSAFE_ENGINE=1 rejected dry-run 'All CRM tables must use InnoDB'
FAKE_PENDING=yes rejected release 'Pending migrations'
FAKE_DUMP=broken rejected release 'MySQL dump failed'
FAKE_DUMP=empty rejected release 'empty or incomplete'
run dry-run || { cat "$work/log"; exit 1; }
unchanged
[[ -z "$(ls -A "$backup")" ]]
FAKE_PENDING=yes run prepare-migration || { cat "$work/log"; exit 1; }
unchanged
grep -q 'pending=2026-01-01-000019' "$work/log"
prepared=$(sed -n 's/^Prepared release ID: //p' "$work/log")
[[ "$prepared" == "$FAKE_SHA".* && -f "$base/releases/$prepared/spark" ]]
grep -q "^prepared_release=$base/releases/$prepared$" "$backup"/*/manifest
FAKE_HTTP_FAIL=yes rejected release 'previous code restored'
FAKE_STALE_PHP=yes rejected release 'previous code restored'
run release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$FAKE_LIVE")" != "$old" ]]
[[ "$(realpath "$FAKE_LIVE/.env")" == "$base/shared/.env" ]]
[[ "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
shopt -s nullglob
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 4 ]]
for snapshot in "${snapshots[@]}"; do
    (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null)
    tar -tzf "$snapshot/code.tar.gz" > "$work/archive"
    if grep -Eq '^\./(\.env|writable)(/|$)' "$work/archive"; then exit 1; fi
done
# Start a fresh initial conversion from a plain directory after the ordinary deployment cases.
rm "$FAKE_LIVE"
mkdir -p "$FAKE_LIVE/public"
cp -a "$base/shared/.env" "$base/shared/writable" "$FAKE_LIVE/"
cp "$old/spark" "$old/public/index.php" "$FAKE_LIVE/public/"
mv "$FAKE_LIVE/public/spark" "$FAKE_LIVE/spark"
mv "$base/shared/.env" "$work/staged-env"
mv "$base/shared/writable" "$work/staged-writable"
if FAKE_DUMP=broken run initialize-staging; then exit 1; fi
grep -q 'MySQL dump failed' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
if FAKE_CHANGED_DURING_DUMP=yes run initialize-staging; then exit 1; fi
grep -q 'changed after the snapshot' "$work/log"
[[ ! -L "$FAKE_LIVE" && ! -e "$base/shared/writable" ]]
grep -qx 'late write' "$FAKE_LIVE/writable/example"
printf 'preserve\n' > "$FAKE_LIVE/writable/example"
export FAKE_SIGNAL_LOG="$work/signals"
rc=0
FAKE_INTERRUPT=yes run initialize-staging || rc=$?
[[ "$rc" == 143 && "$(wc -l < "$FAKE_SIGNAL_LOG")" == 2 ]]
grep -q 'original staging directory restored' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
[[ ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
recovered=("$base"/recovery-*/writable/example)
[[ "${#recovered[@]}" == 1 && "$(cat "${recovered[0]}")" == preserve ]]
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 6 ]]
for snapshot in "${snapshots[@]}"; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
sha256sum -c "$work/production" >/dev/null
# Exercise the distinct production controller using only the localhost test fixtures and fake clients.
production_base="$HOME/.crm-deploy/production"
production_backup="$HOME/crm_backups/julia-vit-production"
mkdir -p "$production_base"/{releases,shared} "$production_backup"
production_old="$production_base/releases/original"
mv "$production" "$production_old"
mv "$production_old/.env" "$production_old/writable" "$production_base/shared/"
cp "$old/spark" "$production_old/spark"
ln -s "$production_base/shared/.env" "$production_old/.env"
ln -s "$production_base/shared/writable" "$production_old/writable"
ln -s "$production_old" "$production"
touch "$production_base/shared/backup.cnf"
cat > "$HOME/.config/julia-vit-crm/deploy.production.conf" <<CONFIG
CRM_TARGET=production
CRM_LAYOUT_VERIFIED=yes
CRM_WRITES_ENABLED=no
CRM_PHP=$work/bin/php
CRM_COMPOSER_PHAR=$HOME/composer.phar
CONFIG
run_fake_production() {
    FAKE_DB=kozer1234_julia_crm FAKE_LIVE="$production" FAKE_DOMAIN=crm.julia-vit-repetitor.ru FAKE_SCHEME=https \
        bash "$script" "$1" "$FAKE_SHA" "$digest" "$bundle" production > "$work/log" 2>&1
}
run_fake_production dry-run || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" == "$production_old" && -z "$(ls -A "$production_backup")" ]]
if run_fake_production release; then exit 1; fi
grep -q 'Write operations are disabled' "$work/log"
sed -i 's/CRM_WRITES_ENABLED=no/CRM_WRITES_ENABLED=yes/' "$HOME/.config/julia-vit-crm/deploy.production.conf"
if FAKE_HTTP_FAIL=yes run_fake_production release; then exit 1; fi
grep -q 'previous code restored' "$work/log"
[[ "$(realpath "$production")" == "$production_old" ]]
run_fake_production release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" != "$production_old" && -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" ]]
sha256sum -c "$work/production" >/dev/null
for snapshot in "$production_backup"/*; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
echo 'Deploy tests passed: repeated TERM rollback, recovery data, production separation, staging and synthetic production failures and releases.'
information_schema\nperformance_schema\nother_schema' rejected dry-run 'unexpected database'
FAKE_PRODUCTION_ACCESS=yes rejected dry-run 'can access the production database'
FAKE_BACKUP_UUID=wrong rejected dry-run 'Backup server does not match'
FAKE_UNSAFE_ENGINE=1 rejected dry-run 'All CRM tables must use InnoDB'
FAKE_PENDING=yes rejected release 'Pending migrations'
FAKE_DUMP=broken rejected release 'MySQL dump failed'
FAKE_DUMP=empty rejected release 'empty or incomplete'
run dry-run || { cat "$work/log"; exit 1; }
unchanged
[[ -z "$(ls -A "$backup")" ]]
FAKE_PENDING=yes run prepare-migration || { cat "$work/log"; exit 1; }
unchanged
grep -q 'pending=2026-01-01-000019' "$work/log"
prepared=$(sed -n 's/^Prepared release ID: //p' "$work/log")
[[ "$prepared" == "$FAKE_SHA".* && -f "$base/releases/$prepared/spark" ]]
grep -q "^prepared_release=$base/releases/$prepared$" "$backup"/*/manifest
FAKE_HTTP_FAIL=yes rejected release 'previous code restored'
FAKE_STALE_PHP=yes rejected release 'previous code restored'
run release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$FAKE_LIVE")" != "$old" ]]
[[ "$(realpath "$FAKE_LIVE/.env")" == "$base/shared/.env" ]]
[[ "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
shopt -s nullglob
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 4 ]]
for snapshot in "${snapshots[@]}"; do
    (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null)
    tar -tzf "$snapshot/code.tar.gz" > "$work/archive"
    if grep -Eq '^\./(\.env|writable)(/|$)' "$work/archive"; then exit 1; fi
done
# Start a fresh initial conversion from a plain directory after the ordinary deployment cases.
rm "$FAKE_LIVE"
mkdir -p "$FAKE_LIVE/public"
cp -a "$base/shared/.env" "$base/shared/writable" "$FAKE_LIVE/"
cp "$old/spark" "$old/public/index.php" "$FAKE_LIVE/public/"
mv "$FAKE_LIVE/public/spark" "$FAKE_LIVE/spark"
mv "$base/shared/.env" "$work/staged-env"
mv "$base/shared/writable" "$work/staged-writable"
if FAKE_DUMP=broken run initialize-staging; then exit 1; fi
grep -q 'MySQL dump failed' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
if FAKE_CHANGED_DURING_DUMP=yes run initialize-staging; then exit 1; fi
grep -q 'changed after the snapshot' "$work/log"
[[ ! -L "$FAKE_LIVE" && ! -e "$base/shared/writable" ]]
grep -qx 'late write' "$FAKE_LIVE/writable/example"
printf 'preserve\n' > "$FAKE_LIVE/writable/example"
export FAKE_SIGNAL_LOG="$work/signals"
rc=0
FAKE_INTERRUPT=yes run initialize-staging || rc=$?
[[ "$rc" == 143 && "$(wc -l < "$FAKE_SIGNAL_LOG")" == 2 ]]
grep -q 'original staging directory restored' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
[[ ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
recovered=("$base"/recovery-*/writable/example)
[[ "${#recovered[@]}" == 1 && "$(cat "${recovered[0]}")" == preserve ]]
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 6 ]]
for snapshot in "${snapshots[@]}"; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
sha256sum -c "$work/production" >/dev/null
# Exercise the distinct production controller using only the localhost test fixtures and fake clients.
production_base="$HOME/.crm-deploy/production"
production_backup="$HOME/crm_backups/julia-vit-production"
mkdir -p "$production_base"/{releases,shared} "$production_backup"
production_old="$production_base/releases/original"
mv "$production" "$production_old"
mv "$production_old/.env" "$production_old/writable" "$production_base/shared/"
cp "$old/spark" "$production_old/spark"
ln -s "$production_base/shared/.env" "$production_old/.env"
ln -s "$production_base/shared/writable" "$production_old/writable"
ln -s "$production_old" "$production"
touch "$production_base/shared/backup.cnf"
cat > "$HOME/.config/julia-vit-crm/deploy.production.conf" <<CONFIG
CRM_TARGET=production
CRM_LAYOUT_VERIFIED=yes
CRM_WRITES_ENABLED=no
CRM_PHP=$work/bin/php
CRM_COMPOSER_PHAR=$HOME/composer.phar
CONFIG
run_fake_production() {
    FAKE_DB=kozer1234_julia_crm FAKE_LIVE="$production" FAKE_DOMAIN=crm.julia-vit-repetitor.ru FAKE_SCHEME=https \
        bash "$script" "$1" "$FAKE_SHA" "$digest" "$bundle" production > "$work/log" 2>&1
}
run_fake_production dry-run || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" == "$production_old" && -z "$(ls -A "$production_backup")" ]]
if run_fake_production release; then exit 1; fi
grep -q 'Write operations are disabled' "$work/log"
sed -i 's/CRM_WRITES_ENABLED=no/CRM_WRITES_ENABLED=yes/' "$HOME/.config/julia-vit-crm/deploy.production.conf"
if FAKE_HTTP_FAIL=yes run_fake_production release; then exit 1; fi
grep -q 'previous code restored' "$work/log"
[[ "$(realpath "$production")" == "$production_old" ]]
run_fake_production release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" != "$production_old" && -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" ]]
sha256sum -c "$work/production" >/dev/null
for snapshot in "$production_backup"/*; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
echo 'Deploy tests passed: repeated TERM rollback, recovery data, production separation, staging and synthetic production failures and releases.'
information_schema\nperformance_schema\nother_schema' rejected dry-run 'unexpected database'
FAKE_PRODUCTION_ACCESS=yes rejected dry-run 'can access the production database'
FAKE_BACKUP_UUID=wrong rejected dry-run 'Backup server does not match'
FAKE_UNSAFE_ENGINE=1 rejected dry-run 'All CRM tables must use InnoDB'
FAKE_PENDING=yes rejected release 'Pending migrations'
FAKE_DUMP=broken rejected release 'MySQL dump failed'
FAKE_DUMP=empty rejected release 'empty or incomplete'
run dry-run || { cat "$work/log"; exit 1; }
unchanged
[[ -z "$(ls -A "$backup")" ]]
FAKE_PENDING=yes run prepare-migration || { cat "$work/log"; exit 1; }
unchanged
grep -q 'pending=2026-01-01-000019' "$work/log"
prepared=$(sed -n 's/^Prepared release ID: //p' "$work/log")
[[ "$prepared" == "$FAKE_SHA".* && -f "$base/releases/$prepared/spark" ]]
grep -q "^prepared_release=$base/releases/$prepared$" "$backup"/*/manifest
FAKE_HTTP_FAIL=yes rejected release 'previous code restored'
FAKE_STALE_PHP=yes rejected release 'previous code restored'
run release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$FAKE_LIVE")" != "$old" ]]
[[ "$(realpath "$FAKE_LIVE/.env")" == "$base/shared/.env" ]]
[[ "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
shopt -s nullglob
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 4 ]]
for snapshot in "${snapshots[@]}"; do
    (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null)
    tar -tzf "$snapshot/code.tar.gz" > "$work/archive"
    if grep -Eq '^\./(\.env|writable)(/|$)' "$work/archive"; then exit 1; fi
done
# Start a fresh initial conversion from a plain directory after the ordinary deployment cases.
rm "$FAKE_LIVE"
mkdir -p "$FAKE_LIVE/public"
cp -a "$base/shared/.env" "$base/shared/writable" "$FAKE_LIVE/"
cp "$old/spark" "$old/public/index.php" "$FAKE_LIVE/public/"
mv "$FAKE_LIVE/public/spark" "$FAKE_LIVE/spark"
mv "$base/shared/.env" "$work/staged-env"
mv "$base/shared/writable" "$work/staged-writable"
if FAKE_DUMP=broken run initialize-staging; then exit 1; fi
grep -q 'MySQL dump failed' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
if FAKE_CHANGED_DURING_DUMP=yes run initialize-staging; then exit 1; fi
grep -q 'changed after the snapshot' "$work/log"
[[ ! -L "$FAKE_LIVE" && ! -e "$base/shared/writable" ]]
grep -qx 'late write' "$FAKE_LIVE/writable/example"
printf 'preserve\n' > "$FAKE_LIVE/writable/example"
export FAKE_SIGNAL_LOG="$work/signals"
rc=0
FAKE_INTERRUPT=yes run initialize-staging || rc=$?
[[ "$rc" == 143 && "$(wc -l < "$FAKE_SIGNAL_LOG")" == 2 ]]
grep -q 'original staging directory restored' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
[[ ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
recovered=("$base"/recovery-*/writable/example)
[[ "${#recovered[@]}" == 1 && "$(cat "${recovered[0]}")" == preserve ]]
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 6 ]]
for snapshot in "${snapshots[@]}"; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
sha256sum -c "$work/production" >/dev/null
# Exercise the distinct production controller using only the localhost test fixtures and fake clients.
production_base="$HOME/.crm-deploy/production"
production_backup="$HOME/crm_backups/julia-vit-production"
mkdir -p "$production_base"/{releases,shared} "$production_backup"
production_old="$production_base/releases/original"
mv "$production" "$production_old"
mv "$production_old/.env" "$production_old/writable" "$production_base/shared/"
cp "$old/spark" "$production_old/spark"
ln -s "$production_base/shared/.env" "$production_old/.env"
ln -s "$production_base/shared/writable" "$production_old/writable"
ln -s "$production_old" "$production"
touch "$production_base/shared/backup.cnf"
cat > "$HOME/.config/julia-vit-crm/deploy.production.conf" <<CONFIG
CRM_TARGET=production
CRM_LAYOUT_VERIFIED=yes
CRM_WRITES_ENABLED=no
CRM_PHP=$work/bin/php
CRM_COMPOSER_PHAR=$HOME/composer.phar
CONFIG
run_fake_production() {
    FAKE_DB=kozer1234_julia_crm FAKE_LIVE="$production" FAKE_DOMAIN=crm.julia-vit-repetitor.ru FAKE_SCHEME=https \
        bash "$script" "$1" "$FAKE_SHA" "$digest" "$bundle" production > "$work/log" 2>&1
}
run_fake_production dry-run || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" == "$production_old" && -z "$(ls -A "$production_backup")" ]]
if run_fake_production release; then exit 1; fi
grep -q 'Write operations are disabled' "$work/log"
sed -i 's/CRM_WRITES_ENABLED=no/CRM_WRITES_ENABLED=yes/' "$HOME/.config/julia-vit-crm/deploy.production.conf"
if FAKE_HTTP_FAIL=yes run_fake_production release; then exit 1; fi
grep -q 'previous code restored' "$work/log"
[[ "$(realpath "$production")" == "$production_old" ]]
run_fake_production release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" != "$production_old" && -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" ]]
sha256sum -c "$work/production" >/dev/null
for snapshot in "$production_backup"/*; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
echo 'Deploy tests passed: repeated TERM rollback, recovery data, production separation, staging and synthetic production failures and releases.'
information_schema\\nperformance_schema\\nother_schema' rejected dry-run 'unexpected database'
FAKE_PRODUCTION_ACCESS=yes rejected dry-run 'can access the production database'
FAKE_UNSAFE_ENGINE=1 rejected dry-run 'All CRM tables must use InnoDB'
FAKE_PENDING=yes rejected release 'Pending migrations'
FAKE_DUMP=broken rejected release 'MySQL dump failed'
FAKE_DUMP=empty rejected release 'empty or incomplete'
run dry-run || { cat "$work/log"; exit 1; }
unchanged
[[ -z "$(ls -A "$backup")" ]]
FAKE_PENDING=yes run prepare-migration || { cat "$work/log"; exit 1; }
unchanged
grep -q 'pending=2026-01-01-000019' "$work/log"
prepared=$(sed -n 's/^Prepared release ID: //p' "$work/log")
[[ "$prepared" == "$FAKE_SHA".* && -f "$base/releases/$prepared/spark" ]]
grep -q "^prepared_release=$base/releases/$prepared$" "$backup"/*/manifest
FAKE_HTTP_FAIL=yes rejected release 'previous code restored'
FAKE_STALE_PHP=yes rejected release 'previous code restored'
run release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$FAKE_LIVE")" != "$old" ]]
[[ "$(realpath "$FAKE_LIVE/.env")" == "$base/shared/.env" ]]
[[ "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
shopt -s nullglob
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 4 ]]
for snapshot in "${snapshots[@]}"; do
    (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null)
    tar -tzf "$snapshot/code.tar.gz" > "$work/archive"
    if grep -Eq '^\./(\.env|writable)(/|$)' "$work/archive"; then exit 1; fi
done
# Start a fresh initial conversion from a plain directory after the ordinary deployment cases.
rm "$FAKE_LIVE"
mkdir -p "$FAKE_LIVE/public"
cp -a "$base/shared/.env" "$base/shared/writable" "$FAKE_LIVE/"
cp "$old/spark" "$old/public/index.php" "$FAKE_LIVE/public/"
mv "$FAKE_LIVE/public/spark" "$FAKE_LIVE/spark"
mv "$base/shared/.env" "$work/staged-env"
mv "$base/shared/writable" "$work/staged-writable"
if FAKE_DUMP=broken run initialize-staging; then exit 1; fi
grep -q 'MySQL dump failed' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
if FAKE_CHANGED_DURING_DUMP=yes run initialize-staging; then exit 1; fi
grep -q 'changed after the snapshot' "$work/log"
[[ ! -L "$FAKE_LIVE" && ! -e "$base/shared/writable" ]]
grep -qx 'late write' "$FAKE_LIVE/writable/example"
printf 'preserve\n' > "$FAKE_LIVE/writable/example"
export FAKE_SIGNAL_LOG="$work/signals"
rc=0
FAKE_INTERRUPT=yes run initialize-staging || rc=$?
[[ "$rc" == 143 && "$(wc -l < "$FAKE_SIGNAL_LOG")" == 2 ]]
grep -q 'original staging directory restored' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
[[ ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
recovered=("$base"/recovery-*/writable/example)
[[ "${#recovered[@]}" == 1 && "$(cat "${recovered[0]}")" == preserve ]]
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 6 ]]
for snapshot in "${snapshots[@]}"; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
sha256sum -c "$work/production" >/dev/null
# Exercise the distinct production controller using only the localhost test fixtures and fake clients.
production_base="$HOME/.crm-deploy/production"
production_backup="$HOME/crm_backups/julia-vit-production"
mkdir -p "$production_base"/{releases,shared} "$production_backup"
production_old="$production_base/releases/original"
mv "$production" "$production_old"
mv "$production_old/.env" "$production_old/writable" "$production_base/shared/"
cp "$old/spark" "$production_old/spark"
ln -s "$production_base/shared/.env" "$production_old/.env"
ln -s "$production_base/shared/writable" "$production_old/writable"
ln -s "$production_old" "$production"
touch "$production_base/shared/backup.cnf"
cat > "$HOME/.config/julia-vit-crm/deploy.production.conf" <<CONFIG
CRM_TARGET=production
CRM_LAYOUT_VERIFIED=yes
CRM_WRITES_ENABLED=no
CRM_PHP=$work/bin/php
CRM_COMPOSER_PHAR=$HOME/composer.phar
CONFIG
run_fake_production() {
    FAKE_DB=kozer1234_julia_crm FAKE_LIVE="$production" FAKE_DOMAIN=crm.julia-vit-repetitor.ru FAKE_SCHEME=https \
        bash "$script" "$1" "$FAKE_SHA" "$digest" "$bundle" production > "$work/log" 2>&1
}
run_fake_production dry-run || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" == "$production_old" && -z "$(ls -A "$production_backup")" ]]
if run_fake_production release; then exit 1; fi
grep -q 'Write operations are disabled' "$work/log"
sed -i 's/CRM_WRITES_ENABLED=no/CRM_WRITES_ENABLED=yes/' "$HOME/.config/julia-vit-crm/deploy.production.conf"
if FAKE_HTTP_FAIL=yes run_fake_production release; then exit 1; fi
grep -q 'previous code restored' "$work/log"
[[ "$(realpath "$production")" == "$production_old" ]]
run_fake_production release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" != "$production_old" && -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" ]]
sha256sum -c "$work/production" >/dev/null
for snapshot in "$production_backup"/*; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
echo 'Deploy tests passed: repeated TERM rollback, recovery data, production separation, staging and synthetic production failures and releases.'
information_schema\nperformance_schema\nother_schema' rejected dry-run 'unexpected database'
FAKE_PRODUCTION_ACCESS=yes rejected dry-run 'can access the production database'
FAKE_BACKUP_UUID=wrong rejected dry-run 'Backup server does not match'
FAKE_UNSAFE_ENGINE=1 rejected dry-run 'All CRM tables must use InnoDB'
FAKE_PENDING=yes rejected release 'Pending migrations'
FAKE_DUMP=broken rejected release 'MySQL dump failed'
FAKE_DUMP=empty rejected release 'empty or incomplete'
run dry-run || { cat "$work/log"; exit 1; }
unchanged
[[ -z "$(ls -A "$backup")" ]]
FAKE_PENDING=yes run prepare-migration || { cat "$work/log"; exit 1; }
unchanged
grep -q 'pending=2026-01-01-000019' "$work/log"
prepared=$(sed -n 's/^Prepared release ID: //p' "$work/log")
[[ "$prepared" == "$FAKE_SHA".* && -f "$base/releases/$prepared/spark" ]]
grep -q "^prepared_release=$base/releases/$prepared$" "$backup"/*/manifest
FAKE_HTTP_FAIL=yes rejected release 'previous code restored'
FAKE_STALE_PHP=yes rejected release 'previous code restored'
run release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$FAKE_LIVE")" != "$old" ]]
[[ "$(realpath "$FAKE_LIVE/.env")" == "$base/shared/.env" ]]
[[ "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
shopt -s nullglob
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 4 ]]
for snapshot in "${snapshots[@]}"; do
    (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null)
    tar -tzf "$snapshot/code.tar.gz" > "$work/archive"
    if grep -Eq '^\./(\.env|writable)(/|$)' "$work/archive"; then exit 1; fi
done
# Start a fresh initial conversion from a plain directory after the ordinary deployment cases.
rm "$FAKE_LIVE"
mkdir -p "$FAKE_LIVE/public"
cp -a "$base/shared/.env" "$base/shared/writable" "$FAKE_LIVE/"
cp "$old/spark" "$old/public/index.php" "$FAKE_LIVE/public/"
mv "$FAKE_LIVE/public/spark" "$FAKE_LIVE/spark"
mv "$base/shared/.env" "$work/staged-env"
mv "$base/shared/writable" "$work/staged-writable"
if FAKE_DUMP=broken run initialize-staging; then exit 1; fi
grep -q 'MySQL dump failed' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
if FAKE_CHANGED_DURING_DUMP=yes run initialize-staging; then exit 1; fi
grep -q 'changed after the snapshot' "$work/log"
[[ ! -L "$FAKE_LIVE" && ! -e "$base/shared/writable" ]]
grep -qx 'late write' "$FAKE_LIVE/writable/example"
printf 'preserve\n' > "$FAKE_LIVE/writable/example"
export FAKE_SIGNAL_LOG="$work/signals"
rc=0
FAKE_INTERRUPT=yes run initialize-staging || rc=$?
[[ "$rc" == 143 && "$(wc -l < "$FAKE_SIGNAL_LOG")" == 2 ]]
grep -q 'original staging directory restored' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
[[ ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
recovered=("$base"/recovery-*/writable/example)
[[ "${#recovered[@]}" == 1 && "$(cat "${recovered[0]}")" == preserve ]]
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 6 ]]
for snapshot in "${snapshots[@]}"; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
sha256sum -c "$work/production" >/dev/null
# Exercise the distinct production controller using only the localhost test fixtures and fake clients.
production_base="$HOME/.crm-deploy/production"
production_backup="$HOME/crm_backups/julia-vit-production"
mkdir -p "$production_base"/{releases,shared} "$production_backup"
production_old="$production_base/releases/original"
mv "$production" "$production_old"
mv "$production_old/.env" "$production_old/writable" "$production_base/shared/"
cp "$old/spark" "$production_old/spark"
ln -s "$production_base/shared/.env" "$production_old/.env"
ln -s "$production_base/shared/writable" "$production_old/writable"
ln -s "$production_old" "$production"
touch "$production_base/shared/backup.cnf"
cat > "$HOME/.config/julia-vit-crm/deploy.production.conf" <<CONFIG
CRM_TARGET=production
CRM_LAYOUT_VERIFIED=yes
CRM_WRITES_ENABLED=no
CRM_PHP=$work/bin/php
CRM_COMPOSER_PHAR=$HOME/composer.phar
CONFIG
run_fake_production() {
    FAKE_DB=kozer1234_julia_crm FAKE_LIVE="$production" FAKE_DOMAIN=crm.julia-vit-repetitor.ru FAKE_SCHEME=https \
        bash "$script" "$1" "$FAKE_SHA" "$digest" "$bundle" production > "$work/log" 2>&1
}
run_fake_production dry-run || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" == "$production_old" && -z "$(ls -A "$production_backup")" ]]
if run_fake_production release; then exit 1; fi
grep -q 'Write operations are disabled' "$work/log"
sed -i 's/CRM_WRITES_ENABLED=no/CRM_WRITES_ENABLED=yes/' "$HOME/.config/julia-vit-crm/deploy.production.conf"
if FAKE_HTTP_FAIL=yes run_fake_production release; then exit 1; fi
grep -q 'previous code restored' "$work/log"
[[ "$(realpath "$production")" == "$production_old" ]]
run_fake_production release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" != "$production_old" && -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" ]]
sha256sum -c "$work/production" >/dev/null
for snapshot in "$production_backup"/*; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
echo 'Deploy tests passed: repeated TERM rollback, recovery data, production separation, staging and synthetic production failures and releases.'
information_schema\nperformance_schema\nother_schema' rejected dry-run 'unexpected database'
FAKE_PRODUCTION_ACCESS=yes rejected dry-run 'can access the production database'
FAKE_BACKUP_UUID=wrong rejected dry-run 'Backup server does not match'
FAKE_UNSAFE_ENGINE=1 rejected dry-run 'All CRM tables must use InnoDB'
FAKE_PENDING=yes rejected release 'Pending migrations'
FAKE_DUMP=broken rejected release 'MySQL dump failed'
FAKE_DUMP=empty rejected release 'empty or incomplete'
run dry-run || { cat "$work/log"; exit 1; }
unchanged
[[ -z "$(ls -A "$backup")" ]]
FAKE_PENDING=yes run prepare-migration || { cat "$work/log"; exit 1; }
unchanged
grep -q 'pending=2026-01-01-000019' "$work/log"
prepared=$(sed -n 's/^Prepared release ID: //p' "$work/log")
[[ "$prepared" == "$FAKE_SHA".* && -f "$base/releases/$prepared/spark" ]]
grep -q "^prepared_release=$base/releases/$prepared$" "$backup"/*/manifest
FAKE_HTTP_FAIL=yes rejected release 'previous code restored'
FAKE_STALE_PHP=yes rejected release 'previous code restored'
run release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$FAKE_LIVE")" != "$old" ]]
[[ "$(realpath "$FAKE_LIVE/.env")" == "$base/shared/.env" ]]
[[ "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
shopt -s nullglob
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 4 ]]
for snapshot in "${snapshots[@]}"; do
    (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null)
    tar -tzf "$snapshot/code.tar.gz" > "$work/archive"
    if grep -Eq '^\./(\.env|writable)(/|$)' "$work/archive"; then exit 1; fi
done
# Start a fresh initial conversion from a plain directory after the ordinary deployment cases.
rm "$FAKE_LIVE"
mkdir -p "$FAKE_LIVE/public"
cp -a "$base/shared/.env" "$base/shared/writable" "$FAKE_LIVE/"
cp "$old/spark" "$old/public/index.php" "$FAKE_LIVE/public/"
mv "$FAKE_LIVE/public/spark" "$FAKE_LIVE/spark"
mv "$base/shared/.env" "$work/staged-env"
mv "$base/shared/writable" "$work/staged-writable"
if FAKE_DUMP=broken run initialize-staging; then exit 1; fi
grep -q 'MySQL dump failed' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
if FAKE_CHANGED_DURING_DUMP=yes run initialize-staging; then exit 1; fi
grep -q 'changed after the snapshot' "$work/log"
[[ ! -L "$FAKE_LIVE" && ! -e "$base/shared/writable" ]]
grep -qx 'late write' "$FAKE_LIVE/writable/example"
printf 'preserve\n' > "$FAKE_LIVE/writable/example"
export FAKE_SIGNAL_LOG="$work/signals"
rc=0
FAKE_INTERRUPT=yes run initialize-staging || rc=$?
[[ "$rc" == 143 && "$(wc -l < "$FAKE_SIGNAL_LOG")" == 2 ]]
grep -q 'original staging directory restored' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
[[ ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
recovered=("$base"/recovery-*/writable/example)
[[ "${#recovered[@]}" == 1 && "$(cat "${recovered[0]}")" == preserve ]]
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 6 ]]
for snapshot in "${snapshots[@]}"; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
sha256sum -c "$work/production" >/dev/null
# Exercise the distinct production controller using only the localhost test fixtures and fake clients.
production_base="$HOME/.crm-deploy/production"
production_backup="$HOME/crm_backups/julia-vit-production"
mkdir -p "$production_base"/{releases,shared} "$production_backup"
production_old="$production_base/releases/original"
mv "$production" "$production_old"
mv "$production_old/.env" "$production_old/writable" "$production_base/shared/"
cp "$old/spark" "$production_old/spark"
ln -s "$production_base/shared/.env" "$production_old/.env"
ln -s "$production_base/shared/writable" "$production_old/writable"
ln -s "$production_old" "$production"
touch "$production_base/shared/backup.cnf"
cat > "$HOME/.config/julia-vit-crm/deploy.production.conf" <<CONFIG
CRM_TARGET=production
CRM_LAYOUT_VERIFIED=yes
CRM_WRITES_ENABLED=no
CRM_PHP=$work/bin/php
CRM_COMPOSER_PHAR=$HOME/composer.phar
CONFIG
run_fake_production() {
    FAKE_DB=kozer1234_julia_crm FAKE_LIVE="$production" FAKE_DOMAIN=crm.julia-vit-repetitor.ru FAKE_SCHEME=https \
        bash "$script" "$1" "$FAKE_SHA" "$digest" "$bundle" production > "$work/log" 2>&1
}
run_fake_production dry-run || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" == "$production_old" && -z "$(ls -A "$production_backup")" ]]
if run_fake_production release; then exit 1; fi
grep -q 'Write operations are disabled' "$work/log"
sed -i 's/CRM_WRITES_ENABLED=no/CRM_WRITES_ENABLED=yes/' "$HOME/.config/julia-vit-crm/deploy.production.conf"
if FAKE_HTTP_FAIL=yes run_fake_production release; then exit 1; fi
grep -q 'previous code restored' "$work/log"
[[ "$(realpath "$production")" == "$production_old" ]]
run_fake_production release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" != "$production_old" && -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" ]]
sha256sum -c "$work/production" >/dev/null
for snapshot in "$production_backup"/*; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
echo 'Deploy tests passed: repeated TERM rollback, recovery data, production separation, staging and synthetic production failures and releases.'
information_schema\nperformance_schema\nother_schema' rejected dry-run 'unexpected database'
FAKE_PRODUCTION_ACCESS=yes rejected dry-run 'can access the production database'
FAKE_BACKUP_UUID=wrong rejected dry-run 'Backup server does not match'
FAKE_UNSAFE_ENGINE=1 rejected dry-run 'All CRM tables must use InnoDB'
FAKE_PENDING=yes rejected release 'Pending migrations'
FAKE_DUMP=broken rejected release 'MySQL dump failed'
FAKE_DUMP=empty rejected release 'empty or incomplete'
run dry-run || { cat "$work/log"; exit 1; }
unchanged
[[ -z "$(ls -A "$backup")" ]]
FAKE_PENDING=yes run prepare-migration || { cat "$work/log"; exit 1; }
unchanged
grep -q 'pending=2026-01-01-000019' "$work/log"
prepared=$(sed -n 's/^Prepared release ID: //p' "$work/log")
[[ "$prepared" == "$FAKE_SHA".* && -f "$base/releases/$prepared/spark" ]]
grep -q "^prepared_release=$base/releases/$prepared$" "$backup"/*/manifest
FAKE_HTTP_FAIL=yes rejected release 'previous code restored'
FAKE_STALE_PHP=yes rejected release 'previous code restored'
run release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$FAKE_LIVE")" != "$old" ]]
[[ "$(realpath "$FAKE_LIVE/.env")" == "$base/shared/.env" ]]
[[ "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
shopt -s nullglob
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 4 ]]
for snapshot in "${snapshots[@]}"; do
    (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null)
    tar -tzf "$snapshot/code.tar.gz" > "$work/archive"
    if grep -Eq '^\./(\.env|writable)(/|$)' "$work/archive"; then exit 1; fi
done
# Start a fresh initial conversion from a plain directory after the ordinary deployment cases.
rm "$FAKE_LIVE"
mkdir -p "$FAKE_LIVE/public"
cp -a "$base/shared/.env" "$base/shared/writable" "$FAKE_LIVE/"
cp "$old/spark" "$old/public/index.php" "$FAKE_LIVE/public/"
mv "$FAKE_LIVE/public/spark" "$FAKE_LIVE/spark"
mv "$base/shared/.env" "$work/staged-env"
mv "$base/shared/writable" "$work/staged-writable"
if FAKE_DUMP=broken run initialize-staging; then exit 1; fi
grep -q 'MySQL dump failed' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
if FAKE_CHANGED_DURING_DUMP=yes run initialize-staging; then exit 1; fi
grep -q 'changed after the snapshot' "$work/log"
[[ ! -L "$FAKE_LIVE" && ! -e "$base/shared/writable" ]]
grep -qx 'late write' "$FAKE_LIVE/writable/example"
printf 'preserve\n' > "$FAKE_LIVE/writable/example"
export FAKE_SIGNAL_LOG="$work/signals"
rc=0
FAKE_INTERRUPT=yes run initialize-staging || rc=$?
[[ "$rc" == 143 && "$(wc -l < "$FAKE_SIGNAL_LOG")" == 2 ]]
grep -q 'original staging directory restored' "$work/log"
[[ -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" && "$(cat "$FAKE_LIVE/writable/example")" == preserve ]]
[[ ! -e "$base/shared/.env" && ! -e "$base/shared/writable" ]]
recovered=("$base"/recovery-*/writable/example)
[[ "${#recovered[@]}" == 1 && "$(cat "${recovered[0]}")" == preserve ]]
snapshots=("$backup"/*)
[[ "${#snapshots[@]}" == 6 ]]
for snapshot in "${snapshots[@]}"; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
sha256sum -c "$work/production" >/dev/null
# Exercise the distinct production controller using only the localhost test fixtures and fake clients.
production_base="$HOME/.crm-deploy/production"
production_backup="$HOME/crm_backups/julia-vit-production"
mkdir -p "$production_base"/{releases,shared} "$production_backup"
production_old="$production_base/releases/original"
mv "$production" "$production_old"
mv "$production_old/.env" "$production_old/writable" "$production_base/shared/"
cp "$old/spark" "$production_old/spark"
ln -s "$production_base/shared/.env" "$production_old/.env"
ln -s "$production_base/shared/writable" "$production_old/writable"
ln -s "$production_old" "$production"
touch "$production_base/shared/backup.cnf"
cat > "$HOME/.config/julia-vit-crm/deploy.production.conf" <<CONFIG
CRM_TARGET=production
CRM_LAYOUT_VERIFIED=yes
CRM_WRITES_ENABLED=no
CRM_PHP=$work/bin/php
CRM_COMPOSER_PHAR=$HOME/composer.phar
CONFIG
run_fake_production() {
    FAKE_DB=kozer1234_julia_crm FAKE_LIVE="$production" FAKE_DOMAIN=crm.julia-vit-repetitor.ru FAKE_SCHEME=https \
        bash "$script" "$1" "$FAKE_SHA" "$digest" "$bundle" production > "$work/log" 2>&1
}
run_fake_production dry-run || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" == "$production_old" && -z "$(ls -A "$production_backup")" ]]
if run_fake_production release; then exit 1; fi
grep -q 'Write operations are disabled' "$work/log"
sed -i 's/CRM_WRITES_ENABLED=no/CRM_WRITES_ENABLED=yes/' "$HOME/.config/julia-vit-crm/deploy.production.conf"
if FAKE_HTTP_FAIL=yes run_fake_production release; then exit 1; fi
grep -q 'previous code restored' "$work/log"
[[ "$(realpath "$production")" == "$production_old" ]]
run_fake_production release || { cat "$work/log"; exit 1; }
[[ "$(realpath "$production")" != "$production_old" && -d "$FAKE_LIVE" && ! -L "$FAKE_LIVE" ]]
sha256sum -c "$work/production" >/dev/null
for snapshot in "$production_backup"/*; do (cd "$snapshot" && sha256sum -c SHA256SUMS >/dev/null); done
echo 'Deploy tests passed: repeated TERM rollback, recovery data, production separation, staging and synthetic production failures and releases.'
