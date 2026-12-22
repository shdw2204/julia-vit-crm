from pathlib import Path
import re
from email import policy
from email.parser import BytesParser
from html import unescape
from urllib.request import HTTPCookieProcessor
from zoneinfo import ZoneInfo
import runpy

scope = runpy.run_path(str(Path(__file__).with_name('calendar_scenarios.py')))
request, submit, browser, teacher, student, root = (scope[k] for k in ('request', 'submit', 'browser', 'teacher', 'student', 'ROOT'))
today = scope['start'].date() - scope['timedelta'](days=2)
base = 'teacher/finance'

def action(operation, form, **fields):
    forms = re.findall(r'<form\b[^>]*>.*?</form>', form, flags=re.S)
    form = next(f for f in forms if f'action="{root}{base}/action/{operation}"' in f)
    key = re.search(r'name="request_key" value="([^"]+)"', form)[1]
    back = re.search(r'name="back" value="([^"]+)"', form)[1]
    _, headers = submit(teacher, f'{base}/action/{operation}', form, request_key=key, back=back, **fields)
    return headers['Location'].removeprefix(root)

request(browser(), base, 302, location='auth/login')
request(student, base, 302, location='')
request(teacher, 'student/finance', 404)
request(teacher, base, contains='Заработано за занятия')
for page in ('packages','expired','journal','corrections','tariffs','unallocated'):
    request(teacher, f'{base}/{page}')
print('OK: finance routes load and enforce teacher/student scope')

form, _ = request(teacher, base+'/payments', contains='Robokassa')
draft = next(f for f in re.findall(r'<form\b[^>]*>.*?</form>', form, flags=re.S)
             if f'action="{root}{base}/action/receive"' in f)
controls = re.findall(r'<(?:select|input|textarea)\b(?![^>]*type="hidden")[^>]*>', draft)
assert [re.search(r'name="([^"]+)"', c)[1] for c in controls] == ['preparation_id', 'quantity', 'validity_days', 'comment']
assert 'disabled' in controls[2] and 'required' not in controls[3]
assert f'formaction="{root}{base}/action/draft"' in draft and 'Подтвердить получение' in draft
assert all('required' in c for c in controls[:2]) and 'required' not in controls[2]
assert 'name="reference"' not in draft and 'Номер платежа Robokassa' not in form
fields = dict(student_id='12', amount='650.01', received_on=today.isoformat())
for missing in fields:
    assert action('draft', form, **{k: v for k, v in fields.items() if k != missing}) == base+'/payments'
    form, _ = request(teacher, base+'/payments')
for invalid in (dict(student_id=''), dict(amount='0'), dict(reference='RK-TEST:123')):
    assert action('draft', form, **(fields | invalid)) == base+'/payments'
    form, _ = request(teacher, base+'/payments')
payment = action('draft', form, **fields)
assert re.fullmatch(base+r'/payment/[0-9]+', payment), payment
pay_number = payment.rsplit('/',1)[1]
detail, _ = request(teacher, payment, contains='Подтвердить поступление')
assert 'Игорь' in detail and '650,01 ₽' in detail and 'Номер платежа' not in detail
# Retry the same logical operation with a fresh CSRF token.
key = re.search(r'name="request_key" value="([^"]+)"', form)[1]
_, replay = submit(teacher, base+'/action/draft', detail, request_key=key, back='payments', **fields)
assert replay['Location'] == root + payment
assert root + payment not in request(teacher, base+'/journal')[0]
form, _ = request(teacher, payment)
action('confirm', form, id=pay_number)
journal, _ = request(teacher, base+'/journal')
receipts = [row for row in re.findall(r'<tr>.*?</tr>', journal, re.S) if f'href="{root}{payment}"' in row]
assert len(receipts) == 1 and '650,01 ₽' in receipts[0] and today.isoformat() in receipts[0]
print('OK: three required manual payment fields, no reference, replay returns same ID, one confirmed journal entry')
form, _ = request(teacher, payment, contains='Нераспределённый остаток')
action('allocate', form, id=pay_number, preparation_id='11', amount='300.01', reason='Ученица Анна')
form, _ = request(teacher, payment, contains='Распределения оплаты')
action('allocate', form, id=pay_number, preparation_id='12', amount='250.00', reason='Ученица Ольга')
request(teacher, base+'/unallocated', contains='100,00 ₽')
print('OK: manual Robokassa confirmation and partial distribution across students via HTTP')

form, _ = request(teacher, base+'/packages', contains='Создать пакет')
action('buy', form, preparation_id='11', name='Пакет Анны', amount='300.01',
       lesson_count='1', validity_days='14', funding_ids='', reason='Покупка Анны')
