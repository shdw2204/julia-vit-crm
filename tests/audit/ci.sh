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
http_group=0
user_created=0
container=${CRM_CI_MYSQL_CONTAINER:-}
if [[ -n "$container" ]]; then
    mysql_admin_command=(docker exec -i "$container" mysql --default-character-set=utf8mb4 --protocol=socket -uroot)
else
    cnf=$(realpath "${CRM_AUDIT_MYSQL_CNF:?Use an isolated MySQL server and set CRM_AUDIT_MYSQL_CNF.}")
    mysql_admin_command=("$mysql_bin" --defaults-extra-file="$cnf" --default-character-set=utf8mb4)
fi
mysql_admin() {
    "${mysql_admin_command[@]}" "$@"
}
sql() { printf '%s\n' "$1" | mysql_admin "${@:2}"; }
cleanup() {
    local rc=$?
    trap - EXIT
    set +e
    if [[ -n "$http_pid" ]]; then
        if (( http_group )); then kill -- "-$http_pid" 2>/dev/null; else kill "$http_pid" 2>/dev/null; fi
        wait "$http_pid" 2>/dev/null
    fi
    for schema in "${schemas[@]}"; do sql "DROP DATABASE IF EXISTS \`$schema\`" >> "$raw" 2>&1; done
    if [[ "$user_created" == 1 ]]; then sql "DROP USER IF EXISTS '$prefix'@'%'" >> "$raw" 2>&1; fi
    python3 - "$raw" "$report/smoke.log" <<'PY'
import os
import re
import sys
from pathlib import Path
src, dst = map(Path, sys.argv[1:])
log = src.read_text(errors="replace").replace(os.environ["CRM_CI_TEST_PASSWORD"], "[redacted]")
for key in ('CRM_SYNTHETIC_ROBO_1', 'CRM_SYNTHETIC_ROBO_2'):
    secret = os.environ.get(key)
    if secret:
        log = log.replace(secret, '[redacted]')
log = re.sub(r'(auth/invitation/)[0-9a-f]{64}', r'\1[redacted]', log)
dst.write_text(log)
PY
    if [[ "$rc" != 0 ]]; then tail -90 "$report/smoke.log" >&2; else cat "$report/smoke.log"; fi
    rm -rf "$scratch"
    exit "$rc"
}
trap cleanup EXIT
sql "CREATE USER '$prefix'@'%' IDENTIFIED BY '$CRM_CI_TEST_PASSWORD'" >> "$raw" 2>&1
user_created=1
for suffix in planupgrade bootstrap calendar finance http notifications homework ownership final; do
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
finance.settingsOwner = 1
registration.teacherOwner = 1
system.operatorId = 1
system.testMailRecipient = 'system-check@example.test'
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

# Exercise 034 with a previously populated plan, before any application code uses row_id.
personal_migration=app/Database/Migrations/2026-01-01-000042_PersonalCalendar.php
mv "$personal_migration" "$scratch/042.php"
env_for planupgrade
undated=app/Database/Migrations/2026-01-01-000034_AllowUnscheduledPlanLessons.php
mv "$undated" "$scratch/034.php"
upgrade37=app/Database/Migrations/2026-01-01-000037_TeacherLinks.php
upgrade38=app/Database/Migrations/2026-01-01-000038_KeepPackageMoney.php
mv "$upgrade37" "$scratch/upgrade37.php"
mv "$upgrade38" "$scratch/upgrade38.php"
migrate
mysql_admin "$db_name" < tests/http/fixture.sql.example >> "$raw" 2>&1
sql "INSERT INTO learning_programs(id,teacher_id,request_key,created_at,updated_at)
    VALUES(1,1,REPEAT('b',32),UTC_TIMESTAMP(),UTC_TIMESTAMP());
    INSERT INTO learning_versions(id,program_id,number,title,description,subject_id,direction_id,exam_year,duration_hours,difficulty,published_at,created_at,updated_at)
    VALUES(1,1,1,'Существующий план','',1,1,2027,40,'basic',UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP());
    INSERT INTO learning_assignments(id,program_id,version_id,preparation_id,student_id,created_at)
    VALUES(1,1,1,11,10,UTC_TIMESTAMP());
    INSERT INTO learning_plan_lessons(assignment_id,entry_id,position,node_key,teacher_comment,automatically_planned,topic_minutes)
    VALUES(1,100,1,REPEAT('a',32),'Материал',1,JSON_ARRAY(JSON_OBJECT('node',REPEAT('a',32),'minutes',45)));" "$db_name" >> "$raw" 2>&1
snapshot_plan='SELECT assignment_id,entry_id,position,node_key,teacher_comment,automatically_planned,topic_minutes FROM learning_plan_lessons;
    CHECKSUM TABLE learning_programs,learning_versions,learning_assignments,learning_history,calendar_entries;'
prior_plan=$(sql "$snapshot_plan" -BN "$db_name")
mv "$scratch/034.php" "$undated"
migrate
[[ "$(sql "$snapshot_plan" -BN "$db_name")" == "$prior_plan" ]]
echo 'OK: migration 034 preserved prior plan, calendar link, topic minutes and comment.' >> "$raw"
sql "UPDATE calendar_entries SET status='confirmed',confirmed_by=1,confirmed_at=UTC_TIMESTAMP() WHERE id=100;
    INSERT INTO calendar_participants(id,entry_id,preparation_id,student_id,attendance,charge_decision,charge_source)
    VALUES(100,100,11,10,'present','half','manual');
    INSERT INTO finance_payments(id,student_id,amount_cents,received_on,created_by,created_at,confirmed_by,confirmed_at)
    VALUES(1,10,150001,CURDATE(),1,UTC_TIMESTAMP(),1,UTC_TIMESTAMP());
    INSERT INTO finance_allocations(id,payment_id,preparation_id,amount_cents) VALUES(1,1,11,150001);
    INSERT INTO finance_packages(id,preparation_id,name,lesson_count,price_cents,validity_days,purchased_at,activated_on,expires_before)
    VALUES(1,11,'Legacy half',1,150001,30,UTC_TIMESTAMP(),CURDATE(),CURDATE()+INTERVAL 30 DAY);
    INSERT INTO finance_funding(package_id,allocation_id,preparation_id,amount_cents) VALUES(1,1,11,150001);
    INSERT INTO finance_ledger(kind,actor_id,occurred_at,effective_on,amount_cents,lesson_count,payment_id,allocation_id,package_id,preparation_id,participant_id,entry_id,slot_no,reason,details)
    VALUES('debit',1,UTC_TIMESTAMP(),CURDATE(),75001,1,NULL,NULL,1,11,100,100,1,'Legacy half',JSON_OBJECT('rate',50,'slot_cents',150001,'waived_cents',75000));
    INSERT INTO finance_slots(package_id,slot_no,amount_cents,active_participant_id,active_debit_id)
    VALUES(1,1,150001,100,LAST_INSERT_ID());
    INSERT INTO homework_assignments(teacher_id,title,description,instructions,preparation_ids,group_ids,status,due_at,created_at,updated_at)
    VALUES(1,'Legacy 036','Keep','',JSON_ARRAY(11),JSON_ARRAY(),'draft',UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP());" "$db_name" >> "$raw" 2>&1
old_links=$(sql 'CHECKSUM TABLE homework_assignments,finance_payments,finance_ledger,finance_slots,finance_packages' -BN "$db_name")
mv "$scratch/upgrade37.php" "$upgrade37"
migrate
[[ "$(sql 'SELECT COUNT(*) FROM homework_assignments WHERE title="Legacy 036" AND plan_topic IS NULL' -BN "$db_name")" == 1 ]]
[[ "$(sql 'SELECT COUNT(*) FROM teacher_receipts' -BN "$db_name")" == 0 ]]
before_money=$(sql 'CHECKSUM TABLE homework_assignments,finance_payments,finance_ledger,finance_slots,finance_packages' -BN "$db_name")
mv "$scratch/upgrade38.php" "$upgrade38"
migrate
[[ "$(sql 'CHECKSUM TABLE homework_assignments,finance_payments,finance_ledger,finance_slots,finance_packages' -BN "$db_name")" == "$before_money" ]]
[[ "$(sql 'SELECT COUNT(*) FROM finance_residual_funding' -BN "$db_name")" == 0 ]]
[[ "$(sql "SELECT amount_cents FROM finance_ledger WHERE details->>'$.waived_cents'=75000 AND details->>'$.retained_cents' IS NULL" -BN "$db_name")" == 75001 ]]
echo 'OK: 037 preserves existing homework and 038 leaves legacy half-charge and package records untouched.' >> "$raw"


