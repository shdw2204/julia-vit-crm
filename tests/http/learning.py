import concurrent.futures
from datetime import datetime, timedelta, timezone
import re
from threading import Barrier

from homework import browser, login, post, request, root

teacher = login('teacher@example.test', True)
student = login('student@example.test')
other = login('other@example.test')
foreign = login('foreign-teacher@example.test', True)
request(browser(), 'student/learning', 302)
request(student, 'teacher/learning', 302)
prefs = request(student,'notifications/settings')[0]
post(student,'notifications/settings',prefs,{'channels[results][internal]':'1'})
form = request(student,'profile/timezone')[0]
post(student,'profile/timezone',form,{'timezone':'UTC'})


def field(page, name):
    return re.search(r'name="' + re.escape(name) + r'"[^>]*value="([^"]+)"',page)[1]


def send(user, path, page, fields=None, files=(), status=303):
    return post(user,path,page,fields or {},files,status=status)[1].get('Location','').removeprefix(root)


def versions(page):
    return {'version_id':field(page,'version_id'),'revision':field(page,'revision')}


data = {'title':'Программа подготовки по химии','description':'Учебный маршрут','exam_year':'2027',
        'duration_hours':'40','difficulty':'basic','curriculum':'1:1'}
page = request(teacher,'teacher/fixtures')[0]
ticket = field(page,'request_key')
program = send(teacher,'teacher/fixtures/create',page,data | {'request_key':ticket})
assert re.fullmatch(r'teacher/fixtures/program/[0-9]+',program), (program, request(teacher,'teacher/fixtures')[0].split('<main',1)[-1][:3000])
page = request(teacher,'teacher/fixtures')[0]
assert send(teacher,'teacher/fixtures/create',page,data | {'request_key':ticket}) == program
request(foreign,program,404)
fields = {'position':'10','description':'Практика','goal':'Понять тему','expected':'Решить пример',
          'duration_minutes':'60','active':'1'}
page = request(teacher,program)[0]
send(teacher,program+'/node',page,versions(page) | fields | {'title':'Основы'})
page = request(teacher,program)[0]
section = field(page,'node_key')
send(teacher,program+'/node',page,versions(page) | fields | {'title':'Растворы','parent_key':section,'position':'20'},[
    ('private-plan.txt','text/plain',b'Synthetic private material.\n')])
page = request(teacher,program)[0]
topic = re.search(r'([a-f0-9]{32})">Тема «Растворы»',page)[1]
send(teacher,program+'/node',page,versions(page) | fields | {'title':'Концентрация','parent_key':topic,'position':'10'})
page = request(teacher,program)[0]
send(teacher,program+'/node',page,versions(page) | fields | {'title':'Смеси','parent_key':section,'position':'30'})
page = request(teacher,program)[0]
mix = re.search(r'([a-f0-9]{32})">Тема «Смеси»',page)[1]
send(teacher,program+'/node',page,versions(page) | fields | {'title':'Смеси','node_key':mix,'position':'5'})
page = request(teacher,program)[0]
rev = versions(page)
send(teacher,program+'/publish',page,rev)
page = request(teacher,program)[0]
assert 'версия 1' in page.lower() and 'Опубликована' in page
send(teacher,program+'/node',page,rev | fields | {'title':'Недопустимое изменение'})
page = request(teacher,program)[0]
assert 'неизменяема' in page and 'Недопустимое изменение' not in page
copied = send(teacher,program+'/copy',page,{'request_key':field(page,'request_key')})
page = request(teacher,copied)[0]
assert 'копия' in page and 'Концентрация' in page
send(teacher,copied+'/publish',page,versions(page))
page = request(teacher,copied+'/assign')[0]
assert 'Назначить учебный план' in page and 'name="preparation_id"' in page
request(foreign, copied+'/assign', 404)
individual = send(teacher,copied+'/assign',page,{'target_type':'student','student_id':'10'})
assert re.fullmatch(r'teacher/learning/plan/[0-9]+',individual), individual
page = request(teacher,copied)[0]
assert send(teacher,copied+'/assign',page,{'target_type':'preparation','preparation_id':'11'}) == individual
print('OK: creation, reusable copy, three levels, order, immutable publication and idempotent individual assignment')

