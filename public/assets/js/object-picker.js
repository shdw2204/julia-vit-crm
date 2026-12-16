/* One progressive enhancement; the native select remains the form's source of truth. */
(() => {
    'use strict';
    const instances = new Map();
    const eligible = 'select:not([data-native-select])';
    let open = null, serial = 0, pending = false;
    const element = (tag, cls, text) => {
        const node = document.createElement(tag);
        if (cls) node.className = cls;
        if (text !== undefined) node.textContent = text;
        return node;
    };
    const button = (cls, text) => {
        const node = element('button', cls, text);
        node.type = 'button';
        return node;
    };
    const normalize = value => String(value || '').toLocaleLowerCase('ru').trim();
    const available = option => !option.disabled && !option.hidden &&
        !(option.parentElement.tagName === 'OPTGROUP' && (option.parentElement.disabled || option.parentElement.hidden));
    const labelOf = select => select.getAttribute('aria-label') ||
        [...(select.labels || [])].map(label => [...label.childNodes].filter(n => n.nodeType === 3).map(n => n.textContent).join(' ').trim()).filter(Boolean).join(' ') ||
        'Выберите значение';

    class Picker {
        constructor(select) {
            this.select = select;
            this.originalTabindex = select.getAttribute('tabindex');
            this.trigger = button('object-picker-trigger');
            this.trigger.setAttribute('aria-haspopup', 'listbox');
            this.trigger.setAttribute('aria-expanded', 'false');
            this.trigger.addEventListener('click', () => open === this ? this.close() : this.show());
            this.trigger.addEventListener('keydown', event => {
                if (['ArrowDown', 'ArrowUp'].includes(event.key)) {
                    event.preventDefault();
                    this.show();
                    this.navigate(event.key === 'ArrowDown' ? 1 : -1);
                }
            });
            select.classList.add('object-picker-native');
            select.tabIndex = -1;
            select.setAttribute('aria-hidden', 'true');
            select.after(this.trigger);
            this.refresh();
        }

        refresh() {
            const select = this.select;
            // A moved form control must keep its associated trigger, including in drawers.
            if (select.nextElementSibling !== this.trigger) select.after(this.trigger);
            const chosen = [...select.selectedOptions].filter(option => option.value !== '');
            const description = select.multiple
                ? (chosen.length === 1 ? chosen[0].label : chosen.length ? 'Выбрано: ' + chosen.length : (select.dataset.pickerPlaceholder || 'Выберите значения'))
                : (select.selectedOptions[0]?.label || 'Выберите значение');
            this.trigger.textContent = description;
            this.trigger.title = description;
            this.trigger.setAttribute('aria-label', labelOf(select) + ': ' + description);
            this.trigger.disabled = select.matches(':disabled');
            this.trigger.hidden = select.hidden;
            this.trigger.setAttribute('aria-invalid', select.getAttribute('aria-invalid') === 'true' ? 'true' : 'false');
            if (open === this && (this.trigger.disabled || this.trigger.hidden || !this.trigger.getClientRects().length)) this.close(false);
        }

        show() {
            if (open === this || this.select.matches(':disabled')) return;
            open?.close(false);
            // Existing dependent lists may populate/filter on focus.
            this.select.dispatchEvent(new FocusEvent('focusin', {bubbles:true}));
            open = this;
            this.category = null;
            this.limit = 80;
            this.index = -1;
            this.panel = element('section', 'object-picker-popover');
            this.panel.id = 'object-picker-' + ++serial;
            this.search = element('input','object-picker-search');
            this.search.type = 'search';
            this.search.placeholder = 'Поиск';
            this.search.setAttribute('aria-label', 'Поиск вариантов');
            this.search.addEventListener('input', () => { this.limit = 80; this.index = -1; this.render(); });
            this.tabs = element('div','object-picker-tabs');
            this.tabs.setAttribute('aria-label', 'Категории');
            this.options = element('div','object-picker-options');
            this.options.id = this.panel.id + '-options';
            this.options.setAttribute('role','listbox');
            this.options.setAttribute('aria-label', labelOf(this.select));
            if (this.select.multiple) this.options.setAttribute('aria-multiselectable','true');
            this.search.setAttribute('role', 'combobox');
            this.search.setAttribute('aria-controls', this.options.id);
            this.search.setAttribute('aria-expanded','true');
            this.search.setAttribute('aria-autocomplete','list');
            this.footer = element('div','object-picker-footer');
            this.panel.append(this.search, this.tabs, this.options, this.footer);
            // Native modal dialogs form a separate top layer. Keep the menu in that dialog.
            (this.select.closest('dialog[open]') || document.body).append(this.panel);
            this.trigger.setAttribute('aria-controls', this.options.id);
            this.trigger.setAttribute('aria-expanded','true');
            this.render();
            this.position();
            this.search.focus({preventScroll:true});
        }

        position() {
            if (!this.panel || !this.trigger.isConnected) return;
            const r = this.trigger.getBoundingClientRect();
            const space = 8, width = Math.min(Math.max(r.width, 290), window.innerWidth - 2*space);
            const below = window.innerHeight - r.bottom - space;
            const above = r.top - space;
            this.panel.style.width = width + 'px';
            this.panel.style.left = Math.max(space, Math.min(r.left, window.innerWidth-width-space)) + 'px';
            this.panel.style.maxHeight = Math.max(100, Math.min(420, Math.max(below, above))) + 'px';
            this.panel.style.top = below >= Math.min(this.panel.scrollHeight, 300) || below >= above
                ? Math.min(r.bottom + 5, window.innerHeight-space-100) + 'px'
                : Math.max(space, r.top-this.panel.offsetHeight-5) + 'px';
        }

        render() {
            if (!this.panel) return;
            const select = this.select;
            const groups = [...select.querySelectorAll('optgroup')].filter(g => !g.hidden && !g.disabled);
            if (this.category && !groups.includes(this.category)) this.category = null;
            this.tabs.replaceChildren();
            if (groups.length) {
                for (const group of [null, ...groups]) {
                    const tab = button('object-picker-tab', group?.label || 'Все');
                    tab.setAttribute('aria-pressed', String(this.category === group));
                    tab.addEventListener('click', () => { this.category = group; this.limit = 80; this.index = -1; this.render(); this.search.focus(); });
                    this.tabs.append(tab);
                }
            }
            this.tabs.hidden = !groups.length;
            const query = normalize(this.search.value);
            this.visible = [...select.options].filter(option => !option.hidden &&
                !(option.parentElement.tagName === 'OPTGROUP' && option.parentElement.hidden) &&
                (!this.category || option.parentElement === this.category) &&
                normalize(option.label + ' ' + (option.dataset.detail || '')).includes(query));
            this.options.replaceChildren();
            this.index = -1;
            this.search.removeAttribute('aria-activedescendant');
            for (const option of this.visible.slice(0,this.limit)) {
                const row = button('object-picker-option');
                row.id = this.panel.id + '-item-' + option.index;
                row.setAttribute('role', 'option');
                if (option.dataset.tone) row.dataset.tone = option.dataset.tone;
                row.setAttribute('aria-selected', String(option.selected));
                row.disabled = !available(option);
                row.tabIndex = -1;
                const mark = element('span', select.multiple ? 'object-picker-check' : 'object-picker-avatar',
                    select.multiple ? (option.selected ? '✓' : '') : (option.value ? (option.dataset.icon || option.label.trim().slice(0,1).toUpperCase()) : '–'));
                mark.setAttribute('aria-hidden','true');
                const caption = element('span','object-picker-caption');
                caption.append(element('span','', option.label));
                if (option.dataset.detail) caption.append(element('small','',option.dataset.detail));
                row.append(mark, caption);
                if (!select.multiple && option.selected) row.append(element('span','object-picker-selected','✓'));
                row.addEventListener('click', () => this.choose(option));
                this.options.append(row);
            }
            if (!this.visible.length) this.options.append(element('p','object-picker-empty', query ? 'Ничего не найдено' : 'Нет доступных вариантов'));
            this.footer.replaceChildren();
            const count = [...select.selectedOptions].filter(o => o.value !== '').length;
            if (this.visible.length > this.limit) {
                const more = button('object-picker-action','Показать ещё (' + (this.visible.length-this.limit) + ')');
                more.addEventListener('click', () => {
                    const previous = this.limit;
                    this.limit += 80;
                    this.render();
                    this.search.focus({preventScroll:true});
                    this.options.querySelectorAll('[role=option]')[previous]?.scrollIntoView({block:'nearest'});
                });
                this.footer.append(more);
            }
            if (select.multiple) {
                const all = button('object-picker-action','Выбрать все');
                all.disabled = !this.visible.some(option => available(option) && !option.selected);
                all.addEventListener('click', () => {
                    this.visible.filter(available).forEach(o => { o.selected = true; });
                    this.change();
                    this.render();
                });
                this.footer.append(element('span','object-picker-count','Выбрано: ' + count),all);
            }
            const blank = [...select.options].find(o => o.value === '' && available(o));
            if (select.multiple || blank) {
                const clear = button('object-picker-action','Сбросить');
                clear.disabled = !count;
                clear.addEventListener('click', () => {
                    if (select.multiple) [...select.options].filter(available).forEach(o => { o.selected = false; });
                    else select.value = '';
                    if (!select.multiple) this.close();
                    this.change();
                    if (select.multiple) this.render();
                });
                this.footer.append(clear);
            }
            this.footer.hidden = !this.footer.childElementCount;
        }

        change() {
            this.select.dispatchEvent(new Event('input',{bubbles:true}));
            this.select.dispatchEvent(new Event('change',{bubbles:true}));
            this.refresh();
            schedule();
        }

        choose(option) {
            if (!available(option)) return;
            if (this.select.multiple) {
                option.selected = !option.selected;
                this.change();
                this.render();
                this.search.focus({preventScroll:true});
            } else {
                const changed = !option.selected;
                this.select.selectedIndex = option.index;
                this.close();
                if (changed) this.change();
            }
        }

        navigate(direction) {
            const rows = [...this.options.querySelectorAll('[role=option]')];
            if (!rows.length) return;
            let position = this.index < 0 ? (direction > 0 ? -1 : 0) : this.index;
            for (let n = 0; n < rows.length; n++) {
                position = (position + direction + rows.length) % rows.length;
                if (!rows[position].disabled) {
                    rows.forEach(row => row.removeAttribute('data-highlight'));
                    this.index = position;
                    rows[position].dataset.highlight = '';
                    this.search.setAttribute('aria-activedescendant', rows[position].id);
                    rows[position].scrollIntoView({block:'nearest'});
                    break;
                }
            }
        }

        close(focus = true) {
            if (!this.panel) return;
            this.panel.remove();
            this.panel = null;
            this.trigger.setAttribute('aria-expanded','false');
            this.trigger.removeAttribute('aria-controls');
            if (open === this) open = null;
            this.refresh();
            if (focus && this.trigger.isConnected) this.trigger.focus({preventScroll:true});
        }

        destroy() {
            this.close(false);
            this.trigger.remove();
            this.select.classList.remove('object-picker-native');
            this.select.removeAttribute('aria-hidden');
            if (this.originalTabindex === null) this.select.removeAttribute('tabindex');
            else this.select.setAttribute('tabindex',this.originalTabindex);
        }
    }

    function scan(root) {
        if (!(root instanceof Element)) return;
        const selects = [...(root.matches(eligible) ? [root] : []), ...root.querySelectorAll(eligible)];
        for (const select of selects) {
            if (!instances.has(select) && (!select.hasAttribute('size') || select.multiple)) {
                // A drawer may contain a cloned enhanced form. Remove stale presentation.
                if (select.nextElementSibling?.classList.contains('object-picker-trigger')) select.nextElementSibling.remove();
                instances.set(select, new Picker(select));
            }
        }
    }

    function schedule() {
        if (pending) return;
        pending = true;
        queueMicrotask(() => {
            pending = false;
            for (const [select, picker] of instances) {
                if (!select.isConnected) { picker.destroy(); instances.delete(select); }
                else picker.refresh();
            }
        });
    }

    scan(document.body);
    new MutationObserver(records => {
        let changed = false, optionsChanged = false;
        for (const record of records) {
            if (record.target.closest?.('.object-picker-popover,.object-picker-trigger')) continue;
            if (record.type === 'childList') for (const node of record.addedNodes) scan(node);
            if (record.target.closest?.('select')) optionsChanged = true;
            changed = true;
        }
        if (changed) schedule();
        if (optionsChanged && open) open.render();
    }).observe(document.body,{subtree:true, childList:true, attributes:true,
        attributeFilter:['disabled','hidden','selected','aria-invalid','open','value','label']});

    for (const type of ['input','change','reset']) document.addEventListener(type, event => {
        // reset event precedes the browser's restoration of default values.
        if (type === 'reset') setTimeout(schedule,0);
        else if (!event.target.closest('.object-picker-popover')) schedule();
    });
    document.addEventListener('focusin', event => {
        const picker = instances.get(event.target);
        if (picker) picker.trigger.focus({preventScroll:true});
    });
    document.addEventListener('invalid', event => {
        const picker = instances.get(event.target);
        if (picker) { picker.trigger.setAttribute('aria-invalid','true'); }
    },true);
    document.addEventListener('pointerdown', event => {
        if (open && !open.panel.contains(event.target) && !open.trigger.contains(event.target)) open.close(false);
    },true);
    document.addEventListener('keydown', event => {
        if (!open) return;
        if (event.key === 'Escape') {
            event.preventDefault(); event.stopImmediatePropagation(); open.close(); return;
        }
        if (!open.panel.contains(event.target) && event.target !== open.trigger) return;
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault(); open.navigate(event.key === 'ArrowDown' ? 1 : -1);
        } else if (event.key === 'Enter' && event.target === open.search) {
            event.preventDefault(); if (open.index >= 0) open.choose(open.visible[open.index]);
        }
    },true);
    document.addEventListener('focusin',event => {
        if (open && !open.panel.contains(event.target) && event.target !== open.trigger) open.close(false);
    });
    window.addEventListener('resize', () => open?.position());
    document.addEventListener('scroll', event => {
        if (open && !open.panel.contains(event.target)) open.position();
    },true);

    // Semantic anchors remain available for keyboard navigation and link copying.
    document.addEventListener('click', event => {
        const row = event.target.closest('[data-object-row]');
        if (!row || event.defaultPrevented || event.button !== 0 || event.target.closest('a,button,input,select,label,textarea,summary,[role=button]') ||
            window.getSelection()?.toString()) return;
        row.querySelector('a[data-object-primary]')?.click();
    });
})();

