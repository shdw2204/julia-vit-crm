from homework import login, post, request

teacher = login('teacher@example.test', True)
foreign = login('foreign-teacher@example.test', True)
student = login('student@example.test')
other = login('other@example.test')

request(teacher, 'teacher/calendar/100', contains='Прошедшее занятие')
request(foreign, 'teacher/calendar/100', 404)
request(foreign, 'teacher/preparations/11', 404)
request(teacher, 'teacher/preparations/14', 404)
request(teacher, 'teacher/analytics/group/26/export', 404)
request(foreign, 'teacher/analytics/group/25/export', 404)
request(student, 'teacher/analytics/export', 302)
request(student, 'student/calendar/100', contains='Прошедшее занятие')
request(other, 'student/calendar/100', contains='Прошедшее занятие')

foreign_form, _ = request(foreign, 'teacher/calendar/create')
assert 'Тестовая группа' not in foreign_form
for action in ('confirm', 'cancel', 'move'):
    post(foreign, f'teacher/calendar/100/{action}', foreign_form, {'reason':'Synthetic cross-tenant request'}, status=303)

teacher_form, _ = request(teacher, 'teacher/preparations/12')
assert 'Смешанная тестовая группа' not in teacher_form
post(teacher, 'teacher/preparations/12/groups/26/members', teacher_form, {'preparation_id':'12'}, status=404)
print('OK: calendar and group GET/POST isolation, historical student links and protected CSV')
