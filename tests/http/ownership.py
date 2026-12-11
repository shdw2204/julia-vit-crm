import sys

from homework import login, post, request

teacher = login('teacher@example.test', True)
foreign = login('foreign-teacher@example.test', True)
if '--create-empty-group' in sys.argv:
    form, _ = request(foreign, 'teacher/preparations/14')
    post(foreign, 'teacher/preparations/14/groups', form, {'name':'Проверка владельца новой группы'})
    assert 'Проверка владельца новой группы' in request(foreign,'teacher/calendar/create')[0]
    assert 'Проверка владельца новой группы' not in request(teacher,'teacher/calendar/create')[0]
    print('OK: an empty group created over HTTP remains visible only to its creator')
    sys.exit(0)

student = login('student@example.test')
other = login('other@example.test')
foreign_pupil = login('foreign-pupil@example.test')

assert 'Прошедшее занятие' in request(teacher, 'teacher/calendar/100')[0]
request(foreign, 'teacher/calendar/100', 404)
request(foreign, 'teacher/preparations/11', 404)
request(teacher, 'teacher/preparations/14', 404)
request(teacher, 'teacher/analytics/group/26/export', 404)
request(foreign, 'teacher/analytics/group/25/export', 404)
request(student, 'teacher/analytics/export', 302)
request(foreign_pupil,'student/calendar/100',404)
assert 'Ольга' not in request(foreign_pupil,'student/finance')[0]
assert 'Проведено' in request(student, 'student/calendar/100')[0]
assert 'Проведено' in request(other, 'student/calendar/100')[0]

foreign_form, _ = request(foreign, 'teacher/calendar/create')
assert 'Тестовая группа' not in foreign_form
assert 'Пустая собственная группа' in foreign_form
assert 'Пустая собственная группа' not in request(teacher,'teacher/calendar/create')[0]
for action in ('confirm', 'cancel', 'move'):
    foreign_form, _ = request(foreign, 'teacher/calendar/create')
    post(foreign, f'teacher/calendar/100/{action}', foreign_form, {'reason':'Synthetic cross-tenant request'}, status=303)

teacher_form, _ = request(teacher, 'teacher/preparations/12')
assert 'Смешанная тестовая группа' not in teacher_form
post(teacher, 'teacher/preparations/12/groups/26/members', teacher_form, {'preparation_id':'12'}, status=404)
print('OK: calendar and group GET/POST isolation, historical student links and protected CSV')

owner_page, _ = request(teacher, 'teacher/finance/payment/700')
assert 'ISO-OWNER-1' in owner_page
unrelated, _ = request(foreign, 'teacher/finance/payments')
assert '/teacher/finance/payment/700' not in unrelated and '/teacher/finance/payment/701' in unrelated
request(foreign, 'teacher/finance/payment/700', 404)
request(teacher, 'teacher/finance/payment/701', 404)
foreign_form, _ = request(foreign, 'teacher/calendar/create')
post(foreign, 'teacher/finance/action/confirm', foreign_form,
     {'id':'700','request_key':'f'*32,'back':'payments'})
post(teacher, 'teacher/finance/action/allocate', owner_page,
     {'id':'700','preparation_id':'14','amount':'1','reason':'Synthetic cross-tenant request',
      'request_key':'a'*32,'back':'payment/700'})
foreign_form, _ = request(foreign, 'teacher/calendar/create')
post(foreign, 'teacher/settings/finance-timezone', foreign_form, {'timezone':'Asia/Tokyo'}, status=403)
print('OK: teacher payment requests, related preparation substitution and global zone edit rejected')
