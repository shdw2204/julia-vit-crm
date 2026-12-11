#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
previous="$(realpath "${1:?Usage: tests/audit/run.sh path/to/julia_vit_crm_v0.8.zip [path/to/julia_vit_crm_v0.9.zip]}")"
previous_finance=''
if [[ -n "${2:-}" ]]; then previous_finance="$(realpath "$2")"; fi
mysql_cnf="${CRM_AUDIT_MYSQL_CNF:?Set CRM_AUDIT_MYSQL_CNF to a MySQL client option file for an isolated test server.}"
mysql_cnf="$(realpath "$mysql_cnf")"
php_bin="${CRM_AUDIT_PHP:-php}"
composer_bin="${CRM_AUDIT_COMPOSER:-composer}"
mysql_bin="${CRM_AUDIT_MYSQL:-mysql}"
dump_bin="${CRM_AUDIT_MYSQLDUMP:-mysqldump}"
mysql() { "$mysql_bin" --defaults-extra-file="$mysql_cnf" --default-character-set=utf8mb4 "$@"; }
mysql_dump() { "$dump_bin" --defaults-extra-file="$mysql_cnf" --single-transaction --no-tablespaces --routines --triggers --events --set-gtid-purged=OFF "$@"; }
db_host="${CRM_AUDIT_DB_HOST:-127.0.0.1}"
db_port="${CRM_AUDIT_DB_PORT:-3306}"
http_port="${CRM_AUDIT_HTTP_PORT:-18080}"
[[ "$db_host" =~ ^[a-zA-Z0-9.-]+$ && "$db_port" =~ ^[0-9]+$ && "$http_port" =~ ^[0-9]+$ ]]
"$php_bin" -r 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 4 ? 0 : 1);'
mysql -BN -e "SELECT VERSION(), @@GLOBAL.log_bin, @@GLOBAL.log_bin_trust_function_creators"
scratch="$(mktemp -d)"
prefix="crm_audit_$("$php_bin" -r 'echo bin2hex(random_bytes(5));')"
db_user="$prefix"
db_pass="$("$php_bin" -r 'echo bin2hex(random_bytes(16));')"
schemas=(calendar finance old upgrade restored restricted http)
if [[ -n "$previous_finance" ]]; then schemas+=(oldfinance upgradedfinance restoredfinance); fi
created=()
http_pid=''
user_created=0
cleanup() {
    local rc=$?
    if [[ -n "$http_pid" ]]; then kill "$http_pid" 2>/dev/null || true; wait "$http_pid" 2>/dev/null || true; fi
    for db in "${created[@]}"; do mysql -e "DROP DATABASE \`$db\`" || true; done
    if [[ "$user_created" == 1 ]]; then mysql -e "DROP USER '$db_user'@'%'" || true; fi
    if [[ "$rc" == 0 ]]; then rm -rf "$scratch"; else echo "Audit logs retained in $scratch" >&2; fi
}
trap cleanup EXIT
mysql -e "CREATE USER '$db_user'@'%' IDENTIFIED BY '$db_pass'"
user_created=1
for suffix in "${schemas[@]}"; do
    db="${prefix}_$suffix"
    mysql -e "CREATE DATABASE \`$db\`"
    created+=("$db")
    mysql -e "GRANT ALL ON \`$db\`.* TO '$db_user'@'%'"
done
mysql -e "REVOKE TRIGGER ON \`${prefix}_restricted\`.* FROM '$db_user'@'%'"
mkdir -p "$scratch/current" "$scratch/old" "$scratch/http"
cp -R "$root"/{app,public,tests,resources,spark,composer.json,composer.lock} "$scratch/current/"
mkdir -p "$scratch/current/writable"/{cache,debugbar,logs,session,uploads}
unzip -q "$previous" -d "$scratch/old"
current="$scratch/current"
old="$scratch/old/julia_vit_crm"
apps=("$current" "$old")
if [[ -n "$previous_finance" ]]; then
    unzip -q "$previous_finance" -d "$scratch/old_finance"
    old_finance="$scratch/old_finance/julia_vit_crm"
    apps+=("$old_finance")
