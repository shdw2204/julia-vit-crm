"""Capture actual authenticated pages without exporting cookies, HTML forms or traces."""
from html import escape
import json
from pathlib import Path
import re
import shutil
import subprocess
import sys
from urllib.request import HTTPCookieProcessor
from urllib.parse import quote
from playwright.sync_api import sync_playwright
from appearance import matrix, switch_preparation, persistence
from homework import browser as anonymous, login, post, request, root

assert re.fullmatch(r'http://127\.0\.0\.1:\d+/', root)
out = Path(sys.argv[1])
out.mkdir(exist_ok=True)
subprocess.run(["php", "tests/database/report_layout.php", str(out/"pr32-long.pdf")],check=True)
teacher = login('teacher@example.test', True)
student = login('student@example.test')
learner = anonymous()
post(learner, 'auth/login', request(learner, 'auth/login')[0],
     dict(email='new-invite@example.test', password='synthetic-invitation-2027'))
plan = re.search(r'student/learning/plan/\d+', request(learner, 'student/learning')[0])[0]
teacher_plan = plan.replace('student/', 'teacher/', 1)
add_lesson = teacher_plan + '/lessons/add'
fixture_lessons = []
for _ in range(2):
    form = request(teacher, add_lesson)[0]
    entry = re.search(r'<option value="(\d+)">[^<]+Gallery plan slot', form)[1]
    revision = re.search(r'name="assignment_revision" value="(\d+)"', form)[1]
    post(teacher, add_lesson, form, {'entry_id':entry,'assignment_revision':revision,
                                     'teacher_comment':f'План · пример {len(fixture_lessons) + 1}'})
    fixture_lessons.append(entry)
work = re.search(r'student/homework/\d+', request(learner, 'student/homework?history=1')[0])[0]
material = 'https://materials.example.test/lesson?unit=3&part=2'
group = re.search(r'teacher/groups/\d+', request(teacher, 'teacher/groups?q=' + quote('Бета'))[0])[0]
shared = ['', 'settings/profile', 'settings/account', 'profile/timezone', 'settings/audit', 'settings/storage', 'notifications', 'notifications/settings']
routes = [
    ('auth', None, ['auth/login', 'auth/register', 'auth/forgot-password', 'missing-page']),
    ('teacher', teacher, shared + ['teacher/'+part for part in (
        'calendar', 'calendar/create', 'calendar/create?type=block', 'calendar/settings',
        'students', 'students/10', 'students/10/edit', 'students/create',
        'preparations', 'preparations/create', 'preparations/11', 'groups', 'groups/create', 'groups?q=NoSuchGroup',
        'learning/plans?student=10', 'learning/plans', 'finance', 'finance/payments', 'finance/packages', 'finance/journal',
        'finance/tariffs', 'finance/corrections', 'homework', 'homework/create',
        'progress', 'progress/create', 'feedback', 'feedback/create', 'analytics', 'accounts'
    )] + [group, group+'/edit', plan.replace('student/', 'teacher/', 1),
           'teacher/calendar?view=day', 'teacher/calendar?view=month']),
    ('learner', learner, ['student/learning', plan, 'student/progress', 'student/homework', work]),
    ('student', student, shared + ['student/'+part for part in (
        'calendar', 'learning', 'finance', 'finance/checkout', 'homework', 'progress', 'feedback'
    )]),
]
# Synthetic result for detail, revision and student read-only screens.
from datetime import datetime, timedelta, timezone
form = request(teacher, 'teacher/progress/create')[0]
_, created = post(teacher, 'teacher/progress/create', form, {
    'request_key': re.search(r'name="request_key" value="([a-f0-9]{32})"', form)[1],
    'version': '0', 'title': 'Самостоятельная работа', 'preparation_id': '11',
    'assessed_at': (datetime.now(timezone.utc) - timedelta(days=1)).strftime('%Y-%m-%dT%H:%M'),
    'lesson_id': '', 'scale': 'points', 'score': '20', 'max_score': '25',
    'comment': 'Уверенное решение задач', 'strengths': 'Расчёты', 'focus': 'Графики',
})
result = created['Location'].removeprefix(root)
assert re.fullmatch(r'teacher/progress/result/\d+', result), result
teacher_result_path = result
routes[3][2].append(result.replace('teacher/', 'student/', 1))
# Append only, keeping baseline screenshot numbers stable.
extra = routes[1][2]
extra.extend([result, result + '/edit'])
extra.extend('settings/' + key for key in ('branding','registration','security','display','mail','integrations','files','backups'))
extra.extend(['teacher/analytics/finance','teacher/analytics/progress','teacher/analytics/preparation/11',
              'teacher/progress/student/10','teacher/homework?status=draft','notifications?filter=hidden'])
for source, pattern in [
        ('teacher/accounts', r'teacher/accounts/\d+/sessions'),
        ('teacher/homework', r'teacher/homework/\d+'),

        ('teacher/analytics', r'teacher/analytics/student/\d+'),
        ('teacher/analytics', r'teacher/analytics/group/\d+')]:
    match = re.search(pattern, request(teacher, source)[0])
    if match:
        extra.append(match[0])
        for child in re.findall(pattern + r'/(?:edit|assign|work/\d+)', request(teacher, match[0])[0]):
            if child not in extra:
                extra.append(child)
routes[1][2].append("settings/appearance")
routes[3][2].append("settings/appearance")
sizes = [(360,800), (390,844), (768,1024), (1280,800), (1920,1080)]
index = ['<!doctype html><meta charset="utf-8"><title>Julia Vit · CRM</title>',
         '<style>body{background:#f9f8ff;color:#27232f;font:16px system-ui;margin:3%}'
         'img{width:19%;vertical-align:top;border-radius:10px}</style><h1>Julia Vit · Chromium</h1>',
         '<p>Синтетические данные · 360 / 390 / 768 / 1280 / 1920 px</p>']
issues = []
captures = []


def capture(label):
    name = f'{role}-{number:02d}-{label}-{width}.jpg'
    overflow = page.evaluate('document.documentElement.scrollWidth - innerWidth')
    if overflow > 1:
        issues.append((name, overflow, page.evaluate("""[...document.querySelectorAll('body *')]
            .filter(e=>e.getBoundingClientRect().right>innerWidth+1).slice(0,5).map(e=>e.localName+'.'+e.className)""")))
    if label in ('page','drawer'):
        clipped = page.evaluate("""[...document.querySelectorAll('input,select,textarea,button')]
            .filter(e=>e.getBoundingClientRect().width && e.closest('form') &&
                    (e.getBoundingClientRect().left < -1 || e.getBoundingClientRect().right > innerWidth+1)
                    && !e.closest('.table-card'))
            .map(e=>e.localName+'.'+e.name)""")
        if clipped:
            issues.append((name, 'fields', clipped[:5]))
    page.screenshot(path=out / name, quality=76, animations='disabled')
    captures.append(name)

