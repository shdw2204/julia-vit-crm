"""Exercise the student card and audit history against a disposable CI MySQL schema."""

from contextlib import contextmanager
import json
import re
import subprocess
import sys
from urllib.parse import urlsplit

from homework import login, post, request, root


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
create = 'teacher/students/create'
fields = dict(full_name='Synthetic contact audit student', phone='', birth_date='')


def contact(name, **values):
    return {'full_name': name, 'relationship': None, 'phone': None, 'email': None, 'comment': None,
            'is_primary': 0} | values


def payload(profile, contacts, reason=''):
    data = profile | {'change_reason': reason}
    for index, row in enumerate(contacts):
        for field, value in row.items():
            if field == 'is_primary' and not value:
                continue
            data[f'contacts[{index}][{field}]'] = '' if value is None else str(value)
    return data


def save(path, profile, contacts, reason=''):
    form, _ = request(teacher, path)
    _, headers = post(teacher, path, form, payload(profile, contacts, reason))
    return headers['Location'].removeprefix(root)


def history(student_id):
    data = sql(f"SELECT JSON_OBJECT('id',id,'old',old_values,'new',new_values,'reason',change_reason,"
               f"'actor',changed_by,'at',created_at) FROM student_profile_history WHERE student_id={student_id} ORDER BY id;")
    return [json.loads(row) for row in data.splitlines()]


def stored(student_id):
    profile = sql(f'SELECT full_name, phone, birth_date FROM students WHERE id={student_id};')
    rows = sql(f"SELECT JSON_OBJECT('id',id,'full_name',full_name,'relationship',relationship,'phone',phone,"
               f"'email',email,'comment',comment,'is_primary',is_primary) FROM student_contacts "
               f"WHERE student_id={student_id} ORDER BY id;")
    return profile, [json.loads(row) for row in rows.splitlines()], history(student_id)


def snapshot(actual, expected):
    canonical = lambda rows: sorted(json.dumps(row, sort_keys=True) for row in rows)
    assert canonical(actual) == canonical(expected), actual


def create_card(profile, submitted, expected):
    path = save(create, profile, submitted)
    assert re.fullmatch(r'teacher/students/[0-9]+', path), path
    student_id = int(path.rsplit('/', 1)[1])
    event, = history(student_id)
    assert event['actor'] == 1 and event['at'] and event['old'] == []
    assert event['new']['full_name'] == profile['full_name']
    assert event['reason'] == 'Создание карточки ученика'
    snapshot(event['new']['contacts'], expected)
    return path, student_id


alice = contact('Synthetic Alice', relationship='Parent', is_primary=1)
bob = contact('Synthetic Bob')
carol = contact('Synthetic Carol')
card, student = create_card(fields, [alice], [alice])
create_card(fields | {'full_name': 'Synthetic multiple contacts'}, [alice, bob | {'is_primary': 1}], [alice, bob])
create_card(fields | {'full_name': 'Synthetic no contacts'}, [], [])
edit = card + '/edit'
current = [alice]


def change(contacts, reason, profile=fields):
    global current
    previous = history(student)
    assert save(edit, profile, contacts, reason) == card
    events = history(student)
    assert events[:-1] == previous
    event = events[-1]
    assert event['reason'] == reason and event['actor'] == 1 and event['at']
    snapshot(event['old']['contacts'], current)
    snapshot(event['new']['contacts'], contacts)
    snapshot([{key: value for key, value in row.items() if key != 'id'} for row in stored(student)[1]], contacts)
    current = contacts
    return event


change([alice, bob], 'Add second representative')
change([alice, bob, carol], 'Add third representative')
change([alice, bob], 'Remove third representative')
alice = alice | {'full_name': 'Synthetic Alice Renamed'}
change([alice, bob], 'Rename representative')
alice = alice | {'phone': '+70000000001', 'email': 'audit-parent@example.test'}
change([alice, bob], 'Update phone and email')
alice = alice | {'comment': 'Synthetic contact note', 'relationship': 'Guardian'}
change([alice, bob], 'Update relationship and comment')
alice = alice | {'is_primary': 0}
change([alice, bob], 'Remove primary status')
bob = bob | {'is_primary': 1}
change([alice, bob], 'Assign a different primary representative')
alice, bob = alice | {'is_primary': 1}, bob | {'is_primary': 0}
event = change([alice, bob], 'Replace primary representative')
assert [item['full_name'] for item in event['old']['contacts'] if item['is_primary']] == [bob['full_name']]
assert [item['full_name'] for item in event['new']['contacts'] if item['is_primary']] == [alice['full_name']]
page, _ = request(teacher, card)
blocks = re.findall(r'<div class="history-item">.*?<pre>(.*?)</pre>', page, re.S)
assert any(json.loads(block) == {'до': event['old'], 'после': event['new']} for block in blocks)
assert 'Replace primary representative' in page

updated = fields | {'full_name': 'Synthetic renamed student', 'phone': '+70000000002'}
event = change([alice], 'Update profile and remove representative', updated)
assert event['old']['full_name'] == fields['full_name'] and event['old']['phone'] is None
assert event['new']['full_name'] == updated['full_name'] and event['new']['phone'] == updated['phone']
change([], 'Remove all representatives', updated)
change([alice, bob], 'Restore both representatives', updated)

for submitted in (current, list(reversed(current))):
    _, previous_rows, previous_events = stored(student)
    assert save(edit, updated, submitted, 'No substantive change') == card
    _, rows, events = stored(student)
    assert events == previous_events
    assert {row['id'] for row in rows}.isdisjoint(row['id'] for row in previous_rows)

# Historical empty strings and incoming blank fields normalize to the same snapshot.
sql(f"UPDATE student_contacts SET phone='', comment=' ' WHERE student_id={student} AND is_primary=0;")
previous = history(student)
assert save(edit, updated, current) == card and history(student) == previous


@contextmanager
def fail_insert(table):
    trigger = 'contact_audit_fixture_fail'
    sql(f"CREATE TRIGGER {trigger} BEFORE INSERT ON {table} FOR EACH ROW "
        "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic contact audit write failure';")
    try:
        yield
    finally:
        sql(f'DROP TRIGGER {trigger};')


baseline = stored(student)
failed_profile = updated | {'full_name': 'Synthetic update to roll back'}
for table in ('student_profile_history', 'student_contacts'):
    with fail_insert(table):
        assert save(edit, failed_profile, [carol], 'Must roll back') == edit
        assert 'Не удалось сохранить изменения.' in request(teacher, edit)[0]
        assert stored(student) == baseline
        assert save(create, failed_profile, [carol]) == create
        assert 'Не удалось создать карточку ученика.' in request(teacher, create)[0]
        assert sql("SELECT COUNT(*) FROM students WHERE full_name='Synthetic update to roll back';") == '0'

own_form, _ = request(foreign, 'profile/timezone')
request(foreign, card, 404)
request(foreign, edit, 404)
post(foreign, edit, own_form, payload(failed_profile, [carol]), status=404)
request(teacher, edit, 403, payload(failed_profile, [carol]))
assert stored(student) == baseline
print('OK: student contact history covers creation, edits, primary changes, no-op replacement, atomic rollback, ownership and display.')