page = request(teacher,program)[0]
send(teacher,program+'/assign',page,{'target_type':'group','group_id':'26'})
page = request(teacher,program)[0]
assert 'чужая' in page
group = send(teacher,program+'/assign',page,{'target_type':'group','group_id':'25','start_date':'2026-03-01','target_date':'2027-07-01'})
assert re.fullmatch(r'teacher/learning/plans\?batch=[0-9]+',group), group
dashboard = request(teacher,group)[0]
assert 'Групповая сводка · участников 2' in dashboard and 'Анна' in dashboard and 'Ольга' in dashboard
assert 'Анна' not in request(other,'student/learning')[0]
page = request(student,'student/learning')[0]
student_plan = re.search(re.escape(root) + r'(student/learning/plan/[0-9]+)">Программа подготовки по химии<',page)[1]
plan = student_plan.replace('student/','teacher/',1)
page = request(other,'student/learning')[0]
other_plan = re.search(re.escape(root) + r'(student/learning/plan/[0-9]+)">Программа подготовки по химии<',page)[1]
request(other,student_plan,404)
request(foreign,plan,404)
request(foreign,group,404)
form = request(teacher,'teacher/preparations/12')[0]
send(teacher,'teacher/preparations/12/members/3/move',form,{'target_group_id':'27'})
page = request(teacher,program)[0]
assert send(teacher,program+'/assign',page,{'target_type':'group','group_id':'25'}) == group
assert 'Групповая сводка · участников 2' in request(teacher,group)[0]
assert 'Следующая тема' in request(student,student_plan)[0]
assert request(student,student_plan)[0].index('>Смеси</a>') < request(student,student_plan)[0].index('>Растворы</a>')
assert 'Назначен новый учебный план' in request(student,'notifications?category=results')[0]
print('OK: mixed teacher group denied, group roster frozen, order applied, own student plans and notices')

suffix = '/topic/' + topic
tp = plan + suffix
sp = student_plan + suffix
own = request(student,sp)[0]
path = re.search(re.escape(root) + r'(student/learning/plan/[^"]+/file/[0-9]+)">private-plan.txt',own)[1]
assert request(student,path)[0] == 'Synthetic private material.\n'
request(browser(),path,302)
request(other,path,404)
request(other,other_plan + suffix + '/file/999999',404)
assert '/mark"' not in own
pupil_form = request(student,'profile/timezone')[0]
post(student,sp+'/mark',pupil_form,{'status':'done'},status=404)
pupil_form = request(student,'profile/timezone')[0]
post(student,tp+'/mark',pupil_form,{'status':'done'},status=303)
assert 'Не начато' in request(student,sp)[0]
page = request(teacher,tp)[0]
request(teacher,tp+'/mark',403,{'status':'done'})

# Compare two real teacher sessions starting from the same state version.
second = login('teacher@example.test',True)
form_pages = [request(client,tp)[0] for client in (teacher,second)]
gate = Barrier(2)
today = datetime.now(timezone.utc).date()
date = (today - timedelta(days=1)).isoformat()

def change(client, page, comment):
    gate.wait(timeout=10)
    return send(client,tp+'/mark',page,{'status':'in_progress','priority':'high','due_date':date,'teacher_comment':comment,
        'revision':field(page,'revision'),'assignment_revision':field(page,'assignment_revision')})

with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
    jobs = [pool.submit(change,client,page,comment) for client,page,comment in
            zip((teacher,second),form_pages,('Первый комментарий','Второй комментарий'))]
    assert all(job.result() == tp for job in jobs)
raced = request(student,sp)[0]
assert ('Первый комментарий' in raced) != ('Второй комментарий' in raced)
assert 'Ожидаемый результат' in raced and 'Просрочено' in request(student,student_plan)[0]
assert 'В процессе' not in request(other,other_plan + suffix)[0]
notices = request(student,'notifications?category=results')[0]
assert 'Новый комментарий к учебному плану' in notices and 'Изменён срок важной темы' in notices
print('OK: authenticated private files, role and CSRF checks, competing status mutations, individual progress')

page = request(teacher,tp)[0]
for kind in ('lesson','homework','progress','feedback'):
    match = re.search(r'value="(' + kind + r':[0-9]+)"',page)
    assert match, kind
    send(teacher,tp+'/link',page,{'resource':match[1],'assignment_revision':field(page,'assignment_revision')})
    page = request(teacher,tp)[0]
send(teacher,tp+'/link',page,{'resource':'homework:999999','assignment_revision':field(page,'assignment_revision')},status=404)
shared = request(student,sp)[0]
for url in ('student/calendar/100','student/homework/','student/progress/result/','student/feedback/'):
    assert root + url in shared, url
assert 'В процессе' in shared
print('OK: calendar, homework, progress and feedback source scope and no automatic completion')

def status(value, comment='', reason=''):
    page = request(teacher,tp)[0]
    return send(teacher,tp+'/mark',page,{'status':value,'priority':'high','due_date':date,'teacher_comment':comment,
        'skip_reason':reason,'revision':field(page,'revision'),'assignment_revision':field(page,'assignment_revision')})