def verify_drawers(page, context):
    panel = page.locator('dialog.workspace-editor[open]')
    students_page = root + 'teacher/students?q=DrawerFixture&status=active'
    page.goto(students_page)
    page.evaluate('window.drawerPageIdentity = true')
    page.locator('a[data-drawer-link]').click()
    panel.wait_for()
    assert page.url == students_page and page.locator('input[name=q]').input_value() == 'DrawerFixture'
    panel.locator('[data-add-contact]').click()
    panel.locator('input[name="contacts[1][full_name]"]').fill('Синтетический представитель')
    panel.locator('input[name="contacts[1][is_primary]"]').check()
    panel.locator('input[name=full_name]').fill('X')
    panel.get_by_role('button', name='Сохранить карточку').click()
    panel.locator('.drawer-server-error:visible').wait_for()
    assert panel.locator('input[name="contacts[1][full_name]"]').input_value() == 'Синтетический представитель'
    assert panel.locator('input[name="contacts[1][is_primary]"]').is_checked()
    panel.locator('input[name=full_name]').fill('DrawerFixture Ученик')
    panel.get_by_role('button', name='Сохранить карточку').click()
    page.locator('.student-name', has_text='DrawerFixture Ученик').wait_for()
    assert page.evaluate('window.drawerPageIdentity') and page.url == students_page
    assert page.locator('input[name=q]').input_value() == 'DrawerFixture'
    assert page.locator('select[name=status]').input_value() == 'active'
    page.locator('.student-name', has_text='DrawerFixture Ученик').click()
    card = page.url
    page.get_by_role('link', name='Редактировать', exact=True).click()
    panel.locator('input[name="contacts[0][full_name]"]').wait_for()
    assert panel.locator('input[name="contacts[0][full_name]"]').input_value() == 'Синтетический представитель'
    panel.locator('input[name=phone]').fill('123456')
    panel.get_by_role('button', name='Сохранить карточку').click()
    panel.wait_for(state='hidden')
    assert page.url == card and '123456' in page.locator('#workspace').inner_text()

    preparations = root + 'teacher/preparations'
    page.goto(preparations)
    page.locator('a[data-drawer-link]').click()
    panel.locator('[name=exam_year]').fill('2031')
    panel.locator('[data-drawer-picker] input[name=q]').fill('DrawerFixture')
    panel.get_by_role('button', name='Найти ученика').click()
    panel.locator('select[name=student_id] option', has_text='DrawerFixture Ученик').wait_for(state='attached')
    assert panel.locator('[name=exam_year]').input_value() == '2031' and page.url == preparations
    page.locator('dialog.workspace-editor[open]:not([aria-busy])').wait_for()
    panel.locator('[data-drawer-picker] input[name=q]').focus()
    page.keyboard.press('Escape')
    panel.get_by_role('button', name='Закрыть без сохранения', exact=True).click()

    groups = root + 'teacher/groups?q=DrawerFixture'
    page.goto(groups)
    page.locator('a[data-drawer-link]').click()
    panel.locator('[name=name]').fill('DrawerFixture Группа')
    for key in ('subject_id', 'direction_id'):
        picker = panel.locator(f'select[name={key}]')
        picker.select_option(picker.locator('option[value="1"]').get_attribute('value'))
    panel.get_by_role('button', name='Создать группу', exact=True).click()
    page.get_by_role('heading', name='DrawerFixture Группа', exact=True).wait_for()
    assert page.url == groups and page.locator('input[name=q]').input_value() == 'DrawerFixture'

    payments = root + 'teacher/finance/payments'
    page.goto(payments)
    page.get_by_role('button', name='Добавить оплату', exact=False).click()
    panel.locator('select[name=preparation_id]').select_option('11')
    panel.locator('input[name=quantity]').fill('1')
    panel.locator('textarea[name=comment]').fill('Тестовый платёж')
    assert not panel.locator('[name=student_id],[name=amount],[name=received_on]').count()
    panel.get_by_role('button', name='Создать черновик').click()
    page.get_by_role('cell', name='123,47 ₽', exact=True).first.wait_for()
    assert page.url == payments and '/teacher/finance/payment/' in page.locator('.workspace-feedback a').get_attribute('href')

    page.goto(root + 'teacher/calendar/settings')
    page.get_by_role('button', name='Добавить рабочие часы', exact=True).click()
    panel.locator('[name=weekday]').select_option('3')
    panel.locator('[name=from]').fill('09:00')
    panel.locator('[name=to]').fill('11:00')
    panel.locator('.drawer-footer button[type=submit]').click()
    panel.wait_for(state='hidden')
    calendar = root + 'teacher/calendar?week=2030-01-07&view=week'
    page.goto(calendar)
    slot = page.locator('[data-calendar-start="2030-01-09T08:30"]')
    slot.click()
    panel.locator('[name=starts_at]').wait_for()
    assert panel.locator('[name=starts_at]').input_value() == '2030-01-09T08:30'
    assert panel.locator('[name=ends_at]').input_value() == '2030-01-09T09:00'
    assert page.url == calendar
    page.keyboard.press('Escape')
    panel.wait_for(state='hidden')
    page.locator('.schedule-options summary').click()
    page.locator('[data-mode=agenda]').click()
    page.locator('.schedule-options summary').click()
    page.get_by_role('link', name='+ Занятие', exact=True).click()
    panel.locator('select[name=target]').wait_for()
    targets = panel.locator('select[name=target] option[value^="preparation:"]')
    participant_name = targets.first.inner_text().split(' · ')[0].strip()
    panel.locator('select[name=target]').select_option(targets.first.get_attribute('value'))
    panel.locator('input[name=title]').fill('Синтетическое занятие Drawer')
    panel.locator('input[name=starts_at]').fill('2030-01-09T03:00')
    panel.locator('input[name=ends_at]').fill('2030-01-09T03:30')
    panel.get_by_role('button', name='Сохранить', exact=True).click()
    confirm = page.locator('dialog.workspace-editor[open]').filter(has_text='Подтверждение события')
    assert page.url == calendar
    confirm.get_by_role('button', name='Сохранить вне рабочих часов').click()
    agenda_event = page.locator('.agenda-mode .schedule-event',has_text='Синтетическое занятие Drawer')
    agenda_event.get_by_text(participant_name,exact=True).wait_for()
    agenda_event.get_by_text('Синтетическое занятие Drawer',exact=True).wait_for()
    assert agenda_event.get_attribute('aria-label') == participant_name+' · Синтетическое занятие Drawer'
    assert page.url == calendar
    page.locator('.agenda-mode .schedule-event', has_text='Синтетическое занятие Drawer').click()
    panel.get_by_role('heading', name='Синтетическое занятие Drawer').wait_for()
    page.screenshot(path=out/'pr30-individual-lesson-panel.png',animations='disabled')
    assert page.url == calendar
    page.keyboard.press('Escape')
    panel.wait_for(state='hidden')
    page.goto(root + 'teacher/calendar?week=2030-01-09&view=day')
    assert page.locator('.schedule-day').count() == 1
    with page.expect_navigation() as month_response:
        page.get_by_role('link', name='Месяц', exact=True).click()
    assert month_response.value.ok and 'view=month' in page.url
    page.locator('.schedule-month section').first.wait_for()
    assert page.locator('.schedule-month section').count() >= 28
    day = page.locator('[data-month-date="2030-01-09"]')
    day.get_by_role('link', name='Добавить занятие 09.01.2030').click()
    panel.locator('[name=starts_at]').wait_for()
    assert panel.locator('[name=starts_at]').input_value().startswith('2030-01-09T')
    page.keyboard.press('Escape')
    panel.wait_for(state='hidden')
    day.locator('.schedule-event', has_text='Синтетическое занятие Drawer').click()
    panel.get_by_role('heading', name='Синтетическое занятие Drawer').wait_for()
    page.screenshot(path=out / 'month-event-drawer.jpg', quality=82, animations='disabled')
    page.keyboard.press('Escape')
    panel.wait_for(state='hidden')
    event = day.locator('.schedule-event', has_text='Синтетическое занятие Drawer')
    target = page.locator('[data-month-date="2030-01-10"] h3')
    transfer = page.evaluate_handle('new DataTransfer()')
    event.dispatch_event('dragstart', {'dataTransfer': transfer})
    target.dispatch_event('dragover', {'dataTransfer': transfer})
    target.dispatch_event('drop', {'dataTransfer': transfer})
    panel.locator('[name=starts_at]').wait_for()
    assert panel.locator('[name=starts_at]').input_value() == '2030-01-10T03:00'
    assert panel.locator('[name=ends_at]').input_value() == '2030-01-10T03:30'
    assert event.count() == 1
    panel.locator('form[action$="/move"] input[name=reason]').fill('Проверка месячного переноса')
    panel.get_by_role('button', name='Сохранить изменение', exact=True).click()
    confirm.get_by_role('button', name='Сохранить вне рабочих часов').click()
    page.locator('[data-month-date="2030-01-10"] .schedule-event', has_text='Синтетическое занятие Drawer').wait_for()
    assert event.count() == 0
    print('OK: month calendar navigation, dated creation, drawer preview and confirmed calendar move')
    page.get_by_role('link', name='Следующий период').click()
    page.get_by_role('heading', name='Февраль 2030').wait_for()
    page.get_by_role('link', name='Предыдущий период').click()
    page.get_by_role('heading', name='Январь 2030').wait_for()


    list_url = root + 'teacher/homework?status=draft'
    page.goto(list_url)
    page.evaluate('window.drawerPageIdentity = true')
    page.locator('details.filter-drawer summary').click()
    page.get_by_role('link', name='Создать задание').click()
    panel.locator('input[name=title]').fill('Drawer проверка вложения')
    panel.locator('textarea[name=description]').fill('Синтетическое задание для CI')
    panel.locator('input[name=due]').fill('2030-01-01T12:00')
    panel.locator('input[name=material_url]').fill('ftp://materials.example.test/lesson')
    upload = panel.locator('input[type=file]')
    upload.set_input_files(dict(name='fixture.txt', mimeType='text/plain', buffer=b'Synthetic lesson material.'))
    before = page.locator('meta[name=crm-csrf]').get_attribute('content')
    panel.locator('button[name=action][value=save]').click()
    error = panel.locator('.drawer-server-error:visible')
    error.wait_for()
    assert panel.locator('input[name=title]').input_value() == 'Drawer проверка вложения'
    assert upload.evaluate('(input) => input.files[0]?.name') == 'fixture.txt'
    assert page.locator('meta[name=crm-csrf]').get_attribute('content') != before
    token = panel.locator('input[name=crm_csrf]').input_value()
    assert token == page.locator('meta[name=crm-csrf]').get_attribute('content')
    panel.locator('input[name=material_url]').fill('https://materials.example.test/lesson')
    context.route(root + 'teacher/homework/create',
                  lambda route: route.abort() if route.request.method == 'POST' else route.fallback(), times=1)
    panel.locator('button[name=action][value=save]').click()
    page.get_by_text('Не удалось получить ответ сервера.', exact=False).wait_for()
    assert upload.evaluate('(input) => input.files[0]?.name') == 'fixture.txt'
    posts = []
    def count_post(req):
        if req.method == 'POST' and req.url == root + 'teacher/homework/create':
            posts.append(req.url)
    page.on('request', count_post)
    panel.locator('button[name=action][value=save]').evaluate('button => { button.form.requestSubmit(button); button.form.requestSubmit(button); }')
    task = page.get_by_role('link', name='Drawer проверка вложения', exact=True)
    task.wait_for()
    assert len(posts) == 1 and task.count() == 1 and page.evaluate('window.drawerPageIdentity')
    assert page.url == list_url and page.locator('select[name=status]').input_value() == 'draft'
    assert not page.locator('details.filter-drawer').evaluate('(details) => details.open')
    task.click()
    task_url = page.url
    page.get_by_role('link', name='Редактировать', exact=True).click()
    panel.locator('input[name="preparations[]"][value="11"]').check()
    panel.locator('button[name=action][value=publish]').click()
    page.get_by_role('link', name='Анна', exact=True).wait_for()
    assert page.url == task_url and 'fixture.txt' in page.locator('#workspace').inner_text()
    print('OK: Drawer keeps list URL, filters and calendar mode, recovers CSRF, retains files on errors, blocks duplicate submission', flush=True)



