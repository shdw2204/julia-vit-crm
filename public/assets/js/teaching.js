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
        week.hidden = week.disabled = !get('apply_week').checked;
        preview(form, changed);
    }
    function preview(form, changed) {
        const get = k => field(form,k);
        const box = form.querySelector('[data-teaching]');
        const week = box.querySelector('[data-week]');
        if (week.hidden) return;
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
            if (!time.disabled) days[i] = time.value ? time.value+' – '+display : '';
        }
        box.querySelector('[data-total]').textContent = Object.keys(days).length+' зан. в неделю';
        for (const k of ['week_from','week_until','confirm_week']) get(k).required = !week.hidden;
        const dates = [], proposed = new Set();
        const format = new Intl.DateTimeFormat('sv-SE',{
            timeZone:box.dataset.zone,year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',
        });
        const now = Date.now();
        const day = new Date(get('week_from').value+'T12:00Z');
        const last = new Date(get('week_until').value+'T12:00Z');
        const invalidPeriod = last-day > 730*86400000 || day>last;
        const resolve = wall => {
            const civil = Date.parse(wall.replace(' ','T')+'Z');
            // Candidate offsets on either side of a clock change, then exact round-trip.
            const candidates = new Set([-86400000,86400000].map(delta => {
                const sample = civil+delta;
                return civil-(Date.parse(format.format(sample).replace(' ','T')+'Z')-sample);
            }).filter(timestamp => format.format(timestamp) === wall));
            return candidates.size === 1 ? [...candidates][0] : null;
        };
        let invalid = !get('minutes').value || !get('minutes').validity.valid;
        let count = 0;
        if (invalidPeriod) dates.push('Проверьте период расписания (до двух лет).');
        if (!invalid && !invalidPeriod) {
            for (let n=0;day<=last && n<=730;n++,day.setUTCDate(day.getUTCDate()+1)) {
                const i = day.getUTCDay() || 7;
                if (!days[i]) continue;
                const date = day.toISOString().slice(0,10);
                const dateLabel = date.split('-').reverse().join('.');
                const time = get('time'+i).value;
                const start = resolve(date+' '+time);
                if (start !== null && start <= now) continue;
                if (start === null && date+' '+time < format.format(now)) continue;
                const end = start === null ? null : format.format(start+duration*60000);
                if (end === null || resolve(end) === null) {
                    invalid = true;
                    dates.push(dateLabel+' · '+time+' · Выберите другое время из-за перевода часов');
                    continue;
                }
                proposed.add(start);
                count++;
                dates.push(dateLabel+' · '+time+' – '+end.slice(11)+(end.slice(0,10)!==date ? ' +1' : ''));
            }
        }
        if (count > 200) dates.unshift('Сократите период: не более 200 будущих занятий.');
        const old = JSON.parse(week.dataset.existing || '[]').map(x=>Date.parse(x.replace(' ','T')+'Z'));
        week.querySelector('[data-warning]').hidden = !old.some(t=>t>now && (!proposed.has(t) || duration!==Number(week.dataset.duration)));
        get('confirm_week').disabled = invalid || count === 0 || count > 200 || invalidPeriod;
        box.querySelector('[data-dates]').textContent = [count+' зан.',...dates].join('\n');
    }
    function lesson(form, changed) {
        const get = k => field(form,k);
        const option = get('target').selectedOptions[0];
        const fixed = get('frequency').value === 'fixed_week';
        const chosenGroup = option.value.startsWith('group:');
        const box = form.querySelector('[data-teaching]');
        const week = box.querySelector('[data-week]');
        const settings = JSON.parse(option.dataset.schedule || '{}');
        week.dataset.existing = JSON.stringify(settings.existing || []);
        week.dataset.duration = settings.minutes || 0;
        const switchingTarget = changed === get('target');
        // Load saved values on target switch; do not overwrite a rejected or edited draft.
        if (switchingTarget) {
            get('lesson_price').value = option.dataset.price || '';
            get('week_revision').value = settings.revision || 0;
            get('week_from').value = settings.from || get('starts_at').value.slice(0,10) || form.dataset.from;
            get('week_until').value = settings.until || '';
            get('outside').checked = false;
            for (let i=1;i<=7;i++) {
                get('day'+i).checked = !!settings.days?.[i];
                get('time'+i).value = settings.days?.[i] || '';
            }
        }
        if (switchingTarget || (changed === get('frequency') && fixed && settings.minutes)) {
            get('minutes').value = (fixed && settings.minutes) || option.dataset.minutes || 90;
        }
        get('lesson_price').disabled = chosenGroup;
        box.dataset.zone = settings.zone || form.dataset.zone;
        box.querySelector('[data-week-zone]').textContent = box.dataset.zone;
        box.querySelector('[data-shared-week]').hidden = !chosenGroup;
        week.hidden = week.disabled = !fixed;
        box.hidden = !fixed;
        for (const selector of ['[data-lesson-times]', '[data-legacy-repeat]']) {
            const section = form.querySelector(selector);
            section.hidden = section.disabled = fixed;
        }
        form.querySelector('[data-legacy-hint]').hidden = fixed;
        form.querySelector('[data-lesson-zone]').hidden = fixed;
        get('title').required = !fixed;
        get('minutes').required = fixed;
        if (fixed) {
            preview(form,changed);
            return;
        }
        const start = get('starts_at').valueAsNumber;
        const end = get('ends_at');
        if (changed === end && Number.isFinite(start) && end.valueAsNumber > start) {
            get('minutes').value = (end.valueAsNumber-start)/60000;
        } else if (changed && Number.isFinite(start) && get('minutes').validity.valid) {
            end.valueAsNumber = start + Number(get('minutes').value)*60000;
        }
    }
    // Covers both direct navigation and drawers fetched into the calendar.
    const initialize = root => {
        if (root.nodeType !== Node.ELEMENT_NODE) return;
        if (root.matches('form[data-calendar-lesson]')) lesson(root,null);
        for (const form of root.querySelectorAll('form[data-calendar-lesson]')) lesson(form,null);
    };
    initialize(document.documentElement);
    new MutationObserver(changes => {
        for (const change of changes) for (const node of change.addedNodes) initialize(node);
    }).observe(document.body,{childList:true,subtree:true});

    document.addEventListener('input',e=>{
        const f = e.target.form;
        if (!f) return;
        if (f.matches('[data-calendar-lesson]')) lesson(f,e.target);
        else if (f.querySelector('[data-teaching]')) terms(f,e.target);
        if (e.target.matches('[data-charge]')) {
            e.target.closest('[data-charge-row],fieldset, [data-conduct-fields]').querySelector('output').textContent =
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

function filterAssignmentLinks(form) {
    const targets = Array.from(form.querySelectorAll('input[name="groups[]"]:checked,input[name="preparations[]"]:checked'),
        el => el.name[0] + el.value);
    for (const option of form.querySelectorAll('[data-hw-link] option[data-owner]')) {
        option.hidden = option.disabled = targets.length !== 1 || targets[0] !== option.dataset.owner;
        if (option.disabled && option.selected) option.parentElement.value = '';
    }
}
document.addEventListener('focusin',event=>{
    if (event.target.matches('[data-hw-link]')) filterAssignmentLinks(event.target.form);
});
document.addEventListener('change',event=>{
    if (event.target.matches('.homework-form input[type=checkbox]')) filterAssignmentLinks(event.target.form);
});
document.addEventListener('input',event=>{
    if (!event.target.matches('[data-zone-search]')) return;
    const select = event.target.form.elements.namedItem('timezone');
    const query = event.target.value.trim().toLocaleLowerCase('ru');
    for (const option of select.options) option.hidden = !option.text.toLocaleLowerCase('ru').includes(query);
});