// Report form presets use the teacher's local calendar date supplied by the server.
document.addEventListener('click', event => {
    const control=event.target.closest('[data-report-period]');
    if (!control) return;
    const form=control.form;
    const today=control.closest('[data-report-today]').dataset.reportToday;
    const end=new Date(today+'T12:00:00Z');
    const start=new Date(end);
    const key=control.dataset.reportPeriod;
    if (key==='all') {
        const option=form.querySelector('select[name=preparation_id]').selectedOptions[0];
        if (!option?.dataset.start) {form.querySelector('select[name=preparation_id]').focus();return;}
        start.setTime(Date.parse(option.dataset.start+'T12:00:00Z'));
    } else if (key==='week'||key==='month') start.setUTCDate(start.getUTCDate()-(key==='week'?6:29));
    else {
        const day=start.getUTCDate();
        start.setUTCDate(1);
        start.setUTCMonth(start.getUTCMonth()-(key==='quarter'?3:12));
        const last=new Date(Date.UTC(start.getUTCFullYear(),start.getUTCMonth()+1,0)).getUTCDate();
        start.setUTCDate(Math.min(day,last));
        start.setUTCDate(start.getUTCDate()+1);
    }
    form.elements.from.value=start.toISOString().slice(0,10);
    form.elements.through.value=today;
    form.elements.from.dispatchEvent(new Event('input',{bubbles:true}));
});
document.addEventListener('change',event=>{
    if (!event.target.matches('[data-report-form] select[name=preparation_id]')) return;
    const title=event.target.form.elements.title;
    if (!title.value || title.value.startsWith('Итоги обучения')) title.value='Итоги обучения — '+(event.target.selectedOptions[0]?.dataset.student||'');
});
document.addEventListener('submit',event=>{
    if (event.target.matches('[data-confirm-report-delete]') && !window.confirm('Удалить сохранённый отчёт? Исходные данные обучения останутся без изменений.')) event.preventDefault();
});