form, _ = request(teacher, base+'/packages', contains='Пакет Анны')
action('buy', form, preparation_id='12', name='Пакет Ольги', amount='250.00',
       lesson_count='1', validity_days='14', reason='Покупка Ольги')
form, _ = request(teacher, base+'/packages', contains='Пакет Ольги')
student_html, _ = request(student, 'student/finance', contains='Пакет Анны')
assert 'Пакет Ольги' not in student_html
print('OK: package purchases are presented only to the owning student')

form, _ = request(teacher, 'teacher/calendar/100')
charge = re.search(r'action="[^"]+(/teacher/calendar/100/participants/[0-9]+/charge)"', form)[1].lstrip('/')
submit(teacher, charge, form, value='charge', previous='no_charge', previous_source='manual', reason='Провести списание')
request(teacher, 'teacher/calendar/100', contains='Списание проведено')
form, _ = request(teacher, base+'/journal', contains='300,01 ₽')
debit_id = re.search(r'name="id" value="([0-9]+)"', next(f for f in re.findall(r'<form\b[^>]*>.*?</form>', form, re.S)
                         if f'action="{root}{base}/action/refund"' in f))[1]
student_html, _ = request(student, 'student/finance', contains='Осталось занятий · 0')
mark = re.search(r'action="[^"]+(/student/finance/notifications/[0-9]+/read)"', student_html)[1].lstrip('/')
submit(student, mark, student_html)
student_html, _ = request(student, 'student/finance', contains='Осталось занятий · 0')
assert mark not in student_html
action('refund', form, id=debit_id, reason='Вернуть по решению преподавателя')
request(teacher, base+'/journal', contains='Возврат занятия')
request(student, 'student/finance', contains='Возврат занятия')
request(teacher, base, contains='0,00 ₽')
print('OK: calendar posts a financial debit, student sees and acknowledges notice, teacher returns original slot')

other = browser()
form, _ = request(other, 'auth/login')
submit(other, 'auth/login', form, email='other@example.test', password=scope['password'])
body, _ = request(other, 'student/finance', contains='Пакет Ольги')
assert 'Пакет Анны' not in body and 'Вернуть по решению преподавателя' not in body
body, _ = request(other, 'student/finance?before=999999', contains='Пакет Ольги')
assert 'Возврат занятия' not in body
form, _ = request(other, 'profile/timezone', contains='Личные настройки')
submit(other, 'profile/timezone', form, timezone='Asia/Tokyo', user_id='2')
request(other, 'profile/timezone', contains='Укажите допустимую зону для своего профиля.')
form, _ = request(other, 'profile/timezone')
submit(other, 'profile/timezone', form, timezone='Asia/Tokyo')
new_preferences, _ = request(other, 'profile/timezone')
assert 'value="Asia/Tokyo" selected' in unescape(new_preferences)
submit(other, 'profile/timezone', new_preferences, timezone='+03:00')
new_preferences, _ = request(other, 'profile/timezone', contains='Укажите допустимую зону для своего профиля.')
assert 'value="Asia/Tokyo" selected' in unescape(new_preferences)
request(student, 'profile/timezone', contains='value="UTC" selected')
form, _ = request(other, 'profile/timezone')
_, denied = submit(other, 'teacher/settings/finance-timezone', form, timezone='Asia/Tokyo')
assert denied['Location'] == root
print('OK: second student sees only their data and can edit only their own timezone')

# Generate an unread notification for the first student by restoring the same financial decision.
form, _ = request(teacher, 'teacher/calendar/100')
submit(teacher, charge, form, value='charge', previous='no_charge', previous_source='manual', reason='Проверка изоляции')
student_page, _ = request(student, 'student/finance', contains='Осталось занятий · 0')
foreign_notice = re.search(r'action="[^"]+(/student/finance/notifications/[0-9]+/read)"', student_page)[1].lstrip('/')
form, _ = request(other, 'profile/timezone')
submit(other, foreign_notice, form)
student_page, _ = request(student, 'student/finance')
assert foreign_notice in student_page
request(other, base+'/payment/'+pay_number, 302, location='')
form, _ = request(other, 'profile/timezone')
_, denied = submit(other, base+'/action/correct_receipt', form, id=pay_number, amount='600', reason='Forbidden')
assert denied['Location'] == root
net_receipt = 'Получено с учётом корректировок <strong>650,01 ₽</strong>'
request(teacher, payment, contains=net_receipt)
request(teacher, base+'/action/correct_receipt', 403, {'id': pay_number, 'amount': '600'})
request(teacher, payment, contains=net_receipt)
print('OK: cross-student notification and unauthorized or CSRF-less payment mutation leave data unchanged')

