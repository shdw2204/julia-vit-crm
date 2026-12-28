"""Exercise group lifecycle through real HTTP sessions on the final CI schema."""
from concurrent.futures import ThreadPoolExecutor
from threading import Barrier
import re
import secrets
import subprocess
import sys
from urllib.parse import quote, urlsplit

from homework import browser, login, post, request, root


database, *mysql = sys.argv[1:]
assert re.fullmatch(r'crm_ci_[a-f0-9]{10}_final', database)
assert urlsplit(root).hostname == '127.0.0.1'


def sql(statement):
    return subprocess.run(
        [*mysql, '--batch', '--raw', '--skip-column-names', '--database=' + database],
        input=statement, text=True, capture_output=True, check=True, timeout=15,
    ).stdout.strip()


assert sql('SELECT DATABASE();') == database
teacher = login('teacher@example.test', True)
foreign = login('foreign-teacher@example.test', True)

other = login('teacher@example.test', True)
student = login('student@example.test')
base = 'teacher/groups'
create = base + '/create'
request(student, base, 302)
request(teacher, create, 403, {'name': 'csrf'})
sql("""
INSERT INTO students (id,full_name,created_by) VALUES
 (2001,'Вера Летняя',1),(2002,'Илья Снежный',1),(2003,'Чужая карточка',4);
INSERT INTO preparations (id,student_id,subject_id,direction_id,exam_year,format,created_by) VALUES
 (2001,2001,1,1,2027,'group',1),(2002,2002,1,1,2027,'group',1),(2003,2003,1,1,2027,'group',4);
""")
ledger = "SELECT CONCAT(COUNT(*),':',SUM(amount_cents)) FROM finance_ledger"
before = sql(ledger)


def submit(path, name, limit, state='active', repeat=False, roster=()):
    data = dict(name=name, subject_id=1, direction_id=1, exam_year=2027, status=state,
                color='#7456bb', max_members=limit)
    for index, sid in enumerate(roster):
        data[f'students[{index}]'] = sid
    form = request(teacher, path)[0]
    data['form_id'] = re.search(r'name="form_id" value="([^"]+)"', form)[1]
    result = post(teacher, path, form, data)[1]['Location']
    if repeat:
        post(teacher, path, request(teacher, base)[0], data)
    return result.removeprefix(root)


for limit in ('0', '1.5', '65536'):
    assert submit(create, 'Invalid', limit) == create
assert sql("SELECT COUNT(*) FROM student_groups WHERE name='Invalid'") == '0'
a = submit(create, 'Поток Альфа', 1, repeat=True)
b = submit(create, 'Поток Бета', 8)
aid, bid = (int(path.split('/')[-1]) for path in (a, b))
assert sql("SELECT COUNT(*) FROM student_groups WHERE name='Поток Альфа'") == '1'
assert 'Участников пока нет' in request(teacher, a)[0]
assert 'Поток Бета' not in request(teacher, base+'?q='+quote('Альфа'))[0]
assert 'Группы не найдены' in request(teacher, base+'?page=1000000')[0]
assert 'Поток Альфа' not in request(foreign, base)[0]
request(foreign, a, 404)
request(foreign, a+'/edit', 404)
post(foreign, a+'/members', request(foreign, base)[0], {'preparation_id': 2003}, status=404)
post(teacher, a+'/members', request(teacher, a)[0], {'preparation_id': 2003}, status=404)
post(teacher, a+'/members', request(teacher, a)[0], {'preparation_id': 13})
members = f"SELECT id FROM group_memberships WHERE group_id={aid} AND status='active'"
assert not sql(members)
sql("UPDATE students SET status='archived' WHERE id=2001")
post(teacher, a+'/members', request(teacher, a)[0], {'preparation_id': 2001})
assert not sql(members)
sql("UPDATE students SET status='active' WHERE id=2001")
gate = Barrier(2)


def race(client, prep):
    form = request(client, a)[0]
    gate.wait(timeout=10)
    post(client, a+'/members', form, {'preparation_id': prep})


with ThreadPoolExecutor(max_workers=2) as pool:
    list(pool.map(race, (teacher, other), (2001, 2002)))
member = int(sql(members))
winner = int(sql(f"SELECT preparation_id FROM group_memberships WHERE id={member}"))
assert winner in (2001, 2002)
post(teacher, a+'/members', request(teacher, a)[0], {'preparation_id': winner})
assert sql(members) == str(member)
assert submit(a+'/edit', 'Закрыто', 1, 'archived') == a+'/edit'
assert sql(f'SELECT status FROM student_groups WHERE id={aid}') == 'active'
move = f'{a}/members/{member}/move'
free = 4003 - winner
finance_sql = "CHECKSUM TABLE finance_ledger, finance_slots, finance_packages, finance_allocations, finance_funding"
finances = sql(finance_sql)
assert len(finances.splitlines()) == 5 and 'NULL' not in finances


