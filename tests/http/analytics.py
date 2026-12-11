from csv import reader
from datetime import datetime, timedelta, timezone
from io import StringIO
from sys import argv
from time import perf_counter
from urllib.parse import urlencode

from homework import browser, login, post, request, root

teacher = login('teacher@example.test', True)
base = 'teacher/analytics'


def zone(client, name):
    form = request(client,'profile/timezone')[0]
    post(client,'profile/timezone',form,{'timezone':name})


def csv(path='', **filters):
    body, headers = request(teacher,base+path+'/export?'+urlencode(filters))
    assert body.startswith('\ufeff')
    assert headers['Content-Type'].lower().startswith('text/csv')
    assert headers['Cache-Control'] == 'private, no-store'
    rows = list(reader(StringIO(body.lstrip('\ufeff')),delimiter=';'))
    return {(r[0],r[1]):r[2] for r in rows if len(r)==5},rows


if '--performance' in argv:
    zone(teacher,'UTC')
    started = perf_counter()
    totals, _ = csv(period='custom', **{'from':'2080-08-03','through':'2080-08-03'})
    elapsed = perf_counter()-started
    assert totals['Занятия','Запланировано'] == '6000', totals
    assert totals['Успеваемость','Проверочные работы'] == '750', totals
    assert totals['Успеваемость','Средняя успеваемость'] == '83,0%'
    assert totals['Финансы','Поступления с корректировками'] == '757,50 ₽'
    assert elapsed < 8, elapsed
    print(f'OK: 7500 lessons, 750 ledger receipts and 750 scores; own 6000 lessons counted; combined CSV in {elapsed:.3f}s (limit 8s)')
    raise SystemExit(0)

foreign = login('foreign-teacher@example.test', True)
student = login('student@example.test')
other = login('other@example.test')
request(browser(),base,302)
for user in [student,other]:
    request(user,base,302)
    request(user,base+'/export',302)
    request(user,base+'/student/10',302)
for path in ('/student/10','/student/10/export','/preparation/11','/preparation/11/export','/group/25','/group/25/export'):
    request(foreign,base+path,404)
for query in ('student=14','preparation=14'):
    request(teacher,base+'?'+query,404)
    request(teacher,base+'/export?'+query,404)
request(teacher,base+'?subject=1%20OR%201%3D1',400)
request(teacher,base+'?period=custom&from=2025-03-01&through=2025-02-01',400)
zone(teacher,'UTC')
today = datetime.now(timezone.utc).date()
window = {'period':'custom','from':(today-timedelta(days=20)).isoformat(),'through':today.isoformat()}
body, _ = request(teacher,base+'?'+urlencode(window))
assert 'Динамика' in body and 'Назначенные программы' in body and 'Внутренняя запись для аудита' not in body
assert 'Закрытый тестовый ученик' not in body and 'Контрольный ученик другого преподавателя' not in body
assert 'Аналитика' in request(teacher,'teacher/students/10')[0]
assert 'Аналитика группы' in request(teacher,'teacher/preparations/11')[0]
safe, rows = csv(**window)
assert any("'=Формула из профиля" in row for row in rows)
assert safe['Ученики','Всего'] == '3'
assert safe['Занятия','Проведено'] == '1'
assert safe['Занятия','Посещаемость'] == '50,0%'
assert safe['Занятия','Пропуски'] == '1'
assert safe['Занятия','Часы преподавания'] == '24,00'
assert safe['Домашние задания','Отправлено'] == '4', safe
assert safe['Домашние задания','Попыток'] == '5'
assert safe['Домашние задания','Проверено'] == '3'
assert safe['Домашние задания','Принято'] == '3'
assert safe['Домашние задания','Возвращено'] == '1'
assert safe['Домашние задания','На проверке'] == '1'
assert safe['Учебные планы','Назначенные программы'] == '3'
assert safe['Учебные планы','Завершённые программы'] == '1'
assert safe['Учебные планы','Завершено тем'] == '4'
assert safe['Учебные планы','Прохождение планов'] == '40,0%'
assert safe['Успеваемость','Средний результат домашних'] == '72,0%'
assert safe['Успеваемость','Средняя успеваемость'] in ('84,0%','85,3%')
print('OK: deduplicated participants and attempts, hours, learning completion and normalized grades')

group, _ = csv('/group/25',subject=1,direction=1,**window)
assert group['Занятия','Посещаемость'] == '50,0%'
assert group['Учебные планы','Назначенные программы'] == '2'
assert group['Финансы','Поступления с корректировками'] == 'Не атрибутируется'
prep, _ = csv('/preparation/11',group=25,student=10,subject=1,direction=1,**window)
assert prep['Занятия','Посещаемость'] == '100,0%'
assert prep['Учебные планы','Назначенные программы'] == '1'
assert prep['Домашние задания','Отправлено'] == '1'
assert prep['Домашние задания','Попыток'] == '2'
detail, _ = request(teacher,base+'/student/10?'+urlencode(window))
assert 'История обратной связи' in detail and root+'teacher/feedback/' in detail
assert 'Внутренняя запись для аудита' not in detail and 'Обсудили дроби на занятии' not in detail
mixed, _ = request(teacher,base+'/group/26?'+urlencode(window))
assert 'Контрольный ученик другого преподавателя' not in mixed
own, _ = request(foreign,base+'?'+urlencode(window))
assert 'Контрольный ученик другого преподавателя' in own and 'Ольга' not in own
print('OK: intersecting filters, historic group and frozen sources, teacher isolation and feedback metadata only')

jan1 = {'period':'custom','from':'2081-01-01','through':'2081-01-01'}
jan2 = {'period':'custom','from':'2081-01-02','through':'2081-01-02'}
assert csv(**jan1)[0]['Занятия','Запланировано'] == '1'
assert csv(**jan2)[0]['Занятия','Запланировано'] == '0'
zone(teacher,'Asia/Tokyo')
assert csv(**jan1)[0]['Занятия','Запланировано'] == '0'
assert csv(**jan2)[0]['Занятия','Запланировано'] == '1'
for period in ['today','week','quarter','month','year']:
    request(teacher,base+'/progress?period='+period)
print('OK: local midnight boundary is included exactly once and all date presets respond')
