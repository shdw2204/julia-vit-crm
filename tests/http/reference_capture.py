"""Authenticated reference captures. Record the viewport and mark the six synthetic rows."""
import json
import re
from urllib.request import HTTPCookieProcessor

from homework import login, request, root


def capture_references(browser, out):
    out.mkdir(exist_ok=True)
    cases = (
        ('teacher', 'reference-teacher@example.test'),
        ('student', 'reference-learner@example.test'),
    )
    captures = {}
    for role, email in cases:
        client = login(email, role == 'teacher')
        plan_html, _ = request(client, f'{role}/learning/plans' if role == 'teacher' else 'student/learning')
        plan = re.search(rf'{role}/learning/plan/\d+', plan_html)[0]
        context = browser.new_context(
            locale='ru-RU', timezone_id='Europe/Moscow', device_scale_factor=1, reduced_motion='reduce',
        )
        context.route('**/*', lambda route: route.continue_() if route.request.url.startswith(root) else route.abort())
        jar = next(h.cookiejar for h in client.handlers if isinstance(h, HTTPCookieProcessor))
        context.add_cookies([dict(name=c.name, value=c.value, url=root) for c in jar])
        page = context.new_page()
        screens = [
            ('calendar', f'{role}/calendar?week=2026-12-09&view=week', 1920, {
                'navigation': '.sidebar', 'header': '.topbar',
                'toolbar': '.reference-schedule-toolbar', 'grid': '.calendar-scroll',
                'weekdays': '.schedule-head', 'interval': '[data-calendar-start="2026-12-07T08:00"]',
                'lesson': '.schedule-event[aria-label$="hbhbhbhb"]',
            }),
            ('plan', plan, 1919, {
                'navigation': '.sidebar', 'header': '.topbar', 'selectors': '.reference-plan-selectors',
                'overview': '.reference-plan-overview', 'toolbar': '.lesson-sheet-tools', 'table': '.lesson-sheet-scroll',
                'table_header': '.lesson-sheet-scroll thead', 'first_row': '[data-lesson-row]',
            }),
        ]
        if role == 'teacher':
            screens.extend([
                ('students','teacher/students',1920,{'directory':'.roster','header':'.record-head','course':'.course-grid'}),
                ('groups','teacher/groups',1920,{'directory':'.roster','header':'.record-head','members':'.member-chips'}),
                ('feedback','teacher/feedback',1920,{'toolbar':'.feedback-tools','table':'.thread-list table'}),
                ('finance','teacher/finance',1920,{'toolbar':'.finance-nav','summary':'.income-values','graph':'.income svg'}),
            ])
        for name, path, width, selectors in screens:
            height = {'students':913,'groups':921,'finance':914}.get(name,917)
            if name == 'finance':
                finance = login('teacher@example.test', True)
                jar = next(h.cookiejar for h in finance.handlers if isinstance(h, HTTPCookieProcessor))
                context.clear_cookies()
                context.add_cookies([dict(name=c.name, value=c.value, url=root) for c in jar])
            page.set_viewport_size(dict(width=width, height=height))
            response = page.goto(root + path)
            assert response.ok, (role, path, response.status)
            page.evaluate('document.fonts.ready')
            page.mouse.move(0, 0)
            if name == 'plan':
                rows = page.locator('[data-lesson-row]:visible')
                assert rows.count() == 6 and rows.first.get_attribute('data-status') == 'confirmed'
                assert rows.evaluate_all("(rows) => rows.map(row => row.dataset.date.slice(0,10))") == [
                    '2026-12-09', '2026-12-14', '2026-12-16', '2026-12-21', '2026-12-23', '2026-12-28',
                ]
            if name == 'calendar' and role == 'teacher':
                assert page.locator(selectors['lesson']).count() == 1
            env = page.evaluate("""() => ({
                viewport: [innerWidth, innerHeight],
                dpr: devicePixelRatio,
                pageScale: visualViewport.scale,
                timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
                language: navigator.language,
                scroll: [scrollX, scrollY],
                calendarScroll: document.querySelector('.calendar-scroll')?.scrollTop ?? null,
                theme: document.documentElement.dataset.theme ?? 'light',
                browser: navigator.userAgent,
                font: getComputedStyle(document.body).fontFamily,
            })""")
            assert env['viewport'] == [width, height] and env['dpr'] == env['pageScale'] == 1
            stem = f'reference-{name}' if role == 'teacher' else f'reference-student-{name}'
            env['browserVersion'] = browser.version
            env['headless'] = True
            if role == 'teacher':
                env['geometry'] = {key: page.locator(selector).first.bounding_box()
                                   for key, selector in selectors.items()}
                if name == 'plan':
                    env['columnWidths'] = page.locator('.lesson-sheet-scroll thead th').evaluate_all(
                        '(cells) => cells.map(cell => cell.getBoundingClientRect().width)'
                    )
                    env['rowHeights'] = page.locator('[data-lesson-row]').evaluate_all(
                        '(rows) => rows.map(row => row.getBoundingClientRect().height)'
                    )
            captures[stem] = env
            page.screenshot(path=out / f'{stem}.png', animations='disabled')
            # Capture real form states without submitting or modifying the fixture.
            drawers = {
                'students': [('student-create',1920,910,'.roster a[data-drawer-link]'),
                             ('student-edit',1918,913,'.record-title a[href$="/edit"]')],
                'groups': [('group-edit',1920,919,'.record-title a[href$="/edit"]')],
                'finance': [('payment',1919,911,'.receipt-action .drawer-trigger')],
                'feedback': [('recommendation',1920,916,'.feedback-tools a[data-drawer-link]')],
            }
            for state, w, h, trigger in drawers.get(name, []):
                page.set_viewport_size(dict(width=w, height=h))
                if name == 'feedback':
                    page.locator('.feedback-tools').locator('xpath=ancestor::details[1]/summary').click()
                page.locator(trigger).click()
                dialog = page.locator('dialog.workspace-editor[open]')
                dialog.wait_for()
                page.evaluate('document.fonts.ready')
                page.mouse.move(0, 0)
                assert page.url == root + path
                assert page.evaluate('[innerWidth,innerHeight,devicePixelRatio,visualViewport.scale]') == [w,h,1,1]
                extra = 'reference-' + state
                captures[extra] = dict(env, viewport=[w,h], geometry={'drawer':dialog.bounding_box()})
                page.screenshot(path=out / f'{extra}.png', animations='disabled')
                page.keyboard.press('Escape')
                dialog.wait_for(state='hidden')
            page.set_viewport_size(dict(width=width,height=height))
            if name == 'students':
                assert page.locator('.course-grid').count() == 1
                page.locator('[data-facet="subject"]').select_option(index=1)
                assert page.locator('.roster li:visible').count() == 3
                assert page.locator('.roster li[aria-current]').is_visible()
            if name == 'groups':
                assert page.locator('.member-chips a').count() == 2
                page.locator('[data-find-member]').fill('Мария')
                assert page.locator('.member-chips a:visible').count() == 1
            if name == 'feedback':
                assert page.locator('[data-threads] tr[data-name]').count() == 1
                page.locator('[data-order-threads]').select_option('az')
            if name == 'finance':
                assert page.locator('.income svg circle').count() == 60
                with page.expect_navigation():
                    page.locator('button[value=week]').click()
                assert page.locator('.income svg circle').count() == 14
        context.close()
    (out / 'reference-geometry.json').write_text(json.dumps(captures, indent=2), encoding='utf-8')
    from reference_gallery import gallery
    gallery(out)
    review = browser.new_page()
    review.goto((out / 'index.html').resolve().as_uri())
    sections = review.locator('section')
    assert sections.count() == 11
    for section, size in zip(sections.all(), [[1919,917],[1920,917],[1920,913],[1920,921],[1920,914],[1920,917],
            [1920,910],[1918,913],[1920,919],[1919,911],[1920,916]]):
        buttons = section.locator('button')
        assert buttons.count() == 4
        for button in buttons.all():
            button.click()
            assert section.locator('img:visible').evaluate(
                '(im) => [im.naturalWidth, im.naturalHeight]'
            ) == size
    review.close()

