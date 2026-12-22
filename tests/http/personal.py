from homework import root, request


def personal_calendar(page, out, student):
    url=root+'teacher/calendar?week=2032-01-07&view=day'
    page.set_viewport_size(dict(width=1280,height=960))
    page.goto(url)
    page.evaluate('window.personalAlive=true')
    drawer=page.locator('dialog.workspace-editor[open]')
    form=drawer.locator('form[data-personal]')
    def field(name):
        return form.locator('[name="'+name+'"]')
    def matrix(stage,focus):
        for width in (390,768,1280,1920):
            page.set_viewport_size(dict(width=width,height=960))
            focus.scroll_into_view_if_needed()
            if stage=='create':
                drawer.locator('.drawer-content').evaluate('el=>el.scrollTop=0')
            for palette in ('coffee','green'):
                for mode in ('light','dark'):
                    assert page.evaluate("""([palette,mode])=>{
                        const d=document.documentElement;
                        d.dataset.palette=palette;
                        if(mode==='dark') d.dataset.theme=mode; else delete d.dataset.theme;
                        const form=document.querySelector('dialog[open] [data-personal]');
                        if (form) {
                            const label=getComputedStyle(form.querySelector('label')).color;
                            const probe=document.createElement('span');
                            probe.style.color='var(--text)';
                            form.append(probe);
                            const expected=getComputedStyle(probe).color;
                            probe.remove();
                            if (label!==expected) return false;
                        }
                        return d.scrollWidth<=innerWidth+1;
                    }""",[palette,mode]), (stage,width,palette,mode)
                    page.screenshot(path=out/f'personal-{stage}-{width}-{palette}-{mode}.jpg',quality=84,animations='disabled')
        page.set_viewport_size(dict(width=1280,height=960))
        page.evaluate("document.documentElement.dataset.palette='coffee';delete document.documentElement.dataset.theme")
    def save():
        drawer.get_by_role('button',name='Сохранить дело').click()
    def choose():
        drawer.locator('[data-event-kind][value=personal]').check()
        field('personal_title').wait_for()
    page.locator('[data-calendar-start="2032-01-07T10:00"]').click()
    choose()
    assert field('starts_at_date').input_value()=='2032-01-07' and field('starts_at_time').input_value()=='10:00'
    assert field('blocking').is_checked()
    name='Встреча в студии'
    field('personal_title').fill(name)
    field('ends_at_time').fill('11:17')
    field('color').fill('#296c96')
    field('alert_900').check()
    field('alert_3600').check()
    field('comment').fill('Синтетическое дело PR34')
    matrix('create',field('personal_title'))
    field('personal_repeat').select_option('weekdays',force=True)
    field('day_3').check()
    field('day_5').check()
    field('finish').select_option('count',force=True)
    field('times').fill('4')
    matrix('repeat',field('times'))
    save()
    drawer.wait_for(state='hidden')
    event=page.locator('[data-personal-event]').filter(has_text=name).first
    page.screenshot(path=out/'personal-created.jpg')
    event.wait_for()
    assert page.evaluate('window.personalAlive') and page.url==url
    assert event.get_attribute('data-event-minutes')=='77'
    matrix('calendar',event)
    event_id=event.get_attribute('href').split('/')[-1]
    request(student,'teacher/calendar/'+event_id,302)
    request(student,'student/calendar/'+event_id,404)
    assert name not in request(student,'student/calendar?week=2032-01-07')[0]
    assert name not in request(student,'notifications')[0]
    page.get_by_role('link',name='+ Занятие',exact=True).click()
    choose()
    field('personal_title').fill('Проверка пересечения')
    for key in ('starts_at','ends_at'):
        field(key+'_date').fill('2032-01-07')
    field('starts_at_time').fill('10:10')
    field('ends_at_time').fill('10:40')
    save()
    warning=drawer.locator('.drawer-server-error').filter(has_text='Пересечение')
    warning.wait_for()
    matrix('conflict',warning)
    field('blocking').uncheck()
    save()
    drawer.wait_for(state='hidden')
    transfer=page.evaluate_handle('new DataTransfer()')
    target=page.locator('[data-calendar-start="2032-01-07T12:00"]')
    event.dispatch_event('dragstart',{'dataTransfer':transfer})
    target.dispatch_event('dragover',{'dataTransfer':transfer})
    target.dispatch_event('drop',{'dataTransfer':transfer})
    assert field('starts_at_time').input_value()=='12:00'
    assert field('ends_at_time').input_value()=='13:17'
    assert field('color').input_value()=='#296c96'
    assert field('comment').input_value()=='Синтетическое дело PR34'
    assert field('alert_900').is_checked() and field('alert_3600').is_checked()
    field('ends_at_time').fill('13:25')
    matrix('edit',field('ends_at_time'))
    save()
    drawer.wait_for(state='hidden')
    assert event.get_attribute('data-event-minutes')=='85' and page.evaluate('window.personalAlive')
    page.goto(url+'&hide_personal=1')
    assert page.locator('[data-personal-event]').count()==0
    for view in ('week','month','agenda','day'):
        page.goto(url.replace('view=day','view='+view))
        event.wait_for()
    event.click()
    page.once('dialog',lambda dialog:dialog.accept())
    drawer.get_by_role('button',name='Удалить',exact=True).click()
    drawer.wait_for(state='hidden')
    assert event.count()==0
    page.get_by_role('link',name='+ Занятие',exact=True).click()
    choose()
    field('personal_title').fill('Личные выходные')
    field('all_day').check()
    assert not field('starts_at_time').is_visible()
    field('starts_at_date').fill('2032-01-08')
    field('ends_at_date').fill('2032-01-09')
    field('blocking').uncheck()
    save()
    drawer.wait_for(state='hidden')
    page.goto(url.replace('view=day','view=week'))
    assert page.locator('.schedule-head [data-personal-event]').filter(has_text='Личные выходные').count()==2
    print('OK: PR34 personal drawer, slot, recurrence, conflict, private visibility, filters, move and delete')