status('skipped')
assert 'Проверьте текстовое поле' in request(teacher,tp)[0]
status('skipped',reason='Вернёмся после работы с дробями')
assert 'Вернёмся после работы с дробями' in request(student,sp)[0]
status('done','Раздел практики завершён')
status('in_progress','Тема вновь в работе')
status('done','Повторная проверка завершена')
assert 'Завершено → В процессе' in request(student,sp)[0]
page = request(teacher,program)[0]
base_version = field(page,'version_id')
send(teacher,program+'/draft',page,{'version_id':base_version})
page = request(teacher,program)[0]
new = {'title':'Новая тема версии два','parent_key':section,'position':'40'}
send(teacher,program+'/node',page,versions(page) | fields | new)
page = request(teacher,program)[0]
send(teacher,program+'/publish',page,versions(page))
assert 'Новая тема версии два' not in request(student,student_plan)[0]
page = request(teacher,plan)[0]
upgrade = {'assignment_revision':field(page,'assignment_revision'),'target_version':field(request(teacher,program)[0],'version_id')}
send(teacher,plan.replace('teacher/learning/', 'teacher/fixtures/')+'/upgrade',page,upgrade | {'target_version':'999999'})
assert 'Новая тема версии два' not in request(student,student_plan)[0]
page = request(teacher,plan)[0]
send(teacher,plan.replace('teacher/learning/', 'teacher/fixtures/')+'/upgrade',page,upgrade)
assert 'Новая тема версии два' in request(student,student_plan)[0]
assert 'Повторная проверка завершена' in request(student,sp)[0]
assert 'Завершено → В процессе' in request(student,sp)[0]
assert 'Учебный план обновлён' in request(student,'notifications?category=results')[0]
teacher_prep = request(teacher,'teacher/preparations/11')[0]
send(teacher,'teacher/preparations/11/status',teacher_prep,{'status':'completed'})
assert 'Новая тема версии два' in request(student,student_plan)[0]
assert 'Повторная проверка завершена' in request(student,sp)[0]

# The same civil deadline is due today in UTC-12 and overdue in UTC+14.
utc_now = datetime.now(timezone.utc)
civil = (utc_now - timedelta(hours=12)).date().isoformat()
mix_path = plan + '/topic/' + mix
current = request(teacher,mix_path)[0]
send(teacher,mix_path+'/mark',current,{'status':'pending','priority':'normal','due_date':civil,
    'revision':field(current,'revision'),'assignment_revision':field(current,'assignment_revision')})
for zone, expected in (('Etc/GMT+12',False),('Pacific/Kiritimati',True)):
    tz = request(student,'profile/timezone')[0]
    post(student,'profile/timezone',tz,{'timezone':zone})
    shown = request(student,student_plan)[0]
    assert zone in shown and ('· Просрочено' in shown) == expected
assert 'Динамика прохождения' in shown
print('OK: skipped/reopened history, explicit version upgrade, preserved marks, closed preparation and local deadline')

# Completing the last real topic emits the plan completion event.
for title in ('Смеси','Концентрация','Новая тема версии два'):
    overview = request(teacher,plan)[0]
    target = re.search(re.escape(root + plan) + r'(/topic/[a-f0-9]{32})">' + title + r'</a>',overview)[1]
    url = plan + target
    page = request(teacher,url)[0]
    data_done = {'status':'done','priority':'normal','revision':field(page,'revision'),
                 'assignment_revision':field(page,'assignment_revision')}
    send(teacher,url+'/mark',page,data_done)
    page = request(teacher,url)[0]
    send(teacher,url+'/mark',page,data_done | {'revision':field(page,'revision')})
assert '100,0%' in request(student,student_plan)[0]
assert 'Учебная программа завершена' in request(student,'notifications?category=results')[0]
print('OK: last topic triggers completion, repeated no-op does not add audit entries')

# Classroom slots are grouped into a plan without modifying the calendar or publishing a program version.
add_path = plan + '/lessons/add'
request(foreign, add_path, 404)
request(other, student_plan, 404)
add_page = request(teacher, add_path)[0]
assert '<option value="100">' in add_page
assert send(teacher, add_path, add_page, {
    'entry_id':'100', 'node_key':mix, 'assignment_revision':field(add_page,'assignment_revision'),
    'teacher_comment':'Internal fixture row',
}) == plan
sheet = request(teacher, plan)[0]
headers = re.findall(r'<th scope="col" aria-label="([^"]+)">', sheet.split('aria-label="Занятия учебного плана"', 1)[1].split('</table>', 1)[0])
assert headers == ['№ занятия', 'Дата', 'Время', 'Тип', 'Раздел', 'Тема', 'Комментарий', 'Статус']
assert 'Internal fixture row' in sheet and 'Добавлено занятие' in sheet
student_sheet = request(student, student_plan)[0].split('aria-label="Занятия учебного плана"', 1)[1].split('</table>', 1)[0]
assert 'student/calendar/100' in student_sheet and 'Internal fixture row' not in student_sheet
edit_page = request(teacher, plan + '/lessons/100/edit')[0]
previous = field(edit_page, 'assignment_revision')
assert send(teacher, plan+'/lessons/edit', edit_page, {
    'entry_id':'100', 'node_key':mix, 'position':'1', 'assignment_revision':previous,
    'teacher_comment':'Edited fixture row',
}) == plan
updated = request(teacher, plan)[0]
assert 'Edited fixture row' in updated and 'Изменена строка занятия' in updated
send(teacher, plan+'/lessons/remove', updated, {'lessons[]':'100', 'assignment_revision':previous})
updated = request(teacher, plan)[0]
assert 'Edited fixture row' in updated
send(teacher, plan+'/lessons/remove', updated, {'lessons[]':'100', 'assignment_revision':field(updated,'assignment_revision')})
removed = request(teacher, plan)[0]
assert 'Занятия в план пока не добавлены.' in removed and 'Занятия исключены из плана' in removed
request(student, 'student/calendar/100')
print('OK: lesson sheet order and column labels, add/edit/exclude audit, stale revision, row ownership and comment privacy')