sql "INSERT INTO calendar_entries(type,title,starts_at,ends_at,status) VALUES('personal','Legacy 041','2010-01-01','2010-01-02','scheduled');
INSERT INTO calendar_series(title,anchor_local,timezone,duration_minutes,frequency,repeat_every,preparation_id)
SELECT 'Legacy','2010-01-01','UTC',90,'weekly',1,id FROM preparations LIMIT 1;" "$db_name"

calendar_snapshot="SELECT id,title,starts_at,ends_at,status,series_id,teacher_id FROM calendar_entries ORDER BY id;
SELECT id,title,anchor_local,duration_minutes,frequency,teacher_id FROM calendar_series ORDER BY id;
CHECKSUM TABLE calendar_history,calendar_participants,finance_ledger,learning_plan_lessons;"
before42=$(sql "$calendar_snapshot" -BN "$db_name")
mv "$scratch/042.php" "$personal_migration"
migrate
[[ "$(sql "$calendar_snapshot" -BN "$db_name")" == "$before42" ]]
sql "DELETE FROM calendar_entries WHERE title='Legacy 041';" "$db_name"
echo 'OK: migration 042 preserves legacy calendar data.' >> "$raw"
env_for bootstrap
migrate
CRM_TEACHER_EMAIL='first-bootstrap@example.test' CRM_TEACHER_PASSWORD="$CRM_CI_TEST_PASSWORD" \
    "$php_bin" spark crm:create-teacher >> "$raw" 2>&1 &
first_bootstrap=$!
CRM_TEACHER_EMAIL='second-bootstrap@example.test' CRM_TEACHER_PASSWORD="$CRM_CI_TEST_PASSWORD" \
    "$php_bin" spark crm:create-teacher >> "$raw" 2>&1 &
second_bootstrap=$!
first_result=0
second_result=0
wait "$first_bootstrap" || first_result=$?
wait "$second_bootstrap" || second_result=$?
[[ "$first_result:$second_result" == 0:1 || "$first_result:$second_result" == 1:0 ]]
[[ "$(sql "SELECT COUNT(*) FROM users WHERE role='teacher' AND status='active'" -BN "$db_name")" == 1 ]]
echo 'OK: concurrent initial provisioning creates one teacher in a clean synthetic database.' >> "$raw"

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
sql 'UPDATE student_groups SET teacher_id=1 WHERE id=25; UPDATE calendar_entries SET teacher_id=1 WHERE id=100;' "$db_name" >> "$raw" 2>&1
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
[[ "$(sql "SELECT COUNT(*) FROM finance_ledger WHERE kind='receipt_correction'" -BN "$db_name")" == 1 ]]
[[ "$(sql "SELECT COUNT(*) FROM finance_payments WHERE reference IS NULL AND confirmed_at IS NOT NULL
    AND ((student_id=12 AND amount_cents=65001) OR (student_id=10 AND amount_cents=2507))" -BN "$db_name")" == 2 ]]
[[ "$(sql "SELECT COUNT(*) FROM finance_payments" -BN "$db_name")" == 2 ]]
kill "$http_pid"
wait "$http_pid" 2>/dev/null || true
http_pid=''
# New end-to-end flows have their own synthetic data and fake payment credentials.
env_for final 'App\Database\MySQLi'
for schema in kozer1234_julia_crm_test kozer1234_julia_crm "foreign_${prefix}_test" \
    kozer1234_julia_crm_test_copy kozer1234_copy_julia_crm_test "crm_test_${prefix#crm_ci_}"; do
    # CREATE without IF NOT EXISTS ensures cleanup can only remove schemas created by this run.
    sql "CREATE DATABASE \`$schema\` CHARACTER SET utf8mb4" >> "$raw" 2>&1
    schemas+=("$schema")
    sql "GRANT SELECT ON \`${schema//_/\\_}\`.* TO '$prefix'@'%'" >> "$raw" 2>&1
done
app tests/database/robokassa_isolation_smoke.php "$prefix"
export CRM_SYNTHETIC_ROBO_1 CRM_SYNTHETIC_ROBO_2
CRM_SYNTHETIC_ROBO_1=$("$php_bin" -r 'echo bin2hex(random_bytes(20));')
CRM_SYNTHETIC_ROBO_2=$("$php_bin" -r 'echo bin2hex(random_bytes(20));')
cat >> .env <<EOF
payments.robokassaTestDatabase = '$db_name'
payments.robokassaPassword1 = '$CRM_SYNTHETIC_ROBO_1'
payments.robokassaPassword2 = '$CRM_SYNTHETIC_ROBO_2'
EOF
migrate
mysql_admin "$db_name" < tests/http/fixture.sql.example >> "$raw" 2>&1
sql "UPDATE users SET password_hash='$hash';" "$db_name" >> "$raw" 2>&1
mysql_admin "$db_name" < tests/http/final_completion.sql >> "$raw" 2>&1
setsid env PHP_CLI_SERVER_WORKERS=4 "$php_bin" -S "127.0.0.1:$port" -t public > "$scratch/server.log" 2>&1 &
http_pid=$!
http_group=1
for trial in {1..30}; do
    if curl --noproxy '*' -fsS "http://127.0.0.1:$port/auth/login" >/dev/null 2>&1; then break; fi
    sleep .2
done
CRM_AUDIT_PHP="$php_bin" CRM_AUDIT_HTTP_URL="http://127.0.0.1:$port/" CRM_AUDIT_HTTP_DIR="$scratch/http" \
    python3 tests/http/final_completion.py >> "$raw" 2>&1
[[ "$(sql "SELECT CONCAT(s.id,':',u.role,':',u.status,':',u.email_verified_at IS NOT NULL)
    FROM students s JOIN users u ON u.id=s.user_id WHERE u.email='new-invite@example.test'" -BN "$db_name")" == '30:student:active:1' ]]
[[ "$(sql "SELECT COUNT(*) FROM users WHERE email IN ('new-invite@example.test','tampered@example.test')" -BN "$db_name")" == 1 ]]
[[ "$(sql "SELECT COUNT(*) FROM system_events WHERE category='registration' AND action='invitation_accepted' AND object_id=30" -BN "$db_name")" == 1 ]]
[[ "$(sql "SELECT COUNT(*) FROM account_action_logs WHERE target_user_id=2 AND action='revoke_session'" -BN "$db_name")" == 1 ]]
[[ "$(sql "SELECT status FROM system_backups WHERE id=1" -BN "$db_name")" == queued ]]
[[ "$(sql "SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema=DATABASE()
    AND table_name='students' AND index_name IN ('crm_students_owner_name','crm_students_owner_status_name')" -BN "$db_name")" == 2 ]]
[[ "$(sql "SELECT COUNT(*) FROM robokassa_test_orders WHERE paid_at IS NOT NULL" -BN "$db_name")" == 2 ]]
[[ "$(sql "SELECT CONCAT(COUNT(*),':',SUM(amount_cents)) FROM finance_ledger WHERE kind='received'" -BN "$db_name")" == '2:2002' ]]
[[ "$(sql "SELECT GROUP_CONCAT(amount_cents ORDER BY package_id,slot_no) FROM finance_slots" -BN "$db_name")" == '334,334,333,334,334,333' ]]
CRM_AUDIT_HTTP_URL="http://127.0.0.1:$port/" CRM_AUDIT_HTTP_DIR="$scratch/http" \
    python3 tests/http/viewports.py --final >> "$raw" 2>&1
