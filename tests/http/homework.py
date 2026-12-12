import concurrent.futures
from datetime import datetime, timedelta, timezone
from email import policy
from email.parser import BytesParser
from html import unescape
from http.cookiejar import CookieJar
import os
from pathlib import Path
import re
import subprocess
from threading import Barrier
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import build_opener, HTTPCookieProcessor, HTTPRedirectHandler, Request

root = os.environ['CRM_AUDIT_HTTP_URL']
fixture = Path(os.environ['CRM_AUDIT_HTTP_DIR'])
password = 'local-calendar-test-password'


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def browser():
    return build_opener(NoRedirect(), HTTPCookieProcessor(CookieJar()))


def request(client, path, status=200, data=None, files=()):
    headers = {}
    if files:
        boundary = 'crm-local-test-multipart-boundary'
        parts = []
        for name, value in data.items():
            for field in (value if isinstance(value, list) else [value]):
                parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{field}\r\n'.encode())
        for name, mime, body in files:
            parts.extend([f'--{boundary}\r\nContent-Disposition: form-data; name="files[]"; filename="{name}"\r\n'
                          f'Content-Type: {mime}\r\n\r\n'.encode(), body, b'\r\n'])
        data = b''.join(parts) + f'--{boundary}--\r\n'.encode()
        headers['Content-Type'] = f'multipart/form-data; boundary={boundary}'
    elif data is not None:
        data = urlencode(data, doseq=True).encode()
    try:
        response = client.open(Request(root + path, data=data, headers=headers), timeout=15)
    except HTTPError as error:
        response = error
    with response:
        body = response.read().decode(errors='replace')
        if response.code != status:
            title = re.search(r'<title>(.*?)</title>', body)
            raise AssertionError((path, response.code, status, title[1] if title else body[:300]))
        return unescape(body), response.headers


def post(client, path, form, fields=None, files=(), status=303):
    token = re.search(r'name="crm_csrf" value="([^"]+)"', form)[1]
    result = {'crm_csrf': token}
    result.update(fields or {})
    return request(client, path, status, result, files)


def login(email, teacher=False):
    client = browser()
    page, _ = request(client, 'auth/login')
    post(client, 'auth/login', page, {'email': email, 'password': password})
    if teacher:
        msg = BytesParser(policy=policy.default).parsebytes((fixture / 'mail.eml').read_bytes())
        otp = re.search(r'\b[0-9]{6}\b', msg.get_body().get_content())[0]
        page, _ = request(client, 'auth/teacher-code')
        post(client, 'auth/teacher-code', page, {'code': otp})
    return client


def version(page):
    return re.search(r'name="version" value="([0-9]+)"', page)[1]


def student_path(page, title):
    match = re.search(r'href="' + re.escape(root) + r'(student/homework/[0-9]+)">' + re.escape(title) + r'</a>', page)
    assert match, title
    return match[1]


def file_path(page, name):
    return re.search(r'href="' + re.escape(root) + r'(homework/files/[0-9]+)">' + re.escape(name) + r'</a>', page)[1]


