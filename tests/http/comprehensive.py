import concurrent.futures
from datetime import datetime, timedelta, timezone
from email import policy
from email.parser import BytesParser
from pathlib import Path
import re
from threading import Barrier

from homework import browser, fixture, login, post, request, root

teacher = login('teacher@example.test', True)
other_teacher = login('foreign-teacher@example.test', True)
student = login('student@example.test')
other_student = login('other@example.test')
for user in [student,other_student]:
    panel, _ = request(user,'')
    assert all(root + path in panel for path in ('student/learning','student/progress','auth/logout'))
    assert 'teacher/accounts' not in panel and 'teacher/preparations' not in panel and 'Режим разработки' not in panel
    request(user,'teacher/students/10',302)
    request(user,'teacher/accounts/2/sessions',302)

own, _ = request(teacher,'teacher/students/10')
assert 'Внутренняя запись для аудита' in own
assert 'Ольга' in request(teacher,'teacher/students?status=all')[0]
assert 'Контрольный ученик другого преподавателя' not in request(teacher,'teacher/students?status=all')[0]
assert 'Контрольный ученик другого преподавателя' in request(other_teacher,'teacher/students?status=all')[0]
assert 'student@example.test' not in request(other_teacher,'teacher/accounts')[0]
for path in ('teacher/students/10','teacher/students/10/edit','teacher/preparations/11','teacher/accounts/2/sessions'):
    request(other_teacher,path,404)
for path in ('teacher/students/10/edit','teacher/students/10/archive','teacher/students/10/restore','teacher/students/10/notes',
             'teacher/students/10/notes/1/edit','teacher/students/10/notes/1/archive','teacher/preparations/11/status',
             'teacher/preparations/11/groups','teacher/accounts/2/block','teacher/accounts/2/approve','teacher/accounts/2/sessions/1/revoke'):
    form, _ = request(other_teacher,'profile/timezone')
    post(other_teacher,path,form,{'content':'Синтетическое содержимое','reason':'Тест владения','status':'archived'},status=404)
form, _ = request(teacher,'profile/timezone')
post(teacher,'teacher/preparations/11/status',form,{'status':'completed'})
assert 'Внутренняя запись для аудита' in request(teacher,'teacher/students/10')[0]
assert 'Программа подготовки по химии' in request(student,'student/learning')[0]
print('OK: scoped cards, notes, preparations and account management; historical learner access retained')

# The mail fixture is local sendmail. Two sessions try to consume one reset.
visitor = browser()
form, _ = request(visitor,'auth/forgot-password')
post(visitor,'auth/forgot-password',form,{'email':'student@example.test'},status=200)
mail = BytesParser(policy=policy.default).parsebytes((Path(fixture) / 'mail.eml').read_bytes())
path = re.search(r'auth/reset-password/[0-9a-f]{64}',mail.get_body().get_content())[0]
invalid, _ = request(visitor, path)
too_long = 'a' * 73
rendered, _ = post(visitor, path, invalid, {'password':too_long,'confirm_password':too_long},status=200)
assert 'не более 72 байт' in rendered
clients = [browser(),browser()]
forms = [request(client,path)[0] for client in clients]
barrier = Barrier(2)

def reset(client, form, password):
    barrier.wait(timeout=10)
    return post(client,path,form,{'password':password,'confirm_password':password},status=200)[0]

with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
    jobs = [pool.submit(reset,clients[i],forms[i],f'local-reset-synthetic-{i}') for i in range(2)]
    results = [job.result() for job in jobs]
assert sum('Пароль изменён' in html for html in results) == 1
assert sum('Ссылка недействительна' in html for html in results) == 1
request(student,'student/learning',302)
print('OK: one parallel password reset succeeds; the token and earlier student session are revoked')

# A and F run on one synthetic student, through the normal UI.

