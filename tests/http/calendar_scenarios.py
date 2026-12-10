from datetime import datetime, timedelta
from email import policy
from email.parser import BytesParser
from http.cookiejar import CookieJar
from pathlib import Path
import os
import re
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import build_opener, HTTPCookieProcessor, HTTPRedirectHandler, Request
from zoneinfo import ZoneInfo

ROOT = os.environ.get('CRM_AUDIT_HTTP_URL', 'http://127.0.0.1:18080/')
project_tooling = Path(os.environ.get('CRM_AUDIT_HTTP_DIR', Path(__file__).parent))
password = 'local-calendar-test-password'

class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None

def browser():
    return build_opener(NoRedirect(), HTTPCookieProcessor(CookieJar()))

def request(client, path, status=200, data=None, contains=None, location=None):
    if data is not None:
        data = urlencode(data).encode()
    try:
        response = client.open(Request(ROOT + path, data=data), timeout=5)
    except HTTPError as exc:
        response = exc
    body = response.read().decode()
    if response.code != status:
        (project_tooling / 'http-failure.html').write_text(body)
        raise AssertionError((path, response.code, status, response.headers.get('Location')))
    if contains is not None:
        assert contains in body, (path, contains)
    if location is not None:
        assert response.headers['Location'] == ROOT + location, (path, response.headers['Location'], location)
    return body, response.headers

def submit(client, path, form, **fields):
    token = re.search('name="crm_csrf" value="([^"]+)"', form)[1]
    return request(client, path, 303, {'crm_csrf': token, **fields})

visitor = browser()
request(visitor, 'teacher/calendar', 302, location='auth/login')
print('OK: unauthenticated GET is redirected')
student = browser()
form, _ = request(student, 'auth/login')
submit(student, 'auth/login', form, email='student@example.test', password=password)
request(student, 'teacher/calendar', 302, location='')
form, _ = request(student, 'auth/login')
_, headers = submit(student, 'teacher/calendar/create', form, type='lesson')
assert headers['Location'] == ROOT
print('OK: student cannot view or POST calendar changes')

teacher = browser()
form, _ = request(teacher, 'auth/login')
_, headers = submit(teacher, 'auth/login', form, email='teacher@example.test', password=password)
assert headers['Location'] == ROOT + 'auth/teacher-code'
message = BytesParser(policy=policy.default).parsebytes((project_tooling / 'mail.eml').read_bytes())
otp = re.search(r'\b[0-9]{6}\b', message.get_body().get_content())[0]
form, _ = request(teacher, 'auth/teacher-code')
submit(teacher, 'auth/teacher-code', form, code=otp)
request(teacher, 'teacher/calendar', contains='Расписание')
request(teacher, 'teacher/calendar/settings', contains='Рабочие часы')
request(teacher, 'teacher/calendar/history', contains='История календаря')
print('OK: teacher email OTP, authenticated teacher routes and session registry')

form, _ = request(teacher, 'teacher/calendar/create', contains='Игорь')
request(teacher, 'teacher/calendar/create', 403, {'type': 'lesson'})
print('OK: mutations reject missing CSRF')
start = (datetime.now(ZoneInfo('Europe/Moscow')) + timedelta(days=2)).replace(hour=10, minute=0)
end = start + timedelta(hours=1)
stamp = lambda dt: dt.strftime('%Y-%m-%dT%H:%M')
title = 'Онлайн-проверка <календаря>'
_, headers = submit(teacher, 'teacher/calendar/create', form, type='lesson', title=title, target='preparation:13',
                    frequency='once', starts_at=stamp(start), ends_at=stamp(end))
entry = headers['Location'].removeprefix(ROOT)
assert re.fullmatch('teacher/calendar/[0-9]+', entry), entry
form, _ = request(teacher, entry, contains='Онлайн-проверка &lt;календаря&gt;')
submit(teacher, entry + '/move', form, reason='Проверка переноса', starts_at=stamp(end), ends_at=stamp(end + timedelta(hours=1)))
form, _ = request(teacher, entry, contains='Событие перенесено.')
submit(teacher, entry + '/cancel', form, reason='Проверка отмены')
request(teacher, entry, contains='Отменено')
print('OK: create, move and cancel through forms, and escaped event title')

form, _ = request(teacher, 'teacher/calendar/100', contains='Подтвердить проведение')
submit(teacher, 'teacher/calendar/100/confirm', form)
form, _ = request(teacher, 'teacher/calendar/100', contains='Проведение подтверждено')
attendance = re.search(r'action="[^"]+(/teacher/calendar/100/participants/[0-9]+/attendance)"', form)[1].lstrip('/')
submit(teacher, attendance, form, value='absent', previous='pending')
form, _ = request(teacher, 'teacher/calendar/100', contains='Отсутствовал')
submit(teacher, attendance.rsplit('/',1)[0] + '/charge', form,
       value='no_charge', previous='charge', previous_source='default_absence', reason='Проверка решения')
