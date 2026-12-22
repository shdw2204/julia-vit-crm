"""Financial balance regression via the real teacher forms on the disposable Chromium fixture."""
import re
from pathlib import Path
from homework import root


def half_balance(page, out):
    panel = page.locator('dialog.workspace-editor[open]')
    page.set_viewport_size(dict(width=1500,height=950))
    def shot(name):
        page.screenshot(path=Path(out)/('half-balance-'+name+'.png'),animations='disabled')
    def submit(name):
        panel.get_by_role('button',name=name,exact=True).click()
        panel.wait_for(state='hidden')
        assert not page.locator('meta[name=crm-error]').count(), page.url
    page.goto(root+'teacher/preparations/create?student_id=10')
    panel.locator('[name=student_id]').select_option('10')
    panel.locator('[name=exam_year]').fill('2042')
    panel.locator('[name=unit_price]').fill('1500')
    panel.locator('[name=pack_count]').fill('10')
    panel.locator('[name=pack_price]').fill('15000')
    panel.get_by_role('button',name='Создать подготовку',exact=True).click()
    page.wait_for_url(re.compile('/teacher/preparations/[0-9]+$'))
    prep = page.url.rsplit('/',1)[1]

    page.goto(root+'teacher/finance/payments')
    page.get_by_role('button',name='Добавить оплату',exact=True).click()
    panel.locator('[name=preparation_id]').select_option(prep)
    panel.locator('[name=quantity]').fill('10')
    panel.locator('[name=comment]').fill('Проверка денежного остатка 50%')
    shot('01-payment')
    submit('Создать черновик')
    pay = page.locator('.workspace-feedback a[href*="/teacher/finance/payment/"]').get_attribute('href')
    page.goto(pay)
    assert '15 000,00 ₽' in page.locator('#workspace').inner_text()
    page.get_by_role('button',name='Подтвердить поступление',exact=True).click()
    submit('Подтвердить поступление')
    page.goto(pay)
    page.get_by_role('button',name='Распределить оплату',exact=True).click()
    panel.locator('[name=preparation_id]').select_option(prep)
    panel.locator('[name=amount]').fill('15000')
    panel.locator('[name=reason]').fill('Подготовка для проверки 50%')
    submit('Распределить')
    page.goto(root+'teacher/finance/packages')
    page.get_by_role('button',name='Создать пакет',exact=True).click()
    panel.locator('[name=preparation_id]').select_option(prep)
    for field,value in {'name':'Проверка остатка 50%','amount':'15000','lesson_count':'10','validity_days':'365','reason':'Тестовый пакет'}.items():
        panel.locator('[name='+field+']').fill(value)
    submit('Купить за распределённые средства')
    package = page.locator('tr[id^=finance-package-]',has_text='Проверка остатка 50%')
    package.wait_for()
    def balance(count, amount, phase):
        page.goto(root+'teacher/finance/packages')
        assert f'{count} зан. · {amount} ₽' in package.inner_text(),package.inner_text()
        shot(phase)
        page.reload()
        assert f'{count} зан. · {amount} ₽' in package.inner_text()
    balance(10,'15 000,00','02-funded')
    first = None
    for i, (decision,count,amount) in enumerate([
        ('half',9,'14 250,00'),('charge',8,'12 750,00'),('half',7,'12 000,00'),('no_charge',7,'12 000,00')
    ],1):
        page.goto(root+'teacher/calendar/create')
        panel.locator('[name=target]').select_option('preparation:'+prep)
        panel.locator('[name=title]').fill(f'Проверка списания {i}')
        panel.locator('[name=starts_at]').fill(f'2042-03-0{i}T10:00')
        panel.locator('[name=ends_at]').fill(f'2042-03-0{i}T11:30')
        panel.get_by_role('button',name='Сохранить',exact=True).click()
        outside = panel.get_by_role('button',name='Сохранить вне рабочих часов',exact=True)
        try:
            outside.wait_for(timeout=1500)
            outside.click()
        except Exception:
            pass
        page.wait_for_url(re.compile('/teacher/calendar/[0-9]+$'))
        url = page.url
        page.get_by_role('button',name='Отменить событие',exact=True).click()
        panel.locator('[name=reason]').fill('Синтетическое занятие для проверки списания')
        submit('Отменить событие')
        page.goto(url)
        # Cancelled events still use the real, independent financial decision form.
        page.get_by_role('button',name='Изменить участие',exact=True).click()
        panel.locator('[name=value]').select_option(decision)
        panel.locator('[name=reason]').fill('Проверка независимых финансовых остатков')
        submit('Сохранить')
        page.goto(url)
        assert f'{count} зан. · Баланс {amount} ₽' in page.locator('.calendar-participant').inner_text()
        if i==1:
            first = url
        shot(f'{i+2:02d}-decision-{decision}')
        balance(count,amount,f'{i+2:02d}-balance-{decision}')
    page.goto(first)
    page.get_by_role('button',name='Изменить участие',exact=True).click()
    panel.locator('[name=value]').select_option('no_charge')
    panel.locator('[name=reason]').fill('Отмена списания 50%')
    submit('Сохранить')
    balance(8,'12 750,00','07-refund')
    page.goto(root+'teacher/finance/journal')
    body = page.locator('#workspace').inner_text()
    assert 'Сохранено на балансе 750,00 ₽' in body and '−750,00 ₽' in body
    shot('08-journal')
    page.goto(root+'teacher/analytics/preparation/'+prep)
    assert '12 750,00 ₽' in page.locator('#workspace').inner_text()
    shot('09-analytics')
    print('OK: real Chromium 10 lessons / 15000, 50%, 100%, 50%, no charge, refund, reload, journal, analytics',flush=True)

    card = root+'teacher/students/10?overview='+prep
    for width in (390,768,1280,1920):
        page.set_viewport_size(dict(width=width,height=920))
        page.goto(card)
        page.locator('.card-finance').get_by_role('button',name='Добавить оплату').click()
        assert panel.locator('[name=preparation_id]').input_value()==prep
        qty = panel.locator('[name=quantity]')
        qty.fill('0')
        assert not qty.evaluate('el=>el.checkValidity()')
        qty.fill('2')
        assert panel.locator('[name=net]').input_value()=='225000'
        days=panel.locator('[name=validity_days]')
        if days.is_enabled():
            days.fill('90')
        panel.locator('[name=comment]').fill('PR32 · Зачёт остатка')
        shot('pr32-receipt-'+str(width))
    panel.locator('form').evaluate("f => f.addEventListener('formdata', e => e.formData.set('net','1'), {once:true})")
    panel.locator('[data-receive]').click()
    panel.get_by_text('Цена или остаток изменились',exact=False).wait_for()
    assert qty.input_value()=='2' and panel.locator('[name=comment]').input_value()=='PR32 · Зачёт остатка'
    qty.fill('2')
    qty.dispatch_event('input')
    payload=panel.locator('form').evaluate('f=>Object.fromEntries(new FormData(f))')
    submit('Подтвердить получение')
    assert page.url==card
    assert '15 000,00 ₽' in page.locator('.card-finance-grid').first.inner_text()
    payload['crm_csrf']=page.locator('meta[name=crm-csrf]').get_attribute('content')
    payment=page.locator('.workspace-feedback a[href*="/teacher/finance/payment/"]').get_attribute('href')
    replay=page.context.request.post(root+'teacher/finance/action/receive',form=payload)
    assert replay.ok and replay.url==payment
    page.reload()
    metrics=page.locator('.card-finance-grid').first
    assert '15 000,00 ₽' in metrics.inner_text(),metrics.inner_text()
    assert metrics.get_by_text('10',exact=True).count()==1
    metrics.scroll_into_view_if_needed()
    shot('pr32-funded')
    page.goto(root+'teacher/finance/payments')
    assert '2 250,00 ₽' in page.locator('#workspace').inner_text()
    page.get_by_role('button',name='Добавить оплату',exact=True).click()
    panel.locator('[name=preparation_id]').select_option(prep)
    panel.locator('[name=quantity]').fill('1')
    assert panel.locator('[name=net]').input_value()=='150000'
    if days.is_enabled():
        days.fill('90')
    submit('Подтвердить получение')
    page.goto(card)
    assert '16 500,00 ₽' in metrics.inner_text() and metrics.get_by_text('11',exact=True).count()==1
    print('OK: PR32 student receipt, rollback, retained funds, package and history')

    # Ephemeral PR32 probe, exclusively inside the disposable CI schema.
    import os, subprocess, json
    assert re.fullmatch(r'http://127\.0\.0\.1:\d+/',root)
    assert os.environ['DB_HOST']=='127.0.0.1' and re.fullmatch('crm_ci_[0-9a-f]{10}',os.environ['DB_USER'])
    def sql(statement):
        code="""$u=getenv('DB_USER');$db=new mysqli('127.0.0.1',$u,getenv('DB_PASS'),$u.'_final',(int)getenv('DB_PORT'));
        $r=$db->query(stream_get_contents(STDIN));echo json_encode($r===true?[]:$r->fetch_all());"""
        return json.loads(subprocess.check_output(['php','-r',code],input=statement.encode()))
    plan,ind,practice,gid=page.probe_context
    members=[r[0] for r in sql(f"SELECT preparation_id FROM group_memberships WHERE group_id={gid} AND left_at IS NULL ORDER BY preparation_id")]
    assert len(members)==2
    data=[]
    def record(*args):
        data.append(args)
        (out/'probe32.json').write_text(json.dumps(data,ensure_ascii=False,indent=2))
        print('PROBE32',*args,flush=True)
    for pid in members:
        sql(f"INSERT INTO teaching_conditions(preparation_id,unit_cents,minutes,revision) VALUES({pid},120000,90,1) ON DUPLICATE KEY UPDATE unit_cents=120000")
    units={p:int(sql(f'SELECT unit_cents FROM teaching_conditions WHERE preparation_id={p}')[0][0]) for p in members+[ind]}
    def readcard(pid):
        sid=sql(f'SELECT student_id FROM preparations WHERE id={pid}')[0][0]
        page.goto(root+f'teacher/students/{sid}?overview={pid}')
        tiles=page.locator('.card-finance-grid').first.locator('strong').all_inner_texts()
        return [int(re.sub(r'\D','',v)) for v in tiles[:3]]
    before=readcard(prep)
    page.locator('.card-finance .drawer-trigger').click()
    choice=panel.locator('[name=preparation_id]')
    assert choice.input_value()==prep
    panel.locator('[name=quantity]').fill('3')
    for p in [ind,prep,ind]:
        choice.select_option(p)
        assert int(panel.locator('[name=net]').input_value())==3*units.get(p,150000)
    if days.is_enabled():days.fill('90')
    shot('switch32')
    submit('Подтвердить получение')
    assert page.locator('select[name=overview]').input_value()==ind,page.url
    assert readcard(prep)==before
    record('switch',prep,ind,before,readcard(ind))
    for p in members:
        page.goto(root+'teacher/finance/payments')
        page.get_by_role('button',name='Добавить оплату',exact=True).click()
        choice.select_option(p)
        panel.locator('[name=quantity]').fill('3')
        if days.is_enabled(): days.fill('90')
        submit('Подтвердить получение')
    expected={p:[3*u,3,0] for p,u in units.items()}
    for p in expected: assert readcard(p)==expected[p],(p,readcard(p),expected[p])
    page.goto(plan)
    individual=page.locator('tr[data-status=scheduled] [name="lessons[]"]').evaluate_all('xs=>xs.map(x=>x.value)')[:3]
    assert len(individual)==3,individual
    group=[]
    for n in range(3):
        page.goto(root+'teacher/calendar/create')
        panel.locator('[name=target]').select_option('group:'+gid)
        panel.locator('[name=title]').fill('PR32 group '+str(n))
        panel.locator('[name=starts_at]').fill(f'2036-03-{17+n}T13:00')
        panel.locator('[name=ends_at]').fill(f'2036-03-{17+n}T14:30')
        panel.get_by_role('button',name='Сохранить',exact=True).click()
        outside=page.get_by_role('button',name='Сохранить вне рабочих часов',exact=True)
        try: outside.wait_for(timeout=1000)
        except Exception: pass
        if outside.count(): outside.click()
        page.wait_for_url(re.compile('/teacher/calendar/[0-9]+$'))
        group.append(page.url.split('/')[-1])
    for n,e in enumerate(individual+group):
        sql(f"UPDATE calendar_entries SET starts_at=UTC_TIMESTAMP()-INTERVAL 12 HOUR+INTERVAL {n*2} HOUR, ends_at=UTC_TIMESTAMP()-INTERVAL 12 HOUR+INTERVAL {n*2+1} HOUR WHERE id={e} AND status='scheduled'")
    for url,entries,students in [(plan,individual,[ind]),(practice,group,members)]:
        for i,e in enumerate(entries):
            page.goto(url)
            row=page.locator(f'tr[data-lesson-row]:has(input[name="lessons[]"][value="{e}"])')
            row.locator('[data-slot=status]').click()
            page.locator('.plan-slot-editor:visible').get_by_text('Проведено',exact=True).click()
            form=panel.locator('form[action$="/complete"]')
            form.wait_for()
            checks={}
            for j,p in enumerate(students):
                k=(i+j)%3
                a=['present','absent','excused'][k]
                decision=['charge','half','no_charge'][k]
                form.locator(f'[name="people[{p}][attendance]"]').select_option(a)
                form.locator(f'[name="people[{p}][decision]"]').select_option(decision)
                amount=[units[p],units[p]//2,0][k]
                expected[p][0]-=amount
                expected[p][1]-=int(k!=2)
                expected[p][2]+=units[p]//2 if k==1 else 0
                checks[p]=(a,decision,amount)
            shot('conduct32-'+e)
            payload=form.evaluate('f=>Object.fromEntries(new FormData(f))')
            submit('Сохранить и закрыть')
            assert page.url==url and row.get_attribute('data-status')=='confirmed'
            def facts():
                return sql(f"""SELECT c.preparation_id,c.attendance,c.charge_decision,COUNT(l.id),COALESCE(SUM(l.amount_cents),0)
                    FROM calendar_participants c LEFT JOIN finance_ledger l ON l.participant_id=c.id AND l.kind='debit'
                    WHERE c.entry_id={e} GROUP BY c.id ORDER BY c.preparation_id""")
            saved=facts()
            payload['crm_csrf']=page.locator('meta[name=crm-csrf]').get_attribute('content')
            retry=page.context.request.post(root+'teacher/calendar/'+e+'/complete',form=payload)
            assert retry.ok and saved==facts() and len(saved)==len(students)
            for p,a,d,num,total in saved:
                assert (a,d,int(total))==checks[p] and int(num)==int(d!='no_charge'),saved
                balance_now=readcard(p)
                assert balance_now==expected[p],(balance_now,expected[p])
                record('group' if len(students)==2 else 'individual',e,p,a,d,num,total,balance_now)
