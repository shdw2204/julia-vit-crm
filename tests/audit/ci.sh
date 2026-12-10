#!/usr/bin/env bash
set -euo pipefail
umask 077

root=$(cd "$(dirname "$0")/../.." && pwd)
php_bin=${CRM_AUDIT_PHP:-php}
mysql_bin=${CRM_AUDIT_MYSQL:-mysql}
db_port=${CRM_CI_DB_PORT:-3306}
report=${CRM_CI_REPORT_DIR:-"$PWD/ci-report"}
[[ "$db_port" =~ ^[0-9]+$ ]]
[[ -d "$root/vendor" ]] || { echo 'Install Composer dependencies first.' >&2; exit 1; }
"$php_bin" -r 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 4 ? 0 : 1);'
"$php_bin" "$root/tests/audit/staging_grants.php"
scratch=$(mktemp -d)
mkdir -p "$report"
raw="$scratch/smoke.log"
touch "$raw"
prefix="crm_ci_$("$php_bin" -r 'echo bin2hex(random_bytes(5));')"
export CRM_CI_TEST_PASSWORD
CRM_CI_TEST_PASSWORD=$("$php_bin" -r 'echo bin2hex(random_bytes(20));')
schemas=()
http_pid=''
user_created=0
container=${CRM_CI_MYSQL_CONTAINER:-}
if [[ -z "$container" ]]; then
    cnf=$(realpath "${CRM_AUDIT_MYSQL_CNF:?Use an isolated MySQL server and set CRM_AUDIT_MYSQL_CNF.}")
fi
mysql_admin() {
    if [[ -n "$container" ]]; then
        docker exec -i "$container" mysql --default-character-set=utf8mb4 --protocol=socket -uroot "$@"
    else
        "$mysql_bin" --defaults-extra-file="$cnf" --default-character-set=utf8mb4 "$@"
    fi
}
sql() { printf '%s\n' "$1" | mysql_admin "${@:2}"; }
cleanup() {
    local rc=$?
    trap - EXIT
    set +e
    if [[ -n "$http_pid" ]]; then kill "$http_pid" 2>/dev/null; wait "$http_pid" 2>/dev/null; fi
    for schema in "${schemas[@]}"; do sql "DROP DATABASE IF EXISTS \`$schema\`" >> "$raw" 2>&1; done
    if [[ "$user_created" == 1 ]]; then sql "DROP USER IF EXISTS '$prefix'@'%'" >> "$raw" 2>&1; fi
    python3 - "$raw" "$report/smoke.log" <<'PY'
import os
import sys
from pathlib import Path
src, dst = map(Path, sys.argv[1:])
log = src.read_text(errors="replace").replace(os.environ["CRM_CI_TEST_PASSWORD"], "[redacted]")
dst.write_text(log)
PY
    if [[ "$rc" != 0 ]]; then tail -90 "$report/smoke.log" >&2; else cat "$report/smoke.log"; fi
    rm -rf "$scratch"
    exit "$rc"
}
trap cleanup EXIT
sql "CREATE USER '$prefix'@'%' IDENTIFIED BY '$CRM_CI_TEST_PASSWORD'" >> "$raw" 2>&1
user_created=1
for suffix in calendar finance http notifications; do
    schema="${prefix}_$suffix"
    sql "CREATE DATABASE \`$schema\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci" >> "$raw" 2>&1
    schemas+=("$schema")
    sql "GRANT ALL ON \`$schema\`.* TO '$prefix'@'%'" >> "$raw" 2>&1
done
# This setting is scoped to the disposable service container. The local runner leaves its server alone.
if [[ -n "$container" ]]; then
    sql "SET GLOBAL time_zone = '+05:00'; SET GLOBAL log_bin_trust_function_creators = 1;" >> "$raw" 2>&1
fi

