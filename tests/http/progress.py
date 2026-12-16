import concurrent.futures
from datetime import datetime, timedelta, timezone
import re
from threading import Barrier
from urllib.parse import urlencode

from homework import browser, login, post, request, root, student_path, version

teacher = login('teacher@example.test', True)
student = login('student@example.test')
other = login('other@example.test')
foreign = login('foreign-teacher@example.test', True)
settings, _ = request(teacher, 'profile/timezone')
post(teacher, 'profile/timezone', settings, {'timezone': 'UTC'})
request(browser(), 'student/progress', 302)
request(student, 'teacher/progress', 302)
request(foreign, 'teacher/progress/student/10', 404)
assert 'Успеваемость' in request(teacher, 'teacher/students/10')[0]
assert 'Историческая оценка без шкалы' in request(student, 'student/progress')[0]
assert 'без числовой шкалы' in request(student, 'student/progress')[0]
assert 'Пока недостаточно числовых результатов' in request(student, 'student/progress')[0]
assert 'Историческая оценка без шкалы' not in request(foreign, 'teacher/progress')[0]

page, _ = request(teacher, 'teacher/calendar/100')
post(teacher, 'teacher/calendar/100/confirm', page)
assert 'Добавить результат занятия' in request(teacher, 'teacher/calendar/100')[0]
now = datetime.now(timezone.utc)
lesson_date = (now - timedelta(days=4, hours=12)).strftime('%Y-%m-%dT%H:%M')
recent = (now - timedelta(minutes=10)).strftime('%Y-%m-%dT%H:%M')
past_period = (now - timedelta(days=10)).strftime('%Y-%m-%dT%H:%M')


def request_key(form):
    return re.search(r'name="request_key" value="([a-f0-9]{32})"', form)[1]


def create(page, fields, client=teacher):
    _, headers = post(client, 'teacher/progress/create', page,
                      {'request_key': request_key(page), 'version': '0'} | fields)
    return headers['Location'].removeprefix(root)


fields = {'title': 'Проверка по занятию', 'preparation_id': '11', 'assessed_at': lesson_date,
          'lesson_id': '100', 'scale': 'points', 'score': '20', 'max_score': '25',
          'comment': 'Комментарий преподавателя', 'strengths': 'Уверенное чтение графиков', 'focus': 'Дроби'}
page, _ = request(teacher, 'teacher/progress/create?lesson=100&preparation=11')
one = create(page, fields)
assert re.fullmatch(r'teacher/progress/result/[0-9]+', one), one
fresh, _ = request(teacher, 'teacher/progress/create')
assert create(fresh, fields | {'request_key': request_key(page)}) == one
rid = one.rsplit('/', 1)[1]
student_detail = 'student/progress/result/' + rid
assert 'Комментарий преподавателя' in request(student, student_detail)[0]
request(other, student_detail, 404)
request(foreign, one, 404)
request(foreign, one + '/edit', 404)
pupil_landing, _ = request(student, 'profile/timezone')
post(student, one + '/edit', pupil_landing, {'version': '1'}, status=303)
request(teacher, one + '/edit', 403, {'version': '1'})
foreign_form, _ = request(foreign, 'teacher/progress/create')
post(foreign, one + '/edit', foreign_form,
     fields | {'version': '1', 'request_key': request_key(foreign_form)}, status=404)
print('OK: confirmed lesson, student and teacher ownership, CSRF and idempotent create')

page, _ = request(teacher, 'teacher/progress/create')
two = create(page, fields | {'title': 'Самостоятельная работа', 'scale': 'five', 'score': '5',
                             'lesson_id': '', 'assessed_at': recent})
page, _ = request(teacher, 'teacher/progress/create')
old = create(page, fields | {'title': 'Контрольная за прошлый период', 'scale': 'percent', 'score': '60',
                             'lesson_id': '', 'assessed_at': past_period})
