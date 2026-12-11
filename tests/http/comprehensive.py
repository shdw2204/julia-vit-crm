import concurrent.futures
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
