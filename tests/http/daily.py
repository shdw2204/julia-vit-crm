"""Real teacher workflow, using the existing disposable gallery account and funded package."""
from pathlib import Path
import re
from homework import root


def daily(page, out):
    assert re.fullmatch(r'http://127\.0\.0\.1:\d+/', root)
    page.set_viewport_size(dict(width=1500,height=950))
    page.set_default_timeout(10000)
    def shot(name):
        page.screenshot(path=Path(out)/('daily-'+name+'.png'),animations='disabled')
    def assert_ok():
        error = page.locator('meta[name=crm-error]')
        assert not error.count(), error.first.get_attribute('content')
        assert page.locator('meta[name=crm-success]').count(), page.url
    create_url = root+'teacher/preparations/create?student_id=10'
    page.goto(create_url)
    js = page.locator('script[src*="teaching.js"]')
    css = page.locator('link[href*="teaching.css"]')
    def asset_urls():
        return js.get_attribute('src'), css.get_attribute('href')
    previous = asset_urls()
    assert all(re.search(r'\?v=[0-9a-f]{16}$', url) for url in previous)
    # This suite runs only inside the disposable CI app copy.
    assets = Path(__file__).resolve().parents[2] / 'public' / 'assets'
    js_path, css_path = assets / 'js' / 'teaching.js', assets / 'css' / 'teaching.css'
    originals = {path: path.read_bytes() for path in (js_path, css_path)}
    try:
        js_path.write_bytes(originals[js_path] + b'\ndocument.documentElement.dataset.assetVersionProbe = "updated";\n')
        css_path.write_bytes(originals[css_path] + b'\n:root { --asset-version-probe: updated }\n')
        # Navigate normally in the same browser context, without clearing the cache.
        page.goto(root+'teacher/calendar')
        page.goto(create_url)
        assert all(old != new for old, new in zip(previous, asset_urls()))
        assert page.locator('html').get_attribute('data-asset-version-probe') == 'updated'
        assert page.evaluate("getComputedStyle(document.documentElement).getPropertyValue('--asset-version-probe').trim()") == 'updated'
    finally:
        for path, content in originals.items():
            path.write_bytes(content)
    page.goto(root+'teacher/calendar')
    page.goto(create_url)
    assert asset_urls() == previous
    print('OK: updated CSS and JS load on normal navigation in an existing browser context', flush=True)
    panel = page.locator('dialog.workspace-editor[open]')
    panel.locator('[name=student_id]').select_option('10')
    panel.locator('[name=exam_year]').fill('2037')
    panel.locator('[name=unit_price]').fill('1500')
    panel.locator('[name=pack_count]').fill('8')
    assert panel.locator('[name=pack_price]').input_value() == '12000.00'
    panel.locator('[name=pack_price]').fill('11000')
    panel.locator('[name=minutes]').fill('75')
    shot('01-terms')
    panel.locator('[name=apply_week]').check()
    panel.locator('[name=week_from]').fill('2036-03-03')
    panel.locator('[name=week_until]').fill('2036-03-16')
    for day, start in [(1,'16:00'),(3,'17:00')]:
        panel.locator(f'[name=day{day}]').check()
        panel.locator(f'[name=time{day}]').fill(start)
    assert '17:15' in panel.locator('[data-dates]').inner_text()
    assert '18:15' in panel.locator('[data-dates]').inner_text()
    panel.locator('[name=outside]').check()
    panel.locator('[name=confirm_week]').check()
    # Server rejection must preserve the proposed schedule and entered prices.
    panel.locator('[name=unit_price]').fill('не цена')
    panel.locator('[name=confirm_week]').check()
    panel.get_by_role('button',name='Создать подготовку',exact=True).click()
    panel.get_by_text('Укажите стоимость в рублях с точностью до копейки.').first.wait_for()
    assert panel.locator('[name=unit_price]').input_value() == 'не цена'
    assert panel.locator('[name=pack_price]').input_value() == '11000'
    assert panel.locator('[name=time3]').input_value() == '17:00'
    assert panel.locator('[name=day3]').is_checked()
    panel.locator('[name=unit_price]').fill('1500')
    assert not panel.locator('[name=confirm_week]').is_checked()
    panel.locator('[name=confirm_week]').check()
    shot('02-week')
    panel.get_by_role('button',name='Создать подготовку',exact=True).click()
    page.wait_for_url(re.compile('/teacher/preparations/[0-9]+$'))
    prep = page.url.split('/')[-1]
    page.goto(root+'teacher/calendar/create')
    panel.locator('select[name=target]').select_option('preparation:'+prep)
    panel.locator('[name=starts_at]').fill('2036-03-23T12:00')
    assert panel.locator('[name=ends_at]').input_value()=='2036-03-23T13:15'
    assert panel.locator('[name=lesson_price]').input_value()=='1500.00'
    shot('03-create')
    page.on('dialog',lambda dialog: dialog.accept())
    page.goto(root+'teacher/learning/plans/new')
    panel.locator('[name=title]').fill('Химия · Подготовка к экзамену')
    panel.locator('[name=target]').select_option('preparation:'+prep)
    panel.get_by_role('button',name='Создать план',exact=True).click()
    page.wait_for_url(re.compile('/teacher/learning/plan/[0-9]+$'))
    plan = page.url
    rows = page.locator('[data-lesson-row]')
    assert rows.count()==4, rows.count()
    ids = rows.locator('input[type=checkbox]').evaluate_all('xs=>xs.map(x=>x.value)')
    shot('04-plan')
    for kind, value in [('topic-cell','Валентность'),('sheet-comment','Разобрать примеры'),('topic-cell','Химические связи')]:
        cell = rows.first.locator('.'+kind)
        cell.locator('summary').click()
        cell.locator('textarea').fill(value)
        shot('05-'+kind)
        cell.locator('[type=submit]').click()
        cell.locator('summary',has_text=value).wait_for()
        assert page.url==plan and not panel.count()
    shot('06-saved')
    page.set_viewport_size(dict(width=390, height=844))
    topic_cell = rows.first.locator('.topic-cell')
    edit_topic = topic_cell.locator('textarea')
    assert not edit_topic.is_visible()
    assert edit_topic.evaluate('e => e.getBoundingClientRect().width') == 0
    topic_cell.locator('summary').click()
    edit_topic.fill('Не сохранять эту тему')
    topic_cell.get_by_role('button', name='Отмена', exact=True).click()
    assert not edit_topic.is_visible()
    assert 'Химические связи' in topic_cell.locator('summary').inner_text()
    topic_cell.locator('summary').click()
    edit_topic.fill('Химические связи — практика')
    topic_cell.get_by_role('button', name='Сохранить', exact=True).click()
    rows.first.locator('.topic-cell summary', has_text='Химические связи — практика').wait_for()
    assert page.url == plan and not panel.count()
    page.set_viewport_size(dict(width=1500, height=950))
    page.goto(root+'teacher/calendar/'+ids[0])
    result = page.locator('form[action$="/complete"]')
    assert result.locator('[name$="[topic]"]').input_value()=='Химические связи — практика'
    assert result.locator('textarea').input_value()=='Разобрать примеры'
    result.locator('textarea').fill('Вернуться к заданиям')
    with page.expect_navigation():
        result.locator('button').click()
    assert_ok()
    page.goto(plan)
    assert 'Вернуться к заданиям' in rows.first.inner_text()
    for start in ['15:00','15:00']:
        page.locator('a[href$="/terms"]').first.click()
        panel.locator('[name=apply_week]').check()
        panel.locator('[name=time1]').fill(start)
        panel.locator('[name=unit_price]').fill('1600')
        panel.locator('[name=outside]').check()
        panel.locator('[name=confirm_week]').check()
        panel.get_by_role('button',name='Сохранить',exact=True).click()
        panel.wait_for(state='hidden')
        assert rows.locator('input[type=checkbox]').evaluate_all('xs=>xs.map(x=>x.value)')==ids
        assert '15:00' in rows.first.inner_text()
    page.goto(root+'teacher/calendar?week=2036-03-03')
    shot('07-calendar')
    print('OK: terms, custom package, weekly preview, links, auto time, inline edits and repeated schedule',flush=True)
    page.goto(root+'teacher/preparations/11/terms')
    panel.locator('[name=minutes]').fill('65')
    panel.locator('[name=apply_week]').check()
    panel.locator('[name=week_from]').fill('2038-01-04')
    panel.locator('[name=week_until]').fill('2038-01-04')
    panel.locator('[name=day1]').check()
    panel.locator('[name=time1]').fill('11:30')
    assert '12:35' in panel.locator('[data-dates]').inner_text()
    panel.locator('[name=outside]').check()
    panel.locator('[name=confirm_week]').check()
    panel.get_by_role('button',name='Сохранить',exact=True).click()
    page.wait_for_url(root+'teacher/preparations/11')
    page.goto(root+'teacher/calendar/create')
    panel.locator('[name=target]').select_option('group:25')
    panel.locator('[name=starts_at]').fill('2038-01-05T11:30')
    assert panel.locator('[name=minutes]').input_value() == '65'
    assert panel.locator('[name=ends_at]').input_value() == '2038-01-05T12:35'
    assert panel.locator('[name=lesson_price]').input_value() == ''
    shot('08-group-duration')
    page.goto(root+'teacher/calendar/100')
    result.locator('[name="people[11][attendance]"]').select_option('present')
    result.locator('[name="people[12][attendance]"]').select_option('excused')
    for select in result.locator('select[data-charge]').all():
        select.select_option('no_charge')
    result.locator('[name="people[11][price]"]').fill('не цена')
    result.locator('[name="people[11][private_note]"]').fill('Не потерять этот комментарий')
    with page.expect_navigation():
        result.locator('button').click()
    assert 'Укажите стоимость' in page.locator('meta[name=crm-error]').get_attribute('content')
    assert result.locator('[name="people[11][price]"]').input_value() == 'не цена'
    assert result.locator('[name="people[11][private_note]"]').input_value() == 'Не потерять этот комментарий'
    assert result.locator('[name="people[12][attendance]"]').input_value() == 'excused'
    result.locator('[name="people[11][price]"]').fill('3.34')
    print('OK: group lesson uses shared duration; per-participant inputs survive rejection', flush=True)
    for decision in ['charge','half','half','unpaid','no_charge']:
        for select in result.locator('select[name$="[attendance]"]').all():
            select.select_option('present')
        for select in result.locator('select[data-charge]').all():
            select.select_option(decision if select.get_attribute('name')=='people[11][decision]' else 'no_charge')
        result.locator('[name=reason]').fill('Уточнение результатов занятия')
        result.locator('textarea').first.fill('Практика по теме')
        if decision=='half':
            assert '1.67' in result.inner_text()
        shot('08-'+decision)
        with page.expect_navigation():
            result.locator('button').click()
        assert_ok()
        assert result.locator('[name="people[11][decision]"]').input_value()==decision
    page.goto(root+'teacher/finance/journal')
    assert '50% от' in page.locator('#workspace').inner_text()
    shot('09-journal')
    print('OK: full, half, replay, unpaid and waiver on same purchased slot',flush=True)