assert re.fullmatch(r'teacher/progress/result/[0-9]+', two) and re.fullmatch(r'teacher/progress/result/[0-9]+', old)
invalid, _ = request(teacher, 'teacher/progress/create')
assert create(invalid, fields | {'scale': 'five', 'score': '5.1'}) == 'teacher/progress/create'
assert 'Оценка выходит за пределы' in request(teacher, 'teacher/progress/create')[0]
start = (now - timedelta(days=6)).strftime('%Y-%m-%d')
through = now.strftime('%Y-%m-%d')
journal, _ = request(teacher, f'teacher/progress/student/10?preparation=11&group=25&from={start}&through={through}')
assert '90,0%' in journal and '60,0%' in journal and 'Выше на 30,0 п. п.' in journal
assert 'Уверенное чтение графиков' in journal and 'Дроби' in journal and 'Контрольная за прошлый период' not in journal
data, _ = request(teacher, 'teacher/progress?' + urlencode({'lesson': 100, 'search': 'Проверка'}))
assert 'Проверка по занятию' in data and 'Самостоятельная работа' not in data
assert 'Добавлен результат проверки знаний' in request(student, 'notifications?category=results')[0]
assert 'Добавлен результат проверки знаний' not in request(other, 'notifications?category=results')[0]
print('OK: distinct scales, normalized mean and equal-period comparison, filters and scoped result notifications')

edit, _ = request(teacher, one + '/edit')
post(teacher, one + '/edit', edit,
     fields | {'score': '22', 'comment': 'Уточнённая проверка', 'reason': 'Найден пропущенный балл',
               'request_key': request_key(edit), 'version': version(edit)})
detail, _ = request(teacher, one)
assert '20 → 22' in detail and 'Найден пропущенный балл' in detail and 'Уточнённая проверка' in detail
assert 'Результат проверки знаний изменён' in request(student, 'notifications?category=results')[0]

# Two authenticated sessions edit the same version with different request keys.
second_teacher = login('teacher@example.test', True)
forms = [request(client, one + '/edit')[0] for client in (teacher, second_teacher)]
assert version(forms[0]) == version(forms[1]) and request_key(forms[0]) != request_key(forms[1])
barrier = Barrier(2)


def update(client, form, score):
    barrier.wait(timeout=10)
    return post(client, one + '/edit', form,
                fields | {'score': score, 'reason': 'Конкурентное исправление',
                          'request_key': request_key(form), 'version': version(form)})[1]['Location']


with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
    jobs = [pool.submit(update, client, form, score) for client, form, score in
            zip([teacher, second_teacher], forms, ['23', '24'])]
    locations = [job.result() for job in jobs]
assert sorted(locations) == sorted([root + one, root + one + '/edit'])
assert request(teacher, one)[0].count('Конкурентное исправление') == 1
print('OK: competing updates accept one version and retain prior scores, author and reason')

# Grade an actual homework attempt using its existing review flow.
title = 'Практическая работа с баллами'
page, _ = request(teacher, 'teacher/homework/create')
_, headers = post(teacher, 'teacher/homework/create', page, {
    'title': title, 'description': 'Оценка в попытке', 'instructions': 'Решить пример',
    'due': (now + timedelta(hours=5)).strftime('%Y-%m-%dT%H:%M'), 'preparations[]': ['11'], 'action': 'publish'})
task = headers['Location'].removeprefix(root)
work = student_path(request(student, 'student/homework')[0], title)
page, _ = request(student, work)
post(student, work + '/submit', page, {'version': version(page), 'answer': 'Ответ для оценки'})
review = task + '/work/' + work.rsplit('/', 1)[1]
page, _ = request(teacher, review)
post(teacher, review + '/accepted', page,
     {'version': version(page), 'grade': '18', 'grade_scale': 'points', 'grade_max': '25', 'feedback': 'Решение проверено'})
graded, _ = request(student, work)
assert 'Оценка: 18' in graded and 'Решение проверено' in graded, request(teacher, review)[0].split('<main', 1)[-1][-4000:]
assert title in request(student, 'student/progress')[0], 'Reviewed attempt missing from unfiltered journal'
journal, _ = request(student, 'student/progress?preparation=11')
for expected in [title, '18 из 25', '72,0%', 'Решение проверено']:
    assert expected in journal, (expected, journal.split('История результатов', 1)[-1][:3500])