app tests/database/final_audit_smoke.php "$db_name"
app spark crm:finance-check
echo 'OK: final invitation created exactly one linked account; two signed receipts total 2002 cents in six exact slots.' >> "$raw"
CRM_AUDIT_HTTP_URL="http://127.0.0.1:$port/" CRM_AUDIT_HTTP_DIR="$scratch/http" \
    python3 tests/http/student_contacts_history.py "$db_name" "${mysql_admin_command[@]}" >> "$raw" 2>&1
CRM_AUDIT_HTTP_URL="http://127.0.0.1:$port/" CRM_AUDIT_HTTP_DIR="$scratch/http" \
    python3 tests/http/groups.py "$db_name" "${mysql_admin_command[@]}" >> "$raw" 2>&1
# Calendar slots for the invited learner's spreadsheet, isolated to the visual fixture database.
sql "INSERT INTO calendar_entries (teacher_id,type,title,preparation_id,starts_at,ends_at,status)
    SELECT p.created_by,'lesson',CONCAT('Gallery plan slot ',d.day_offset),p.id,
        UTC_DATE()+INTERVAL d.day_offset DAY+INTERVAL 12 HOUR,
        UTC_DATE()+INTERVAL d.day_offset DAY+INTERVAL 13 HOUR,'scheduled'
    FROM learning_assignments a JOIN preparations p ON p.id=a.preparation_id
    JOIN students s ON s.id=p.student_id JOIN users u ON u.id=s.user_id
    CROSS JOIN (SELECT 2 AS day_offset UNION ALL SELECT 3) d
    WHERE u.email='new-invite@example.test';" "$db_name" >> "$raw" 2>&1
sql "INSERT INTO calendar_entries (teacher_id,type,title,preparation_id,starts_at,ends_at,status)
    SELECT p.created_by,'lesson',CONCAT('Контрольный слот ',d.day_offset),p.id,
        '2030-01-09 13:00:00'+INTERVAL d.day_offset DAY,
        '2030-01-09 14:30:00'+INTERVAL d.day_offset DAY,'scheduled'
    FROM learning_assignments a JOIN preparations p ON p.id=a.preparation_id
    JOIN students s ON s.id=p.student_id JOIN users u ON u.id=s.user_id
    CROSS JOIN (SELECT 0 AS day_offset UNION ALL SELECT 5 UNION ALL SELECT 7 UNION ALL SELECT 12) d
    WHERE u.email='new-invite@example.test';" "$db_name" >> "$raw" 2>&1
sql "INSERT INTO calendar_work_hours (teacher_id,weekday,starts_at,ends_at,active,timezone)
    VALUES (1,1,'09:00','19:00',1,'Europe/Moscow'),(1,2,'09:00','19:00',1,'Europe/Moscow'),
        (1,3,'11:00','19:00',1,'Europe/Moscow'),(1,4,'09:00','19:00',1,'Europe/Moscow'),
        (1,5,'09:00','19:00',1,'Europe/Moscow');" "$db_name" >> "$raw" 2>&1
sql "INSERT INTO teaching_conditions(preparation_id,unit_cents,minutes,revision) VALUES(11,12347,90,1)
    ON DUPLICATE KEY UPDATE unit_cents=12347" "$db_name" >> "$raw" 2>&1
mysql_admin "$db_name" < tests/http/reference_fixture.sql >> "$raw" 2>&1
sql "INSERT INTO system_events (owner_id,actor_id,category,action,object_id,occurred_at,before_state,after_state) VALUES
(1,NULL,'settings','historical_unknown_fixture',NULL,'2024-02-29 12:34:56.123456',NULL,JSON_OBJECT('date_format','d/m/Y','time_format','g:i A')),
(1,NULL,'groups','group_updated',999999,'2024-02-29 12:34:57.123456',NULL,NULL);" "$db_name" >> "$raw" 2>&1

python3 -m pip install --disable-pip-version-check --target "$scratch/visual" playwright==1.56.0 Pillow==11.3.0 >> "$raw" 2>&1
# Changes of teaching prices and weekly schedules must not rewrite purchased package terms.
package_max=$(sql 'SELECT COALESCE(MAX(id),0) FROM finance_packages' -BN "$db_name")
package_terms="SELECT id,preparation_id,lesson_count,price_cents,validity_days,purchased_at FROM finance_packages WHERE id<=$package_max ORDER BY id"
purchased_before=$(sql "$package_terms" -BN "$db_name")
PYTHONPATH="$scratch/visual" CRM_AUDIT_HTTP_URL="http://127.0.0.1:$port/" CRM_AUDIT_HTTP_DIR="$scratch/http" \
    python3 tests/http/gallery.py "$report/gallery" >> "$raw" 2>&1
[[ "$(sql "$package_terms" -BN "$db_name")" == "$purchased_before" ]]
echo 'OK: purchased package terms are unchanged after editing teaching prices and schedules.' >> "$raw"
app spark crm:finance-check
[[ "$(sql "SELECT COUNT(*) FROM finance_ledger l JOIN finance_ledger r ON r.reverses_id=l.id
    WHERE l.entry_id=100 AND l.kind='debit' AND l.details->>'$.rate'='50'
      AND l.lesson_count=1 AND l.amount_cents=167 AND l.details->>'$.retained_cents'='167'
      AND r.kind='return' AND r.lesson_count=-1 AND r.amount_cents=-167
      AND l.package_id=r.package_id AND l.slot_no=r.slot_no" -BN "$db_name")" == 1 ]]
echo 'OK: exactly one 50% debit, one whole slot, retained balance and matching return.' >> "$raw"
kill -- "-$http_pid"
wait "$http_pid" 2>/dev/null || true
http_pid=''
http_group=0

# Upgrade an existing 019 schema with fixture records before serving homework.
env_for homework 'App\Database\MySQLi'
plan_rows_migration=app/Database/Migrations/2026-01-01-000032_CreateLearningPlanLessons.php
undated=app/Database/Migrations/2026-01-01-000034_AllowUnscheduledPlanLessons.php
generation_migration=app/Database/Migrations/2026-01-01-000033_AddLearningPlanGeneration.php
link_migration=app/Database/Migrations/2026-01-01-000031_AddHomeworkMaterialUrl.php
mv "$link_migration" "$scratch/031.php"
mv "$undated" "$scratch/034.php"
mv "$generation_migration" "$scratch/033.php"
mv "$plan_rows_migration" "$scratch/032.php"
homework_migration=app/Database/Migrations/2026-01-01-000020_CreateHomework.php
links_migration=app/Database/Migrations/2026-01-01-000037_TeacherLinks.php
mv "$links_migration" "$scratch/037.php"
mv "$homework_migration" "$scratch/020.php"
progress_migration=app/Database/Migrations/2026-01-01-000021_CreateProgress.php
mv "$progress_migration" "$scratch/021.php"
feedback_migration=app/Database/Migrations/2026-01-01-000022_CreateFeedback.php
mv "$feedback_migration" "$scratch/022.php"
learning_migration=app/Database/Migrations/2026-01-01-000023_CreateLearningPlans.php
mv "$learning_migration" "$scratch/023.php"
ownership_migration=app/Database/Migrations/2026-01-01-000024_AddDataOwnership.php
mv "$personal_migration" "$scratch/042.php"
mv "$ownership_migration" "$scratch/024.php"
paged_migration=app/Database/Migrations/2026-01-01-000028_IndexPagedLists.php
mv "$paged_migration" "$scratch/028.php"

