"""Invitation, role-scoped calendar, paging and test payment regressions on a synthetic schema."""
from concurrent.futures import ThreadPoolExecutor
from csv import reader
from datetime import datetime, timedelta, timezone
from io import StringIO
from urllib.parse import urlencode
from zoneinfo import ZoneInfo
from email import policy
from email.parser import BytesParser
import fcntl
import hashlib
import os
from pathlib import Path
import re
import subprocess
from threading import Barrier
from time import sleep

from homework import browser, fixture, login, post, request, root

teacher = login('teacher@example.test', True)
foreign = login('foreign-teacher@example.test', True)
student = login('student@example.test')
other = login('other@example.test')
password = 'synthetic-invitation-2027'
card = 'teacher/students/30'
form, _ = request(teacher, card)
request(teacher, card + '/invitation/send', 403, {'email': 'new-invite@example.test'})
foreign_form, _ = request(foreign, 'profile/timezone')
post(foreign, card + '/invitation/send', foreign_form, {'email': 'new-invite@example.test'}, status=404)
student_form, _ = request(student, 'profile/timezone')
_, forbidden = post(student, card + '/invitation/send', student_form, {'email': 'new-invite@example.test'}, status=303)
assert forbidden['Location'] == root


def invite_link():
    message = BytesParser(policy=policy.default).parsebytes((fixture / 'mail.eml').read_bytes())
    match = re.search(r'auth/invitation/[0-9a-f]{64}', message.get_body().get_content())
    assert match, 'The fixture mail contains no invitation'
    return match[0]


post(teacher, card + '/invitation/send', form, {'email': 'new-invite@example.test'})
path = invite_link()
visitor = browser()
_, headers = request(visitor, path)
assert headers['Referrer-Policy'] == 'no-referrer'
request(visitor, path, 403, {'password': password, 'confirm_password': password})
for expired in ('a', 'b', 'c'):
    request(browser(), 'auth/invitation/' + expired * 64, 410)

form, _ = request(teacher, 'teacher/students/31')
post(teacher, 'teacher/students/31/invitation/resend', form)
rotated = invite_link()
assert rotated != path
request(browser(), 'auth/invitation/' + 'd' * 64, 410)
form, _ = request(teacher, 'teacher/students/31')
post(teacher, 'teacher/students/31/invitation/revoke', form)
request(browser(), rotated, 410)

clients = [browser(), browser()]
forms = [request(client, path)[0] for client in clients]
tokens = [re.search(r'name="crm_csrf" value="([^"]+)"', form)[1] for form in forms]
barrier = Barrier(2)


def redeem(index):
    from urllib.error import HTTPError
    from urllib.parse import urlencode
    from urllib.request import Request

    encoded = urlencode({'crm_csrf': tokens[index], 'password': password, 'confirm_password': password,
                         'email': 'tampered@example.test', 'role': 'teacher'}).encode()
    barrier.wait(timeout=10)
    try:
        with clients[index].open(Request(root + path, data=encoded), timeout=15) as result:
            return result.code
    except HTTPError as exc:
        with exc:
            return exc.code


with ThreadPoolExecutor(max_workers=2) as pool:
    results = sorted(pool.map(redeem, range(2)))
assert results in ([303, 409], [303, 410]), results
request(browser(), path, 410)
accounts, _ = request(teacher, 'teacher/accounts')
assert 'Existing invited card' in accounts and 'new-invite@example.test' in accounts
assert 'tampered@example.test' not in accounts
assert 'Ученик принял приглашение' in request(teacher, 'notifications?category=registration')[0]
assert 'Existing invited card' in request(teacher, card)[0]
approval = re.search(r'(teacher/accounts/[0-9]+/approve)"', accounts)[1]
account = approval.rsplit('/',1)[0]
post(teacher, account + '/block', accounts, {'reason':'Synthetic review hold'})
post(teacher, account + '/unblock', request(teacher,'teacher/accounts')[0])
pending, _ = request(teacher, 'teacher/accounts')
assert approval in pending and 'Блокировка снята. Заявка ожидает одобрения.' in pending
post(teacher, card + '/archive', request(teacher,card)[0], {'reason':'Synthetic archive during review'})
post(teacher, card + '/restore', request(teacher,card)[0])
post(teacher, account + '/unblock', request(teacher,'teacher/accounts')[0])
accounts, _ = request(teacher, 'teacher/accounts')
assert approval in accounts
page, _ = request(visitor, 'auth/login')
post(visitor, 'auth/login', page, {'email':'new-invite@example.test','password':password}, status=200)
request(visitor, 'student/calendar', 302)
post(teacher, approval, accounts)
form, _ = request(visitor, 'auth/login')
post(visitor, 'auth/login', form, {'email': 'new-invite@example.test', 'password': password})
assert 'Мой календарь' in request(visitor, '')[0]
oversized = 'y' * 73
registration_probe = browser()
form, _ = request(registration_probe, 'auth/register')
invalid, _ = post(registration_probe,'auth/register',form,{'full_name':'Synthetic oversized password',
    'email':'oversized@example.test','password':oversized,'confirm_password':oversized},status=200)