fi
for app_dir in "${apps[@]}"; do
    (cd "$app_dir" && "$composer_bin" install --no-interaction --no-progress)
done

env_for() {
    local dir=$1
    local schema=$2
    cat > "$dir/.env" <<EOF
CI_ENVIRONMENT = development
app.baseURL = 'http://127.0.0.1:$http_port/'
app.indexPage = ''
database.default.hostname = '$db_host'
database.default.port = $db_port
database.default.database = '${prefix}_$schema'
database.default.username = '$db_user'
database.default.password = '$db_pass'
database.default.DBDriver = MySQLi
calendar.timezone = 'Europe/Moscow'
finance.settingsOwner = 1
registration.teacherOwner = 1
email.fromEmail = 'crm@example.test'
email.fromName = 'CRM test'
email.protocol = 'sendmail'
email.mailPath = '$scratch/http/sendmail'
EOF
}
app() { (cd "$current" && "$php_bin" "$@"); }
db_count() { mysql -BN "${prefix}_$1" -e "$2"; }
add_backup_probes() {
    mysql "${prefix}_$1" <<'SQL'
CREATE PROCEDURE crm_audit_backup_probe() SELECT 'crm-audit-restored';
CREATE EVENT crm_audit_backup_event ON SCHEDULE EVERY 1 DAY DISABLE DO SELECT 'crm-audit-restored';
SQL
}
object_manifest() {
    mysql -BN "${prefix}_$1" <<'SQL'
SELECT TRIGGER_NAME, EVENT_MANIPULATION, ACTION_TIMING, ACTION_ORDER, EVENT_OBJECT_TABLE,
       DEFINER, SQL_MODE, HEX(ACTION_STATEMENT)
  FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() ORDER BY TRIGGER_NAME;
SELECT ROUTINE_NAME, ROUTINE_TYPE, DEFINER, SQL_MODE, HEX(ROUTINE_DEFINITION)
  FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE() ORDER BY ROUTINE_NAME;
SELECT EVENT_NAME, STATUS, DEFINER, SQL_MODE, HEX(EVENT_DEFINITION), INTERVAL_VALUE, INTERVAL_FIELD
  FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE() ORDER BY EVENT_NAME;
SQL
}
assert_backup_objects() {
    local triggers
    object_manifest "$1" > "$scratch/objects.before"
    object_manifest "$2" > "$scratch/objects.after"
    cmp "$scratch/objects.before" "$scratch/objects.after"
    triggers=$(db_count "$2" 'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()')
    [[ "$triggers" -gt 0 ]]
    [[ "$(db_count "$2" 'CALL crm_audit_backup_probe()')" == crm-audit-restored ]]
    [[ "$(db_count "$2" "SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE() AND EVENT_NAME='crm_audit_backup_event' AND STATUS='DISABLED'")" == 1 ]]
    printf 'OK: restored %s triggers, callable procedure and disabled event (%s → %s)\n' "$triggers" "$1" "$2"
}
assert_migration() {
    local schema=$1
    local version=$2
    [[ "$(db_count "$schema" "SELECT COUNT(*) FROM migrations WHERE version='$version'")" == 1 ]]
}
export DB_HOST="$db_host" DB_PORT="$db_port" DB_USER="$db_user" DB_PASS="$db_pass"
find "$current"/{app,public,tests} -name '*.php' -print0 | xargs -0 -n1 "$php_bin" -l > "$scratch/lint.log"
"$php_bin" -l "$current/spark" >> "$scratch/lint.log"
printf 'OK: PHP lint passed for %s files\n' "$(wc -l < "$scratch/lint.log")"

env_for "$current" calendar
app spark crm:db-session-check
app spark migrate
assert_migration calendar 2026-01-01-000018
DB_NAME="${prefix}_calendar" app tests/database/schema_smoke.php
app tests/database/calendar_smoke.php "${prefix}_calendar"