with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=shutil.which('google-chrome') or shutil.which('chromium'))
    for role, client, paths in routes:
        context = browser.new_context(locale='ru-RU', reduced_motion='reduce')
        context.route('**/*', lambda route: route.continue_() if route.request.url.startswith(root) else route.abort())
        if client:
            jar = next(h.cookiejar for h in client.handlers if isinstance(h, HTTPCookieProcessor))
            context.add_cookies([dict(name=c.name, value=c.value, url=root) for c in jar])
        if role == 'learner':
            context.route(material, lambda route: route.fulfill(content_type='text/html', body='<title>Lesson fixture</title>'))
        page = context.new_page()
        page.set_default_timeout(5000)
        page.on('pageerror', lambda error: issues.append((role, path, type(error).__name__)))
        for number, path in enumerate(paths):
            print('Chromium', role, path or 'dashboard', flush=True)
            response = page.goto(root + path)
            assert response.status == (404 if path == 'missing-page' else 200) and page.url == root + path, (role, path, response.status)
            if client:
                assert page.locator('html.enhanced').count()
                assert not page.locator('a[href*="/learning/program/"],form[action*="/learning/program/"],form[action$="/learning/create"],form[action$="/upgrade"],[data-program-desk]').count(), path
                if '/learning' in path:
                    assert not page.get_by_text(re.compile('Библиотека программ|Программы и шаблоны|Назначить эту программу|Учебные программы|Создать программу')).count(), path
            if not path:
                contrast = page.evaluate("""() => {
                    function luminance(color) {
                        const [r,g,b] = color.match(/[0-9]+/g).slice(0,3).map(n=>n/255)
                            .map(v=>v<=0.04045 ? v/12.92 : ((v+0.055)/1.055)**2.4);
                        return .2126*r+.7152*g+.0722*b;
                    }
                    return ['body','.nav-link[aria-current]','.button.primary','.panel'].map(selector=>{
                        const style=getComputedStyle(document.querySelector(selector));
                        const a=luminance(style.color), b=luminance(style.backgroundColor);
                        return (Math.max(a,b)+.05)/(Math.min(a,b)+.05);
                    });
                }""")
                assert min(contrast) >= 4.5, (role, contrast)
            start = len(captures)
            for width, height in sizes:
                page.set_viewport_size(dict(width=width, height=height))
                page.mouse.move(0, 0)
                page.evaluate('scrollTo(0,0)')
                capture('page')
                matrix(page, role, number, width, path, out)
                modular = page.locator('link[href*="/modules.css?v="]').count()
                protected = re.match(r'^(teacher|student)/(calendar|students|groups|finance|feedback|learning/plans?)(/|[?]|$)', path)
                if protected or path == 'student/learning':
                    assert not modular, path
                else:
                    assert modular or path == 'missing-page', path
                    page.evaluate("document.documentElement.dataset.theme = 'dark'")
                    capture('dark')
                    page.evaluate("delete document.documentElement.dataset.theme")
                if client and not path:
                    if width < 881:
                        page.locator('.menu-open').click()
                        assert page.locator('#navigation nav').is_visible()
                        capture('navigation')
                        page.keyboard.press('Escape')
                        page.wait_for_selector('.menu-open:focus')
                    page.keyboard.press('Control+k')
                    page.wait_for_selector('#finder input:focus')
                    page.keyboard.type('zzz')
                    assert page.locator('#finder p').is_visible()
                    page.keyboard.press('Escape')
                    page.wait_for_selector('#finder', state='hidden')
                    page.wait_for_selector('.search-open:focus')
                if path in ('teacher/calendar', 'student/calendar', plan, teacher_plan, 'teacher/students',
                            'teacher/groups', 'teacher/finance', 'student/finance', 'teacher/feedback', 'student/feedback'):
                    theme = page.get_by_role('button', name='Тёмная тема')
                    theme.click()
                    page.locator('[data-theme-toggle]:not([data-saving])').wait_for()
                    assert page.locator('html[data-theme=dark]').count() == 1
                    if path == 'teacher/calendar':
                        assert page.locator('[data-month-date]').count() in (28, 35, 42)
                        assert page.get_by_role('link', name='Месяц', exact=True).get_attribute('aria-current') == 'page'
                        assert page.locator('.month-grid').evaluate(
                            "(grid) => getComputedStyle(grid).backgroundColor === getComputedStyle(grid.parentElement).backgroundColor"
                        )
                    assert page.locator('.sidebar .nav-link[aria-current]').evaluate("""link => {
                        const lightness = color => color.match(/[0-9]+/g).slice(0, 3).map(Number)
                            .map(v => v / 255).map(v => v <= .04045 ? v / 12.92 : ((v + .055) / 1.055) ** 2.4)
                            .reduce((sum, v, i) => sum + v * [.2126, .7152, .0722][i], 0);
                        const css = getComputedStyle(link);
                        const a = lightness(css.color), b = lightness(css.backgroundColor);
                        return (Math.max(a, b) + .05) / (Math.min(a, b) + .05) >= 4.5;
                    }""")
                    capture('dark')
                    theme.click()
                    page.locator('[data-theme-toggle]:not([data-saving])').wait_for()
                    assert page.locator('html[data-theme=dark]').count() == 0
                if path == 'student/calendar':
                    page.locator('[data-mode=agenda]').click()
                    assert page.locator('.calendar-week.agenda-mode').count()
                    capture('agenda')
                    page.locator('[data-mode=week]').click()
                editor = page.locator('dialog.workspace-editor[open]')
                trigger = page.locator('[data-drawer-link]:visible, button.drawer-trigger:visible').first
                if editor.count() or trigger.count():
                    opened_here = not editor.count()
                    if opened_here:
                        trigger.focus()
                        trigger.press('Enter')
                    editor.wait_for()
                    assert page.url == root + path
                    assert page.locator('#workspace').count() == 1
                    assert editor.locator('.drawer-heading h2').inner_text().strip()
                    footer = editor.locator('.drawer-footer').bounding_box()
                    assert footer and footer['y'] + footer['height'] <= height + 1
                    capture('drawer')
                    if modular:
                        page.evaluate("document.documentElement.dataset.theme = 'dark'")
                        capture('editorDark')
                        page.evaluate("delete document.documentElement.dataset.theme")
                    if opened_here:
                        page.keyboard.press('Escape')
                        editor.wait_for(state='hidden')
                        assert trigger.evaluate('(button) => document.activeElement === button')
                if path == 'teacher/homework/create':
                    title = editor.locator('input[name=title]')
                    title.fill('Проверка редактора')
                    page.keyboard.press('Escape')
                    confirmation = editor.locator('.discard-dialog[open]')
                    confirmation.wait_for()
                    capture('confirmation')
                    confirmation.get_by_role('button', name='Продолжить редактирование').click()
                    assert title.input_value() == 'Проверка редактора'
                    required = editor.locator('textarea[name=description]')
                    assert not required.evaluate('(field) => field.checkValidity()')
                    editor.locator('button[name=action][value=save]').click()
                    assert required.evaluate('(field) => document.activeElement === field')
                    assert editor.locator('.drawer-validation').is_visible()
                    capture('validation')
                    title.fill('')
                page.evaluate('scrollTo(0,0)')
            if path == 'teacher/homework/create':
                editor = page.locator('dialog.workspace-editor[open]')
                editor.locator('input[name=title]').fill('Проверка серверной валидации')
                editor.locator('textarea[name=description]').fill('Описание для проверки формы')
                editor.locator('input[name=due]').fill('2030-01-01T12:00')
                editor.locator('input[name=material_url]').fill('ftp://materials.example.test/lesson')
                editor.locator('button[name=action][value=save]').click()
                editor.locator('.drawer-server-error:visible').wait_for()
                assert editor.locator('input[name=title]').input_value() == 'Проверка серверной валидации'
                assert editor.locator('input[name=material_url]').input_value().startswith('ftp:')
            if role == 'learner' and path == plan:
                page.locator('details[data-plan-topics] > summary').click()
                table = page.get_by_role('table', name='Темы учебного плана')
                assert table.locator('[data-topic-row]').count() > 0
                page.locator('[data-plan-search]').fill('NoSuchTopicFixture')
                assert table.locator('[data-topic-row]:visible').count() == 0
                table.locator('[data-plan-empty]').wait_for()
                page.locator('[data-plan-search]').fill('')
                assert table.locator('[data-topic-row]:visible').count() > 0
                page.locator('[data-plan-sort]').select_option('name')
                table.get_by_role('link').first.click()
                page.locator('dialog.workspace-editor[open] [data-drawer-preview]').wait_for()
                assert page.url == root + plan
                page.keyboard.press('Escape')
                page.locator('dialog.workspace-editor[open]').wait_for(state='hidden')
            if role == 'learner' and path == work:
                link = page.get_by_role('link', name=re.compile('Открыть материал'))
                assert link.get_attribute('href') == material
                with context.expect_page() as opened:
                    link.click()
                tab = opened.value
                tab.wait_for_load_state()
                assert tab.url == material and tab.title() == 'Lesson fixture'
                assert tab.evaluate('window.opener === null') and tab.evaluate('document.referrer') == ''
                assert page.url == root + work
                tab.close()
                print('OK: published homework material opened in a separate isolated Chromium tab')
            index.append(f'<h2>{role} · {escape(path or "Обзор")}</h2>')
            for label in ('page','navigation','agenda','drawer','editorDark','validation','confirmation','dark'):
                photos = [n for n in captures[start:] if '-'+label+'-' in n]
                if photos:
                    index.append('<p>'+label+'</p>'+''.join(f'<a href="{n}"><img loading="lazy" alt="{n}" src="{n}"></a>' for n in photos))
        if role == 'teacher':
            page.set_viewport_size(dict(width=1920,height=917))
            page.goto(root+'teacher/calendar')
            page.locator('.sidebar a[href$="/teacher/learning"]').click()
            page.wait_for_url(re.compile(r'/teacher/learning/plan/\d+$'))
            assert page.locator('.lesson-sheet-scroll').is_visible()
            assert not page.locator('a[href*="/learning/program/"],form[action$="/upgrade"]').count()
            page.screenshot(path=out/'plan-menu.png',animations='disabled')
            for removed in ['teacher/learning/program/1','teacher/learning/program/1/assign','teacher/fixtures','teacher/learning/create']:
                assert context.request.get(root+removed, max_redirects=0).status == 404, removed
            print('OK: menu opened lesson table, no program links or retired pages',flush=True)
            page.goto(root+'teacher/students/10')
            note = page.get_by_role('button', name='Добавить заметку', exact=True)
            note.click()
            editor = page.locator('dialog.workspace-editor[open]')
            title = editor.locator('input[name=title]')
            title.fill('Проверка отмены заметки')
            page.keyboard.press('Escape')
            editor.get_by_role('button', name='Закрыть без сохранения', exact=True).click()
            note.focus()
            note.press('Enter')
            assert title.input_value() == ''
            title.fill('Синтетическая заметка из Drawer')
            editor.locator('textarea[name=content]').fill('Проверка записи через обычную форму')
            editor.locator('.drawer-footer button.primary').click()
            page.get_by_role('heading', name='Синтетическая заметка из Drawer').wait_for()
            assert page.url == root + 'teacher/students/10'
            assert page.get_by_role('heading', name='Синтетическая заметка из Drawer').count() == 1
            page.set_viewport_size(dict(width=1920, height=917))
            page.goto(root + 'teacher/calendar')
            assert page.evaluate('() => [innerWidth, innerHeight]') == [1920, 917]
            month = page.get_by_role('link', name='Месяц', exact=True)
            assert month.get_attribute('aria-current') == 'page'
            assert page.locator('[data-month-date]').count() in (28, 35, 42)
            assert page.locator('.schedule-day').count() == 0
            page.evaluate('document.fonts.ready')
            screenshot = page.screenshot(animations='disabled')
            with page.expect_navigation() as week_response:
                page.get_by_role('link', name='Неделя', exact=True).click()
            assert week_response.value.ok and 'view=week' in page.url
            assert page.get_by_role('link', name='Неделя', exact=True).get_attribute('aria-current') == 'page'
            assert page.locator('.schedule-day').count() == 7
            assert page.locator('[data-month-date]').count() == 0
            (out.parent / 'teacher-calendar-month.png').write_bytes(screenshot)
            print('OK: Chromium 1920 × 917 opens teacher calendar in month view and switches to the seven-day grid')
            page.set_viewport_size(dict(width=1920, height=1080))
            verify_drawers(page, context)
            # PR31: verify the approved teacher grid with the real enhanced controls.
            page.goto(root + teacher_plan)
            plan_pickers = page.locator('.plan-picker-field > .object-picker-trigger')
            plan_pickers.last.wait_for()
            for plan_width, plan_height in ((1920,917), (1280,800), (768,1024), (390,844)):
                page.set_viewport_size(dict(width=plan_width, height=plan_height))
                assert plan_pickers.count() == 3
                boxes = [picker.bounding_box() for picker in plan_pickers.all()]
                assert all(box and box['height'] == 44 for box in boxes), boxes
                if plan_width >= 1200:
                    assert max(box['y'] for box in boxes) - min(box['y'] for box in boxes) <= 1, boxes
                assert page.evaluate('document.documentElement.scrollWidth <= innerWidth + 1')
                geometry = page.locator('.teacher-plan-sheet .lesson-sheet-scroll').evaluate('''scroller => {
                    const header = scroller.querySelector('thead');
                    const first = scroller.querySelector('[data-lesson-row]');
                    const controls = Array.from(header.querySelectorAll('.sheet-header-select > button'));
                    return {
                        overflow: scroller.scrollWidth - scroller.clientWidth,
                        controls: controls.length,
                        contained: controls.every(control => {
                            const button = control.getBoundingClientRect();
                            const cell = control.closest('th').getBoundingClientRect();
                            return button.height <= 26 && button.width <= 24
                                && button.left >= cell.left - 1 && button.right <= cell.right + 1
                                && button.top >= cell.top - 1 && button.bottom <= cell.bottom + 1
                                && button.bottom <= first.getBoundingClientRect().top + 1;
                        })
                    };
                }''')
                assert geometry['controls'] == 4 and geometry['contained'], (plan_width, geometry)
                if plan_width == 1920:
                    assert geometry['overflow'] <= 1, geometry
                page.screenshot(path=out / f'pr31-plan-after-{plan_width}.png', animations='disabled')
            page.set_viewport_size(dict(width=1920, height=917))
            for picker in plan_pickers.all():
                picker.click()
                popover = page.locator('.object-picker-popover')
                assert popover.get_by_role('option').count() >= 1
                popover.get_by_role('combobox').fill('Нет такого варианта PR31')
                assert popover.get_by_text('Ничего не найдено').is_visible()
                page.keyboard.press('Escape')
                assert not popover.count()
            for field, text, value, count in (
                ('[data-lesson-sort]', 'По дате', 'date', 2),
                ('[data-sheet-column="3"]', 'Индивидуальное', 'Индивидуальное', 2),
                ('[data-sheet-column="4"]', 'Без раздела', 'Без раздела', 2),
                ('[data-lesson-filter]', 'Без даты', 'pending', 0),
                ('[data-lesson-filter]', 'Все', '', 2),
            ):
                page.locator(field + ' + .object-picker-trigger').click()
                page.locator('.object-picker-popover .object-picker-caption').get_by_text(text, exact=True).click()
                assert page.locator(field).input_value() == value
                assert page.locator('[data-lesson-row]:visible').count() == count
            page.goto(root + teacher_plan)
            page.set_viewport_size(dict(width=1920, height=1080))
            print('OK: PR31 plan layout at 390 / 768 / 1280 / 1920 px, all three pickers and four header controls')
            grips = page.locator('table[data-resize-plan] .column-grip')
            assert grips.count() == 8
            def column_widths():
                return page.locator('table[data-resize-plan] thead th').evaluate_all('(cells) => cells.map(c => c.offsetWidth)')
            initial_widths = column_widths()
            for column_index in range(8):
                grips.nth(column_index).press('ArrowRight')
            assert all(a > b for a,b in zip(column_widths(),initial_widths))
            grip = grips.nth(5)
            grip.scroll_into_view_if_needed()
            point = grip.bounding_box()
            x, y = point['x'] + 4, point['y'] + point['height']/2
            old_topic = column_widths()[5]
            page.mouse.move(x, y)
            page.mouse.down()
            page.mouse.move(x + 32, y, steps=4)
            page.mouse.up()
            resized = column_widths()
            assert resized[5] >= old_topic + 30, (resized, old_topic)
            page.reload()
            assert column_widths() == resized
            page.get_by_role('button',name='Сбросить ширину столбцов').click()
            assert column_widths() == initial_widths
            print('OK: all 8 columns, pointer resize, reload and reset')
            page.evaluate('window.sheetPageIdentity = true')
            sheet = page.locator('[data-lesson-sheet]')
            sheet.locator('[data-lesson-search]').fill('NoSuchLessonFixture')
            assert sheet.locator('[data-lesson-row]:visible').count() == 0
            sheet.locator('[data-lesson-search]').fill('')
            assert sheet.locator('[data-lesson-row]:visible').count() == 2
            sheet.locator('[data-lesson-select-all]').check()
            assert sheet.locator('[data-lesson-row] input:checked').count() == 2
            assert sheet.locator('[data-edit-selected]').is_disabled()
            sheet.locator('[data-sheet-column="3"]').select_option(label='Индивидуальное')
            sheet.locator('[data-sheet-column="4"]').select_option(label='Без раздела')
            assert sheet.locator('[data-lesson-row]:visible').count() == 2
            sheet.locator('[data-lesson-filter]').select_option('scheduled')
            sheet.locator('[data-lesson-row]').first.get_by_role('checkbox').uncheck()
            sheet.locator('[data-edit-selected]').click()
            editor.locator('input[name=position]').fill('1')
            editor.locator('textarea[name=teacher_comment]').fill('Пример изменения порядка')
            editor.get_by_role('button', name='Сохранить', exact=True).click()
            sheet.locator('[data-lesson-row]').first.locator('.sheet-comment summary', has_text='Пример изменения порядка').wait_for()
            assert page.evaluate('window.sheetPageIdentity') and page.url == root + teacher_plan
            assert sheet.locator('[data-lesson-filter]').input_value() == 'scheduled'
            assert sheet.locator('[data-sheet-column="4"]').input_value() == 'Без раздела'
            sheet.locator('[data-lesson-select-all]').check()
            sheet.get_by_role('button', name='Исключить выбранные занятия', exact=True).click()
            editor.get_by_role('button', name='Исключить', exact=True).click()
            sheet.get_by_text('Занятия в план пока не добавлены.').wait_for()
            for entry in fixture_lessons:
                sheet.get_by_role('link', name='+ Занятие', exact=True).click()
                editor.locator('select[name=entry_id]').select_option(entry)
                editor.get_by_role('button', name='Сохранить', exact=True).click()
                editor.wait_for(state='hidden')
            assert sheet.locator('[data-lesson-row]:visible').count() == 2 and page.evaluate('window.sheetPageIdentity')
            print('OK: spreadsheet add, search, multiple selection, bulk exclude, editing and persisted order in Chromium')
            sheet.locator('.sheet-comment summary').first.click()
            inline = sheet.locator('.sheet-comment[open] form')
            inline.locator('textarea').fill('Комментарий изменён в ячейке')
            inline.get_by_role('button', name='Сохранить', exact=True).click()
            sheet.locator('.sheet-comment summary', has_text='Комментарий изменён в ячейке').wait_for()
            assert page.evaluate('window.sheetPageIdentity') and page.url == root + teacher_plan

            page.goto(root + 'teacher/calendar?week=2030-01-09')
            filter_target = page.locator('select[name="target[]"]')
            sample = filter_target.locator('optgroup[label="Ученики"] option').first.get_attribute('value')
            student_label = filter_target.locator('optgroup[label="Ученики"] option').first.inner_text()
            page.locator('#calendar-filters .object-picker-trigger').click()
            picker = page.locator('.object-picker-popover')
            picker.get_by_role('button', name='Ученики', exact=True).click()
            if filter_target.locator('optgroup[label="Ученики"] option').count()>80:
                assert picker.get_by_role('option').count()==80
                picker.get_by_role('button',name=re.compile('Показать ещё')).click()
                assert picker.get_by_role('option').count()>80
            picker.get_by_role('combobox').fill(student_label)
            picker.get_by_role('option', name=student_label, exact=True).click()
            assert filter_target.input_value() == sample
            picker.get_by_role('combobox').fill('')
            picker.get_by_role('button', name='Личное', exact=True).click()
            picker.get_by_role('option', name='Личные события и отпуска').click()
            assert filter_target.evaluate('s=>Array.from(s.selectedOptions,o=>o.value)') == [sample, 'personal']
            picker.get_by_role('button', name='Ученики', exact=True).click()
            page.screenshot(path=out/'pr30-calendar-picker.png',animations='disabled')
            page.keyboard.press('Escape')
            assert picker.count() == 0
            with page.expect_navigation():
                page.locator('.schedule-apply').click()
            assert filter_target.evaluate('s=>Array.from(s.selectedOptions,o=>o.value)') == [sample, 'personal']
            with page.expect_navigation():
                page.get_by_role('link', name='Следующий период').click()
            assert filter_target.evaluate('s=>Array.from(s.selectedOptions,o=>o.value)') == [sample, 'personal']
            print('OK: inline comment persisted, calendar filter survives week navigation')

            # Reference screenshots: active/archive lists and each plan selector.
            _, grade_created = post(teacher, 'teacher/students/create', request(teacher,'teacher/students/create')[0],
                                    {'full_name':'Синтетический класс PR30','school_grade':'10'})
            grade_path = grade_created['Location'].removeprefix(root)
            assert re.fullmatch(r'teacher/students/\d+',grade_path), grade_path
            page.goto(root+grade_path)
            assert page.locator('.details-grid').get_by_text('10',exact=True).count()==1
            post(teacher,grade_path+'/archive',request(teacher,grade_path)[0],{'reason':'Синтетическая проверка архива'})
            page.goto(root+'teacher/students?status=archived&q='+quote('Синтетический класс PR30'))
            assert page.get_by_text('Синтетический класс PR30',exact=True).count()>=1
            assert page.get_by_text('10 класс',exact=False).count()>=1
            page.screenshot(path=out/'pr30-archived-grade.png',animations='disabled')
            print('OK: recorded school grade survives archive and is visible in the list')
            for status in ('active','archived'):
                page.goto(root+'teacher/students?status='+status)
                assert page.locator('.directory-tabs [aria-current=page]').count()==1
                page.screenshot(path=out/('pr30-students-'+status+'.png'),animations='disabled')
            for status in ('current','archived'):
                page.goto(root+'teacher/groups?status='+status)
                assert page.locator('.directory-tabs [aria-current=page]').count()==1
                page.screenshot(path=out/('pr30-groups-'+status+'.png'),animations='disabled')
            page.goto(root+'teacher/groups?status=current')
            group_tile=page.locator('.group-tile').first
            assert group_tile.count()==1
            url=page.url
            group_tile.get_by_role('link',name='Изменить статус').click()
            page.locator('dialog.workspace-editor[open]').wait_for()
            assert page.url==url
            page.keyboard.press('Escape')
            page.locator('dialog.workspace-editor[open]').wait_for(state='hidden')
            page.goto(root+teacher_plan)
            for i, caption in enumerate(('Ученик или группа','Подготовка','Учебный план'),1):
                picker_trigger=page.locator('.plan-object-select .object-picker-trigger').nth(i-1)
                box=picker_trigger.bounding_box()
                assert box and box['width']>=150 and box['height']<=100, (caption,box)
                picker_trigger.click()
                menu=page.locator('.object-picker-popover')
                assert menu.get_by_role('combobox').count()==1
                page.screenshot(path=out/('pr30-plan-picker-'+str(i)+'.png'),animations='disabled')
                page.keyboard.press('Escape')

            # Teacher approves actual scale-specific goals; group chart remains an average.
            page.goto(root+'teacher/preparations/11')
            goals=page.locator('#progress-goals')
            form=goals.locator('details form').first
            form.locator('select[name=scale]').select_option('points')
            form.locator('[name=max_score]').fill('100')
            form.locator('[name=minimum_score]').fill('60')
            form.locator('[name=desired_score]').fill('85')
            form.get_by_role('button',name='Утвердить цели').click()
            goals.get_by_text('Утверждено:',exact=False).wait_for()
            page.screenshot(path=out/'pr30-approved-goals.png',animations='disabled')
            page.goto(root+'teacher/students/10?overview=11')
            assert page.locator('[data-goal=minimum]').count()==1
            assert page.locator('[data-goal=desired]').count()==1
            page.screenshot(path=out/'pr30-student-goal-chart.png',animations='disabled')
            page.locator('.card-finance-grid').first.scroll_into_view_if_needed()
            page.screenshot(path=out/'pr30-student-finance.png',animations='disabled')
            export=page.get_by_role('link',name='Экспорт CSV',exact=True)
            response=context.request.get(export.get_attribute('href'))
            assert response.ok and 'text/csv' in response.headers['content-type']

            page.goto(root+'teacher/groups/25')
            assert not page.locator('[data-goal]').count()
            page.screenshot(path=out/'pr30-group-average.png',animations='disabled')
            print('OK: teacher-approved independent target lines, group average without goal lines')

            # Persist a grade on the synthetic report recipient and verify it is included in the snapshot.
            page.goto(root+'teacher/students/10/edit')
            page.locator('select[name=school_grade]').select_option('9')
            page.get_by_role('button',name='Сохранить карточку').click()
            page.wait_for_url(re.compile(r'/teacher/students/10$'))
            assert page.locator('.details-grid').get_by_text('9',exact=True).count()==1
            # Report creation is performed in the existing workspace drawer, then opens the saved snapshot.
            page.goto(root+'teacher/feedback?student=10&preparation=11')
            page.evaluate('window.reportWorkspaceIdentity = true')
            page.get_by_role('link',name='＋ Добавить отчёт').click()
            drawer = page.locator('dialog.workspace-editor[open]')
            assert drawer.locator('select[name=preparation_id]').input_value() == '11'
            drawer.locator('[name=title]').fill('Синтетический отчёт PR30')
            drawer.locator('[name=strengths]').fill('Сильные стороны: проверка кириллицы и переноса текста.')
            drawer.get_by_role('button',name='1 неделя',exact=True).click()
            assert (__import__('datetime').date.fromisoformat(drawer.locator('[name=through]').input_value())-__import__('datetime').date.fromisoformat(drawer.locator('[name=from]').input_value())).days==6
            drawer.locator('[name=from]').fill('2020-01-01')
            drawer.locator('[name=through]').fill('2031-12-31')
            page.screenshot(path=out/'pr30-report-settings.png',animations='disabled')
            drawer.locator('[name=comment]').fill('Подробное наблюдение. '*115)
            drawer.locator('[name=comment]').scroll_into_view_if_needed()
            page.screenshot(path=out/'pr30-report-settings-bottom.png',animations='disabled')
            drawer.get_by_role('button',name='Создать отчёт',exact=True).click()
            page.locator('.report-preview .report-document').wait_for()
            assert page.evaluate('window.reportWorkspaceIdentity')
            assert page.locator('.report-document').get_by_text('Синтетический отчёт PR30',exact=True).count()==1
            assert 'Сильные стороны: проверка кириллицы' in page.locator('.report-document').inner_text()
            assert '9 класс' in page.locator('.report-document').inner_text()
            assert page.locator('.report-document [data-goal=desired]').count()==1
            page.screenshot(path=out/'pr30-report-preview.png',animations='disabled')
            for width in (390,768,1280,1920):
                page.set_viewport_size(dict(width=width,height=920))
                report=page.locator('.report-preview .report-document')
                assert report.locator('p').first.evaluate('el=>getComputedStyle(el).fontSize')=='16px'
                report.screenshot(path=out/f'pr32-report-{width}.png')
            pdf_link=page.locator('.report-preview').get_by_role('link',name='Скачать PDF')
            pdf_response=context.request.get(pdf_link.get_attribute('href'))
            assert pdf_response.status==200 and pdf_response.body().startswith(b'%PDF-1.7')
            (out/'pr30-report.pdf').write_bytes(pdf_response.body())
            assert pdf_response.body().count(b'/Type /Page /Parent')>=2
            page.locator('.report-document table').last.scroll_into_view_if_needed() if page.locator('.report-document table').count() else page.locator('.report-document').scroll_into_view_if_needed()
            page.screenshot(path=out/'pr30-report-preview-bottom.png',animations='disabled')
            assert context.request.get(pdf_link.get_attribute('href')).body()==pdf_response.body()
            student_ctx=browser.new_context()
            student_jar=next(h.cookiejar for h in student.handlers if isinstance(h,HTTPCookieProcessor))
            student_ctx.add_cookies([dict(name=c.name,value=c.value,url=root) for c in student_jar])
            denied=student_ctx.request.get(pdf_link.get_attribute('href'),max_redirects=0)
            assert denied.status in (302,303,403,404) and not denied.body().startswith(b'%PDF')
            student_ctx.close()

            saved_url=page.url
            page.goto(root+'teacher/preparations/11')
            goal=page.locator('#progress-goals article form').first
            goal.locator('[name=desired_score]').fill('86')
            goal.get_by_role('button',name='Утвердить',exact=True).click()
            page.goto(saved_url)
            assert 'Желаемая цель: 85' in page.locator('.report-document').inner_text()
            assert context.request.get(pdf_link.get_attribute('href')).body()==pdf_response.body()
            page.locator('.report-preview').get_by_role('link',name='Закрыть',exact=True).click()
            assert page.locator('.report-preview').count()==0
            page.screenshot(path=out/'pr30-report-list.png',animations='disabled')
            page.locator('.report-list').get_by_role('link',name='Открыть',exact=True).first.click()
            assert page.locator('.report-document h1').inner_text()=='Синтетический отчёт PR30'
            page.locator('.report-preview').get_by_role('link',name='Редактировать настройки').click()
            drawer=page.locator('dialog.workspace-editor[open]')
            assert drawer.locator('[name=title]').input_value()=='Синтетический отчёт PR30'
            drawer.locator('input[name="sections[]"][value="finance"]').uncheck()
            drawer.get_by_role('button',name='Обновить отчёт',exact=True).click()
            page.locator('dialog.workspace-editor[open]').wait_for(state='hidden')
            assert page.locator('.report-document').get_by_text('Оплаты и баланс',exact=True).count()==0
            assert 'Желаемая цель: 86' in page.locator('.report-document').inner_text()
            page.locator('.report-preview').get_by_role('button',name='Дублировать').click()
            page.wait_for_url(re.compile(r'/teacher/feedback\?.*report=\d+$'))
            assert page.locator('.report-document h1').inner_text().startswith('Копия:')
            page.once('dialog', lambda d:d.accept())
            page.locator('.report-preview').get_by_role('button',name='Удалить').click()
            page.wait_for_url(re.compile(r'/teacher/feedback\?.*preparation=11'))
            assert page.locator('.report-list').get_by_text('Синтетический отчёт PR30',exact=True).count()==1
            print('OK: synthetic learning-report drawer, snapshot preview, PDF, duplication and confirmed deletion')
            # Match the number of visible rows in the input reference using only synthetic schedules.
            for _ in range(4):
                form = request(teacher, add_lesson)[0]
                entry = re.search(r'<option value="(\d+)">[^<]+Контрольный слот', form)[1]
                revision = re.search(r'name="assignment_revision" value="(\d+)"', form)[1]
                post(teacher, add_lesson, form, {'entry_id':entry,'assignment_revision':revision})

            # Activation toggle leaves lesson rows and existing progress/history intact.
            page.goto(root+teacher_plan)
            row_count=page.locator('[data-lesson-row]').count()
            page.locator('.plan-object-select .action-menu summary').click()
            page.once('dialog',lambda d:d.accept())
            page.get_by_role('button',name=re.compile('В архив')).click()
            page.wait_for_load_state('networkidle')
            assert page.locator('[data-lesson-row]').count()==row_count
            page.locator('.plan-object-select .action-menu summary').click()
            page.once('dialog',lambda d:d.accept())
            page.get_by_role('button',name=re.compile('Восстановить')).click()
            page.wait_for_load_state('networkidle')
            assert page.locator('[data-lesson-row]').count()==row_count
            print('OK: plan archival and restoration preserve the lesson rows')
            original_url=page.url
            original_id=int(re.search(r'/teacher/learning/plan/(\d+)$',original_url)[1])
            preparation=page.locator('select[aria-label="Подготовка"]').input_value()
            def lesson_snapshot():
                return page.locator('[data-lesson-row]').evaluate_all("""rows => rows.map(row => ({
                    id: row.querySelector('input[name="lessons[]"]')?.value,
                    position: row.dataset.position, date: row.dataset.date,
                    status: row.dataset.status, text: row.innerText
                }))""")
            original_rows=lesson_snapshot()
            assert len(original_rows)==row_count and row_count>0
            assert all(row['id'] for row in original_rows)
            page.locator('.plan-object-select .action-menu summary').click()
            page.get_by_role('link',name='Дублировать структуру').click()
            copy_form=page.locator('dialog.workspace-editor[open]')
            assert copy_form.locator('select[name=target]').input_value()
            copy_form.locator('[name=title]').fill('Синтетическая копия PR30')
            copy_form.get_by_role('button',name='Создать копию').click()
            page.wait_for_url(re.compile(r'/teacher/learning/plan/(?!'+str(original_id)+r'$)\d+$'))
            copy_id=int(re.search(r'/teacher/learning/plan/(\d+)$',page.url)[1])
            assert copy_id!=original_id
            copy_button=page.get_by_role('button',name=re.compile(r'^Учебный план: Синтетическая копия PR30(?: · Архив)?$'))
            copy_button.wait_for(state='visible')
            assert copy_button.is_visible()
            assert page.locator('select[aria-label="Подготовка"]').input_value()==preparation
            assert page.locator('select[aria-label="Учебный план"] option:checked').inner_text()=='Синтетическая копия PR30 · Архив'
            page.locator('.plan-object-select .action-menu summary').click()
            assert page.get_by_role('button',name=re.compile('^Восстановить')).is_visible()
            assert page.locator('form[data-confirm-plan-activity] input[name=active]').input_value()=='1'
            assert page.locator('[data-lesson-row]').count()==0
            page.goto(original_url)
            assert lesson_snapshot()==original_rows
            print(f'OK: inactive copy {copy_id} on the same preparation has no lessons; original {original_id} retains all {row_count} lesson IDs, positions, dates, statuses and visible contents')
            measurements = {}
            references = [
                ('calendar', 'teacher/calendar?week=2030-01-09', 1920, 917, {
                    'navigation':'.sidebar', 'header':'.topbar', 'toolbar':'.reference-schedule-toolbar',
                    'grid':'.calendar-scroll', 'weekdays':'.schedule-head', 'interval':'[data-calendar-start="2030-01-07T08:00"]',
                    'lesson':'.schedule-event[aria-label$=" · Контрольный слот 0"]'
                }),
                ('plan', teacher_plan, 1919, 917, {
                    'navigation':'.sidebar', 'header':'.topbar', 'selectors':'.reference-plan-selectors',
                    'overview':'.reference-plan-overview', 'toolbar':'.lesson-sheet-tools', 'table':'.lesson-sheet-scroll',
                    'table_header':'.lesson-sheet-scroll thead', 'first_row':'[data-lesson-row]'
                }),
            ]
            for name, route, width, height, selectors in references:
                page.set_viewport_size(dict(width=width, height=height))
                page.goto(root + route)
                page.reload()
                page.locator(selectors['toolbar']).wait_for()
                page.evaluate('document.fonts.ready')
                page.mouse.move(0,0)
                measurements[name] = {key:page.locator(selector).first.bounding_box()
                                      for key, selector in selectors.items()}
                measurements[name]['viewport'] = [width,height]
                page.screenshot(path=out / f'reference-{name}.png', animations='disabled')
            (out / 'reference-geometry.json').write_text(json.dumps(measurements, indent=2))

            page.goto(root + teacher_plan)
            page.get_by_role('link', name='Сгенерировать', exact=True).click()
            generator = page.locator('dialog.workspace-editor[open]')
            generator.locator('[name=from]').fill('2031-02-03')
            generator.locator('[name=through]').fill('2031-02-03')
            generator.get_by_text('Дополнительные занятия', exact=True).click()
            generator.locator('[name=add_to_calendar]').check()
            generator.get_by_role('button', name='Предварительный просмотр', exact=True).click()
            preview = page.locator('dialog.workspace-editor[open]').filter(has_text='Проверить изменения учебного плана')
            preview.get_by_text('Новое занятие в календаре', exact=False).wait_for()
            ticket = preview.locator('[name=preview_ticket]').get_attribute('value')
            calendar_path = 'teacher/calendar?week=2031-02-03&view=week'
            assert 'Audit linked topic' not in request(teacher, calendar_path)[0]
            page.screenshot(path=out / 'reference-plan-preview.png', animations='disabled')
            preview.get_by_role('button', name='Подтвердить', exact=True).click()
            page.locator('[data-lesson-row] .sheet-topic', has_text='Audit linked topic · 30 мин').wait_for()
            assert len(re.findall(r'aria-label="[^"]+Audit linked topic"',request(teacher, calendar_path)[0])) == 1
            plan_html = request(teacher, teacher_plan)[0]
            post(teacher, teacher_plan+'/generate/apply', plan_html, {'preview_ticket':ticket})
            assert len(re.findall(r'aria-label="[^"]+Audit linked topic"',request(teacher, calendar_path)[0])) == 1

            form_url = teacher_plan + '/generate'
            edit_form = request(teacher, form_url)[0]
            key = re.search(r'name="topics\[([a-f0-9]{32})\]\[minimum\]"', edit_form)[1]
            recalc_body, _ = post(teacher, form_url+'/preview', edit_form, {
                'mode':'recalculate','from':'2031-02-03','through':'2031-02-03','reserve':'10','split':'1',
                f'topics[{key}][minimum]':'45',f'topics[{key}][desired]':'45',
            }, status=200)
            assert 'Audit linked topic · 45 мин' in ' '.join(recalc_body.split())
            new_ticket = re.search(r'name="preview_ticket" value="([^"]+)"', recalc_body)[1]
            post(teacher, form_url+'/apply', recalc_body, {'preview_ticket':new_ticket})
            assert '45 мин' in request(teacher, teacher_plan)[0]
            page.goto(root + teacher_plan)
            page.locator('[data-lesson-row] .sheet-topic',has_text='45 мин').wait_for()
            page.screenshot(path=out / 'direct-08-calendar.png',animations='disabled')
            assert len(re.findall(r'aria-label="[^"]+Audit linked topic"',request(teacher, calendar_path)[0])) == 1
            export, headers = request(teacher, teacher_plan + '/export')
            assert headers['Content-Type'].startswith('text/csv')
            assert 'Дата;Время;Тип;Раздел;Тема;Комментарий;Статус' in export
            assert 'Audit linked topic' in export
            request(learner, teacher_plan + '/export', 302)
            request(learner, form_url, 302)
            print('OK: plan generation previews before creating a calendar slot, replay is rejected and recalculation reuses the event')
            from daily import daily
            try:
                teacher_avatar = daily(page,out,teacher_result_path,teacher)
                from half_balance_browser import half_balance
                half_balance(page,out)
                switch_preparation(page,out)
                from personal import personal_calendar
                personal_calendar(page,out,student)
                page.goto(root+teacher_plan)
                slot=page.locator('[data-lesson-row]').filter(has_text='45 мин').first
                for width in (390,768,1280,1920):
                    page.set_viewport_size(dict(width=width,height=920))
                    for kind in ('date','time','status'):
                        slot.locator(f'[data-slot={kind}]').click()
                        editor=page.locator('.plan-slot-editor:visible')
                        editor.wait_for()
                        if kind=='status':
                            assert editor.get_by_text('Отменено').count()==1
                        else:
                            assert editor.locator(f'input[type={kind}]').input_value()
                        page.screenshot(path=out/f'pr32-{kind}-{width}.png')
                        page.keyboard.press('Escape')
                        page.evaluate("document.querySelector('.plan-slot-editor:popover-open')?.hidePopover()")
                slot_id=slot.locator('[name="lessons[]"]').input_value()
                slot.locator('[data-slot=status]').click()
                page.locator('.plan-slot-editor:visible').get_by_text('Отменено').click()
                cancel=page.locator('dialog.workspace-editor[open]')
                cancel.locator('[name=reason]').fill('Проверка отмены из учебного плана')
                cancel.get_by_role('button',name='Отменить событие',exact=True).click()
                page.locator(f'[data-status=cancelled] input[name="lessons[]"][value="{slot_id}"]').wait_for(state='attached')
                assert page.url==root+teacher_plan
                assert page.locator(f'input[name="lessons[]"][value="{slot_id}"]').count()==1
                print('OK: PR32 inline date, time and status editors, cancellation on original ID')
                teacher_context = context
            except Exception:
                print('Teacher scenario failed',page.url.split('?')[0],page.locator('.drawer-server-error:visible,.notice.error:visible').all_text_contents(),flush=True)
                page.screenshot(path=out/'teacher-29-error.png')
                raise



        if role == 'student':
            page.goto(root+'student/homework')
            page.get_by_role('link', name='Drawer проверка вложения', exact=True).click()
            work_url = page.url
            page.get_by_role('button', name='Ответить на задание').click()
            page.locator('dialog.workspace-editor[open] [name=answer]').fill('Синтетический ответ из Drawer.')
            page.get_by_role('button', name='Отправить работу').click()
            page.locator('dialog.workspace-editor[open]').wait_for(state='hidden')
            assert page.url == work_url and 'Синтетический ответ из Drawer.' in page.locator('#workspace').inner_text()
            page.goto(root+'settings/profile')
            image = page.locator('.brand-mark').screenshot(type='png')
            page.get_by_role('button', name='Редактировать настройки').click()
            page.locator('input[name=avatar]').set_input_files(
                dict(name='mark.png', mimeType='image/png', buffer=image))
            page.evaluate('window.drawerPageIdentity = true')
            page.locator('.workspace-editor[open] .drawer-footer button.primary').click()
            page.wait_for_selector('.profile-link img')
            assert page.evaluate('window.drawerPageIdentity') and page.url == root+'settings/profile'
            assert context.request.get(root+'settings/avatar').body() == image
            audit = 'settings/audit?category=files&source=avatar'
            assert 'files.downloaded' in request(student, audit)[0]
            assert 'files.downloaded' not in request(learner, audit)[0]
            assert 'files.downloaded' in request(teacher, audit)[0]
            assert teacher_avatar != image
            assert teacher_context.request.get(root+'settings/avatar').body() == teacher_avatar
            request(learner, 'settings/avatar', 404)
            teacher_context.close()
        if role != 'teacher':
            context.close()
    from reference_capture import capture_references
    capture_references(browser, out.parent / "controls")
    persistence(pw.chromium,out)
    browser.close()