form, _ = request(teacher, 'profile/timezone', contains='Общие настройки CRM')
submit(teacher, 'teacher/settings/finance-timezone', form, timezone='America/New_York')
request(student, 'student/finance', contains='America/New_York')
journal, _ = request(teacher, base+'/journal', contains='Europe/Moscow')
form, _ = request(teacher, 'profile/timezone')
submit(teacher, 'profile/timezone', form, timezone='Europe/Berlin')
journal2, _ = request(teacher, base+'/journal', contains='Europe/Berlin')
assert '300,01 ₽' in journal2 and 'America/New_York' not in re.search(r'<th>Время[^<]*</th>', journal2)[0]
request(teacher, 'teacher/calendar', contains='Europe/Berlin')
assert re.search(r'<td>\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}', journal)[0] != re.search(r'<td>\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}', journal2)[0]
print('OK: separate accounting timezone and profile display timezone over HTTP')

request(browser(), 'notifications', 302, location='auth/login')
request(teacher, 'notifications?category=payment', contains='Уведомления преподавателя')
student_inbox, _ = request(student, 'notifications?category=package', contains='Занятие возвращено в пакет')
assert 'student/finance#finance-package-' in student_inbox
read_path = re.search(r'action="[^"]+(/notifications/[0-9]+/read)"', student_inbox)[1].lstrip('/')
foreign_form, _ = request(other, 'notifications?category=package', contains='Мои уведомления')
assert 'Занятие возвращено в пакет' not in foreign_form
submit(other, read_path, foreign_form)
student_inbox, _ = request(student, 'notifications?category=package&filter=unread')
assert read_path in student_inbox
request(student, read_path, 403, {'no-token': '1'})
submit(student, read_path.replace('/read', '/hide'), student_inbox)
hidden, _ = request(student, 'notifications?filter=hidden', contains='Вернуть')
submit(student, read_path.replace('/read', '/restore'), hidden)
student_inbox, _ = request(student, 'notifications')
submit(student, 'notifications/read-all', student_inbox)
request(student, 'notifications?filter=unread', contains='Здесь пока нет уведомлений')
request(student, 'student/calendar/100', contains='Проведено')
request(teacher, 'student/calendar/100', 404)
request(student, scope['entry'].replace('teacher/', 'student/'), 404)
request(student, 'student/calendar/999999', 404)
settings, _ = request(other, 'notifications/settings', contains='Asia/Tokyo')
submit(other, 'notifications/settings', settings, **{'channels[lesson][email]': '1',
       'quiet_start': '23:00', 'quiet_end': '07:00', 'user_id': '2'})
saved, _ = request(other, 'notifications/settings', contains='Настройки сохранены.')
assert 'value="23:00"' in unescape(saved)
settings, _ = request(student, 'notifications/settings')
assert 'value="23:00"' not in unescape(settings)
print('OK: notification role views, finance event isolation, CSRF, read, hide, restore, ownership and preferences')

visitor = browser()
form, _ = request(visitor, 'auth/register')
token = re.search(r'name="crm_csrf" value="([^"]+)"', form)[1]
request(visitor, 'auth/register', 200, {'crm_csrf': token, 'full_name': 'Ученик для проверки',
        'email': 'new-notification-student@example.test', 'password': scope['password'],
        'confirm_password': scope['password']}, contains='Проверьте электронную почту')
request(teacher, 'notifications?category=registration', contains='Новая заявка на регистрацию')
request(student, 'notifications?category=registration', contains='Здесь пока нет уведомлений')
print('OK: actual account registration publishes only to the assigned teacher')

reset = browser()
form, _ = request(reset, 'auth/forgot-password')
token = re.search(r'name="crm_csrf" value="([^"]+)"', form)[1]
request(reset, 'auth/forgot-password', 200, {'crm_csrf': token, 'email': 'other@example.test'})
mail = BytesParser(policy=policy.default).parsebytes((scope['project_tooling'] / 'mail.eml').read_bytes())
message = mail.get_body().get_content()
path = re.search(r'auth/reset-password/[0-9a-f]{64}', message)[0]
form, _ = request(reset, path)
token = re.search(r'name="crm_csrf" value="([^"]+)"', form)[1]
new_password = 'local-new-student-pass'
request(reset, path, 200, {'crm_csrf': token, 'password': new_password, 'confirm_password': new_password},
        contains='Пароль изменён')