assert 'не более 72 байт' in invalid
registration, _ = request(teacher, 'settings/registration')
version = re.search(r'name="version" value="(\d+)"', registration)[1]
post(teacher, 'settings/registration', registration, {'version': version, 'registration_enabled': '0'})
request(browser(), 'auth/invitation/' + 'a' * 64, 403)
unlinked, _ = request(teacher, 'teacher/students/32')
assert 'Регистрация отключена' in unlinked
post(teacher, 'teacher/students/32/invitation/send', unlinked, {'email': 'unavailable@example.test'})
assert 'Регистрация временно недоступна' in request(teacher, 'teacher/students/32')[0]
print('OK: suspension/restoration retained pending approval; invitation email, resend and rotation, revoke, expired/used links, CSRF, roles and concurrent card binding')

week = 'student/calendar?week=2027-03-28'
html, _ = request(student, week)
assert 'Europe/Berlin' in html and '01:30–03:30' in html
assert 'Перенесено' in html and 'Повторяется' in html and 'Отменено' in html
assert all(f'student/calendar/{number}"' in html for number in [810, 813, 815])
assert all(f'student/calendar/{number}"' not in html for number in [811, 812, 814])
assert 'private-staff-title' not in html and 'private-lesson-note' not in html
assert '2027-03-29' in html
assert 'student/calendar/810"' not in request(student, 'student/calendar?week=2027-03-29')[0]
detail, _ = request(student, 'student/calendar/810')
assert '28.03.2027 01:30' in detail and '28.03.2027 03:30' in detail
for number in [811, 812, 814]:
    request(student, f'student/calendar/{number}', 404)
request(other, 'student/calendar/810', 404)
request(teacher, 'student/calendar', 404)
other_week, _ = request(other, week)
assert all(f'student/calendar/{number}"' in other_week for number in [811, 815])
print('OK: personal DST calendar, repeated/moved/cancelled lessons, frozen roster, weekly navigation and data isolation')

list_path = 'teacher/students?status=active&q=Page-fixture'
first, _ = request(teacher, list_path)
second, _ = request(teacher, list_path + '&page=2')
ids = lambda html: set(re.findall(r'teacher/students/(\d+)"', html))
assert len(ids(first)) == len(ids(second)) == 30 and ids(first).isdisjoint(ids(second))
assert 'status=active' in first and 'q=Page-fixture' in first and 'rel="next"' in first
assert 'rel="prev"' in second and 'rel="next"' in second
last, _ = request(teacher, list_path + '&page=25')
assert len(ids(last)) == 30 and 'rel="next"' not in last and 'rel="prev"' in last
assert not ids(request(teacher, list_path + '&page=26')[0])
assert not ids(request(teacher, list_path + '&page=9999')[0])
assert not ids(request(teacher, "teacher/students?q=%27%20OR%201%3D1")[0])
print('OK: bounded pages, stable same-name order, retained filters, empty deep page and literal search')

checkout = 'student/finance/checkout'
callback = 'payments/robokassa/result'
secret1 = os.environ['CRM_SYNTHETIC_ROBO_1']
secret2 = os.environ['CRM_SYNTHETIC_ROBO_2']
request(teacher, checkout, 404)
page, _ = request(student, checkout)
assert 'money-test-' in page and 'foreign-tariff-only' not in page
request(student, checkout, 403, {'preparation': '11', 'tariff': '40'})
key = re.search(r'name="request_key" value="([a-f0-9]{32})"', page)[1]
post(student, checkout, page, {'preparation': '12', 'tariff': '40', 'request_key': key})
page, _ = request(student, checkout)
assert 'Подготовка недоступна' in page
post(student, checkout, page, {'preparation': '11', 'tariff': '41', 'request_key': key})
page, _ = request(student, checkout)
assert 'Тариф недоступен' in page