new_email = 'lifecycle@example.test'
new_name = 'Ученик сквозного сценария'
password = 'lifecycle-synthetic-pass'
signup = browser()
form, _ = request(signup,'auth/register')
response, _ = post(signup,'auth/register',form,{'email':new_email,'full_name':new_name,
    'password':password,'confirm_password':password,'role':'teacher'},status=200)
assert 'Проверьте электронную почту' in response
mail = BytesParser(policy=policy.default).parsebytes((Path(fixture) / 'mail.eml').read_bytes())
verify = re.search(r'auth/verify-email/[0-9a-f]{64}',mail.get_body().get_content())[0]
assert 'Email подтверждён' in request(signup,verify)[0]
accounts, _ = request(teacher,'teacher/accounts')
approve = re.search(re.escape(root) + r'(teacher/accounts/[0-9]+/approve)"',accounts)[1]
post(teacher,approve,accounts)
cards, _ = request(teacher,'teacher/students')
card = re.search(re.escape(root)+r'(teacher/students/[0-9]+)">'+new_name+'</a>',cards)[1]
student_id = card.rsplit('/',1)[1]
form, _ = request(teacher,'teacher/preparations/create')
_, headers = post(teacher,'teacher/preparations/create',form,{'student_id':student_id,'subject_id':'1',
    'direction_id':'1','exam_year':'2027','format':'individual'})
prep = headers['Location'].removeprefix(root)
assert re.fullmatch(r'teacher/preparations/[0-9]+',prep),prep
library, _ = request(teacher,'teacher/fixtures')
program = re.search(re.escape(root)+r'(teacher/fixtures/program/[0-9]+)">Программа подготовки по химии</a>',library)[1]
form, _ = request(teacher,program)
_, headers = post(teacher,program+'/assign',form,{'target_type':'preparation','preparation_id':prep.rsplit('/',1)[1]})
plan = headers['Location'].removeprefix(root)
assert re.fullmatch(r'teacher/learning/plan/[0-9]+',plan),plan
future = datetime.now(timezone.utc) + timedelta(days=3)
form, _ = request(teacher,'teacher/calendar/create')
_, headers = post(teacher,'teacher/calendar/create',form,{'type':'lesson','frequency':'once',
    'title':'Занятие сквозного сценария','target':'preparation:'+prep.rsplit('/',1)[1],
    'starts_at':future.strftime('%Y-%m-%dT%H:%M'),'ends_at':(future+timedelta(hours=1)).strftime('%Y-%m-%dT%H:%M'),
    'accept_outside_hours':'1'})
assert re.fullmatch(r'teacher/calendar/[0-9]+',headers['Location'].removeprefix(root))
learner = browser()
form, _ = request(learner,'auth/login')
post(learner,'auth/login',form,{'email':new_email,'password':password})
assert 'Мой кабинет' in request(learner,'')[0]
assert 'Программа подготовки по химии' in request(learner,'student/learning')[0]
assert 'Запланировано занятие' in request(learner,'notifications?category=lesson')[0]
request(learner,'teacher/accounts',302)
print('OK: scenario A registration, email, approval, preparation, plan, scheduling, notification and student role')

form, _ = request(teacher,prep)
post(teacher,prep+'/status',form,{'status':'completed'})
assert '>0 зан.</strong>' in request(learner,'student/finance')[0]
assert 'Программа подготовки по химии' in request(learner,'student/learning')[0]
form, _ = request(teacher,card)
post(teacher,card+'/archive',form,{'reason':'Завершение сквозного сценария'})
request(learner,'student/learning',302)
assert new_name in request(teacher,card)[0]
assert 'Программа подготовки по химии' in request(teacher,plan)[0]
form, _ = request(teacher,card)
post(teacher,card+'/restore',form)
assert 'Восстановление карточки ученика' in request(teacher,card)[0]
assert 'Программа подготовки по химии' in request(teacher,plan)[0]
print('OK: scenario F completed preparation, zero balance, archive, revoked session, restoration and preserved plan')