def roster_history():
    return sql(f"""SELECT * FROM group_memberships WHERE group_id IN ({aid},{bid}) ORDER BY id;
                   SELECT * FROM system_events WHERE category='groups' ORDER BY id;""")


# Both HTTP entry points must reject an otherwise valid target with free seats.
for state in ('paused', 'completed', 'archived'):
    assert submit(b+'/edit', 'Поток Бета', 8, state) == b
    assert sql(f'SELECT status FROM student_groups WHERE id={bid}') == state
    snapshot = roster_history()
    for path, data in (
        (b+'/members', {'preparation_id': free}),
        (f'teacher/preparations/{free}/groups/{bid}/members', {'preparation_id': free}),
        (move, {'target_group_id': bid}),
        (f'teacher/preparations/{winner}/members/{member}/move', {'target_group_id': bid}),
    ):
        post(teacher, path, request(teacher, base)[0], data, status=404)
        assert roster_history() == snapshot, (state, path)
        assert sql(finance_sql) == finances, (state, path)

assert submit(b+'/edit', 'Поток Бета', 8, 'active') == b
post(teacher, f'{b}/members/{member}/end', request(teacher, b)[0], status=404)
sql(f"UPDATE students SET status='archived' WHERE id={winner}")
post(teacher, move, request(teacher, a)[0], {'target_group_id': bid})
assert sql(members) == str(member)
sql(f"UPDATE students SET status='active' WHERE id={winner}")
sql("CREATE TRIGGER reject_move BEFORE INSERT ON group_memberships FOR EACH ROW SIGNAL SQLSTATE '45000'")
try:
    post(teacher, move, request(teacher, a)[0], {'target_group_id': bid})
    assert sql(members) == str(member)
    assert 'Состав группы не изменён' in request(teacher, a)[0]
finally:
    sql("DROP TRIGGER reject_move")
post(teacher, move, request(teacher, a)[0], {'target_group_id': bid})
assert not sql(members)
new = int(sql(f"SELECT id FROM group_memberships WHERE group_id={bid} AND preparation_id={winner}"))
assert sql(f"SELECT a.left_at=b.joined_at FROM group_memberships a JOIN group_memberships b ON b.id={new} WHERE a.id={member}") == '1'
end = f'{b}/members/{new}/end'
post(teacher, end, request(teacher, b)[0])
post(teacher, end, request(teacher, b)[0], status=404)
assert sql(f"SELECT COUNT(*) FROM group_memberships WHERE preparation_id={winner} AND status='ended'") == '2'
# The existing race and transfer cover active. Exercise both writes into forming too.
assert submit(b+'/edit', 'Поток Бета', 8, 'forming') == b
post(teacher, b+'/members', request(teacher, b)[0], {'preparation_id': free})
post(teacher, a+'/members', request(teacher, a)[0], {'preparation_id': winner})
source_id = int(sql(members))
post(teacher, f'{a}/members/{source_id}/move', request(teacher, a)[0], {'target_group_id': bid})
assert not sql(members)
joined = sql(f"SELECT id,preparation_id FROM group_memberships WHERE group_id={bid} AND status='active' ORDER BY preparation_id")
rows = [line.split() for line in joined.splitlines()]
assert [int(prep) for _, prep in rows] == [2001, 2002]
assert sql(f"SELECT status FROM group_memberships WHERE id={source_id}") == 'ended'
assert sql(finance_sql) == finances
for joined_id, _ in rows:
    post(teacher, f'{b}/members/{joined_id}/end', request(teacher, b)[0])