env_for "$current" finance
app spark migrate
assert_migration finance 2026-01-01-000018
app tests/database/finance_smoke.php "${prefix}_finance"
app spark crm:finance-check
participant="$(app tests/audit/race.php setup)"
[[ "$participant" =~ ^[0-9]+$ ]]
bash "$current/tests/audit/race.sh" "$php_bin" "$current/tests/audit/race.php" "$participant" "$scratch/race"
[[ "$(db_count finance "SELECT COUNT(*) FROM finance_ledger WHERE kind='debit' AND participant_id=$participant")" == 1 ]]
echo 'OK: two PHP processes did not debit the same participant twice'

env_for "$old" old
(cd "$old" && "$php_bin" spark migrate && "$php_bin" tests/database/calendar_smoke.php "${prefix}_old")
assert_migration old 2026-01-01-000016
mysql "${prefix}_old" -e "UPDATE users SET timezone='Europe/Berlin' WHERE id=1; UPDATE calendar_series SET timezone='Asia/Tokyo' ORDER BY id LIMIT 1;"
mysql_dump "${prefix}_old" > "$scratch/baseline.sql"
mysql "${prefix}_upgrade" < "$scratch/baseline.sql"
env_for "$current" upgrade
migration_018="$current/app/Database/Migrations/2026-01-01-000018_AddCalendarAndFinanceTimeZones.php"
migration_019="$current/app/Database/Migrations/2026-01-01-000019_CreateNotifications.php"
mv "$migration_018" "$scratch/018.php"
mv "$migration_019" "$scratch/019.php"
migration_020="$current/app/Database/Migrations/2026-01-01-000020_CreateHomework.php"
mv "$migration_020" "$scratch/020.php"
migration_021="$current/app/Database/Migrations/2026-01-01-000021_CreateProgress.php"
mv "$migration_021" "$scratch/021.php"
migration_022="$current/app/Database/Migrations/2026-01-01-000022_CreateFeedback.php"
mv "$migration_022" "$scratch/022.php"
learning_migration="$current/app/Database/Migrations/2026-01-01-000023_CreateLearningPlans.php"
mv "$learning_migration" "$scratch/023.php"
ownership_migration="$current/app/Database/Migrations/2026-01-01-000024_AddDataOwnership.php"
mv "$ownership_migration" "$scratch/024.php"

app spark migrate
assert_migration upgrade 2026-01-01-000017
echo 'Checkpoint: v0.8 → v0.9 (017)'
app tests/audit/compare.php "${prefix}_old" "${prefix}_upgrade"
mv "$scratch/018.php" "$migration_018"
mv "$scratch/019.php" "$migration_019"
mv "$scratch/020.php" "$migration_020"
mv "$scratch/021.php" "$migration_021"
mv "$scratch/022.php" "$migration_022"
mv "$scratch/023.php" "$learning_migration"
mv "$scratch/024.php" "$ownership_migration"
app spark migrate
assert_migration upgrade 2026-01-01-000018
echo 'Checkpoint: v0.9.1 (018)'
app tests/audit/compare.php "${prefix}_old" "${prefix}_upgrade"
[[ "$(db_count upgrade 'SELECT COUNT(*) FROM finance_ledger')" == 0 ]]
[[ "$(db_count upgrade "SELECT COUNT(*) FROM users WHERE timezone='Europe/Berlin'")" == 1 ]]
[[ "$(db_count upgrade "SELECT COUNT(*) FROM calendar_series WHERE timezone='Asia/Tokyo'")" == 1 ]]
mysql "${prefix}_upgrade" -e "UPDATE crm_time_settings SET finance_timezone='America/New_York' WHERE id=1"
add_backup_probes upgrade
mysql_dump "${prefix}_upgrade" > "$scratch/audit.sql"
mysql "${prefix}_restored" < "$scratch/audit.sql"
app tests/audit/compare.php "${prefix}_upgrade" "${prefix}_restored"
assert_backup_objects upgrade restored
[[ "$(db_count restored "SELECT COUNT(*) FROM crm_time_settings WHERE finance_timezone='America/New_York'")" == 1 ]]

