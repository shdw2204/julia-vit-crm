from concurrent.futures import ThreadPoolExecutor
from threading import Barrier

from homework import fixture, login, post, request

teacher = login('teacher@example.test', True)
foreign = login('foreign-teacher@example.test', True)
student = login('student@example.test')
other = login('other@example.test')

for client in (student, foreign):
    for section in ('branding', 'registration', 'mail', 'integrations', 'backups'):
        request(client, f'settings/{section}', 404)
    request(client, 'settings/backup/1', 404)
    form, _ = request(client, 'settings/profile')
    post(client, 'settings/branding', form, {'version':'0','crm_name':'Unauthorized'},status=404)

form, _ = request(teacher,'settings/branding')
post(teacher,'settings/branding',form,{'crm_name':'Synthetic system brand','version':'0'})
form, _ = request(teacher,'settings/branding')
assert 'Synthetic system brand' in form
post(teacher,'settings/branding',form,{'crm_name':'Stale version','version':'0'})
assert 'Stale version' not in request(teacher,'settings/branding')[0]
request(teacher,'settings/branding',403,{'version':'1','crm_name':'No token'})

profile, _ = request(student,'settings/profile')
post(student,'settings/profile',profile,{'version':'0','display_name':'Synthetic personal profile',
    'personal_timezone':'Pacific/Auckland','role':'teacher','scope_id':'1'})
assert 'Synthetic personal profile' in request(student,'settings/profile')[0]
assert 'Synthetic personal profile' not in request(other,'settings/profile')[0]
assert 'Synthetic personal profile' not in request(teacher,'settings/audit?category=settings')[0]
assert 'Synthetic personal profile' in request(student,'settings/audit?category=settings')[0]
assert 'crm-audit.csv' in request(student,'settings/audit.csv?category=settings')[1].get('Content-Disposition','')
request(student,'settings/branding',404)
assert 'material.txt' in request(teacher,'settings/storage?source=homework')[0]
assert 'material.txt' in request(student,'settings/storage?source=homework')[0]
assert 'material.txt' not in request(foreign,'settings/storage?source=homework')[0]
assert 'files.downloaded' in request(teacher,'settings/audit?category=files&source=learning')[0]
form, _ = request(teacher,'settings/mail')
post(teacher,'settings/mail',form,{'action':'test','address':'forbidden@example.test'})
assert 'Укажите разрешённый адрес' in request(teacher,'settings/mail')[0]

form, _ = request(teacher,'settings/mail')
post(teacher,'settings/mail',form,{'action':'test','address':'system-check@example.test'})
assert b'To: system-check@example.test' in (fixture/'mail.eml').read_bytes()


same_account = login('student@example.test')
editable = [(client,request(client,'settings/profile')[0],f'Concurrent value {index}')
            for index,client in enumerate((student,same_account))]
barrier = Barrier(2)

def write_profile(case):
    client, form, value = case
    barrier.wait()
    return post(client,'settings/profile',form,{'version':'1','contact_details':value})

with ThreadPoolExecutor(2) as pool:
    list(pool.map(write_profile,editable))
saved, _ = request(same_account,'settings/profile')
assert sum(value in saved for _,_,value in editable) == 1
assert 'Concurrent value' not in request(other,'settings/profile')[0]


fields = {'title':'Rejected synthetic upload','description':'Synthetic file policy','due':'2090-02-01T10:00',
          'preparations[]':['11'],'action':'save'}
for filename, content, expected in [
    ('forged.png', b'not a real png', 'Допустимы корректные файлы'),
    ('oversized.txt', b'x' * (21 * 1024 * 1024), 'превышает действующий лимит'),
]:
    form, _ = request(teacher,'teacher/homework/create')
    post(teacher,'teacher/homework/create',form,fields,[(filename,'text/plain',content)])
    assert expected in request(teacher,'teacher/homework/create')[0]
    assert 'Rejected synthetic upload' not in request(teacher,'teacher/homework')[0]
print('OK: MIME mismatch and a 21 MiB upload are rejected before creating an assignment')


account = login('foreign-pupil@example.test')
old_session = login('foreign-pupil@example.test')
form, _ = request(account,'settings/account')
post(account,'settings/account',form,{'current':'local-calendar-test-password','next':'synthetic-changed-password','confirmation':'synthetic-changed-password'})
assert 'security.password_changed' in request(account,'settings/audit?category=security')[0]
request(old_session,'settings/account',302)
print('OK: system operator scope, CSRF, optimistic versions, profile isolation, audit CSV, SMTP recipient restriction and session revocation')


# Distinct synthetic User-Agent strings are preserved by real login routes.
from homework import browser, password, root
import re
for ua, label in [
    ('Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/125.0.0.0 Edg/125.0','Edge · Windows · Компьютер'),
    ('Mozilla/5.0 (Linux; Android 13; SM-A505F) Chrome/125.0 Mobile Safari/537.36','Chrome · Android · Телефон'),
    ('Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) Version/17.0 Mobile Safari/604.1','Safari · iOS · Планшет'),
    ('UnknownSyntheticAgent/1.0','Браузер неизвестен · ОС неизвестна · Тип неизвестен'),
]:
    client = browser()
    client.addheaders = [('User-Agent',ua)]
    post(client,'auth/login',request(client,'auth/login')[0],{'email':'student@example.test','password':password})
    accounts = request(teacher,'teacher/accounts')[0]
    paths = re.findall(r'href="([^"]+/sessions)"',accounts)
    assert paths, accounts
    assert any(label in request(teacher,path.removeprefix(root))[0] for path in paths), label
print('OK: teacher sees real logged-in student device sessions with known and unknown agents')
