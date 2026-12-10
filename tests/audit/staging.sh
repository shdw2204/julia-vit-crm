#!/usr/bin/env bash
# Real loopback SSH, TLS, PHP, Composer and MySQL. Use a disposable MySQL server only.
set -euo pipefail
umask 077
[[ "${CRM_AUDIT_CONFIRM_DISPOSABLE:-}" == yes ]] || { echo 'A disposable MySQL server is required.' >&2; exit 1; }
root=$(cd "$(dirname "$0")/../.." && pwd)
php=$(realpath "$(command -v "${CRM_AUDIT_PHP:-php}")")
mysql=$(realpath "$(command -v "${CRM_AUDIT_MYSQL:-mysql}")")
dump=$(realpath "$(command -v "${CRM_AUDIT_MYSQLDUMP:-mysqldump}")")
sshd=$(command -v sshd)
composer=$(realpath "${CRM_AUDIT_COMPOSER_PHAR:?Set the path to Composer 2 PHAR.}")
cnf=$(realpath "${CRM_AUDIT_MYSQL_CNF:?Set the disposable MySQL admin option file.}")
db_port=${CRM_AUDIT_DB_PORT:-3306}
[[ "$db_port" =~ ^[0-9]+$ ]]
work=$(mktemp -d)
home="$work/home"
base="$home/.crm-deploy/staging"
shared="$base/shared"
db=kozer1234_julia_crm_test
canary=kozer1234_julia_crm
scope='kozer1234\_julia\_crm\_test'
tag=$("$php" -r 'echo bin2hex(random_bytes(5));')
app_user="stage_app_$tag"
backup_user="stage_backup_$tag"
random_password() { "$php" -r 'echo bin2hex(random_bytes(20));'; }
app_pass=$(random_password)
backup_pass=$(random_password)
db_created=0 canary_created=0 users_created=0
pids=()
admin() { "$mysql" --defaults-file="$cnf" --protocol=tcp -h127.0.0.1 -P"$db_port" "$@"; }
sql() { printf '%s\n' "$1" | admin "${@:2}"; }
cleanup() {
    local rc=$?
    trap - EXIT
    set +e
    if (( ${#pids[@]} > 0 )); then kill "${pids[@]}" 2>/dev/null; wait "${pids[@]}" 2>/dev/null; fi
    if (( users_created )); then sql "DROP USER IF EXISTS '$app_user'@'%', '$backup_user'@'%';"; fi
    if (( db_created )); then sql "DROP DATABASE \`$db\`;"; fi
    if (( canary_created )); then sql "DROP DATABASE \`$canary\`;"; fi
    if (( rc )) && [[ -f "$work/tls.log" ]]; then tail -20 "$work/tls.log" >&2; fi
    rm -rf "$work"
    exit "$rc"
}
trap cleanup EXIT
sql "CREATE DATABASE \`$db\` CHARACTER SET utf8mb4;"
db_created=1
sql "CREATE DATABASE \`$canary\`; CREATE TABLE \`$canary\`.sentinel (id INT PRIMARY KEY); INSERT INTO \`$canary\`.sentinel VALUES (1);"
canary_created=1
sql "CREATE USER '$app_user'@'%' IDENTIFIED BY '$app_pass', '$backup_user'@'%' IDENTIFIED BY '$backup_pass';"
users_created=1
sql "GRANT ALL ON \`$scope\`.* TO '$app_user'@'%'; GRANT SELECT, SHOW VIEW, TRIGGER, EVENT ON \`$scope\`.* TO '$backup_user'@'%';"
mkdir -p "$shared" "$base/releases" "$home/.config/julia-vit-crm" "$home/crm_backups/julia-vit-staging" "$work/bin"
domain=kozer1234.xsph.ru
live="$home/domains/$domain/crm_app/julia_vit_crm"
prod="$home/domains/crm.julia-vit-repetitor.ru/crm_app/julia_vit_crm"
mkdir -p "$live/writable"/{cache,debugbar,logs,session,uploads} "$prod/writable" \
    "$home/.crm-deploy/production" "$home/crm_backups/julia-vit-production"
printf 'preserve this synthetic upload\n' > "$live/writable/uploads/probe"
printf 'preserve another category of writable data\n' > "$live/writable/probe"
printf 'synthetic production env\n' > "$prod/.env"
printf 'synthetic production upload\n' > "$prod/writable/probe"
printf 'synthetic production backup\n' > "$home/crm_backups/julia-vit-production/probe"
printf 'synthetic production SSH configuration\n' > "$home/.config/julia-vit-crm/deploy.production.conf"
sha256sum "$prod/.env" "$prod/writable/probe" "$home/crm_backups/julia-vit-production/probe" \
    "$home/.config/julia-vit-crm/deploy.production.conf" > "$work/prod-checksums"
cp "$composer" "$home/composer.phar"
cp -R "$root"/{app,public,resources,spark,composer.json,composer.lock} "$live/"
cat > "$live/.env" <<ENV
CI_ENVIRONMENT = production
app.baseURL = 'https://$domain/'
app.indexPage = ''
database.default.hostname = 127.0.0.1
database.default.port = $db_port
database.default.database = '$db'
database.default.username = '$app_user'
database.default.password = '$app_pass'
database.default.DBDriver = 'App\Database\MySQLi'
ENV
cat > "$shared/backup.cnf" <<CNF
[client]
protocol=tcp
host=127.0.0.1
port=$db_port
user=$backup_user
password=$backup_pass
CNF
env_hash=$(sha256sum < "$live/.env")
upload_hash=$(sha256sum < "$live/writable/uploads/probe")
state_hash=$(sha256sum < "$live/writable/probe")
(cd "$live" && "$php" "$home/composer.phar" install --no-dev --no-interaction --no-progress --no-plugins --no-scripts && "$php" spark migrate) > "$work/setup.log" 2>&1 || { echo 'Initial release setup failed.'; exit 1; }

for server in "$app_user:$app_pass" "$backup_user:$backup_pass"; do
    { printf '[client]\nprotocol=tcp\nhost=127.0.0.1\nport=%s\nuser=%s\npassword=%s\n' \
        "$db_port" "${server%%:*}" "${server#*:}"; } > "$work/probe.cnf"
    for statement in 'SELECT * FROM sentinel' 'UPDATE sentinel SET id=2'; do
        if "$mysql" --defaults-file="$work/probe.cnf" "$canary" -e "$statement" > "$work/denied" 2>&1; then
            echo 'A staging account accessed the canary.'; exit 1
        fi
        grep -qi 'access denied' "$work/denied"
    done
done
echo 'OK: both staging accounts were denied reads and writes to the synthetic production schema'
uuid=$(sql 'SELECT @@server_uuid' -BN)

port() { python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1])'; }
ssh_port=$(port)
tls_port=$(port)
php_port=$(port)
ssh-keygen -q -t ed25519 -N '' -f "$work/ssh-host"
ssh-keygen -q -t ed25519 -N '' -f "$work/ssh-client"
cp "$work/ssh-client.pub" "$work/authorized_keys"
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj "/CN=$domain" -addext "subjectAltName=DNS:$domain" \
    -keyout "$work/tls.key" -out "$work/tls.crt" >/dev/null 2>&1
cat > "$work/sshd.conf" <<CONFIG
HostKey $work/ssh-host
PidFile $work/sshd.pid
ListenAddress 127.0.0.1
Port $ssh_port
PasswordAuthentication no
KbdInteractiveAuthentication no
UsePAM no
StrictModes no
AuthorizedKeysFile $work/authorized_keys
ForceCommand $work/ssh-command
CONFIG
cat > "$work/ssh-command" <<COMMAND
#!/usr/bin/env bash
export HOME='$home'
export PATH='$work/bin':"\$PATH"
export LD_LIBRARY_PATH='${LD_LIBRARY_PATH:-}'
export COMPOSER_CACHE_DIR="${COMPOSER_CACHE_DIR:-$HOME/.cache/composer}"
exec bash -c "\$SSH_ORIGINAL_COMMAND"
COMMAND
printf '#!/usr/bin/env bash\nexec "%s" "$@"\n' "$mysql" > "$work/bin/mysql"
printf '#!/usr/bin/env bash\nexec "%s" "$@"\n' "$dump" > "$work/bin/mysqldump"
printf '#!/usr/bin/env bash\nexec "%s" --disable --noproxy "*" --cacert "%s" --connect-to "%s:443:127.0.0.1:%s" "$@"\n' \
    "$(command -v curl)" "$work/tls.crt" "$domain" "$tls_port" > "$work/bin/curl"
chmod 700 "$work/ssh-command" "$work/bin/"*
cat > "$home/.config/julia-vit-crm/deploy.staging.conf" <<CONFIG
CRM_TARGET=staging
CRM_LAYOUT_VERIFIED=yes
CRM_WRITES_ENABLED=yes
CRM_STAGING_MAINTENANCE_CONFIRMED=yes
CRM_STAGING_MYSQL_UUID=$uuid
CRM_PHP=$php
CRM_COMPOSER_PHAR=$home/composer.phar
CONFIG
cat > "$work/router.php" <<'PHP'
<?php
// Resolve the current web root for each request, as the staging layout requires.
clearstatcache(true);
$public = realpath(getenv('CRM_TEST_LIVE')) . '/public';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/_crm_release.php') {
    require $public . $path;
    return;
}
$_SERVER['HTTPS'] = 'on';
$_SERVER['SCRIPT_NAME'] = '/index.php';
require $public . '/index.php';
PHP
CRM_TEST_LIVE="$live" "$php" -S "127.0.0.1:$php_port" "$work/router.php" > "$work/php.log" 2>&1 &
pids+=("$!")
python3 "$root/tests/audit/staging_https.py" "$work" "$php_port" "$tls_port" > "$work/tls.log" 2>&1 &
pids+=("$!")
"$sshd" -D -e -f "$work/sshd.conf" > "$work/sshd.log" 2>&1 &
pids+=("$!")
for attempt in {1..30}; do
    if "$work/bin/curl" -fsS "https://$domain/auth/login" > "$work/login" 2>/dev/null && grep -qi '<form' "$work/login"; then break; fi
    sleep .2
done
grep -qi '<form' "$work/login" || { echo 'Initial HTTPS login failed.'; exit 1; }

# Build a commit from the local deployment sources, with no vendor, credentials or uploads.
git -C "$work" init -q
tar -cf - -C "$root" app public resources scripts/deploy spark composer.json composer.lock |
    tar -xf - -C "$work"
git -C "$work" add app public resources scripts/deploy spark composer.json composer.lock
git -C "$work" -c user.email=staging@example.test -c user.name='Staging fixture' commit -qm 'Synthetic staging release'
sha=$(git -C "$work" rev-parse HEAD)
# A local edit must not change the script received by SSH for the reviewed SHA.
printf 'exit 97\n' > "$work/scripts/deploy/release.sh"
export CRM_SSH_HOST=127.0.0.1 CRM_SSH_PORT="$ssh_port" CRM_SSH_USER="$(id -un)"
CRM_SSH_KEY=$(cat "$work/ssh-client")
CRM_SSH_KNOWN_HOSTS="[$CRM_SSH_HOST]:$ssh_port $(cut -d' ' -f1,2 "$work/ssh-host.pub")"
export CRM_SSH_KEY CRM_SSH_KNOWN_HOSTS
run() { (cd "$work" && bash scripts/deploy/transport.sh "$1" "$sha" staging); }
expect_failure() {
    local mode=$1 expected=$2 log=$3
    if run "$mode" > "$work/$log" 2>&1; then
        printf 'Unexpected success: %s\n' "$log" >&2
        exit 1
    fi
    grep -q "$expected" "$work/$log" || { cat "$work/$log"; exit 1; }
}
config="$home/.config/julia-vit-crm/deploy.staging.conf"
expect_failure dry-run 'not a verified symlink' plain
cp "$config" "$work/good-config"
sed -i 's/^CRM_STAGING_MYSQL_UUID=.*/CRM_STAGING_MYSQL_UUID=00000000-0000-0000-0000-000000000000/' "$config"
expect_failure initialize-staging 'Read-only database and schema checks failed' bad-uuid
cp "$work/good-config" "$config"
cp "$live/.env" "$work/good-env"
sed -i "s/^database.default.database = .*/database.default.database = '$canary'/" "$live/.env"
expect_failure initialize-staging 'Read-only database and schema checks failed' wrong-db
cp "$work/good-env" "$live/.env"
sql "GRANT PROCESS ON *.* TO '$backup_user'@'%';"
expect_failure initialize-staging 'Backup account privileges are not isolated' excessive-grants
sql "REVOKE PROCESS ON *.* FROM '$backup_user'@'%';"
echo 'OK: real MySQL backup user with global PROCESS privilege rejected'
echo 'OK: wrong DB name and pinned UUID rejected before backups or switching'
[[ -z "$(ls -A "$home/crm_backups/julia-vit-staging")" && ! -L "$live" ]]
touch "$work/fail-login"
expect_failure initialize-staging 'original staging directory restored' initial-rollback
[[ -d "$live" && ! -L "$live" && ! -e "$shared/.env" && ! -e "$shared/writable" ]]
[[ "$(sha256sum < "$live/writable/probe")" == "$state_hash" ]]
shopt -s nullglob
recovered=("$base"/recovery-*/writable/after-switch)
[[ "${#recovered[@]}" == 1 && "$(cat "${recovered[0]}")" == 'during failed release' ]]
[[ ! -e "$live/writable/after-switch" ]]
rm "$work/fail-login"
run initialize-staging
[[ -L "$live" ]]
shopt -s nullglob
initial_backups=("$home/crm_backups/julia-vit-staging/"*)
[[ "${#initial_backups[@]}" == 2 ]]
for backup in "${initial_backups[@]}"; do
    [[ "$(tar -xOzf "$backup/code.tar.gz" ./.env | sha256sum)" == "$env_hash" ]]
    [[ "$(tar -xOzf "$backup/code.tar.gz" ./writable/uploads/probe | sha256sum)" == "$upload_hash" ]]
done
echo 'OK: initial backups include data, failed release state was retained and the original directory was restored'

# The existing stage application account may also be used for the dump.
sed -i "s/^user=.*/user=$app_user/; s/^password=.*/password=$app_pass/" "$shared/backup.cnf"
run dry-run
run release
active=$(realpath "$live")
[[ -f "$active/vendor/autoload.php" ]]
[[ "$(realpath "$live/.env")" == "$shared/.env" && "$(realpath "$live/writable")" == "$shared/writable" ]]
[[ "$(sha256sum < "$live/.env")" == "$env_hash" && "$(sha256sum < "$live/writable/uploads/probe")" == "$upload_hash"
    && "$(sha256sum < "$live/writable/probe")" == "$state_hash" ]]
echo 'OK: real Composer install, HTTPS switch, single staging MySQL account, unchanged .env and writable data'
if CRM_SSH_KNOWN_HOSTS="[$CRM_SSH_HOST]:$ssh_port $(cut -d' ' -f1,2 "$work/ssh-client.pub")" run dry-run > "$work/untrusted" 2>&1; then
    echo 'Unexpectedly accepted a different SSH host key.'; exit 1
fi
grep -qi 'Host key verification failed' "$work/untrusted"
echo 'OK: SSH refused an untrusted host key'
touch "$work/fail-login"
if run release > "$work/rollback" 2>&1; then echo 'The forced HTTPS failure did not prevent release.'; exit 1; fi
grep -q 'HTTP health check failed' "$work/rollback"
grep -q 'previous code restored' "$work/rollback"
[[ "$(realpath "$live")" == "$active" ]]
rm "$work/fail-login"
"$work/bin/curl" -fsS "https://$domain/auth/login" > "$work/login"
grep -qi '<form' "$work/login"
[[ "$(sql "SELECT id FROM \`$canary\`.sentinel" -BN)" == 1 ]]
sha256sum -c "$work/prod-checksums"
for backup in "$home/crm_backups/julia-vit-staging/"*; do
    (cd "$backup" && sha256sum -c SHA256SUMS)
done
echo 'OK: actual HTTPS 503 triggered code rollback, backups verified and canary unchanged'