request(teacher, 'teacher/calendar/history?entity=entry&id=100', contains='Проверка решения')
print('OK: teacher confirmation, individual attendance and charge decisions, history')

form, _ = request(teacher, 'teacher/calendar/create')
series_start = start + timedelta(days=14)
submit(teacher, 'teacher/calendar/create', form, type='lesson', title='Проверочная серия', target='preparation:13',
       frequency='weekly', repeat_every='1', until_date=(series_start + timedelta(days=7)).date().isoformat(),
       starts_at=stamp(series_start), ends_at=stamp(series_start + timedelta(hours=1)))
request(teacher, 'teacher/calendar/settings', contains='Проверочная серия')
request(teacher, 'teacher/calendar/series/1', contains='Ближайшие занятия')
print('OK: create and open a finite series via teacher routes')

form, _ = request(teacher, 'teacher/calendar/settings')
weekday = str(start.isoweekday())
submit(teacher, 'teacher/calendar/hours', form, weekday=weekday, **{'from': '09:00', 'to': '11:00'})
late = start.replace(hour=21)
form, _ = request(teacher, 'teacher/calendar/create')
csrf = re.search('name="crm_csrf" value="([^"]+)"', form)[1]
manual_fields = dict(type='lesson', title='Вне рабочих часов', target='preparation:13', frequency='once',
                     starts_at=stamp(late), ends_at=stamp(late + timedelta(hours=1)))
warning, _ = request(teacher, 'teacher/calendar/create', 200, {'crm_csrf': csrf, **manual_fields},
                     contains='Сохранить вне рабочих часов')
_, headers = submit(teacher, 'teacher/calendar/create', warning, accept_outside_hours='1', **manual_fields)
late_entry = headers['Location'].removeprefix(ROOT)
form, _ = request(teacher, late_entry, contains='Вне рабочих часов')
csrf = re.search('name="crm_csrf" value="([^"]+)"', form)[1]
manual_move = dict(reason='Проверка', starts_at=stamp(late-timedelta(hours=1)), ends_at=stamp(late))
warning, _ = request(teacher, late_entry+'/move', 200, {'crm_csrf': csrf, **manual_move},
                     contains='Сохранить вне рабочих часов')
submit(teacher, late_entry+'/move', warning, accept_outside_hours='1', **manual_move)
print('OK: v0.8 manual create and move outside working hours through warning forms')

late = late - timedelta(hours=1)
form, _ = request(teacher, 'teacher/calendar/create?type=block')
_, headers = submit(teacher, 'teacher/calendar/create', form, type='personal', personal_mode='informational',
                    title='Информационная заметка', starts_at=stamp(late), ends_at=stamp(late+timedelta(hours=1)))
request(teacher, headers['Location'].removeprefix(ROOT), contains='Информационное')
form, _ = request(teacher, 'teacher/calendar/create?type=block')
csrf = re.search('name="crm_csrf" value="([^"]+)"', form)[1]
vacation_fields = dict(type='vacation', title='Отпуск преподавателя',
                       starts_at=stamp(late), ends_at=stamp(late+timedelta(hours=1)))
preview, _ = request(teacher, 'teacher/calendar/create', 200, {'crm_csrf': csrf, **vacation_fields},
                     contains='Вне рабочих часов')
vacation_token = re.search('name="vacation_token" value="([^"]+)"', preview)[1]
assert 'Информационная заметка' not in preview
_, headers = submit(teacher, 'teacher/calendar/create', preview, vacation_token=vacation_token, **vacation_fields)
request(teacher, headers['Location'].removeprefix(ROOT), contains='Отпуск преподавателя')
request(teacher, late_entry, contains='Пересечение с отпуском')
print('OK: v0.8 informational event and vacation preview/confirmation via browser routes')

form, _ = request(teacher, 'teacher/calendar/series/1')
chosen = re.search(r'href="[^"]+(/teacher/calendar/[0-9]+)">', form)[1].lstrip('/')
form, _ = request(teacher, chosen, contains='Редактировать только это занятие')
submit(teacher, chosen+'/move', form, title='Изменено одно занятие', reason='Проверка', starts_at=stamp(series_start),
       ends_at=stamp(series_start + timedelta(hours=1)))
form, _ = request(teacher, chosen+'/edit-series', contains='Выбранное и последующие занятия')
fields = dict(scope='following', expected_series='1', title='Правило после изменения', reason='Проверка',
              starts_at=stamp(series_start), ends_at=stamp(series_start+timedelta(hours=1)),
              frequency='weekly', repeat_every='1', until_date=(series_start+timedelta(days=7)).date().isoformat())
submit(teacher, chosen+'/edit-series', form, **fields)
form, _ = request(teacher, 'teacher/calendar/series/2/edit', contains='Изменятся все незавершённые занятия')
submit(teacher, 'teacher/calendar/series/2/edit', form, **(fields | {'expected_series': '2', 'scope': 'unfinished'}))
request(teacher, 'teacher/calendar/series/3', contains='Правило после изменения')
print('OK: v0.8 all three series scopes through teacher routes')