assert (root + work + '#attempt-') in journal
assert title in request(teacher, 'teacher/progress?preparation=11')[0]
assert title not in request(student, 'student/progress?preparation=11&group=25')[0]
assert 'Практическая работа CRM' in request(teacher, 'teacher/progress?preparation=11&group=25')[0]
assert title not in request(other, 'student/progress')[0]
assert title not in request(foreign, 'teacher/progress')[0]
print('OK: reviewed homework shows its original attempt, normalized score and comments only to authorized users')

settings, _ = request(teacher, 'profile/timezone')
post(teacher, 'profile/timezone', settings, {'timezone': 'Asia/Tokyo'})
page, _ = request(teacher, one)
tokyo_time = (datetime.fromisoformat(lesson_date) + timedelta(hours=9)).strftime('%d.%m.%Y %H:%M')
assert tokyo_time in page and 'Asia/Tokyo' in page
print('OK: stored UTC result renders in the selected timezone')


# Goals remain isolated by preparation and scale, and proposals never change the chart.
goal_page='teacher/preparations/11'
student_goal='student/progress?preparation=11'
goal_data={'scale':'points','max_score':'25','minimum_score':'15','desired_score':'23'}
assert 'data-goal=' not in request(teacher,'teacher/students/10?overview=11')[0]
post(student,'student/progress/goals/11',request(student,student_goal)[0],goal_data)
assert 'Ожидает решения' in request(teacher,goal_page)[0]
assert 'data-goal=' not in request(teacher,'teacher/students/10?overview=11')[0]
post(teacher,'teacher/progress/goals/11',request(teacher,goal_page)[0],goal_data)
chart=request(teacher,'teacher/students/10?overview=11')[0]
assert 'data-goal="minimum"' in chart and 'data-goal="desired"' in chart
assert 'Минимальная цель: 15' in chart and 'Желаемая цель: 23' in chart
assert 'data-goal=' not in request(teacher,'teacher/groups/25')[0]
assert 'data-goal="desired"' in request(student,student_goal)[0]
for invalid in [{'minimum_score':'24','desired_score':'20'},{'desired_score':'26'},{'scale':'five','minimum_score':'0','desired_score':'4'}]:
    post(teacher,'teacher/progress/goals/11',request(teacher,goal_page)[0],goal_data|invalid)
    assert 'notice error' in request(teacher,goal_page)[0]
post(other,'student/progress/goals/11',request(other,'student/progress')[0],goal_data,status=404)
post(foreign,'teacher/progress/goals/11',request(foreign,'teacher/progress')[0],goal_data,status=404)
request(teacher,'teacher/progress/goals/11',403,goal_data)
post(student,'student/progress/goals/11',request(student,student_goal)[0],goal_data|{'desired_score':'25'})
assert 'Желаемая цель: 23' in request(teacher,'teacher/students/10?overview=11')[0]
post(teacher,'teacher/progress/goals/11',request(teacher,goal_page)[0],goal_data|{'minimum_score':'','desired_score':'25'})
chart=request(teacher,'teacher/students/10?overview=11')[0]
assert 'data-goal="minimum"' not in chart and 'Желаемая цель: 25' in chart
post(teacher,'teacher/progress/goals/11',request(teacher,goal_page)[0],goal_data|{'scale':'five','minimum_score':'4','desired_score':''})
chart=request(teacher,'teacher/students/10?overview=11')[0]
assert 'Минимальная цель: 4' in chart and 'Желаемая цель: 25' in chart
post(teacher,'teacher/progress/goals/11',request(teacher,goal_page)[0],goal_data|{'scale':'five','minimum_score':'4','desired_score':''})
assert request(teacher,goal_page)[0].count('Утверждено преподавателем')==3
print('OK: proposal, teacher approval, separate scales, pending proposal, missing/partial goals, bounds, history and ownership')