def order_fields():
    page, _ = request(student, checkout)
    key = re.search(r'name="request_key" value="([a-f0-9]{32})"', page)[1]
    create = {'preparation': '11', 'tariff': '40', 'request_key': key}
    _, headers = post(student, checkout, page, create)
    order = headers['Location'].removeprefix(root)
    page, _ = request(student, checkout)
    _, retry = post(student, checkout, page, create)
    assert retry['Location'] == headers['Location']
    request(other, order, 404)
    html, _ = request(student, order)
    assert secret1 not in html and secret2 not in html
    # Inspect the raw response because the test request helper decodes entities.
    with student.open(root + order, timeout=15) as response:
        assert 'money-test-&lt;b&gt;' in response.read().decode()
    fields = dict(re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]+)">', html))
    assert fields['IsTest'] == '1' and fields['OutSum'] == '10.01'
    basis = f"SyntheticMerchant:10.01:{fields['InvId']}:{secret1}:Shp_crm={fields['Shp_crm']}"
    assert hashlib.sha256(basis.encode()).hexdigest() == fields['SignatureValue']
    return order, fields


def proof(fields, *, amount='10.010000', inv=None, nonce=None):
    inv = inv if inv is not None else fields['InvId']
    nonce = nonce if nonce is not None else fields['Shp_crm']
    signature = hashlib.sha256(f'{amount}:{inv}:{secret2}:Shp_crm={nonce}'.encode()).hexdigest().upper()
    return {'OutSum': amount, 'InvId': inv, 'Shp_crm': nonce, 'SignatureValue': signature}


order, fields = order_fields()
valid = proof(fields)
request(browser(), callback, 400, valid | {'SignatureValue': '0' * 64})
request(browser(), callback, 400, proof(fields, amount='10.02'))
request(browser(), callback, 400, proof(fields, amount='10.010001'))
request(browser(), callback, 400, proof(fields, inv='999999'))
request(browser(), callback, 400, proof(fields, nonce='0' * 32))
request(browser(), callback, 400, valid | {'Shp_other': 'unexpected'})
request(browser(), 'payments/robokassa/success?InvId=' + fields['InvId'], 303)
request(browser(), 'payments/robokassa/fail?InvId=' + fields['InvId'], 303)
assert 'Заказ ожидает подтверждения' in request(student, order)[0]

