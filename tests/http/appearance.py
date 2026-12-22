"""PR33 checks on disposable CRM accounts. Never export session values."""
import json
import re
import time
from urllib.request import HTTPCookieProcessor
from homework import login, root


def matrix(page, role, number, width, path, out):
    if width == 360 or role == 'auth':
        return
    original = page.evaluate("document.documentElement.dataset.palette")
    for palette in ('coffee','green'):
        for mode in ('light','dark'):
            overflow, background, geometry = page.evaluate("""([palette, mode]) => {
                const doc=document.documentElement;
                doc.dataset.palette=palette;
                if(mode==='dark') doc.dataset.theme='dark';
                else delete doc.dataset.theme;
                const shape=[...document.querySelectorAll('.sidebar,.topbar,#workspace,.panel,table')]
                    .map(el=>[el.offsetWidth,el.offsetHeight]);
                return [doc.scrollWidth-innerWidth,getComputedStyle(document.body).backgroundColor,shape]
            }""",[palette, mode])
            if palette=='coffee' and mode=='light':
                baseline=geometry
                colors=set()
            colors.add(background)
            assert overflow<=1 and geometry==baseline,(path,width,palette,mode,overflow)
            if path in ('teacher/calendar','settings/appearance','teacher/students/10','student/finance'):
                page.screenshot(path=out/f'brand-{role}-{number}-{width}-{palette}-{mode}.jpg',
                                quality=81,animations='disabled')
    assert len(colors)==4,(path,width,colors)
    page.evaluate("p=>{document.documentElement.dataset.palette=p;delete document.documentElement.dataset.theme}",original)
    with (out/'theme-checks.jsonl').open('a') as log:
        print(json.dumps([role,path,width]),file=log)


def switch_preparation(page,out):
    # Put the synthetic student with several courses first, then restore their name.
    def rename(name):
        page.goto(root+'teacher/students/10/edit')
        field=page.locator('input[name=full_name]')
        previous=field.input_value()
        field.fill(name)
        page.get_by_role('button',name='Сохранить карточку').click()
        page.wait_for_url(re.compile('/teacher/students/10$'))
        return previous
    previous=rename('000 Анна')
    for width in (390,768,1280,1920):
        page.set_viewport_size(dict(width=width,height=920))
        page.goto(root+'teacher/students')
        page.evaluate('window.sameDirectory=true')
        form=page.locator('form[data-overview]')
        select=form.locator('select[name=overview]')
        assert form.get_attribute('action')==root+'teacher/students/10'
        opts=select.locator('option').evaluate_all('xs=>xs.map(x=>x.value)')
        assert len(opts)>1
        for target in [opts[1],opts[0]]:
            select.select_option(target)
            form.locator('button[type=submit]').click()
            page.wait_for_url(re.compile(r'overview='+target+r'$'))
            assert page.evaluate('window.sameDirectory') and select.input_value()==target
            assert page.locator('.reference-directory-nav .roster li').count()>1
            assert page.locator('form[data-overview] [name=overview] option[selected]').get_attribute('value')==target
        page.screenshot(path=out/f'switch-{width}.png',animations='disabled')
    rename(previous)


def persistence(browser,out):
    for role in ('teacher','student'):
        def fresh():
            client=login(role+'@example.test',role=='teacher')
            jar=next(h.cookiejar for h in client.handlers if isinstance(h,HTTPCookieProcessor))
            sid=next(c for c in jar if c.name=='ci_session')
            assert 604680 < sid.expires-time.time() <=604810
            assert any(k.lower()=='httponly' for k in sid._rest) and not sid.discard
            ctx=browser.new_context()
            ctx.add_cookies([dict(name=sid.name,value=sid.value,url=root,expires=sid.expires,httpOnly=True)])
            page=ctx.new_page()
            page.goto(root+'settings/appearance')
            return ctx,page
        ctx,page=fresh()
        def choose(palette,mode):
            page.evaluate('window.previewAlive=true')
            form=page.locator('[data-appearance]')
            form.locator(f'[name=palette][value={palette}]').check()
            form.locator(f'[name=mode][value={mode}]').check()
            assert page.locator('html').get_attribute('data-palette')==palette
            assert (page.locator('html').get_attribute('data-theme') or 'light')==mode
            form.locator('[type=submit]').click()
            form.get_by_text('Оформление сохранено').wait_for(timeout=5000)
            assert page.evaluate('window.previewAlive')
            page.reload()
            assert page.locator('html').get_attribute('data-palette')==palette
            assert (page.locator('html').get_attribute('data-theme') or 'light')==mode
        assert page.locator('html').get_attribute('data-palette')=='coffee'
        choose('green','dark')
        state=ctx.storage_state()
        ctx.close()
        resumed=browser.new_context(storage_state=state)
        restored=resumed.new_page()
        restored.goto(root+'settings/appearance')
        assert restored.locator('html[data-palette=green][data-theme=dark]').count()==1
        resumed.close()
        ctx,page=fresh()
        assert page.locator('html[data-palette=green][data-theme=dark]').count()==1
        page.screenshot(path=out/f'relogin-{role}.png')
        choose('coffee','light')
        ctx.close()
