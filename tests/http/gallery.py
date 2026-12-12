"""Capture actual authenticated pages without exporting cookies, HTML forms or traces."""
from html import escape
from pathlib import Path
import re
import shutil
import sys
from urllib.request import HTTPCookieProcessor
from playwright.sync_api import sync_playwright
from homework import login, request, root

assert re.fullmatch(r'http://127\.0\.0\.1:\d+/', root)
out = Path(sys.argv[1])
out.mkdir(exist_ok=True)
teacher = login('teacher@example.test', True)
student = login('student@example.test')
group = re.search(r'teacher/groups/\d+', request(teacher, 'teacher/groups?q=' + '%D0%91%D0%B5%D1%82%D0%B0')[0])[0]
shared = ['', 'settings/profile', 'settings/audit', 'settings/storage', 'notifications', 'notifications/settings']
routes = [
    ('auth', None, ['auth/login', 'auth/register', 'auth/forgot-password']),
    ('teacher', teacher, shared + ['teacher/'+part for part in (
        'calendar', 'calendar/create', 'calendar/settings', 'students', 'students/10', 'students/create',
        'preparations', 'preparations/11', 'groups', 'groups/create', 'groups?q=NoSuchGroup',
        'learning', 'learning/plans', 'finance', 'finance/payments', 'finance/packages', 'finance/journal',
        'homework', 'homework/create', 'progress', 'feedback', 'analytics', 'accounts'
    )] + [group, group+'/edit']),
    ('student', student, shared + ['student/'+part for part in (
        'calendar', 'learning', 'finance', 'finance/checkout', 'homework', 'progress', 'feedback'
    )]),
]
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
    page.screenshot(path=out / name, quality=76, animations='disabled')
    captures.append(name)


with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=shutil.which('google-chrome') or shutil.which('chromium'))
    for role, client, paths in routes:
        context = browser.new_context(locale='ru-RU', reduced_motion='reduce')
        context.route('**/*', lambda route: route.continue_() if route.request.url.startswith(root) else route.abort())
        if client:
            jar = next(h.cookiejar for h in client.handlers if isinstance(h, HTTPCookieProcessor))
            context.add_cookies([dict(name=c.name, value=c.value, url=root) for c in jar])
        page = context.new_page()
        page.set_default_timeout(5000)
        page.on('pageerror', lambda error: issues.append((role, path, type(error).__name__)))
        for number, path in enumerate(paths):
            print('Chromium', role, path or 'dashboard', flush=True)
            response = page.goto(root + path)
            assert response.status == 200 and page.url == root + path, (role, path, response.status)
            if client:
                assert page.locator('html.enhanced').count()
            start = len(captures)
            for width, height in sizes:
                page.set_viewport_size(dict(width=width, height=height))
                page.evaluate('scrollTo(0,0)')
                capture('page')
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
                if path.endswith('/calendar'):
                    page.locator('[data-mode=agenda]').click()
                    assert page.locator('.calendar-week.agenda-mode').count()
                    capture('agenda')
                    page.locator('[data-mode=week]').click()
                if path in ('teacher/learning', 'teacher/finance/payments'):
                    trigger = page.locator('button').filter(has_text=re.compile(r'^\+ (Создать программу|Зарегистрировать поступление)'))
                    trigger.click()
                    page.wait_for_selector('dialog.drawer[open] :focus')
                    capture('drawer')
                    page.keyboard.press('Escape')
                    page.wait_for_selector('button.primary:focus')
                page.evaluate('scrollTo(0,0)')
            index.append(f'<h2>{role} · {escape(path or "Обзор")}</h2>')
            for label in ('page','navigation','agenda','drawer'):
                photos = [n for n in captures[start:] if '-'+label+'-' in n]
                if photos:
                    index.append('<p>'+label+'</p>'+''.join(f'<a href="{n}"><img loading="lazy" alt="{n}" src="{n}"></a>' for n in photos))
        context.close()
    browser.close()
(out / 'index.html').write_text('\n'.join(index))
assert not issues, issues[:20]
print(f'OK: {len(captures)} Chromium screenshots, keyboard navigation, dialogs and overflow')