migrate
mysql_admin "$db_name" < tests/http/fixture.sql.example >> "$raw" 2>&1
sql "UPDATE users SET password_hash='$hash'; UPDATE users SET timezone='UTC' WHERE id=1; UPDATE users SET timezone='Asia/Tokyo' WHERE id=3;" "$db_name" >> "$raw" 2>&1
sql "INSERT INTO users (id,email,password_hash,role,status,email_verified_at) VALUES (4,'foreign-teacher@example.test','$hash','teacher','active',UTC_TIMESTAMP());" "$db_name" >> "$raw" 2>&1
snapshot=$(sql "SELECT CONCAT((SELECT COUNT(*) FROM users),':',(SELECT COUNT(*) FROM calendar_entries),':',(SELECT COUNT(*) FROM group_memberships),':',(SELECT sha2(GROUP_CONCAT(full_name ORDER BY id),256) FROM students))" -BN "$db_name")
mv "$scratch/020.php" "$homework_migration"
migrate
[[ "$(sql "SELECT CONCAT((SELECT COUNT(*) FROM users),':',(SELECT COUNT(*) FROM calendar_entries),':',(SELECT COUNT(*) FROM group_memberships),':',(SELECT sha2(GROUP_CONCAT(full_name ORDER BY id),256) FROM students))" -BN "$db_name")" == "$snapshot" ]]
echo 'OK: migration 020 upgrades a populated schema at 019 without changing existing records.' >> "$raw"
# Existing reviewed homework has no machine-readable scale. Preserve it when upgrading.
sql "INSERT INTO homework_assignments (teacher_id,title,description,instructions,preparation_ids,group_ids,status,due_at,created_at,updated_at)
     VALUES (1,'Историческая оценка без шкалы','Тест данных 020','',JSON_ARRAY(11),JSON_ARRAY(),'published',UTC_TIMESTAMP()-INTERVAL 1 DAY,UTC_TIMESTAMP()-INTERVAL 3 DAY,UTC_TIMESTAMP());
     INSERT INTO homework_recipients (assignment_id,student_id,sources,status) VALUES (LAST_INSERT_ID(),10,JSON_ARRAY(JSON_OBJECT('preparation_id',11,'group_id',NULL)),'accepted');
     INSERT INTO homework_attempts (recipient_id,attempt_no,answer,submitted_at,submitted_due_at,grade,feedback,reviewed_at,decision)
     VALUES (LAST_INSERT_ID(),1,'Архив ответа',UTC_TIMESTAMP()-INTERVAL 2 DAY,UTC_TIMESTAMP()-INTERVAL 1 DAY,'5','Комментарий к старой работе',UTC_TIMESTAMP()-INTERVAL 1 DAY,'accepted');" "$db_name" >> "$raw" 2>&1
grade_before=$(sql "SELECT CONCAT(grade,':',feedback,':',answer) FROM homework_attempts WHERE id=1" -BN "$db_name")
mv "$scratch/021.php" "$progress_migration"
migrate
[[ "$(sql "SELECT CONCAT(grade,':',feedback,':',answer) FROM homework_attempts WHERE id=1 AND grade_scale IS NULL AND grade_max IS NULL" -BN "$db_name")" == "$grade_before" ]]
echo 'OK: migration 021 preserves reviewed homework from schema 020 without inventing a scale.' >> "$raw"
# This historical smoke sequence uses current application code for intermediate schemas.
mv "$scratch/037.php" "$links_migration"
mv "$scratch/031.php" "$link_migration"
mv "$scratch/024.php" "$ownership_migration"
mv "$scratch/042.php" "$personal_migration"
migrate

sql "INSERT INTO homework_assignments (teacher_id,title,description,instructions,preparation_ids,group_ids,status,due_at,created_at,updated_at)
     VALUES (1,'Просроченная контрольная','Тест просрочки','',JSON_ARRAY(12),JSON_ARRAY(),'published',UTC_TIMESTAMP()-INTERVAL 1 DAY,UTC_TIMESTAMP(),UTC_TIMESTAMP());
     INSERT INTO homework_recipients (assignment_id,student_id,sources) VALUES (LAST_INSERT_ID(),11,JSON_ARRAY(JSON_OBJECT('preparation_id',12,'group_id',NULL)));" "$db_name" >> "$raw" 2>&1

http_group=1
setsid env PHP_CLI_SERVER_WORKERS=4 "$php_bin" -S "127.0.0.1:$port" -t public > "$scratch/server.log" 2>&1 &
http_pid=$!
for trial in {1..30}; do
    if curl --noproxy '*' -fsS "http://127.0.0.1:$port/auth/login" >/dev/null 2>&1; then break; fi
    sleep .2
done
CRM_AUDIT_PHP="$php_bin" CRM_AUDIT_HTTP_URL="http://127.0.0.1:$port/" CRM_AUDIT_HTTP_DIR="$scratch/http" python3 tests/http/homework.py >> "$raw" 2>&1
[[ "$(sql 'SELECT COUNT(*) FROM homework_attempts WHERE submitted_at IS NOT NULL' -BN "$db_name")" == 4 ]]
[[ "$(sql "SELECT COUNT(*) FROM homework_history WHERE action='submitted'" -BN "$db_name")" == 3 ]]
echo 'OK: three successful submissions produced exactly three immutable attempts and three journal entries.' >> "$raw"
CRM_AUDIT_HTTP_URL="http://127.0.0.1:$port/" CRM_AUDIT_HTTP_DIR="$scratch/http" python3 tests/http/progress.py >> "$raw" 2>&1
[[ "$(sql 'SELECT COUNT(*) FROM progress_results' -BN "$db_name")" == 3 ]]
[[ "$(sql 'SELECT COUNT(*) FROM progress_history' -BN "$db_name")" == 5 ]]
[[ "$(sql "SELECT COUNT(*) FROM homework_attempts WHERE grade_scale='points' AND grade_max=25 AND grade='18'" -BN "$db_name")" == 1 ]]
echo 'OK: exact result, history and original homework attempt counts.' >> "$raw"

# Upgrade a populated 021 schema after the homework and progress HTTP scenarios.
kill -- "-$http_pid"
wait "$http_pid" 2>/dev/null || true
http_pid=''
sql "INSERT INTO student_notes (student_id,created_by,title,content)
     VALUES (10,1,'Внутренняя запись для аудита','Текст доступен преподавателю в карточке ученика');" "$db_name" >> "$raw" 2>&1
snapshot_sql='CHECKSUM TABLE students,student_notes,preparations,group_memberships,calendar_entries,calendar_participants,finance_ledger,homework_attempts,progress_results,progress_history,notification_inbox'
before_feedback=$(sql "$snapshot_sql" -BN "$db_name")
mv "$scratch/022.php" "$feedback_migration"
migrate
[[ "$(sql "$snapshot_sql" -BN "$db_name")" == "$before_feedback" ]]
[[ "$(sql 'SELECT COUNT(*) FROM feedback_threads' -BN "$db_name")" == 0 ]]
echo 'OK: migration 022 upgrades populated schema 021 with identical checksums for existing history and notes.' >> "$raw"
setsid env PHP_CLI_SERVER_WORKERS=4 "$php_bin" -S "127.0.0.1:$port" -t public > "$scratch/server.log" 2>&1 &
http_pid=$!
for trial in {1..30}; do
    if curl --noproxy '*' -fsS "http://127.0.0.1:$port/auth/login" >/dev/null 2>&1; then break; fi
    sleep .2
done
CRM_AUDIT_HTTP_URL="http://127.0.0.1:$port/" CRM_AUDIT_HTTP_DIR="$scratch/http" python3 tests/http/feedback.py >> "$raw" 2>&1
[[ "$(sql 'SELECT COUNT(*) FROM feedback_threads' -BN "$db_name")" == 3 ]]
[[ "$(sql 'SELECT COUNT(*) FROM feedback_messages' -BN "$db_name")" == 8 ]]
[[ "$(sql 'SELECT COUNT(*) FROM feedback_history' -BN "$db_name")" == 10 ]]
[[ "$(sql "SELECT COUNT(*) FROM notification_inbox WHERE object_type='feedback_thread' AND in_app=0" -BN "$db_name")" == 3 ]]
echo 'OK: exact thread, message, audit and channel preference counts after concurrent requests.' >> "$raw"