document.addEventListener('submit',event=>{
    if (event.target.matches('[data-confirm-plan-activity]') && !window.confirm('Изменить активность плана? История и занятия сохранятся.')) event.preventDefault();
});

function filterReportPreparations(form) {
    const student=form.querySelector('select[data-report-student],select[name=student]');
    const preparation=form.querySelector('select[name=preparation_id],select[name=preparation]');
    if (!student || !preparation || preparation.disabled) return;
    let reset=false;
    for (const option of preparation.options) {
        const excluded=!!student.value && !!option.value && option.dataset.studentId!==student.value;
        option.disabled=option.hidden=excluded;
        if (excluded && option.selected) reset=true;
    }
    if (reset) preparation.value='';
}
document.addEventListener('focusin',event=>{
    if (event.target.matches('[data-report-form] select[name=preparation_id],[data-report-filters] select[name=preparation]')) filterReportPreparations(event.target.form);
});
document.addEventListener('change',event=>{
    if (event.target.matches('[data-report-student],[data-report-filters] select[name=student]')) filterReportPreparations(event.target.form);
});

// Status selection changes only the fields submitted to the existing atomic lesson action.
document.addEventListener('change',event=>{
    if (!event.target.matches('[data-conduct-choice]')) return;
    const conduct=event.target.value==='1';
    for (const fields of event.target.form.querySelectorAll('[data-conduct-fields]')) {
        fields.hidden=!conduct;
        fields.style.display=conduct?'':'none';
        for (const select of fields.querySelectorAll('select')) select.disabled=!conduct;
    }
});