request(other, 'notifications', 302, location='auth/login')
form, _ = request(reset, 'auth/login')
submit(reset, 'auth/login', form, email='other@example.test', password=new_password)
request(reset, 'notifications?category=security', contains='Пароль аккаунта изменён')
request(student, 'notifications?category=security', contains='Здесь пока нет уведомлений')
print('OK: real password reset closes the prior session and publishes only to its owner')

# Reconcile the read-only finance analytics with real ledger operations on this fixture.
from csv import reader
from datetime import datetime, timezone, timedelta
from io import StringIO
from urllib.parse import urlencode

form, _ = request(teacher, payment)
action('correct_receipt', form, id=pay_number, amount='650.03', reason='Проверка точности копеек')
form, _ = request(teacher, base+'/packages')
package_id = re.search(r'<tr id="finance-package-([0-9]+)">(?:(?!</tr>).)*Пакет Ольги',form,re.S)[1]
action('void_package', form, id=package_id, reason='Контроль исключения аннулированного пакета')
now = datetime.now(timezone.utc).date()
params = urlencode({'period':'custom','from':(now-timedelta(days=20)).isoformat(),'through':(now+timedelta(days=2)).isoformat()})


def analytics_metrics(extra=''):
    body, headers = request(teacher,'teacher/analytics/finance/export?'+params+extra)
    assert 'text/csv' in headers['Content-Type']
    return {(r[0],r[1]):r[2] for r in reader(StringIO(body.lstrip('\ufeff')),delimiter=';') if len(r)==5}


figures = analytics_metrics()
for label, expected in {
    'Подтверждённые поступления':'650,01 ₽',
    'Корректировки поступлений':'0,02 ₽',
    'Поступления с корректировками':'650,03 ₽',
    'Распределено с отменами':'550,01 ₽',
    'Возвраты занятий':'−300,01 ₽',
    'Стоимость использованных занятий':'300,01 ₽',
    'Использовано занятий':'1',
    'Свободные средства на подготовках':'250,00 ₽',
    'Денежный остаток пакетов':'0,00 ₽',
    'Аннулировано пакетов':'1',
}.items():
    assert figures['Финансы',label] == expected, (label,figures['Финансы',label],expected)
prep = analytics_metrics('&preparation=11')
assert prep['Финансы','Поступления с корректировками'] == 'Не атрибутируется'
assert prep['Финансы','Распределено с отменами'] == '300,01 ₽'
form, _ = request(teacher, payment)
allocations = [f for f in re.findall(r'<form\b[^>]*>.*?</form>',form,re.S) if '/action/reverse_allocation"' in f]
allocation_id = re.search(r'name="id" value="([0-9]+)"',allocations[0])[1]
action('reverse_allocation',form,id=allocation_id,reason='Контроль отмены распределения')
reversed_amounts = analytics_metrics()
assert reversed_amounts['Финансы','Отмены распределений'] == '−250,00 ₽'
assert reversed_amounts['Финансы','Распределено с отменами'] == '300,01 ₽'
assert reversed_amounts['Финансы','Поступления с корректировками'] == '650,03 ₽'
form, _ = request(teacher,base+'/payments')
# This scenario switched the accounting zone to New York, which may still be on yesterday's Moscow date.
accounting_today = datetime.now(ZoneInfo('America/New_York')).date()
student_payment = action('draft',form,amount='25.07',student_id='10',received_on=accounting_today.isoformat())
assert re.fullmatch(base+r'/payment/[0-9]+', student_payment), student_payment
form, _ = request(teacher,student_payment)
action('confirm',form,id=student_payment.rsplit('/',1)[1])
assert analytics_metrics('&student=10')['Финансы','Поступления с корректировками'] == '25,07 ₽'
body, _ = request(teacher,'teacher/analytics/student/10?'+params,contains='Платежи выбранного ученика')
links = re.findall(r'href="([^"]+)"',unescape(body))
assert root+student_payment in links and root+payment not in links, links
print('OK: analytics ledger cents, receipt and allocation separation, return, reversal, correction, voided package and student receipt')

former_session = browser()
for cookie in next(handler.cookiejar for handler in teacher.handlers if isinstance(handler, HTTPCookieProcessor)):
    next(handler.cookiejar for handler in former_session.handlers if isinstance(handler, HTTPCookieProcessor)).set_cookie(cookie)
form, _ = request(teacher, 'auth/login')
submit(teacher, 'auth/logout', form)
request(teacher, base, 302, location='auth/login')
request(former_session, base, 302, location='auth/login')
print('OK: revoked teacher session is rejected even when its former cookie is replayed')