(out / 'index.html').write_text('\n'.join(index))
assert not issues, issues[:20]
print(f'OK: {len(captures)} Chromium screenshots, keyboard navigation, dialogs and overflow')

# Curate a small review artifact alongside the complete, indexed gallery.
picks = [
    ('teacher', '', 'page', 1920, 'Обзор преподавателя'),
    ('teacher', '', 'navigation', 360, 'Главное меню на телефоне'),
    ('teacher', 'teacher/students', 'page', 1280, 'Список учеников'),
    ('teacher', 'teacher/students', 'drawer', 390, 'Новый ученик поверх списка'),
    ('teacher', 'teacher/students/10', 'page', 768, 'Карточка, представители и история'),
    ('teacher', 'teacher/students/10', 'drawer', 1280, 'Правка ученика поверх карточки'),
    ('teacher', 'teacher/groups', 'drawer', 1280, 'Создание группы'),
    ('teacher', group, 'page', 1280, 'Карточка и состав группы'),
    ('teacher', 'teacher/groups?q=NoSuchGroup', 'page', 390, 'Пустой результат поиска'),
    ('teacher', 'teacher/preparations', 'drawer', 390, 'Подготовка с поиском ученика'),
    ('teacher', 'teacher/calendar', 'page', 1920, 'Календарь на широком экране'),
    ('teacher', 'teacher/calendar?view=day', 'page', 390, 'Дневное расписание на телефоне'),
    ('teacher', 'teacher/calendar?view=month', 'page', 1280, 'Календарь на месяц'),
    ('teacher', 'teacher/calendar', 'dark', 1280, 'Календарь в тёмной теме'),
    ('teacher', 'teacher/calendar', 'drawer', 390, 'Создание занятия'),
    ('teacher', 'teacher/homework', 'drawer', 1280, 'Новое домашнее задание поверх списка'),
    ('teacher', 'teacher/homework/create', 'validation', 390, 'Ошибка валидации'),
    ('teacher', 'teacher/homework/create', 'confirmation', 768, 'Подтверждение закрытия без сохранения'),
    ('teacher', 'teacher/finance/payments', 'drawer', 390, 'Ручное поступление'),
    ('teacher', 'teacher/finance/packages', 'drawer', 1280, 'Продажа пакета'),
    ('teacher', 'teacher/analytics', 'page', 1280, 'Аналитика'),
    ('teacher', 'settings/profile', 'page', 1280, 'Настройки преподавателя'),
    ('student', 'student/calendar', 'page', 390, 'Календарь ученика на телефоне'),
    ('student', 'student/finance/checkout', 'page', 390, 'Предложения и тестовая оплата'),
    ('student', 'notifications/settings', 'drawer', 390, 'Уведомления ученика'),
    ('teacher', plan.replace('student/', 'teacher/', 1), 'page', 1280, 'Таблица учебного плана преподавателя'),
    ('learner', plan, 'dark', 1280, 'Учебный план в тёмной теме'),
    ('learner', plan, 'page', 768, 'Учебный план ученика'),
    ('learner', work, 'page', 390, 'Проверенная работа и ссылка на материал'),
]
review = out.parent / 'gallery-review'
review.mkdir(exist_ok=True)
paths_by_role = {name: paths for name, _, paths in routes}
review_index = ['<!doctype html><meta charset="utf-8"><title>Julia Vit CRM — UX-приёмка</title>',
                '<style>body{background:#f9f8ff;color:#27232f;font:16px system-ui;margin:3%}'
                'main{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr));gap:20px}'
                'figure{background:white;border:1px solid #e4e1eb;border-radius:12px;padding:12px;margin:0}'
                'img{width:100%;height:220px;object-fit:contain}figcaption{padding:10px 0}</style>'
                '<h1>Julia Vit CRM · UX-приёмка</h1><p>Синтетические данные. Нажмите на снимок для просмотра оригинала.</p><main>']
for ordinal, (who, route, state, pixels, caption) in enumerate(picks, start=1):
    number = paths_by_role[who].index(route)
    source = out / f'{who}-{number:02d}-{state}-{pixels}.jpg'
    assert source.is_file(), source.name
    name = f'{ordinal:02d}-{source.name}'
    shutil.copyfile(source, review / name)
    review_index.append(f'<figure><a href="{name}"><img loading="lazy" src="{name}" alt="{escape(caption)}"></a>'
                        f'<figcaption>{escape(caption)} · {pixels} px</figcaption></figure>')
(review / 'index.html').write_text('\n'.join(review_index) + '</main>')
print(f'OK: curated Chromium review includes {len(picks)} screenshots', flush=True)