if [[ -n "$previous_finance" ]]; then
    env_for "$old_finance" oldfinance
    (cd "$old_finance" && "$php_bin" spark migrate && "$php_bin" tests/database/finance_smoke.php "${prefix}_oldfinance")
    assert_migration oldfinance 2026-01-01-000017
    add_backup_probes oldfinance
    mysql_dump "${prefix}_oldfinance" > "$scratch/finance-v09.sql"
    mysql "${prefix}_restoredfinance" < "$scratch/finance-v09.sql"
    app tests/audit/compare.php "${prefix}_oldfinance" "${prefix}_restoredfinance"
    assert_backup_objects oldfinance restoredfinance
    ledger_count=$(db_count restoredfinance 'SELECT COUNT(*) FROM finance_ledger')
    [[ "$ledger_count" -gt 0 ]]
    if mysql "${prefix}_restoredfinance" -e 'UPDATE finance_ledger SET reason=reason ORDER BY id LIMIT 1' > "$scratch/restore-guard.log" 2>&1; then
        echo 'A restored immutable ledger accepted an UPDATE.' >&2
        exit 1
    fi
    grep -q 'Financial facts are immutable' "$scratch/restore-guard.log"
    printf 'OK: %s finance ledger rows restored and journal immutability still enforced\n' "$ledger_count"
    mysql "${prefix}_upgradedfinance" < "$scratch/finance-v09.sql"
    env_for "$current" upgradedfinance
    app spark migrate
    assert_migration upgradedfinance 2026-01-01-000018
    echo 'Checkpoint: populated v0.9 finances → v0.9.1'
    app tests/audit/compare.php "${prefix}_oldfinance" "${prefix}_upgradedfinance"
    app spark crm:finance-check
fi

mysql "${prefix}_restricted" < "$scratch/baseline.sql"
env_for "$current" restricted
app spark migrate > "$scratch/restricted.log" 2>&1 || true
grep -Ei 'TRIGGER.*denied|TRIGGER privilege' "$scratch/restricted.log"
[[ "$(db_count restricted "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name LIKE 'finance_%'")" == 0 ]]
echo 'OK: denied TRIGGER permission did not leave financial tables or the preflight table'

env_for "$current" http
app spark migrate
assert_migration http 2026-01-01-000018
mysql "${prefix}_http" < "$current/tests/http/fixture.sql.example"
mysql "${prefix}_http" -e "UPDATE student_groups SET teacher_id=1 WHERE id=25; UPDATE calendar_entries SET teacher_id=1 WHERE id=100;"
mock_hash="$("$php_bin" -r 'echo password_hash("local-calendar-test-password", PASSWORD_DEFAULT);')"
mysql "${prefix}_http" -e "UPDATE users SET password_hash='$mock_hash'"
cat > "$scratch/http/sendmail" <<'MAIL'
#!/bin/sh
cat > "$(dirname "$0")/mail.eml"
MAIL
chmod +x "$scratch/http/sendmail"
# Start the actual PHP binary in this shell so the trap can stop it.
(cd "$current" && exec "$php_bin" -S "127.0.0.1:$http_port" -t public) > "$scratch/http/server.log" 2>&1 &
http_pid=$!
for trial in {1..30}; do
    if curl --noproxy '*' -fsS "http://127.0.0.1:$http_port/auth/login" >/dev/null 2>&1; then break; fi
    sleep .2
done
CRM_AUDIT_HTTP_URL="http://127.0.0.1:$http_port/" CRM_AUDIT_HTTP_DIR="$scratch/http" python3 "$current/tests/http/finance.py"
[[ "$(db_count http "SELECT COUNT(*) FROM finance_ledger WHERE kind='receipt_correction'")" == 0 ]]
echo 'OK: full calendar/finance audit completed'
