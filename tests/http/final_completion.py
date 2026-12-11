"""Invitation, role-scoped calendar, paging and test payment regressions on a synthetic schema."""
from concurrent.futures import ThreadPoolExecutor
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
