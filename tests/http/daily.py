"""Real teacher workflow, using the existing disposable gallery account and funded package."""
from pathlib import Path
import re
from homework import root


def daily(page, out, teacher_result_path, teacher):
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
    other = page.context.new_page()
    other.goto(plan)
    stale = other.locator('[data-lesson-row]').first.locator('.sheet-comment')
    stale.locator('summary').click()
    stale.locator('textarea').fill('Черновик во второй вкладке')
    live = rows.first.locator('.sheet-comment')
    live.locator('summary').click()
    live.locator('textarea').fill('Актуальный комментарий')
    live.locator('[type=submit]').click()
    live.locator('summary',has_text='Актуальный комментарий').wait_for()
    # Session CSRF rotates on any successful POST. Refresh only that token,
    # leaving the second tab's older editor revision and text untouched.
    token = page.locator('meta[name=crm-csrf]').get_attribute('content')
    stale.locator('[name=crm_csrf]').evaluate('(e, token) => e.value = token', token)
    stale.locator('[type=submit]').click()
    stale.locator('[role=alert]').wait_for()
    assert 'Обновите страницу.' in stale.locator('[role=alert]').inner_text()
    assert stale.locator('textarea').input_value() == 'Черновик во второй вкладке'
    other.close()
    # The rejected mutation also rotated the session token in the other tab.
    page.reload()
    live.locator('summary',has_text='Актуальный комментарий').click()
    live.locator('textarea').fill('Разобрать примеры')
    live.locator('[type=submit]').click()
    live.locator('summary',has_text='Разобрать примеры').wait_for()
    print('OK: concurrent inline edits retain the rejected draft without overwriting newer text',flush=True)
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
        result.locator('button[type=submit]').click()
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
    calendar = root+'teacher/calendar?view=week&week=2036-03-03'
    page.goto(calendar)
    for replay in range(2):
        page.get_by_role('link', name='+ Занятие', exact=True).click()
        panel.locator('[name=target]').select_option('preparation:'+prep)
        panel.locator('[name=frequency]').select_option('fixed_week')
        assert not panel.locator('[name=starts_at]').is_visible()
        assert panel.locator('[name=time1]').input_value() == '15:00'
        assert panel.locator('[name=lesson_price]').input_value() == '1600.00'
        panel.locator('[name=time3]').fill('16:30')
        assert '17:45' in panel.locator('[data-dates]').inner_text()
        assert '4 зан.' in panel.locator('[data-dates]').inner_text()
        panel.locator('[name=outside]').check()
        panel.locator('[name=confirm_week]').check()
        assert panel.count() == 1
        if replay == 0:
            shot('07-individual-inline-week')
        panel.get_by_role('button',name='Сохранить',exact=True).click()
        panel.wait_for(state='hidden')
        assert page.url == calendar
    page.goto(plan)
    assert rows.locator('input[type=checkbox]').evaluate_all('xs=>xs.map(x=>x.value)') == ids
    assert '16:30' in rows.nth(1).inner_text()
    page.goto(calendar)
    shot('07-calendar')
    print('OK: individual weekly scheduling directly in the calendar Drawer and idempotent plan links',flush=True)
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
    # A conflict on the second day must roll back the preceding change on the first day.
    page.goto(root+'teacher/calendar/create?type=block')
    panel.locator('[name=type]').select_option('personal')
    panel.locator('[name=title]').fill('Личное блокирующее событие')
    panel.locator('[name=starts_at]').fill('2038-01-05T13:15')
    panel.locator('[name=ends_at]').fill('2038-01-05T14:15')
    panel.get_by_role('button',name='Сохранить',exact=True).click()
    page.wait_for_url(re.compile('/teacher/calendar/[0-9]+$'))
    group_calendar = root+'teacher/calendar?view=week&week=2038-01-04'
    page.goto(group_calendar)
    group_events = page.locator('.schedule-event.schedule-group.calendar-scheduled')
    assert group_events.count() == 1
    original_group_lesson = group_events.first.get_attribute('href')
    page.set_viewport_size(dict(width=390, height=844))
    page.get_by_role('link', name='+ Занятие', exact=True).click()
    panel.locator('[name=target]').select_option('group:25')
    panel.locator('[name=frequency]').select_option('fixed_week')
    assert panel.locator('[data-shared-week]').is_visible()
    assert panel.locator('[name=minutes]').input_value() == '65'
    assert panel.locator('[name=time1]').input_value() == '11:30'
    panel.locator('[name=week_until]').fill('2038-01-05')
    panel.locator('[name=day2]').check()
    panel.locator('[name=time1]').fill('12:00')
    panel.locator('[name=time2]').fill('13:30')
    panel.locator('[name=outside]').check()
    panel.locator('[name=confirm_week]').check()
    panel.get_by_role('button',name='Сохранить',exact=True).click()
    panel.get_by_text('Пересечение с событием',exact=False).first.wait_for()
    assert panel.locator('[name=time1]').input_value() == '12:00'
    assert panel.locator('[name=time2]').input_value() == '13:30'
    audit = page.context.new_page()
    audit.goto(group_calendar)
    unchanged = audit.locator('.schedule-event.schedule-group.calendar-scheduled')
    assert unchanged.count() == 1
    assert unchanged.first.get_attribute('href') == original_group_lesson
    assert unchanged.first.get_attribute('data-event-start') == '2038-01-04T11:30'
    audit.close()
    panel.locator('[name=time2]').fill('15:00')
    assert not panel.locator('[name=confirm_week]').is_checked()
    assert '16:05' in panel.locator('[data-dates]').inner_text()
    panel.locator('[name=confirm_week]').check()
    shot('08-group-inline-week-mobile')
    panel.get_by_role('button',name='Сохранить',exact=True).click()
    panel.wait_for(state='hidden')
    assert group_events.count() == 2
    assert group_events.first.get_attribute('href') == original_group_lesson
    assert group_events.first.get_attribute('data-event-start') == '2038-01-04T12:00'
    assert group_events.nth(1).get_attribute('data-event-start') == '2038-01-05T15:00'
    page.goto(root+'teacher/preparations/11/terms')
    panel.locator('[name=apply_week]').check()
    assert panel.locator('[name=time2]').input_value() == '15:00'
    page.set_viewport_size(dict(width=1500, height=950))
    print('OK: group weekly scheduling in the same Drawer, blocking-event rollback, retained input and shared terms view',flush=True)
    page.goto(root+'teacher/calendar/100')
    day=page.locator('[data-drawer-preview]').get_attribute('data-event-date')
    page.goto(root+'teacher/calendar?week='+day+'&view=week')
    entry=page.locator('a.schedule-event[href$="/calendar/100"]').first
    assert entry.count()==1
    entry.click()
    lesson=page.locator('dialog.workspace-editor[open] [data-drawer-preview]')
    lesson.wait_for()
    shot('pr30-group-lesson-panel')
    if lesson.locator('[data-conduct-choice]').count():
        lesson.locator('[data-conduct-choice]').select_option('1')
    assert page.get_by_role('button',name='Сохранить и закрыть',exact=True).is_visible()
    table=lesson.get_by_role('table',name='Посещаемость и списание участников')
    table.wait_for()
    table.scroll_into_view_if_needed()
    table.locator('[name="people[11][attendance]"]').select_option('present')
    table.locator('[name="people[12][attendance]"]').select_option('excused')
    table.locator('[name="people[11][decision]"]').select_option('half')
    table.locator('[name="people[12][decision]"]').select_option('no_charge')
    shot('pr30-group-attendance-panel')
    page.keyboard.press('Escape')
    confirmation=page.locator('.discard-dialog[open]')
    if confirmation.count(): page.get_by_role('button',name='Закрыть без сохранения',exact=True).click()
    page.locator('dialog.workspace-editor[open]').wait_for(state='hidden')
    page.goto(root+'teacher/calendar/100')
    choice=result.locator('[data-conduct-choice]')
    if choice.count():
        choice.select_option('0')
        assert result.locator('[name="people[11][attendance]"]').is_disabled()
        choice.select_option('1')
        assert result.locator('[name="people[11][attendance]"]').is_enabled()
    result.locator('[name="people[11][attendance]"]').select_option('present')
    result.locator('[name="people[12][attendance]"]').select_option('excused')
    for select in result.locator('select[data-charge]').all():
        select.select_option('no_charge')
    assert result.locator('[name="group_topic"]').count() == 1
    assert not result.locator('[name$="[topic]"]').count()
    result.locator('[name="group_topic"]').fill('Общая тема группы')
    options = result.locator('details[data-person-options="11"]')
    options.locator('summary').click()
    result.locator('[name="people[11][price]"]').fill('не цена')
    result.locator('[name="people[11][private_note]"]').fill('Не потерять этот комментарий')
    with page.expect_navigation():
        result.locator('button[type=submit]').click()
    assert 'Укажите стоимость' in page.locator('meta[name=crm-error]').get_attribute('content')
    assert result.locator('[name="people[11][price]"]').input_value() == 'не цена'
    assert result.locator('[name="people[11][private_note]"]').input_value() == 'Не потерять этот комментарий'
    assert result.locator('[name="people[12][attendance]"]').input_value() == 'excused'
    assert result.locator('[name="group_topic"]').input_value() == 'Общая тема группы'
    result.locator('[name="people[11][price]"]').fill('3.34')
    print('OK: group lesson uses shared duration; per-participant inputs survive rejection', flush=True)
    for decision in ['charge','half','half','unpaid','no_charge']:
        for select in result.locator('select[name$="[attendance]"]').all():
            select.select_option('present')
        for select in result.locator('select[data-charge]').all():
            select.select_option(decision if select.get_attribute('name')=='people[11][decision]' else 'no_charge')
        result.locator('[name=reason]').fill('Уточнение результатов занятия')
        if options.get_attribute('open') is None:
            options.locator('summary').click()
        options.locator('textarea').fill('Практика по теме')
        if decision=='half':
            assert '1.67' in result.inner_text()
        shot('08-'+decision)
        with page.expect_navigation():
            result.locator('button[type=submit]').click()
        assert_ok()
        assert result.locator('[name="group_topic"]').input_value() == 'Общая тема группы'
        assert result.locator('[name="people[11][decision]"]').input_value()==decision
    page.goto(root+'teacher/finance/journal')
    assert '50% от' in page.locator('#workspace').inner_text()
    shot('09-journal')
    print('OK: full, half, replay, unpaid and waiver on same purchased slot',flush=True)

    def change_zone(zone):
        page.goto(root+'profile/timezone')
        page.get_by_role('button',name='Изменить часовой пояс',exact=True).click()
        panel.locator('[name=timezone]').select_option(zone)
        panel.get_by_role('button',name='Сохранить личную настройку').click()
        panel.wait_for(state='hidden')
        assert page.locator('form[action$="/profile/timezone"] select').input_value() == zone

    change_zone('Europe/Berlin')
    page.goto(root+'teacher/calendar/create')
    panel.locator('[name=target]').select_option('preparation:'+prep)
    panel.locator('[name=frequency]').select_option('fixed_week')
    assert panel.locator('[data-week-zone]').inner_text() == 'Europe/Moscow'
    assert panel.locator('[name=time3]').input_value() == '16:30'
    # Use another real preparation to create a schedule in a zone with a clock change.
    page.goto(create_url)
    panel.locator('[name=student_id]').select_option('10')
    panel.locator('[name=exam_year]').fill('2038')
    panel.get_by_role('button',name='Создать подготовку',exact=True).click()
    page.wait_for_url(re.compile('/teacher/preparations/[0-9]+$'))
    dst_prep = page.url.split('/')[-1]
    page.goto(root+'teacher/calendar/create')
    panel.locator('[name=target]').select_option('preparation:'+dst_prep)
    panel.locator('[name=frequency]').select_option('fixed_week')
    panel.locator('[name=week_from]').fill('2038-03-28')
    panel.locator('[name=week_until]').fill('2038-03-28')
    panel.locator('[name=day7]').check()
    panel.locator('[name=time7]').fill('02:30')
    assert 'из-за перевода часов' in panel.locator('[data-dates]').inner_text()
    assert panel.locator('[name=confirm_week]').is_disabled()
    panel.locator('[name=time7]').fill('01:30')
    assert '01:30 – 04:00' in panel.locator('[data-dates]').inner_text()
    panel.locator('[name=outside]').check()
    panel.locator('[name=confirm_week]').check()
    panel.get_by_role('button',name='Сохранить',exact=True).click()
    page.wait_for_url(re.compile(r'/teacher/calendar/?\?view=week&week=2038-03-28$'))
    event = page.locator('.calendar-item[data-event-start="2038-03-28T01:30"]')
    assert event.count() == 1
    assert event.get_attribute('data-event-minutes') == '90'
    assert '04:00' in event.inner_text()
    change_zone('Europe/Moscow')
    print('OK: original schedule zone survives display-zone change; DST preview and elapsed calendar duration match',flush=True)

    page.goto(root+'settings')
    page.get_by_role('button',name='Редактировать настройки').click()
    panel.locator('[name=profile_name]').fill('Тестовый преподаватель')
    panel.locator('[name=display_name]').fill('Учитель')
    panel.locator('[name=contact_details]').fill('example@test.invalid')
    shot('29-profile')
    with page.expect_response(lambda r:r.request.method=='POST' and '/settings/profile' in r.url) as reply:
        panel.get_by_role('button',name='Сохранить',exact=True).click()
    print('Profile POST',reply.value.status,flush=True)
    panel.wait_for(state='hidden')
    page.reload()
    assert 'Тестовый преподаватель' in page.locator('.settings-summary').inner_text()
    shot('29-profile-saved')

    for selector in ['.brand-mark','.profile-link .avatar']:
        avatar = page.locator(selector).screenshot(type='png')
        page.get_by_role('button',name='Редактировать настройки').click()
        panel.locator('[name=avatar]').set_input_files(dict(name='avatar.png',mimeType='image/png',buffer=avatar))
        panel.locator('.drawer-footer button.primary').click()
        panel.wait_for(state='hidden')
        page.reload()
        assert page.context.request.get(root+'settings/avatar').body()==avatar
    page.get_by_role('button',name='Редактировать настройки').click()
    panel.locator('[name=contact_details]').fill('После проверки изображения')
    upload = panel.locator('[name=avatar]')
    upload.set_input_files(dict(name='broken.png',mimeType='image/png',buffer=b'not an image'))
    panel.locator('.drawer-footer button.primary').click()
    panel.locator('.drawer-server-error:visible').wait_for()
    assert panel.locator('[name=contact_details]').input_value()=='После проверки изображения'
    shot('29-profile-error')
    upload.set_input_files([])
    panel.locator('.drawer-footer button.primary').click()
    panel.wait_for(state='hidden')
    page.reload()
    assert page.context.request.get(root+'settings/avatar').body()==avatar
    assert 'После проверки изображения' in page.locator('.settings-summary').inner_text()
    print('OK: teacher profile and avatar persisted',flush=True)

    def group_plan(name):
        page.goto(root+'teacher/learning/plans/new')
        panel.locator('[name=title]').fill('План · '+name)
        choice = panel.locator('[name=target] option',has_text=name).first.get_attribute('value')
        panel.locator('[name=target]').select_option(choice)
        panel.get_by_role('button',name='Создать план',exact=True).click()
        page.wait_for_url(re.compile('/teacher/learning/plan/[0-9]+$'))
        assert not rows.count()
        return page.url, choice
    control,_ = group_plan('Контрольная группа PR29')
    practice,target = group_plan('Практикум PR29')
    from homework import post, request
    for level, title in enumerate(['Растворы и смеси','Массовая доля','Расчёт концентрации']):
        page.goto(practice+'/structure')
        panel.locator('[name=title]').fill(title)
        if level:
            panel.locator('[name=parent_key]').select_option(index=level)
        panel.get_by_role('button',name='Добавить',exact=True).click()
        panel.wait_for(state='hidden')
    page.goto(practice)
    selected = page.locator('[data-topic-name="Массовая доля"]')
    topic_url = selected.locator('a').first.get_attribute('href')
    page.goto(topic_url)
    page.get_by_role('button',name='Изменить прогресс',exact=True).click()
    panel.locator('[name=status]').select_option('in_progress')
    panel.locator('[name=teacher_comment]').fill('Проверить единицы измерения')
    panel.get_by_role('button',name='Сохранить прохождение').click()
    panel.wait_for(state='hidden')
    page.goto(practice)
    assert selected.get_attribute('data-topic-status')=='in_progress'
    if not page.locator('[data-plan-topics][open]').count():
        page.locator('[data-plan-topics] > summary').click()
    selected.scroll_into_view_if_needed()
    shot('29-progress-before')
    original_history = page.locator('#history li').all_text_contents()
    assert original_history and not rows.count()
    page.goto(root+'teacher/calendar/create')
    panel.locator('[name=target]').select_option(target)
    panel.locator('[name=title]').fill('Практика по растворам')
    panel.locator('[name=starts_at]').fill('2036-03-10T10:00')
    panel.get_by_role('button',name='Сохранить',exact=True).click()
    page.wait_for_url(re.compile('/teacher/calendar/[0-9]+$'))
    lesson_url = page.url
    lesson_id = lesson_url.split('/')[-1]
    page.goto(root+'teacher/calendar?view=week&week=2036-03-10')
    new_event = page.locator(f'.schedule-event[href="{lesson_url}"]').first
    assert 'Практикум PR29' in new_event.get_attribute('aria-label')
    assert 'Практика по растворам' in new_event.get_attribute('aria-label')
    shot('29-group-calendar')
    page.goto(lesson_url)
    assert 'Участник А PR29' in page.locator('#workspace').inner_text()
    assert 'Участник Б PR29' in page.locator('#workspace').inner_text()
    page.goto(practice)
    rows.locator('a[href$="/edit"]').first.click()
    panel.locator('[name=node_key]').select_option(label='Расчёт концентрации')
    panel.get_by_role('button',name='Сохранить',exact=True).click()
    panel.wait_for(state='hidden')
    def check_link(clock,status):
        page.goto(practice)
        page.reload()
        assert rows.count()==1 and rows.locator('input[type=checkbox]').input_value()==lesson_id
        assert rows.get_attribute('data-status')==status and clock in rows.inner_text()
        assert 'Расчёт концентрации' in rows.inner_text()
        assert selected.get_attribute('data-topic-status')=='in_progress'
        assert set(original_history).issubset(page.locator('#history li').all_text_contents())
        if clock == '12:00':
            assert '11.03.2036' in rows.inner_text()
        if clock != '10:00':
            assert 'Контрольный комментарий PR29' in rows.inner_text()
        shot('29-group-'+status+'-'+clock.replace(':',''))
        page.goto(control)
        assert not rows.count()
        page.goto(plan)
        assert not rows.locator(f'input[value="{lesson_id}"][type=checkbox]').count()
    check_link('10:00','scheduled')
    page.goto(lesson_url)
    with page.expect_navigation():
        result.locator('button[type=submit]').click()
    assert_ok()
    check_link('10:00','scheduled')
    cell = rows.first.locator('.sheet-comment')
    page.goto(practice)
    cell.locator('summary').click()
    cell.locator('textarea').fill('Контрольный комментарий PR29')
    cell.locator('[type=submit]').click()
    cell.locator('summary',has_text='Контрольный комментарий PR29').wait_for()
    # Change one group slot twice in the plan, then exercise the original calendar controls.
    def inline_move(kind,value):
        rows.locator(f'[data-slot={kind}]').click()
        editor=page.locator('.plan-slot-editor:visible')
        editor.locator(f'input[type={kind}]').fill(value)
        editor.get_by_role('button',name='Перенести').click()
        expected=rows.locator(f'[data-slot=date][data-local*="{value}"]')
        expected.or_(panel).or_(editor.locator('[role=alert]:visible')).first.wait_for()
        if panel.count():
            panel.get_by_role('button',name='Сохранить вне рабочих часов').click()
        expected.wait_for()
        assert page.url==practice and rows.count()==1
        assert 'Контрольный комментарий PR29' in rows.inner_text()
        assert rows.locator('[name="lessons[]"]').input_value()==lesson_id
        shot('pr32-group-'+kind)
    from datetime import datetime as SlotTime
    def interval():
        return [SlotTime.fromisoformat(page.locator(f'form[action$="/move"] [name={key}]').input_value())
                for key in ('starts_at','ends_at')]
    page.goto(lesson_url)
    start,end=interval()
    page.goto(practice)
    page.locator('[data-lesson-search]').fill('Контрольный комментарий PR29')
    page.locator('[data-lesson-sort]').evaluate("e => {e.value='date';e.dispatchEvent(new Event('change',{bubbles:true}))}")
    inline_move('time','10:15')
    assert page.locator('[data-lesson-search]').input_value()=='Контрольный комментарий PR29'
    assert page.locator('[data-lesson-sort]').input_value()=='date'
    inline_move('date','2036-03-11')
    page.goto(lesson_url)
    moved_start,moved_end=interval()
    assert moved_start==SlotTime(2036,3,11,10,15) and moved_end-moved_start==end-start
    for hour in [11,12]:
        page.goto(lesson_url)
        page.get_by_role('button',name='Перенести событие',exact=True).click()
        day = '10' if hour==11 else '11'
        panel.locator('[name=starts_at]').fill(f'2036-03-{day}T{hour}:00')
        panel.locator('[name=ends_at]').fill(f'2036-03-{day}T{hour+1}:00')
        panel.locator('[name=reason]').fill('Изменение времени практикума')
        panel.get_by_role('button',name='Сохранить изменение',exact=True).click()
        panel.wait_for(state='hidden')
        check_link(f'{hour}:00','scheduled')
    page.goto(root+'teacher/homework?status=draft')
    page.get_by_role('link',name='Создать задание').click()
    panel.locator('input[name=title]').fill('Концентрация раствора PR29')
    panel.locator('textarea[name=description]').fill('Определить концентрацию раствора')
    panel.locator('input[name=due]').fill('2037-01-01T12:00')
    group_id = target.split(':')[1]
    panel.locator(f'input[name="groups[]"][value="{group_id}"]').check()
    topic = panel.locator('[name=plan_topic] option',has_text='Расчёт концентрации').first
    panel.locator('[name=plan_topic]').select_option(topic.get_attribute('value'))
    assert panel.locator('[name=lesson_id] option[data-owner]:enabled').count()==1
    panel.locator('[name=lesson_id]').select_option(lesson_id)
    shot('29-homework-topic')
    panel.locator('button[name=action][value=save]').click()
    page.get_by_role('link',name='Концентрация раствора PR29').click()
    assert 'Растворы и смеси' in page.locator('#workspace').inner_text()
    shot('29-homework-draft')
    with page.expect_navigation():
        page.locator('button[value=publish_saved]').click()
    assert_ok()
    page.reload()
    assert not page.locator('button[value=publish_saved]').count()
    assert 'Растворы и смеси' in page.locator('#workspace').inner_text()
    shot('29-homework-published')
    print('OK: group topic persisted and saved draft published directly',flush=True)
    page.goto(root+teacher_result_path+'/edit')
    panel.locator('[name=score]').fill('21')
    panel.locator('[name=reason]').fill('Перепроверка задания PR29')
    panel.get_by_role('button',name='Сохранить',exact=True).click()
    panel.wait_for(state='hidden')
    page.goto(lesson_url)
    page.get_by_role('button',name='Отменить событие',exact=True).click()
    panel.locator('[name=reason]').fill('Завершение проверки')
    panel.get_by_role('button',name='Отменить событие',exact=True).click()
    panel.wait_for(state='hidden')
    check_link('12:00','cancelled')
    page.goto(practice)
    if not page.locator('[data-plan-topics][open]').count():
        page.locator('[data-plan-topics] > summary').click()
    selected.scroll_into_view_if_needed()
    shot('29-progress-after')
    print('OK: one group plan row, repeated moves, reload and cancellation',flush=True)

    page.goto(root+'settings/audit')
    page.locator('details.filter-drawer summary').click()
    page.locator('select[name=category]').select_option('progress')
    page.locator('select[name=action]').select_option('assessment_changed')
    with page.expect_navigation():
        page.locator('details.filter-drawer').get_by_role('button',name='Найти',exact=True).click()
    event = page.locator('details.activity').first
    event.locator('summary').first.click()
    assert 'Оценка' in event.inner_text() and 'Подготовка' in event.inner_text()
    assert all(v in event.inner_text() for v in ['20','21','Перепроверка задания PR29','Анна'])
    shot('29-grade')
    page.goto(root+'settings/audit?action=historical_unknown_fixture')
    event = page.locator('details.activity')
    assert event.count()==1
    event.locator('summary').first.click()
    assert 'Неизвестное историческое действие' in event.inner_text()
    assert 'Связанный объект не указан' in event.inner_text()
    assert '15/12/2026' in event.inner_text() and '2:30 PM' in event.inner_text()
    event.locator('details summary').click()
    assert 'settings.historical_unknown_fixture' in event.inner_text()
    assert 'объект — · инициатор —' in event.inner_text()
    shot('29-historical-unknown')
    page.goto(root+'settings/audit?category=groups&action=group_updated&object_id=999999')
    event = page.locator('details.activity')
    assert event.count()==1
    event.locator('summary').first.click()
    assert 'Группа изменена' in event.inner_text()
    assert 'Название связанного объекта не сохранено или недоступно.' in event.inner_text()
    shot('29-historical-missing-object')

    page.goto(root+'settings/storage')
    page.get_by_role('link',name='История файла').first.click()
    assert 'settings/audit?' in page.url
    shot('29-file-events')
    from homework import login
    from urllib.request import HTTPCookieProcessor
    again = login('teacher@example.test',True)
    jar = next(h.cookiejar for h in again.handlers if isinstance(h,HTTPCookieProcessor))
    second = page.context.browser.new_context()
    second.add_cookies([dict(name=c.name,value=c.value,url=root) for c in jar])
    fresh = second.new_page()
    fresh.goto(root+'settings/profile')
    assert 'Тестовый преподаватель' in fresh.locator('.settings-summary').inner_text()
    assert fresh.locator('.profile-link img').count()==1
    # Competing sessions submit the very same slot through the production controller.
    from concurrent.futures import ThreadPoolExecutor
    from threading import Barrier
    create_path = 'teacher/calendar/create'
    gate = Barrier(2)
    def compete(client):
        html = request(client,create_path)[0]
        gate.wait(timeout=10)
        _,headers = post(client,create_path,html,dict(type='lesson',target=target,title='Параллельная запись',
            frequency='once',starts_at='2036-03-12T12:00',ends_at='2036-03-12T13:00',minutes='60',accept_outside_hours='1'))
        return headers['Location']
    with ThreadPoolExecutor(2) as pool:
        locations = list(pool.map(compete,[teacher,again]))
    assert locations.count(root+create_path)==1,locations
    page.goto(practice)
    assert rows.count()==2 and rows.locator('.status-scheduled').count()==1
    page.goto(control)
    assert not rows.count()
    print('OK: concurrent group requests created one additional row only, history and progress preserved',flush=True)
    page.goto(root+'settings/account')
    assert 'Текущий сеанс' in page.locator('#workspace').inner_text()
    shot('29-sessions')
    with page.expect_navigation():
        page.get_by_role('button',name='Завершить сеанс',exact=True).first.click()
    fresh.reload()
    assert '/auth/login' in fresh.url
    second.close()
    page.locator('.settings-nav a[href$="/profile/timezone"]').click()
    page.locator('.settings-nav a[aria-current=page][href$="/profile/timezone"]').wait_for()
    assert page.locator('nav.settings-nav').count()==1
    page.get_by_role('button',name='Изменить часовой пояс',exact=True).click()
    panel.locator('[data-zone-search]').fill('Волгоград')
    assert panel.locator('option:not([hidden])').first.get_attribute('value')=='Europe/Volgograd'
    shot('29-zone-search')
    print('OK: teacher audit, file history, current session, timezone navigation and search',flush=True)
    return avatar