# Update a populated 022 database and preserve all previous module records.
kill -- "-$http_pid"
wait "$http_pid" 2>/dev/null || true
http_pid=''
sql "INSERT INTO student_groups (id,subject_id,direction_id,exam_year,name,status,teacher_id)
    VALUES (26,1,1,2027,'Смешанная тестовая группа','active',NULL), (27,1,1,2027,'Вторая тестовая группа','active',1), (28,1,1,2027,'Пустая собственная группа','forming',4);
    INSERT INTO users (id,email,password_hash,role,status,email_verified_at) VALUES (5,'foreign-pupil@example.test','$hash','student','active',UTC_TIMESTAMP());
    INSERT INTO students (id,full_name,created_by,user_id) VALUES (14,'Контрольный ученик другого преподавателя',4,5);
    INSERT INTO preparations (id,student_id,subject_id,direction_id,exam_year,format,created_by)
    VALUES (14,14,1,1,2027,'group',4);
    UPDATE preparations SET format='group' WHERE id=13;
    UPDATE group_memberships SET status='ended',left_at=UTC_TIMESTAMP(6) WHERE id=2 AND status='active';
    INSERT INTO group_memberships (id,group_id,preparation_id,student_id,joined_at,created_by)
    VALUES (3,25,12,11,UTC_TIMESTAMP(6)-INTERVAL 1 DAY,1),
           (4,26,13,12,UTC_TIMESTAMP(6)-INTERVAL 1 DAY,1),
           (5,26,14,14,UTC_TIMESTAMP(6)-INTERVAL 1 DAY,4);" "$db_name" >> "$raw" 2>&1
snapshot_sql='CHECKSUM TABLE students,student_notes,preparations,student_groups,group_memberships,calendar_entries,calendar_participants,finance_ledger,homework_attempts,progress_results,progress_history,notification_inbox,feedback_threads,feedback_messages,feedback_history'
before_learning=$(sql "$snapshot_sql" -BN "$db_name")
mv "$scratch/023.php" "$learning_migration"
mv "$scratch/032.php" "$plan_rows_migration"
mv "$scratch/033.php" "$generation_migration"
mv "$scratch/034.php" "$undated"
mv "$scratch/028.php" "$paged_migration"
migrate
[[ "$(sql "$snapshot_sql" -BN "$db_name")" == "$before_learning" ]]
echo 'OK: migration 023 upgrades populated schema 022 with identical checksums for existing CRM records.' >> "$raw"
setsid env PHP_CLI_SERVER_WORKERS=4 "$php_bin" -d upload_max_filesize=24M -d post_max_size=25M -S "127.0.0.1:$port" -t public > "$scratch/server.log" 2>&1 &
http_pid=$!
for trial in {1..30}; do
    if curl --noproxy '*' -fsS "http://127.0.0.1:$port/auth/login" >/dev/null 2>&1; then break; fi
    sleep .2
done
before_plan_lessons=$(sql 'CHECKSUM TABLE calendar_entries,calendar_participants,finance_ledger' -BN "$db_name")
CRM_AUDIT_HTTP_URL="http://127.0.0.1:$port/" CRM_AUDIT_HTTP_DIR="$scratch/http" PYTHONPATH="$scratch/visual" python3 tests/http/learning.py "$report/gallery" >> "$raw" 2>&1
[[ "$(sql 'CHECKSUM TABLE calendar_entries,calendar_participants,finance_ledger' -BN "$db_name")" == "$before_plan_lessons" ]]
[[ "$(sql 'SELECT COUNT(*) FROM learning_programs' -BN "$db_name")" == 2 ]]
[[ "$(sql 'SELECT COUNT(*) FROM learning_assignments' -BN "$db_name")" == 3 ]]
[[ "$(sql 'SELECT COUNT(*) FROM learning_links' -BN "$db_name")" == 4 ]]
[[ "$(sql "SELECT COUNT(*) FROM group_memberships WHERE preparation_id=12 AND group_id=27 AND status='active'" -BN "$db_name")" == 1 ]]
[[ "$(sql "SELECT COUNT(*) FROM learning_history WHERE action='progress'" -BN "$db_name")" == 9 ]]
echo 'OK: exact plan, assignment, link and progress counts, and verified roster transfer.' >> "$raw"

# Both accounts can use their own records. A foreign payment, group and lesson stay inaccessible.
sql "INSERT INTO finance_payments (id,amount_cents,received_on,reference,created_by,created_at,confirmed_by,confirmed_at)
     VALUES (700,1001,'2000-01-01','ISO-OWNER-1',1,UTC_TIMESTAMP(),1,UTC_TIMESTAMP()),
            (701,2202,'2000-01-01','ISO-OWNER-4',4,UTC_TIMESTAMP(),NULL,NULL);
     INSERT INTO finance_ledger (kind,actor_id,occurred_at,effective_on,amount_cents,payment_id,reason)
     VALUES ('received',1,UTC_TIMESTAMP(),'2000-01-01',1001,700,'Synthetic ownership test');
     INSERT INTO calendar_entries (id,teacher_id,type,title,group_id,starts_at,ends_at,status)
     VALUES (702,1,'lesson','Доступное для подтверждения тестовое занятие',25,
         UTC_TIMESTAMP()-INTERVAL 3 DAY,UTC_TIMESTAMP()-INTERVAL 2 DAY,'scheduled');
     INSERT INTO calendar_entries (id,type,title,preparation_id,starts_at,ends_at,status,confirmed_by,confirmed_at)
     VALUES (703,'lesson','Карантин истории',11,'2000-01-03 10:00:00','2000-01-03 11:00:00','confirmed',1,'2000-01-03 11:00:00');
     INSERT INTO calendar_participants (entry_id,preparation_id,student_id) VALUES (703,11,10);" "$db_name" >> "$raw" 2>&1
CRM_AUDIT_HTTP_URL="http://127.0.0.1:$port/" CRM_AUDIT_HTTP_DIR="$scratch/http" python3 tests/http/ownership.py --create-empty-group >> "$raw" 2>&1
[[ "$(sql "SELECT CONCAT(g.teacher_id,':',COUNT(m.id)) FROM student_groups g LEFT JOIN group_memberships m ON m.group_id=g.id WHERE g.name='Проверка владельца новой группы' GROUP BY g.id" -BN "$db_name")" == '4:0' ]]
before_iso=$(sql 'CHECKSUM TABLE student_groups,group_memberships,calendar_entries,calendar_participants,finance_payments,finance_allocations,finance_ledger,finance_requests,crm_time_settings,notification_inbox,notification_deliveries' -BN "$db_name")
CRM_AUDIT_HTTP_URL="http://127.0.0.1:$port/" CRM_AUDIT_HTTP_DIR="$scratch/http" python3 tests/http/ownership.py >> "$raw" 2>&1
[[ "$(sql 'CHECKSUM TABLE student_groups,group_memberships,calendar_entries,calendar_participants,finance_payments,finance_allocations,finance_ledger,finance_requests,crm_time_settings,notification_inbox,notification_deliveries' -BN "$db_name")" == "$before_iso" ]]
echo 'OK: rejected requests left groups, calendar, ledger and notification records unchanged.' >> "$raw"

# Analytics has no schema changes. Test against the populated main schema at version 023.
sql "UPDATE calendar_participants SET attendance='present' WHERE entry_id=100 AND preparation_id=11;
     UPDATE calendar_participants SET attendance='absent' WHERE entry_id=100 AND preparation_id=12;
     INSERT INTO calendar_entries (type,title,preparation_id,starts_at,ends_at,status,teacher_id)
     VALUES ('lesson','Контроль локальной границы',13,'2081-01-01 15:00:00','2081-01-01 16:00:00','scheduled',1);
     UPDATE students SET full_name='=Формула из профиля' WHERE id=12;" "$db_name" >> "$raw" 2>&1