php = os.environ.get('CRM_AUDIT_PHP', 'php')
# An in-flight writer keeps the real backup worker in its drain phase.
with open('writable/.crm-work.lock', 'a') as writer:
    fcntl.flock(writer, fcntl.LOCK_SH)
    worker = subprocess.Popen([php, 'spark', 'crm:backup'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        from urllib.error import HTTPError
        from urllib.request import urlopen

        for _ in range(60):
            try:
                with urlopen(root + 'auth/login', timeout=5):
                    pass
            except HTTPError as exc:
                with exc:
                    if exc.code == 503:
                        assert exc.headers['Retry-After']
                        break
                    raise
            sleep(0.1)
        else:
            raise AssertionError('Backup did not close the gate to new requests')
        request(browser(), callback, 503, valid)
        command = subprocess.run([php, 'spark', 'crm:finance-check'], capture_output=True, timeout=10)
        assert command.returncode == 75
        competitor = subprocess.run([php, 'spark', 'crm:backup'], capture_output=True, timeout=10)
        assert competitor.returncode != 0
    finally:
        worker.kill()
        worker.wait(timeout=10)
assert 'Заказ ожидает подтверждения' in request(student, order)[0]
subprocess.run([php, 'spark', 'crm:robokassa-settle'], check=True, capture_output=True, timeout=15)
assert 'Оплата подтверждена' in request(student, order)[0]
assert request(browser(), callback, 200, valid)[0].strip() == 'OK' + fields['InvId']
print('OK: real backup gate drains writers, blocks HTTP and CLI, releases on termination and retains signed callback')

order, fields = order_fields()
valid = proof(fields, amount='10.01')
barrier = Barrier(2)


def deliver(_):
    barrier.wait(timeout=10)
    return request(browser(), callback, 200, valid)[0].strip()


with ThreadPoolExecutor(max_workers=2) as pool:
    assert list(pool.map(deliver, range(2))) == ['OK' + fields['InvId']] * 2
assert 'Оплата подтверждена' in request(student, order)[0]
assert 'Оплата подтверждена' in request(student, 'notifications?category=payment')[0]
assert 'Тестовый заказ' in request(student, order)[0]
assert 'money-test-' in request(student, 'student/finance')[0]
print('OK: signed minor-unit amounts, verified order ownership, untrusted browser returns, concurrent callbacks and notification')

# C: the same gateway-funded package is debited, refunded and reconciled with CSV.
lesson = 'teacher/calendar/100'
post(teacher, lesson + '/confirm', request(teacher, lesson)[0])
page, _ = request(teacher, lesson)
charge_form = next(form for form in re.findall(r'<form\b[^>]*>.*?</form>', page, re.S)
                   if re.search(r'teacher/calendar/100/participants/[0-9]+/charge"', form))
charge_path = re.search(r'(teacher/calendar/100/participants/[0-9]+/charge)"', charge_form)[1]
post(teacher, charge_path, charge_form, {'previous':'pending','previous_source':'unset','value':'charge','reason':'Synthetic test order debit'})
assert 'Списание проведено' in request(teacher, lesson)[0]
assert 'Проведено' in request(student, 'student/calendar/100')[0]


def finance_action(page, operation, **fields):
    path = 'teacher/finance/action/' + operation
    form = next(form for form in re.findall(r'<form\b[^>]*>.*?</form>', page, re.S)
                if f'action="{root}{path}"' in form)
    args = {key: re.search(r'name="' + key + r'" value="([^"]+)"', form)[1]
            for key in ('request_key','back')}
    args.update(fields)
    post(teacher, path, form, args)


page, _ = request(teacher, 'teacher/finance/journal')
assert '3,34 ₽' in page
refund_form = next(form for form in re.findall(r'<form\b[^>]*>.*?</form>', page, re.S)
                   if 'teacher/finance/action/refund"' in form)
debit = re.search(r'name="id" value="([0-9]+)"', refund_form)[1]
finance_action(page, 'refund', id=debit, reason='Synthetic refund returns the same slot')
page, _ = request(teacher, 'teacher/finance/payments')
payment = re.search(r'(teacher/finance/payment/([0-9]+))"', page)
page, _ = request(teacher, payment[1])
finance_action(page, 'correct_receipt', id=payment[2], amount='10.02', reason='Synthetic one-kopeck receipt correction')
today = datetime.now(timezone.utc).date()
period = urlencode({'period':'custom','from':(today-timedelta(days=2)).isoformat(),'through':(today+timedelta(days=2)).isoformat()})
csv, _ = request(teacher, 'teacher/analytics/finance/export?' + period)
metrics = {(row[0], row[1]):row[2] for row in reader(StringIO(csv.lstrip('\ufeff')), delimiter=';') if len(row) == 5}
assert metrics['Финансы','Поступления с корректировками'] == '20,03 ₽', metrics
assert metrics['Финансы','Возвраты занятий'] == '−3,34 ₽', metrics
assert metrics['Финансы','Использовано занятий'] == '0', metrics
print('OK: test gateway package funded the original FIFO debit; refund and one-kopeck correction reconciled with CSV')

# Invalid form data must be re-rendered with canonical numeric contact indexes.
card_form, _ = request(teacher,'teacher/students/create')
invalid, _ = post(teacher,'teacher/students/create',card_form,{'full_name':'',
    'contacts[legacy][full_name]':'Audit form contact','contacts[legacy][phone][unexpected]':'ignored'},status=200)
assert 'name="contacts[0][full_name]"' in invalid and 'Audit form contact' in invalid
assert 'contacts[legacy]' not in invalid and 'unexpected' not in invalid

# B: add the invited student's preparation to a new one-seat group and schedule it.
path = 'teacher/preparations/create'
page, _ = request(teacher,path)
_, headers = post(teacher,path,page,{'student_id':'30','subject_id':'1','direction_id':'1','exam_year':'2027','format':'group'})
preparation = headers['Location'].removeprefix(root)
assert re.fullmatch(r'teacher/preparations/[0-9]+', preparation)
page, _ = request(teacher,preparation)
post(teacher,preparation+'/groups',page,{'name':'Invalid capacity fixture','max_members':'1.5'})
page, _ = request(teacher,preparation)
assert 'Проверьте название, цвет и лимит группы.' in page and 'Invalid capacity fixture' not in page
post(teacher,preparation+'/groups',page,{'name':'Audit group one seat','max_members':'1'})
page, _ = request(teacher,preparation)
match = re.search(r'Audit group one seat.*?(teacher/preparations/[0-9]+/groups/([0-9]+)/members)"', page, re.S)
member_path, group_id = match.groups()
post(teacher,member_path,page,{'preparation_id':preparation.rsplit('/',1)[1]})
page, _ = request(teacher,preparation)
assert '1 / 1' in page and 'Existing invited card' in page
start = datetime.now(ZoneInfo('Europe/Moscow')) + timedelta(days=3)
page, _ = request(teacher,'teacher/calendar/create')
_, headers = post(teacher,'teacher/calendar/create',page,{'type':'lesson','frequency':'once','title':'Synthetic nominated group lesson',
    'target':'group:'+group_id,'starts_at':start.strftime('%Y-%m-%dT%H:%M'),
    'ends_at':(start+timedelta(hours=1)).strftime('%Y-%m-%dT%H:%M'),'accept_outside_hours':'1'})
group_lesson = headers['Location'].removeprefix(root)
assert re.fullmatch(r'teacher/calendar/[0-9]+',group_lesson)
learner_lesson = group_lesson.replace('teacher/', 'student/',1)
request(visitor,learner_lesson)
request(other,learner_lesson,404)

# E: the recipient follows the lesson notification and keeps the read record.
inbox, _ = request(visitor, 'notifications?category=lesson&filter=unread')
assert learner_lesson in inbox
mark = re.search(r'(notifications/[0-9]+/read)"', inbox)[1]
post(visitor,mark,inbox)
assert learner_lesson not in request(visitor,'notifications?category=lesson&filter=unread')[0]
assert learner_lesson in request(visitor,'notifications?category=lesson')[0]
print('OK: card → group preparation → one-seat group → lesson → learner notification → scoped detail and read history')

# D: create and assign a plan, then publish and review a linked homework item.
def field(page, name):
    return re.search(r'name="' + name + r'"[^>]*value="([^"]+)"',page)[1]


def save_to(client, path, values):
    _, headers = post(client,path,request(client,path.rsplit('/',1)[0])[0],values)
    return headers['Location'].removeprefix(root)


program = save_to(teacher, 'teacher/learning/create', {
    'title':'Synthetic audit program','description':'Audit syllabus','exam_year':'2027',
    'duration_hours':'2','difficulty':'basic','curriculum':'1:1',
    'request_key':field(request(teacher,'teacher/learning')[0], 'request_key'),
})
# The form key need only be unique and originate in this session.
assert re.fullmatch(r'teacher/learning/program/[0-9]+',program), program
page, _ = request(teacher,program)
versions = lambda body: {name:field(body,name) for name in ('version_id','revision')}
node = {'position':'10','description':'Topic content','goal':'Understand the topic',
        'expected':'Complete the problem','duration_minutes':'30','active':'1'}
post(teacher,program+'/node',page,versions(page) | node | {'title':'Audit section'})
page, _ = request(teacher,program)
section = field(page,'node_key')
post(teacher,program+'/node',page,versions(page) | node | {'title':'Audit linked topic','parent_key':section})
page, _ = request(teacher,program)
topic = re.search(r'([a-f0-9]{32})">Тема «Audit linked topic»',page)[1]
post(teacher,program+'/publish',page,versions(page))
plan = save_to(teacher,program+'/assign',{'target_type':'preparation','preparation_id':preparation.rsplit('/',1)[1]})
assert re.fullmatch(r'teacher/learning/plan/[0-9]+',plan), plan
learner_plan = plan.replace('teacher/', 'student/',1)
assert 'Audit linked topic' in request(visitor,learner_plan)[0]
request(other,learner_plan,404)

def reviewed():
    content, _ = request(teacher,'teacher/analytics/student/30/export?' + period)
    rows = reader(StringIO(content.lstrip('\ufeff')), delimiter=';')
    return int(next(row[2] for row in rows if len(row) == 5 and row[:2] == ['Домашние задания','Проверено']))


before_reviews = reviewed()
due = (datetime.now(ZoneInfo('Europe/Moscow')) + timedelta(days=2)).strftime('%Y-%m-%dT%H:%M')
form, _ = request(teacher,'teacher/homework/create')
_, headers = post(teacher, 'teacher/homework/create', form, {
    'title': 'No material', 'description': 'Optional link omitted', 'due': due,
    'preparations[]': preparation.rsplit('/',1)[1], 'action': 'save'})
plain = headers['Location'].removeprefix(root)
assert re.fullmatch(r'teacher/homework/[0-9]+', plain)
assert 'Открыть материал' not in request(teacher, plain)[0]
assert 'No material' not in request(visitor, 'student/homework')[0]
form, _ = request(teacher,'teacher/homework/create')
_, headers = post(teacher,'teacher/homework/create',form,{'title':'Synthetic plan homework','description':'Review this topic',
    'material_url':'https://materials.example.test/lesson?unit=3&part=2',
    'due':due,'preparations[]':preparation.rsplit('/',1)[1], 'action':'publish'})
task = headers['Location'].removeprefix(root)
assert re.fullmatch(r'teacher/homework/[0-9]+',task), task
work_id = re.search(r'student/homework/([0-9]+)">Synthetic plan homework',request(visitor,'student/homework')[0])[1]
tp = plan + '/topic/' + topic
page, _ = request(teacher,tp)
homework_ref = re.search(r'value="(homework:[0-9]+)"[^>]*>[^<]*Synthetic plan homework',page)[1]
post(teacher,tp+'/link',page,{'resource':homework_ref,'assignment_revision':field(page,'assignment_revision')})
work = 'student/homework/' + work_id
assert work in request(visitor,learner_plan+'/topic/'+topic)[0]
assert 'materials.example.test' not in request(other,work,404)[0]
page, _ = request(visitor,work)
post(visitor,work+'/submit',page,{'version':field(page,'version'),'answer':'Synthetic audit response'})
review = task + '/work/' + work_id
page, _ = request(teacher,review)
post(teacher,review+'/accepted',page,{'version':field(page,'version'),'grade':'8','grade_scale':'points',
    'grade_max':'10','feedback':'Synthetic audit grade'})
assert 'Synthetic audit grade' in request(visitor,work)[0]
assert 'Synthetic plan homework' in request(visitor,'student/progress')[0]
assert reviewed() == before_reviews + 1
print('OK: plan → linked homework → answer → graded review → student progress and scoped analytics')

# Two authenticated teacher sessions revoke one synthetic student session.
second_teacher = login('teacher@example.test', True)
session_list = 'teacher/accounts/2/sessions'
teacher_pages = [request(client, session_list)[0] for client in (teacher, second_teacher)]
revoke = re.search(r'(teacher/accounts/2/sessions/[0-9]+/revoke)"', teacher_pages[0])[1]
barrier = Barrier(2)


def revoke_once(item):
    client, page = item
    barrier.wait(timeout=10)
    post(client, revoke, page)
    return request(client, session_list)[0]


with ThreadPoolExecutor(max_workers=2) as pool:
    outcomes = list(pool.map(revoke_once, zip((teacher, second_teacher), teacher_pages)))
assert sum('Сеанс завершён.' in outcome for outcome in outcomes) == 1
request(student,'student/calendar',302)
print('OK: concurrent revocation records exactly one success and the prior session cannot reopen the calendar')

# The synthetic login process uses the same local mail fixture as the other HTTP scenarios.
def challenge():
    client = browser()
    page, _ = request(client, 'auth/login')
    post(client, 'auth/login', page, {'email':'teacher@example.test','password':'local-calendar-test-password'})
    message = BytesParser(policy=policy.default).parsebytes((fixture / 'mail.eml').read_bytes())
    code = re.search(r'\b[1-9][0-9]{5}\b', message.get_body().get_content())[0]
    return client, code


old, old_code = challenge()
new, new_code = challenge()
page, _ = request(old, 'auth/teacher-code')
post(old, 'auth/teacher-code', page, {'code':old_code}, status=200)
request(old, 'teacher/accounts', 302)
page, _ = request(new, 'auth/teacher-code')
post(new, 'auth/teacher-code', page, {'code':new_code})
request(new, 'teacher/accounts')
request(new, 'auth/teacher-code', 302)
limited, valid_code = challenge()
for _ in range(5):
    page, _ = request(limited, 'auth/teacher-code')
    post(limited, 'auth/teacher-code', page, {'code':'000000'}, status=200)
page, _ = request(limited, 'auth/teacher-code')
_, headers = post(limited, 'auth/teacher-code', page, {'code':valid_code})
assert headers['Location'] == root + 'auth/login'
request(limited, 'teacher/accounts', 302)
print('OK: teacher sign-in challenges expire on replacement, are used once and stop after five rejected codes')
