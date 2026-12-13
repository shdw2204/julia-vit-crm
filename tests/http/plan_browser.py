import re
import shutil
from pathlib import Path
from urllib.request import HTTPCookieProcessor
from playwright.sync_api import sync_playwright
from homework import root


def first_plan(client, output):
    assert re.fullmatch(r'http://127\.0\.0\.1:\d+/', root)
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=shutil.which('google-chrome') or shutil.which('chromium'))
        context = browser.new_context(locale='ru-RU', reduced_motion='reduce', viewport={'width':1500,'height':920})
        context.route('**/*',lambda route: route.continue_() if route.request.url.startswith(root) else route.abort())
        jar = next(h.cookiejar for h in client.handlers if isinstance(h, HTTPCookieProcessor))
        context.add_cookies([dict(name=c.name,value=c.value,url=root) for c in jar])
        page = context.new_page()
        page.set_default_timeout(7000)
        def shot(name):
            page.screenshot(path=Path(output)/('direct-'+name+'.png'),animations='disabled')
        page.goto(root+'teacher/learning')
        assert page.url.endswith('/learning/plans')
        shot('01-empty')
        page.locator('a[href$="/plans/new"]').first.click()
        drawer = page.locator('dialog.workspace-editor[open]')
        drawer.locator('[name=title]').fill('Химия · Подготовка к ЕГЭ')
        drawer.locator('[name=target]').select_option('preparation:13')
        ticket = drawer.locator('[name=request_key]').input_value()
        shot('02-create')
        drawer.locator('button[type=submit]').click()
        page.wait_for_url(re.compile(r'/teacher/learning/plan/\d+$'))
        plan = page.url.removeprefix(root)
        assert page.locator('.reference-plan-assign').bounding_box()['height'] < 60
        shot('03-created')
        for title, parent in [('Общая химия',0),('Строение атома',1),('Периодический закон',1)]:
            topics = page.locator('[data-plan-topics]')
            if not topics.evaluate('el => el.open'):
                topics.locator('summary').first.click()
            topics.locator('a[href$="/structure"]').click()
            drawer.locator('[name=title]').fill(title)
            drawer.locator('[name=parent_key]').select_option(index=parent)
            if parent == 1 and title == 'Строение атома':
                shot('07-topic')
            drawer.locator('button[type=submit]').click()
            drawer.wait_for(state='hidden')
            page.locator('[data-topic-row]',has_text=title).first.wait_for(state='attached')
        if topics.evaluate('el => el.open'):
            topics.locator('summary').first.click()
        rows = page.locator('[data-lesson-row]')
        for i, comment in enumerate(['Строение атома','Периодический закон']):
            page.locator('.sheet-add').click()
            drawer.locator('[name=node_key]').select_option(label=comment)
            drawer.locator('[name=teacher_comment]').fill(['Составить схему','Разобрать задачи'][i])
            if not i:
                shot('04-add')
            drawer.locator('button[type=submit]').click()
            rows.nth(i).wait_for()
        rows.first.get_by_role('checkbox').check()
        page.locator('[data-edit-selected]').click()
        drawer.locator('[name=teacher_comment]').fill('Электронные формулы · практика')
        shot('05-edit')
        drawer.locator('button[type=submit]').click()
        rows.first.locator('summary',has_text='практика').wait_for()
        with page.expect_navigation():
            rows.first.locator('[data-row-edit]').drag_to(rows.last)
        assert 'практика' in rows.last.inner_text()
        assert rows.evaluate_all('rs => rs.map(r=>r.dataset.position)') == ['1','2']
        shot('06-filled')
        browser.close()
        return plan,ticket