assert submit(b+'/edit', 'Поток Бета', 8, 'active') == b
print('OK: 12 closed-target POST refusals, both rosters, history and finances intact, active and forming accepted')
assert submit(a+'/edit', 'Поток Альфа', 5, 'paused') == a
post(teacher, a+'/members', request(teacher, a)[0], {'preparation_id': winner}, status=404)
assert sql(f"SELECT COUNT(*) FROM system_events WHERE category='groups' AND action='group_updated' AND object_id={aid}") == '1'
assert sql(ledger) == before
sql(f"INSERT INTO group_memberships(group_id,preparation_id,student_id,created_by) VALUES ({aid},2003,2003,4)")
request(teacher, a, 404)
request(foreign, a, 404)
assert 'Поток Альфа' not in request(teacher, base)[0]
post(teacher, b+'/members', request(teacher, b)[0], {'preparation_id': 4003-winner})
assert 'по настоящее время' in request(teacher, b)[0]
assert 'Поток Альфа' not in request(foreign, 'teacher/students/2003')[0]
assert 'Поток Бета' in request(teacher, f'teacher/students/{4003-winner}')[0]
picker = 'teacher/preparations/create'
assert request(teacher, picker+'?q=Page-fixture&page=2')[0].count('>Page-fixture</option>') == 30
assert 'Чужая карточка' not in request(teacher, picker+'?student_id=2003')[0]
assert 'Илья Снежный' in request(teacher, picker+'?student_id=2002')[0]
sql("""INSERT INTO student_profile_history(student_id,changed_by,old_values,new_values,change_reason,created_at)
WITH RECURSIVE seq(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM seq WHERE n<31)
SELECT 2001,1,JSON_OBJECT(),JSON_OBJECT(),CONCAT('revision-',n),'2026-03-01' FROM seq ORDER BY n""")
card = 'teacher/students/2001'
assert 'revision-1</b>' not in request(teacher, card)[0]
assert 'revision-1</b>' in request(teacher, card+'?history=2')[0]
request(foreign, card+'?history=2', 404)
sql("""INSERT INTO calendar_entries (teacher_id,type,title,group_id,starts_at,ends_at,status)
SELECT 1,'lesson',label,25,t,t+INTERVAL 60 MINUTE,'scheduled' FROM (
SELECT 'Квадратные уравнения' label, UTC_DATE()+INTERVAL 12 HOUR t UNION ALL
SELECT 'Разбор заданий', UTC_DATE()+INTERVAL 15 HOUR UNION ALL
SELECT 'Пробный экзамен', UTC_DATE()+INTERVAL 2 DAY+INTERVAL 10 HOUR
) sample""")
print('OK: group owner, mixed membership, access, CSRF, capacity race, replay, rollback, move, end, status, audit, ledger')

# A reset issued while the account was verified cannot be used after verification is withdrawn.
key = secrets.token_hex(32)
sql(f"""INSERT INTO users (id,email,password_hash,role,status,email_verified_at)
SELECT 2100,'recovery-check@example.test',password_hash,'student','active',UTC_TIMESTAMP() FROM users WHERE id=2;
INSERT INTO auth_tokens(user_id,purpose,token_hash,expires_at)
VALUES(2100,'password_reset',SHA2('{key}',256),UTC_TIMESTAMP()+INTERVAL 1 HOUR);""")
anonymous = browser()
reset = 'auth/reset-password/' + key
form = request(anonymous, reset)[0]
sql('UPDATE users SET email_verified_at=NULL WHERE id=2100')
value = secrets.token_hex(16)
result = post(anonymous, reset, form, dict(password=value, confirm_password=value), status=200)[0]
assert 'Ссылка недействительна' in result
assert sql('SELECT consumed_at IS NULL FROM auth_tokens WHERE user_id=2100') == '1'
assert sql('SELECT a.password_hash=b.password_hash FROM users a JOIN users b ON b.id=2 WHERE a.id=2100') == '1'
print('OK: recovery verifies account eligibility at redemption')

# Group-first enrollment, including a student with no preparation.
sql("""INSERT INTO students (id,full_name,created_by) VALUES
 (2201,'Первый участник',1),(2202,'Второй участник',1),(2203,'Третий участник',1);
 INSERT INTO preparations (id,student_id,subject_id,direction_id,exam_year,format,created_by)
 VALUES (2202,2202,1,1,2027,'group',1);""")
assert submit(create, 'Over capacity', 1, roster=(2201,2202)) == create
assert submit(create, 'Wrong owner', 3, roster=(2201,2003)) == create
assert sql("SELECT COUNT(*) FROM student_groups WHERE name IN ('Over capacity','Wrong owner')") == '0'
assert sql("SELECT COUNT(*) FROM preparations WHERE student_id=2201") == '0'
path = submit(create, 'Общая подготовка', 4, roster=(2201,2202))
gid = int(path.split('/')[-1])
for _ in range(2):
    post(teacher, path+'/members', request(teacher,path)[0], {'student_id':2203})
assert sql(f"SELECT COUNT(*) FROM group_memberships WHERE group_id={gid} AND status='active'") == '3'
assert sql(f"SELECT preparation_id FROM group_memberships WHERE group_id={gid} AND student_id=2202") == '2202'
assert sql("SELECT COUNT(*) FROM preparations WHERE student_id BETWEEN 2201 AND 2203") == '3'
assert sql(ledger) == before
