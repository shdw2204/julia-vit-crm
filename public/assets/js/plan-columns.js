(() => {
    const table = document.querySelector('table[data-resize-plan]');
    if (!table) return;
    const cols = [...table.querySelectorAll('colgroup col')];
    const headers = [...table.tHead.rows[0].cells];
    if (!cols.length || cols.length !== headers.length) return;
    const key = 'julia.plan.widths.v1.' + table.dataset.resizePlan;
    const minimum = [52, 86, 64, 82, 86, 98, 96, 130];
    const measure = () => headers.map(cell => Math.round(cell.getBoundingClientRect().width));
    let widths;
    const reset = document.createElement('button');
    reset.type = 'button';
    reset.className = 'button secondary';
    reset.textContent = 'Сбросить ширину столбцов';
    reset.hidden = true;
    table.parentElement.after(reset);
    function apply(values) {
        widths = values;
        const total = widths.reduce((a,b) => a+b, 0) + 'px';
        table.style.setProperty('table-layout','fixed','important');
        for (const prop of ['width','min-width','max-width']) table.style.setProperty(prop,total,'important');
        cols.forEach((col,i) => {
            col.style.setProperty('width', widths[i] + 'px','important');
            headers[i].querySelector('.column-grip').setAttribute('aria-valuenow', widths[i]);
        });
        reset.hidden = false;
    }
    function save() {
        try { localStorage.setItem(key,JSON.stringify(widths)); } catch {}
    }
    reset.onclick = () => {
        for (const prop of ['width','min-width','max-width','table-layout']) table.style.removeProperty(prop);
        cols.forEach(col => col.style.removeProperty('width'));
        try { localStorage.removeItem(key); } catch {}
        reset.hidden = true;
        measure().forEach((w,i) => headers[i].querySelector('.column-grip').setAttribute('aria-valuenow',w));
    };
    headers.forEach((cell,i) => {
        if (getComputedStyle(cell).position === 'static') cell.style.position = 'relative';
        const grip = document.createElement('span');
        grip.className = 'column-grip';
        grip.tabIndex = 0;
        grip.title = 'Перетащите для изменения ширины';
        grip.setAttribute('role','separator');
        grip.setAttribute('aria-orientation','vertical');
        grip.setAttribute('aria-label','Ширина столбца ' + cell.getAttribute('aria-label'));
        grip.setAttribute('aria-valuemin',minimum[i]);
        grip.setAttribute('aria-valuemax','1600');
        grip.setAttribute('aria-valuenow',cell.offsetWidth);
        cell.append(grip);
        function adjust(base,delta) {
            const next = base.slice();
            next[i] = Math.max(minimum[i], Math.min(1600, Math.round(base[i]+delta)));
            apply(next);
        }
        grip.onpointerdown = e => {
            if (e.button !== 0 || !e.isPrimary) return;
            e.preventDefault();
            e.stopPropagation();
            const base = measure();
            grip.setPointerCapture(e.pointerId);
            grip.onpointermove = move => {
                if (move.pointerId === e.pointerId) adjust(base,move.clientX-e.clientX);
            };
            grip.onlostpointercapture = () => {
                grip.onpointermove = null;
                if (!reset.hidden) save();
            };
        };
        grip.onkeydown = e => {
            if (!['ArrowLeft','ArrowRight'].includes(e.key)) return;
            e.preventDefault();
            e.stopPropagation();
            adjust(measure(),e.key === 'ArrowRight' ? 8 : -8);
            save();
        };
    });
    try {
        const saved = JSON.parse(localStorage.getItem(key));
        if (Array.isArray(saved) && saved.length === cols.length &&
            saved.every(w => Number.isInteger(w) && w >= 24 && w <= 4096)) apply(saved);
    } catch {}
})();