before_reports=$(sql "$snapshot_sql" -BN "$db_name")
CRM_AUDIT_HTTP_URL="http://127.0.0.1:$port/" CRM_AUDIT_HTTP_DIR="$scratch/http" python3 tests/http/analytics.py >> "$raw" 2>&1
[[ "$(sql "$snapshot_sql" -BN "$db_name")" == "$before_reports" ]]
echo 'OK: read-only analytics and CSV leave existing module records unchanged.' >> "$raw"
sql "INSERT INTO calendar_entries (type,title,preparation_id,starts_at,ends_at,status,teacher_id)
     WITH RECURSIVE seq(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM seq WHERE n<750)
     SELECT 'lesson','Нагрузка аналитики',IF(d.n<8,13,14),
         TIMESTAMP('2080-08-03 10:00:00') + INTERVAL seq.n SECOND,
         TIMESTAMP('2080-08-03 11:00:00') + INTERVAL seq.n SECOND,'scheduled',IF(d.n<8,1,4)
     FROM seq CROSS JOIN (SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3
       UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d;" "$db_name" >> "$raw" 2>&1
sql "INSERT INTO progress_results (teacher_id,preparation_id,student_id,title,scale,score,max_score,comment,strengths,focus,assessed_at)
     WITH RECURSIVE seq(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM seq WHERE n<750)
     SELECT 1,13,12,'Нагрузочная оценка','percent',83,100,'','','',
       TIMESTAMP('2080-08-03 10:00:00') + INTERVAL n SECOND FROM seq;
     INSERT INTO finance_payments (amount_cents,received_on,reference,created_by,created_at,confirmed_by,confirmed_at)
     WITH RECURSIVE seq(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM seq WHERE n<750)
     SELECT 101,'2080-08-03',CONCAT('PERFORMANCE-',n),1,'2080-08-03 10:00:00',1,'2080-08-03 10:00:00' FROM seq;
     INSERT INTO finance_ledger (kind,actor_id,occurred_at,effective_on,amount_cents,payment_id,reason)
     SELECT 'received',1,confirmed_at,received_on,amount_cents,id,'Изолированная нагрузочная проверка'
     FROM finance_payments WHERE reference LIKE 'PERFORMANCE-%';" "$db_name" >> "$raw" 2>&1
CRM_AUDIT_HTTP_URL="http://127.0.0.1:$port/" CRM_AUDIT_HTTP_DIR="$scratch/http" python3 tests/http/analytics.py --performance >> "$raw" 2>&1

CRM_AUDIT_HTTP_URL="http://127.0.0.1:$port/" CRM_AUDIT_HTTP_DIR="$scratch/http" python3 tests/http/viewports.py >> "$raw" 2>&1
CRM_AUDIT_HTTP_URL="http://127.0.0.1:$port/" CRM_AUDIT_HTTP_DIR="$scratch/http" python3 tests/http/system_module.py >> "$raw" 2>&1
CRM_AUDIT_HTTP_URL="http://127.0.0.1:$port/" CRM_AUDIT_HTTP_DIR="$scratch/http" python3 tests/http/comprehensive.py >> "$raw" 2>&1

# Test recovery with stopped writers. Only the disposable service schemas and synthetic files are used.
kill -- "-$http_pid"
wait "$http_pid" 2>/dev/null || true
http_pid=''
restore_schema="${prefix}_restore"
sql "CREATE DATABASE \`$restore_schema\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci" >> "$raw" 2>&1
schemas+=("$restore_schema")
sql 'CREATE PROCEDURE audit_restore_probe() SELECT 1;
    CREATE EVENT audit_restore_event ON SCHEDULE AT CURRENT_TIMESTAMP + INTERVAL 1 DAY DISABLE DO SELECT 1;' "$db_name" >> "$raw" 2>&1
fixtures="$scratch/recovery"
mkdir -p "$fixtures/restored"
dump_flags=(--single-transaction --no-tablespaces --routines --triggers --events --set-gtid-purged=OFF)
if [[ -n "$container" ]]; then
    docker exec "$container" mysqldump --protocol=socket -uroot "${dump_flags[@]}" "$db_name" > "$fixtures/db.sql" 2>> "$raw"
else
    mysqldump --defaults-extra-file="$cnf" "${dump_flags[@]}" "$db_name" > "$fixtures/db.sql" 2>> "$raw"
fi
tar -C writable -czf "$fixtures/uploads.tar.gz" uploads
(cd "$fixtures" && sha256sum db.sql uploads.tar.gz > SHA256SUMS && sha256sum --check SHA256SUMS) >> "$raw" 2>&1
mysql_admin "$restore_schema" < "$fixtures/db.sql" >> "$raw" 2>&1
tar -C "$fixtures/restored" -xzf "$fixtures/uploads.tar.gz"
diff -r writable/uploads "$fixtures/restored/uploads" >> "$raw" 2>&1
restored_snapshot="$snapshot_sql,finance_payments,finance_allocations,finance_packages,finance_slots,finance_freezes,finance_residual_funding,teacher_receipts,migrations,learning_assignments,learning_states,learning_history"
[[ "$(sql "$restored_snapshot" -BN "$db_name" | cut -f2-)" == "$(sql "$restored_snapshot" -BN "$restore_schema" | cut -f2-)" ]]
[[ "$(sql 'CALL audit_restore_probe()' -BN "$restore_schema")" == 1 ]]
for spec in 'TRIGGERS TRIGGER_SCHEMA TRIGGER_NAME' 'ROUTINES ROUTINE_SCHEMA ROUTINE_NAME' 'EVENTS EVENT_SCHEMA EVENT_NAME'; do
    read -r relation schema_column object_column <<< "$spec"
    original=$(sql "SELECT $object_column FROM information_schema.$relation WHERE $schema_column='$db_name' ORDER BY $object_column" -BN)
    [[ -n "$original" && "$original" == "$(sql "SELECT $object_column FROM information_schema.$relation WHERE $schema_column='$restore_schema' ORDER BY $object_column" -BN)" ]]
done
echo 'OK: cold restore of the synthetic current schema and private uploads, application checksums and triggers/routines/events verified.' >> "$raw"

echo 'Upgrade/restore from v0.8/v0.9 and restricted trigger grants: run tests/audit/run.sh separately with trusted synthetic release archives.' >> "$raw"

# Independent populated 023 to 024 upgrade.
mv "$link_migration" "$scratch/031.php"
mv "$undated" "$scratch/034.php"
mv "$generation_migration" "$scratch/033.php"
mv "$plan_rows_migration" "$scratch/032.php"
env_for ownership 'App\Database\MySQLi'
system_migration=app/Database/Migrations/2026-01-01-000025_CreateSystemModule.php
mv "$system_migration" "$scratch/025.php"
audit_migrations=(app/Database/Migrations/2026-01-01-000029_*.php app/Database/Migrations/2026-01-01-000030_*.php)
for path in "${audit_migrations[@]}"; do mv "$path" "$scratch/"; done
final_migrations=(app/Database/Migrations/2026-01-01-00002{6,7,8}_*.php)
for path in "${final_migrations[@]}"; do mv "$path" "$scratch/"; done
mv "$personal_migration" "$scratch/042.php"
mv "$ownership_migration" "$scratch/024.php"
migrate
mysql_admin "$db_name" < tests/http/fixture.sql.example >> "$raw" 2>&1
sql "INSERT INTO users (id,email,password_hash,role,status) VALUES (4,'second@example.test','test','teacher','active');
INSERT INTO student_groups (id,subject_id,direction_id,exam_year,name,status) VALUES (26,1,1,2027,'Legacy empty','active'),(27,1,1,2027,'Legacy mixed','active');
INSERT INTO students (id,full_name,created_by) VALUES (14,'Legacy foreign',4);
INSERT INTO preparations (id,student_id,subject_id,direction_id,exam_year,format,created_by) VALUES (14,14,1,1,2027,'group',4);
INSERT INTO group_memberships (group_id,preparation_id,student_id,status,joined_at,left_at,created_by)
VALUES (27,11,10,'ended','2026-01-01','2026-01-02',1),(27,14,14,'ended','2026-01-01','2026-01-02',4);
INSERT INTO calendar_series (id,title,preparation_id,anchor_local,timezone,duration_minutes,frequency,repeat_every,stopped_at)
VALUES (50,'Verified series',11,'2026-01-05 11:00:00','UTC',60,'weekly',1,'2026-02-01'),
       (51,'Contradictory family root',11,'2026-01-05 11:00:00','UTC',60,'weekly',1,'2026-02-01'),
       (52,'Contradictory family child',14,'2026-01-05 11:00:00','UTC',60,'weekly',1,'2026-02-01');
UPDATE calendar_series SET root_series_id=51 WHERE id=52;
INSERT INTO calendar_history (entity_type,entity_id,action,actor_id,occurred_at,after_state)
VALUES ('series',50,'created',1,'2026-01-05',JSON_OBJECT('id',50)),
       ('series',51,'created',1,'2026-01-05',JSON_OBJECT('id',51)),
       ('series',52,'created',4,'2026-01-05',JSON_OBJECT('id',52));
INSERT INTO calendar_entries (id,type,title,preparation_id,series_id,occurrence_local,starts_at,ends_at,status)
VALUES (110,'lesson','Safe inherited owner',11,50,'2026-01-05 11:00:00','2026-01-05 11:00:00','2026-01-05 12:00:00','scheduled'),
       (111,'lesson','Same teacher wrong preparation',12,50,'2026-01-12 11:00:00','2026-01-12 11:00:00','2026-01-12 12:00:00','scheduled'),
       (112,'lesson','Wrong creation author',11,50,'2026-01-19 11:00:00','2026-01-19 11:00:00','2026-01-19 12:00:00','scheduled'),
       (113,'lesson','Unknown creation author',11,50,'2026-01-26 11:00:00','2026-01-26 11:00:00','2026-01-26 12:00:00','scheduled'),
       (114,'lesson','Family quarantined',11,51,'2026-01-05 11:00:00','2026-01-05 11:00:00','2026-01-05 12:00:00','scheduled'),
       (115,'lesson','Insufficient source evidence',11,NULL,NULL,'2026-01-08 11:00:00','2026-01-08 12:00:00','scheduled'),
       (116,'lesson','Contradictory frozen participant',11,50,'2026-02-02 11:00:00','2026-02-02 11:00:00','2026-02-02 12:00:00','cancelled');
INSERT INTO calendar_participants (entry_id,preparation_id,student_id) VALUES (116,14,14);
INSERT INTO calendar_history (entity_type,entity_id,action,actor_id,occurred_at,after_state)
VALUES ('entry',110,'generated',NULL,'2026-01-05',JSON_OBJECT('id',110)),
       ('entry',112,'created',4,'2026-01-19',JSON_OBJECT('id',112)),
       ('entry',113,'created',NULL,'2026-01-26',JSON_OBJECT('id',113));
INSERT INTO finance_payments (id,amount_cents,received_on,created_by,created_at,confirmed_by,confirmed_at) VALUES (1,1101,'2026-01-01',1,'2026-01-01',1,'2026-01-01');
INSERT INTO finance_allocations (payment_id,preparation_id,amount_cents) VALUES (1,11,100),(1,14,200);
INSERT INTO finance_ledger (kind,actor_id,occurred_at,effective_on,amount_cents,payment_id,allocation_id,preparation_id,reason)
VALUES ('received',1,'2026-01-01','2026-01-01',1101,1,NULL,NULL,'Legacy receipt'),
       ('allocated',1,'2026-01-01','2026-01-01',100,1,1,11,'Owned legacy allocation'),
       ('allocated',1,'2026-01-01','2026-01-01',200,1,2,14,'Mixed legacy allocation');
INSERT INTO notification_inbox (id,user_id,event_key,category,title,message,object_type,object_id,created_at)
VALUES (1,4,SHA2('legacy-payment',256),'payment','Legacy broadcast','Other teacher payment','payment',1,'2026-01-01'),
       (2,1,SHA2('own-lesson',256),'lesson','Own lesson','Owned','lesson',100,'2026-01-01'),
       (3,4,SHA2('wrong-lesson',256),'lesson','Legacy broadcast','Other teacher lesson','lesson',100,'2026-01-01');
INSERT INTO notification_deliveries (notification_id,channel,available_at)
VALUES (1,'email','2026-01-01'),(2,'email','2026-01-01'),(3,'email','2026-01-01');" "$db_name" >> "$raw" 2>&1
ownership_history='CHECKSUM TABLE students,preparations,group_memberships,calendar_history,calendar_participants,finance_payments,finance_allocations,finance_ledger,finance_slots'
before_ownership=$(sql "$ownership_history" -BN "$db_name")
calendar_times="SELECT id,type,starts_at,ends_at,confirmed_at,confirmed_by FROM calendar_entries ORDER BY id"
before_times=$(sql "$calendar_times" -BN "$db_name")
mv "$scratch/024.php" "$ownership_migration"
mv "$scratch/042.php" "$personal_migration"
migrate
[[ "$(sql "$ownership_history" -BN "$db_name")" == "$before_ownership" ]]
[[ "$(sql "$calendar_times" -BN "$db_name")" == "$before_times" ]]
[[ "$(sql "SELECT GROUP_CONCAT(COALESCE(teacher_id,'NULL') ORDER BY id) FROM student_groups" -BN "$db_name")" == '1,NULL,NULL' ]]
[[ "$(sql 'SELECT teacher_id FROM calendar_entries WHERE id=100' -BN "$db_name")" == 1 ]]
[[ "$(sql "SELECT GROUP_CONCAT(COALESCE(teacher_id,'NULL') ORDER BY id) FROM calendar_entries WHERE id BETWEEN 110 AND 116" -BN "$db_name")" == '1,NULL,NULL,NULL,NULL,NULL,NULL' ]]
[[ "$(sql "SELECT GROUP_CONCAT(COALESCE(teacher_id,'NULL') ORDER BY id) FROM calendar_series WHERE id BETWEEN 50 AND 52" -BN "$db_name")" == '1,NULL,NULL' ]]
echo 'OK: migration 024 inherits owners only with matching series, target, creation evidence and participants.' >> "$raw" 
[[ "$(sql 'SELECT GROUP_CONCAT(in_app ORDER BY id) FROM notification_inbox' -BN "$db_name")" == '0,1,0' ]]
[[ "$(sql 'SELECT GROUP_CONCAT(status ORDER BY id) FROM notification_deliveries' -BN "$db_name")" == 'cancelled,pending,cancelled' ]]
app tests/database/ownership_smoke.php "$db_name"
echo 'OK: populated 023 upgrades to 024; mixed and ownerless groups are quarantined and original allocations and histories are intact.' >> "$raw"


# Upgrade the now populated 024 schema without altering business records.
system_before=$(sql "$ownership_history" -BN "$db_name")
mv "$scratch/025.php" "$system_migration"
migrate
[[ "$(sql "$ownership_history" -BN "$db_name")" == "$system_before" ]]
echo 'OK: migration 025 preserves the filled 024 financial and historical records.' >> "$raw"
final_before=$(sql "$ownership_history" -BN "$db_name")
for path in "${final_migrations[@]}"; do mv "$scratch/${path##*/}" "$path"; done
migrate
[[ "$(sql "$ownership_history" -BN "$db_name")" == "$final_before" ]]
echo 'OK: migrations 026–028 upgrade populated 025 without changing finance or calendar history.' >> "$raw"
sql "INSERT INTO notification_inbox(user_id,event_key,category,title,message,object_type,created_at)
VALUES (2,SHA2('finance:1',256),'payment','Legacy scoped payment','Synthetic fixture','finance',UTC_TIMESTAMP());" "$db_name" >> "$raw" 2>&1
audit_before=$(sql "$ownership_history" -BN "$db_name")
for path in "${audit_migrations[@]}"; do mv "$scratch/${path##*/}" "$path"; done
migrate
[[ "$(sql "$ownership_history" -BN "$db_name")" == "$audit_before" ]]
[[ "$(sql "SELECT object_id FROM notification_inbox WHERE user_id=2 AND event_key=SHA2('finance:1',256)" -BN "$db_name")" == 1 ]]
echo 'OK: migrations 029–030 preserve populated finance and calendar history and link a historical finance notice.' >> "$raw"
sql "INSERT INTO homework_assignments (teacher_id,title,description,instructions,preparation_ids,group_ids,status,due_at,created_at,updated_at)
    VALUES (1,'Legacy 030','Preserve description','',JSON_ARRAY(),JSON_ARRAY(),'draft','2090-01-01',UTC_TIMESTAMP(),UTC_TIMESTAMP());" "$db_name" >> "$raw" 2>&1
mv "$scratch/031.php" "$link_migration"
mv "$scratch/032.php" "$plan_rows_migration"
mv "$scratch/033.php" "$generation_migration"
mv "$scratch/034.php" "$undated"
migrate
[[ "$(sql "SELECT COUNT(*) FROM homework_assignments WHERE title='Legacy 030' AND description='Preserve description' AND material_url IS NULL" -BN "$db_name")" == 1 ]]
echo 'OK: migration 031 preserves existing homework with a NULL material URL.' >> "$raw"
app tests/database/system_module_smoke.php "$db_name"

# Exercise the new queue worker against the actual isolated MySQL CI service and a generated OpenPGP recipient.
if [[ -n "$container" ]]; then
    backup_client="$scratch/backup-client"
    mkdir -m 700 "$backup_client" "$scratch/gpg"
    export CRM_TEST_BACKUP_CONTAINER="$container"
    for client in mysql mysqldump; do
        cat > "$backup_client/$client" <<'WRAPPER'
#!/usr/bin/env bash
set -euo pipefail
[[ "$1" == --defaults-file=* && -f "${1#--defaults-file=}" ]]
shift
exec docker exec -i "${CRM_TEST_BACKUP_CONTAINER:?}" "${0##*/}" --protocol=socket -uroot "$@"
WRAPPER
        chmod 700 "$backup_client/$client"
    done
    printf '[client]\n' > "$scratch/isolated-backup.cnf"
    chmod 600 "$scratch/isolated-backup.cnf"
    export PATH="$backup_client:$PATH"
    target="crm_restore_${prefix}"
    sql "SET GLOBAL event_scheduler=OFF;
        CREATE DATABASE \`$target\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;" >> "$raw" 2>&1
    schemas+=("$target")
    uuid=$(sql 'SELECT @@server_uuid' -BN)
    gpg --homedir "$scratch/gpg" --batch --passphrase '' --quick-generate-key 'Synthetic CRM <archive@example.test>' rsa2048 encr 1d >> "$raw" 2>&1
    gpg --homedir "$scratch/gpg" --batch --export archive@example.test > "$scratch/backup-public.gpg"
    cat >> .env <<EOF
system.backupMysqlCnf = '$scratch/isolated-backup.cnf'
system.backupRecipient = '$scratch/backup-public.gpg'
system.releaseId = 'synthetic-ci'
system.restoreDatabase = '$target'
system.restoreDatabaseUuid = '$uuid'
system.restoreMysqlCnf = '$scratch/isolated-backup.cnf'
system.restoreGpgHome = '$scratch/gpg'
system.restoreIsolation = 'confirmed'
EOF
    stored_file=$(printf 'backup-private-fixture' | sha256sum | cut -d' ' -f1)
    mkdir -p writable/uploads/homework
    printf 'Private system restore fixture' > "writable/uploads/homework/$stored_file"
    bytes=$(wc -c < "writable/uploads/homework/$stored_file")
    file_sha=$(sha256sum "writable/uploads/homework/$stored_file" | cut -d' ' -f1)
    sql "INSERT INTO homework_assignments (teacher_id,title,description,instructions,preparation_ids,group_ids,status,due_at,created_at,updated_at)
        VALUES (1,'Synthetic backup file','','',JSON_ARRAY(11),JSON_ARRAY(),'draft','2090-01-01',UTC_TIMESTAMP(),UTC_TIMESTAMP());
        INSERT INTO homework_files (assignment_id,stored_name,display_name,mime_type,byte_count)
        VALUES (LAST_INSERT_ID(),'$stored_file','backup-private.txt','text/plain',$bytes);
        INSERT INTO private_file_facts (source,file_id,sha256,uploaded_by,uploaded_at)
        VALUES ('homework',LAST_INSERT_ID(),'$file_sha',1,UTC_TIMESTAMP());" "$db_name" >> "$raw" 2>&1
    sql "CREATE PROCEDURE system_backup_probe() SELECT 1;
        CREATE EVENT system_backup_probe_event ON SCHEDULE AT CURRENT_TIMESTAMP + INTERVAL 1 YEAR DO SET @system_backup_probe_event=1;" "$db_name" >> "$raw" 2>&1
    if ! app spark crm:backup; then
        rg 'System backup [0-9]+ failed at' writable/logs >> "$raw" || true
        exit 1
    fi
    [[ "$(sql "SELECT status FROM system_backups WHERE id=1" -BN "$db_name")" == created ]]
    app spark crm:backup verify 1
    [[ "$(sql "SELECT status FROM system_backups WHERE id=1" -BN "$db_name")" == verified ]]
    if ! app spark crm:backup restore 1; then
        rg 'System trial restore [0-9]+ failed at' writable/logs >> "$raw" || true
        exit 1
    fi
    [[ "$(sql 'CALL system_backup_probe()' -BN "$target")" == 1 ]]
    [[ "$(sql "SELECT status FROM system_backups WHERE id=1" -BN "$db_name")" == restored ]]
    [[ "$(sql "SELECT facts.sha256 FROM private_file_facts facts JOIN homework_files f ON f.id=facts.file_id WHERE f.stored_name='$stored_file' AND facts.source='homework'" -BN "$target")" == "$file_sha" ]]
    echo 'OK: complete queued encrypted backup, checksum verification and trial restore in empty isolated MySQL schema.' >> "$raw"
    sql "INSERT INTO system_backups (requested_by,status) VALUES (1,'queued');" "$db_name" >> "$raw" 2>&1
    printf 'Private system restore fixturE' > "writable/uploads/homework/$stored_file"
    if app spark crm:backup; then
        echo 'A changed private file was unexpectedly accepted into the backup.' >> "$raw"
        exit 1
    fi
    [[ "$(sql "SELECT CONCAT(status,':',artifact IS NULL) FROM system_backups WHERE id=2" -BN "$db_name")" == 'failed:1' ]]
    [[ "$(sql "SELECT COUNT(*) FROM system_events WHERE category='backup' AND action='failed' AND object_id=2" -BN "$db_name")" == 1 ]]
    echo 'OK: backup rejects a private file whose size matches but whose known SHA-256 differs.' >> "$raw"
    printf 'Private system restore fixture' > "writable/uploads/homework/$stored_file"
    # Restore the same schema where a signed callback arrived while the gate was closed.
    env_for final 'App\Database\MySQLi'
    target="crm_restore_${prefix}_callback"
    sql "CREATE DATABASE \`$target\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;" >> "$raw" 2>&1
    schemas+=("$target")
    cat >> .env <<EOF
system.backupMysqlCnf = '$scratch/isolated-backup.cnf'
system.backupRecipient = '$scratch/backup-public.gpg'
system.releaseId = 'synthetic-callback-ci'
system.restoreDatabase = '$target'
system.restoreDatabaseUuid = '$uuid'
system.restoreMysqlCnf = '$scratch/isolated-backup.cnf'
system.restoreGpgHome = '$scratch/gpg'
system.restoreIsolation = 'confirmed'
EOF
    payment_history='CHECKSUM TABLE robokassa_test_orders,finance_payments,finance_allocations,finance_packages,finance_slots,finance_ledger'
    callback_before=$(sql "$payment_history" -BN "$db_name" | cut -f2)
    app spark crm:backup
    app spark crm:backup restore 1
    [[ "$(sql "$payment_history" -BN "$target" | cut -f2)" == "$callback_before" ]]
    [[ "$(sql "SELECT COUNT(*) FROM robokassa_test_orders WHERE paid_at IS NOT NULL" -BN "$target")" == 2 ]]
    echo 'OK: restored the exact payment history for the same schema that recovered a callback during backup.' >> "$raw"

fi