def run():
    teacher = login('teacher@example.test', True)
    student = login('student@example.test')
    other = login('other@example.test')
    foreign_teacher = login('foreign-teacher@example.test', True)
    request(browser(), 'student/homework', 302)
    request(student, 'teacher/homework', 302)

    title = 'Практическая работа CRM'
    due = (datetime.now(timezone.utc) + timedelta(hours=5, minutes=10)).strftime('%Y-%m-%dT%H:%M')
    page, _ = request(teacher, 'teacher/homework/create')
    fields = {'title': title, 'description': 'Описание задания', 'instructions': 'Выполните пункты по порядку',
              'due': due, 'preparations[]': ['11'], 'groups[]': ['25'], 'lesson_id': '100', 'action': 'save'}
    assert 'Ссылка на материал' in page
    for bad in ('javascript:alert(1)', 'data:text/html,test', 'file:///tmp/x', 'ftp://example.test/x',
                '//example.test', 'https://', 'https://user@example.test', 'https://example.test/a b',
                'https://example.test/"onclick="bad', 'https://example.test/' + 'a' * 4097):
        _, denied = post(teacher, 'teacher/homework/create', page, fields | {'material_url': bad})
        assert denied['Location'] == root + 'teacher/homework/create'
        page = request(teacher, 'teacher/homework/create')[0]
        assert 'role="alert"' in page
    initial = 'https://www.youtube.com/watch?v=Example1234&t=12s'
    fields['material_url'] = initial
    _, headers = post(teacher, 'teacher/homework/create', page, fields,
                      [('material.txt', 'text/plain', b'Synthetic teacher material.\n')])
    task = headers['Location'].removeprefix(root)
    assert re.fullmatch(r'teacher/homework/[0-9]+', task), task
    page, _ = request(teacher, task)
    material = file_path(page, 'material.txt')
    assert 'Черновик' in page and initial in page
    assert initial not in request(student, 'student/homework')[0]
    assert title not in request(student, 'student/homework')[0]
    request(student, material, 404)
    request(foreign_teacher, task, 404)
    request(foreign_teacher, material, 404)
    assert request(teacher, material)[0] == 'Synthetic teacher material.\n'
    page, _ = request(foreign_teacher, 'teacher/homework/create')
    post(foreign_teacher, 'teacher/homework/create', page, fields | {'action': 'publish'})
    assert 'недоступны' in request(foreign_teacher, 'teacher/homework/create')[0]
    page, _ = request(teacher, f'{task}/edit')
    assert f'value="{initial}"' in page
    post(teacher, f'{task}/edit', page, fields | {'version': version(page), 'action': 'publish'})
    page, _ = request(teacher, task)
    assert 'Анна' in page and 'Ольга' in page and 'Игорь' not in page
    work = student_path(request(student, 'student/homework')[0], title)
    other_work = student_path(request(other, 'student/homework')[0], title)
    assert work != other_work
    assert f'href="{initial}" target="_blank" rel="noopener noreferrer"' in request(student, work)[0]
    assert initial in request(other, other_work)[0]
    request(foreign_teacher, task + '/edit', 404)
    edit = task + '/edit'
    revision_page = request(teacher, edit)[0]
    post(teacher, edit, revision_page, fields | {'version': version(revision_page), 'material_url': 'JaVaScRiPt:alert(1)'})
    assert initial in request(student, work)[0]
    assert version(request(teacher, task)[0]) == version(revision_page)
    for link in ('http://example.test/lesson#part', '', 'https://drive.google.com/file/d/example/view?usp=sharing'):
        edit_page = request(teacher, edit)[0]
        post(teacher, edit, edit_page, fields | {'version': version(edit_page), 'material_url': link})
        visible = request(student, work)[0]
        assert initial not in visible
        if link:
            assert f'href="{link}"' in visible
            assert f'value="{link}"' in request(teacher, edit)[0]
        else:
            assert 'Открыть материал' not in visible
    history = request(teacher, task)[0]
    assert 'Было · ' + initial in history and 'Стало · ' + link in history
    assert 'Стало · Без ссылки' in history
    del fields['material_url']
    print('OK: homework URL schemes, draft isolation, edit, removal and teacher-only link history')
    tokyo_due = (datetime.fromisoformat(due) + timedelta(hours=9)).strftime('%d.%m.%Y %H:%M')
    other_page, _ = request(other, other_work)
    assert 'Asia/Tokyo' in other_page and tokyo_due in other_page
    prep_page, _ = request(teacher, 'teacher/preparations/11')
    post(teacher, 'teacher/preparations/11/members/2/end', prep_page)
    assert 'Участие завершено' in request(teacher, 'teacher/preparations/11')[0]
    assert title in request(other, other_work)[0]
    assert title in request(teacher, 'teacher/homework?group=25&student=10&status=assigned')[0]
    assert 'Назначено домашнее задание' in request(student, 'notifications?category=homework')[0]
    assert request(student, material)[0] == 'Synthetic teacher material.\n'
    assert request(student, material)[1]['X-Content-Type-Options'] == 'nosniff'
    request(other, work, 404)
    request(student, other_work, 404)
    print('OK: draft, group and individual publication, deduplicated roster, filters and document ownership')

    php = os.environ.get('CRM_AUDIT_PHP', 'php')
    for _ in range(2):
        subprocess.run([php, 'spark', 'crm:notifications'], check=True, stdout=subprocess.DEVNULL)
    assert request(student, 'notifications?category=homework')[0].count('Приближается срок домашнего задания') == 1

    page, _ = request(student, work)
    assert 'Связанное занятие' in page and 'UTC' in page
    post(student, work + '/draft', page, {'version': version(page), 'answer': 'Первый ответ'},
         [('bad.txt', 'text/plain', b'\x00\x01\x02')])
    page, _ = request(student, work)
    assert 'Допустимы корректные' in page and 'Попыток пока нет' in page
    post(student, work + '/draft', page, {'version': version(page), 'answer': 'Первый ответ'},
         [('student.txt', 'text/plain', b'Synthetic student answer.\n')])
    page, _ = request(student, work)
    attachment = file_path(page, 'student.txt')
    revision = version(page)
    assert request(student, attachment)[0] == 'Synthetic student answer.\n'
    request(other, attachment, 404)
    request(teacher, attachment, 404)
    post(other, work + '/submit', request(other, other_work)[0], {'version': revision, 'answer': 'Чужой ответ'}, status=404)
    request(student, work + '/submit', 403, {'version': revision, 'answer': 'Без CSRF'})

    second_student = login('student@example.test')
    pages = [page, request(second_student, work)[0]]
    barrier = Barrier(2)


    def race_submit(client, form):
        barrier.wait(timeout=10)
        return post(client, work + '/submit', form, {'version': revision, 'answer': 'Первая попытка'})


    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        results = [pool.submit(race_submit, client, form) for client, form in zip([student, second_student], pages)]
        for result in results:
            result.result()
    messages = [request(client, work)[0] for client in (student, second_student)]
    assert sum('Запись уже изменилась' in result for result in messages) == 1
    assert all(result.count('Попытка №1') == 1 and 'Отправлено на проверку' in result for result in messages)
    assert request(teacher, attachment)[0] == 'Synthetic student answer.\n'
    review = task + '/work/' + work.rsplit('/', 1)[1]
    request(foreign_teacher, review, 404)
    page, _ = request(teacher, review)
    post(teacher, review + '/returned', page, {'version': version(page), 'feedback': 'Исправьте второй пункт'})
    page, _ = request(student, work)
    assert 'Исправьте второй пункт' in page and 'Возвращено на доработку' in page
    post(student, work + '/submit', page, {'version': version(page), 'answer': 'Вторая попытка'})
    page, _ = request(teacher, review)
    assert 'Первая попытка' in page and 'Вторая попытка' in page
    post(teacher, review + '/accepted', page, {'version': version(page), 'feedback': 'Проверено', 'grade': '5'})
    page, _ = request(student, work)
    assert 'Оценка: 5' in page and 'Принято' in page
    assert title in request(student, 'student/homework?history=1')[0] and title not in request(student, 'student/homework')[0]
    req_notices = request(student, 'notifications?category=homework')[0]
    assert 'Домашняя работа принята' in req_notices and 'Домашняя работа возвращена на доработку' in req_notices
    assert request(teacher, 'notifications?category=homework')[0].count('Работа отправлена на проверку') == 2

    page, _ = request(teacher, task + '/edit')
    post(teacher, task + '/edit', page, fields | {'version': version(page), 'instructions': 'Уточнённые условия'})
    assert link in request(student, work)[0]
    assert 'Уточнённые условия' in request(student, work)[0] and 'Первая попытка' in request(student, work)[0]
    page, _ = request(teacher, task)
    post(teacher, task + '/cancelled', page, {'version': version(page)})
    page, _ = request(teacher, task)
    assert link not in request(student, work)[0]
    post(teacher, task + '/archived', page, {'version': version(page)})
    page, _ = request(student, work)
    assert link not in page
    assert 'В архиве' in page and 'Вторая попытка' in page
    assert request(student, attachment)[0] == 'Synthetic student answer.\n'
    print('OK: private files, CSRF, exam isolation, deadline reminder, concurrent submission, return, resubmission, grade and archive')

    page, _ = request(other, 'student/homework')
    late = student_path(page, 'Просроченная контрольная')
    assert 'Просрочено' in page
    page, _ = request(other, late)
    post(other, late + '/submit', page, {'version': version(page), 'answer': 'Ответ после срока'})
    page, _ = request(other, late)
    assert 'Сдано после срока' in page and 'Отправлено на проверку' in page
    print('OK: overdue state is derived from UTC and late submission retains its original deadline')

    settings, _ = request(teacher, 'profile/timezone')
    post(teacher, 'profile/timezone', settings, {'timezone': 'Europe/Berlin'})
    page, _ = request(teacher, 'teacher/homework/create')
    post(teacher, 'teacher/homework/create', page,
         {'title': 'DST test', 'description': 'DST', 'due': '2027-10-31T02:30', 'action': 'save'})
    assert 'Время повторяется при переводе часов' in request(teacher, 'teacher/homework/create')[0]
    print('OK: timezone conversion, ambiguous DST input and frozen membership after leaving group')


if __name__ == '__main__':
    run()
