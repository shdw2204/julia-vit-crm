(() => {
    const field = (form, key) => form.elements.namedItem(key);
    const clock = n => String(n).padStart(2,'0');
    function terms(form, changed) {
        const get = k => field(form,k);
        const box = form.querySelector('[data-teaching]');
        if (!box) return;
        const pack = get('pack_price');
        if (changed === pack) pack.dataset.custom = pack.value ? '1' : '0';
        if (pack.dataset.custom !== '1' && changed !== pack) {
            const price = Math.round(Number(get('unit_price').value.replace(',','.'))*100);
            pack.value = get('unit_price').value && Number.isFinite(price) && get('pack_count').value
                ? (price*Number(get('pack_count').value)/100).toFixed(2) : '';
        }
        const week = box.querySelector('[data-week]');
        if (!week) return;
        const group = get('format')?.value === 'group';
        get('apply_week').closest('label').hidden = group;
        if (group) get('apply_week').checked = false;
        week.hidden = !get('apply_week').checked;
        if (changed !== get('confirm_week')) get('confirm_week').checked = false;
        const days = {};
        const duration = Number(get('minutes').value);
        for (let i=1;i<=7;i++) {
            const time = get('time'+i);
            time.disabled = week.hidden || !get('day'+i).checked;
            time.required = !time.disabled;
            const [h,m] = time.value.split(':').map(Number);
            const end = h*60+m+duration;
            const display = !time.disabled && time.value ? clock(Math.floor(end/60)%24)+':'+clock(end%60)+(end>=1440?' +1':'') : '—';
            time.nextElementSibling.textContent = display;
            if (!time.disabled) days[i] = time.value+' – '+display;
        }
        box.querySelector('[data-total]').textContent = Object.keys(days).length+' зан. в неделю';
        for (const k of ['week_from','week_until','confirm_week']) get(k).required = !week.hidden;
        const dates = [];
        const now = new Intl.DateTimeFormat('sv-SE',{timeZone:box.dataset.zone,year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit'}).format(new Date());
        const day = new Date(get('week_from').value+'T12:00Z');
        const last = new Date(get('week_until').value+'T12:00Z');
        for (let n=0;day<=last && n<=730;n++,day.setUTCDate(day.getUTCDate()+1)) {
            const i = day.getUTCDay() || 7;
            const date = day.toISOString().slice(0,10);
            if (days[i] && date+' '+get('time'+i).value>now) dates.push(date.split('-').reverse().join('.')+' · '+days[i]);
        }
        box.querySelector('[data-dates]').textContent = [dates.length+' зан.',...dates].join('\n');
    }
    function lesson(form, changed) {
        const get = k => field(form,k);
        if (!get('minutes') || !get('starts_at')) return;
        if (changed === get('target')) {
            const option = changed.selectedOptions[0];
            get('minutes').value = option.dataset.minutes || 90;
            get('lesson_price').value = option.dataset.price || '';
            const url = form.querySelector('[data-week-link]');
            url.hidden = !option.dataset.terms;
            if (!url.hidden) url.href = option.dataset.terms;
        }
        const start = get('starts_at').valueAsNumber;
        const end = get('ends_at');
        if (changed === end && Number.isFinite(start) && end.valueAsNumber > start) {
            get('minutes').value = (end.valueAsNumber-start)/60000;
        } else if (Number.isFinite(start) && get('minutes').validity.valid) {
            end.valueAsNumber = start + Number(get('minutes').value)*60000;
        }
    }
    document.addEventListener('input',e=>{
        const f = e.target.form;
        if (!f) return;
        if (f.querySelector('[data-teaching]')) terms(f,e.target);
        if (f.matches('.calendar-form')) lesson(f,e.target);
        if (e.target.matches('[data-charge]')) {
            e.target.closest('fieldset').querySelector('output').textContent =
                e.target.value === 'charge' ? e.target.dataset.amount+' ₽' : e.target.value === 'half' ? e.target.dataset.half+' ₽' : '0.00 ₽';
        }
    });
    document.addEventListener('click',e=>{
        const cancel = e.target.closest('[data-cell-cancel]');
        if (cancel) {
            cancel.form.reset();
            cancel.closest('details').open = false;
        }
    });
    document.addEventListener('keydown',e=>{
        if (e.key==='Escape') e.target.closest('form[data-plan-inline]')?.querySelector('[data-cell-cancel]')?.click();
    });
})();