app_dir="$scratch/app"
mkdir -p "$app_dir"/writable/{cache,debugbar,logs,session,uploads} "$scratch/http"
cp -R "$root"/{app,public,tests,resources,scripts,vendor,spark,composer.json,composer.lock} "$app_dir/"
cd "$app_dir"
port=$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1])')
app() { "$php_bin" "$@" >> "$raw" 2>&1; }
env_for() {
    db_name="${prefix}_$1"
    cat > .env <<EOF
CI_ENVIRONMENT = development
app.baseURL = 'http://127.0.0.1:$port/'
app.indexPage = ''
database.default.hostname = 127.0.0.1
database.default.port = $db_port
database.default.database = '$db_name'
database.default.username = '$prefix'
database.default.password = '$CRM_CI_TEST_PASSWORD'
database.default.DBDriver = '${2:-MySQLi}'
calendar.timezone = 'Europe/Moscow'
email.fromEmail = 'crm@example.test'
email.fromName = 'CRM test'
email.protocol = 'sendmail'
email.mailPath = '$scratch/http/sendmail'
EOF
}
migrate() {
    app spark migrate
    local expected actual
    expected=$(find app/Database/Migrations -name '[0-9]*_*.php' | wc -l)
    actual=$(sql 'SELECT COUNT(DISTINCT version) FROM migrations WHERE namespace="App"' -BN "$db_name")
    [[ "$actual" == "$expected" ]]
}
find app public tests scripts -name '*.php' -print0 | xargs -0 -n1 "$php_bin" -l > "$scratch/lint" 2>&1 || { cat "$scratch/lint" >> "$raw"; exit 1; }
"$php_bin" -l spark >> "$scratch/lint"
echo "PHP lint passed for $(wc -l < "$scratch/lint") files." >> "$raw"
export DB_HOST=127.0.0.1 DB_PORT="$db_port" DB_USER="$prefix" DB_PASS="$CRM_CI_TEST_PASSWORD"

env_for calendar
app spark list
# config:check prints the configuration object. Discard its output to protect credentials.
"$php_bin" spark config:check App >/dev/null 2>&1
app spark crm:db-session-check
migrate
DB_NAME="$db_name" app tests/database/schema_smoke.php
app tests/database/calendar_smoke.php "$db_name"

env_for finance
migrate
app tests/database/finance_smoke.php "$db_name"
app spark crm:finance-check
participant=$("$php_bin" tests/audit/race.php setup 2>> "$raw")
[[ "$participant" =~ ^[0-9]+$ ]]
bash tests/audit/race.sh "$php_bin" tests/audit/race.php "$participant" "$scratch/race" >> "$raw" 2>&1
[[ "$(sql "SELECT COUNT(*) FROM finance_ledger WHERE kind='debit' AND participant_id=$participant" -BN "$db_name")" == 1 ]]
echo 'OK: concurrent debit creates only one ledger entry.' >> "$raw"

cat > "$scratch/http/sendmail" <<'MAIL'
#!/bin/sh
cat > "$(dirname "$0")/mail.eml"
MAIL
chmod 700 "$scratch/http/sendmail"

env_for notifications
migrate
app tests/database/notification_smoke.php "$db_name"
app spark crm:notifications
grep -qi '^To: user2@example.test' "$scratch/http/mail.eml"
echo 'OK: the spark worker delivered a critical email through the local sendmail fixture.' >> "$raw"


# Also exercise the driver's production spelling with the real web stack.
env_for http 'App\Database\MySQLi'
app spark crm:db-session-check
migrate
app scripts/deploy/preflight.php "$db_name"
if "$php_bin" scripts/deploy/preflight.php "${db_name}_wrong" >> "$raw" 2>&1; then
    echo 'Preflight unexpectedly accepted the wrong schema.' >> "$raw"
    exit 1
fi
echo 'OK: deployment preflight rejects the wrong schema.' >> "$raw"
mysql_admin "$db_name" < tests/http/fixture.sql.example >> "$raw" 2>&1
[[ "$(sql 'SELECT HEX(full_name) FROM students WHERE id=12' -BN "$db_name")" == D098D0B3D0BED180D18C ]] ||
    { echo 'HTTP fixture was not imported as UTF-8.' >> "$raw"; exit 1; }
hash=$("$php_bin" -r 'echo password_hash("local-calendar-test-password", PASSWORD_DEFAULT);')
sql "UPDATE users SET password_hash='$hash'" "$db_name" >> "$raw" 2>&1
"$php_bin" -S "127.0.0.1:$port" -t public > "$scratch/server.log" 2>&1 &
http_pid=$!
for trial in {1..30}; do
    if curl --noproxy '*' -fsS "http://127.0.0.1:$port/auth/login" >/dev/null 2>&1; then break; fi
    sleep .2
done
CRM_AUDIT_HTTP_URL="http://127.0.0.1:$port/" CRM_AUDIT_HTTP_DIR="$scratch/http" python3 tests/http/finance.py >> "$raw" 2>&1
[[ "$(sql "SELECT COUNT(*) FROM finance_ledger WHERE kind='receipt_correction'" -BN "$db_name")" == 0 ]]
echo 'Upgrade/restore from v0.8/v0.9 and restricted trigger grants: run tests/audit/run.sh separately with trusted synthetic release archives.' >> "$raw"
