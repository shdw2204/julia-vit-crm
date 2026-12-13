'use strict';

(() => {
    const main = document.querySelector('#workspace');
    const view = {part:'', query:'', active:'', sort:'', direction:1};
    const closed = new Set(), selected = new Set();

    const warn = event => {
        if (main.querySelector('.cell-input')) {
            event.preventDefault();
            event.returnValue = '';
        }
    };
    window.addEventListener('beforeunload', warn);
    main.addEventListener('click', event => {
        const box = main.querySelector('.cell-input');
        if (box && !box.contains(event.target)) {
            event.preventDefault();
            event.stopImmediatePropagation();
            box.querySelector('input,textarea').focus();
        }
    }, true);

    function bind() {
        const desk = main.querySelector('[data-program-desk]');
        if (!desk) return;
        const menu = main.querySelector('.program-menu-button');
        menu.onclick = () => menu.setAttribute('aria-expanded', String(menu.getAttribute('aria-expanded') !== 'true'));
        const picker = desk.querySelector('[data-part-picker]');
        picker.onchange = () => parts.find(b => b.dataset.part === picker.value).click();
        const body = desk.querySelector('tbody');
        const rows = [...body.rows];
        const peers = new Map();
        const search = desk.querySelector('[data-find-node]');
        const status = desk.querySelector('[data-activity]');
        const all = desk.querySelector('[data-mark-all]');
        const fold = desk.querySelector('[data-fold]');
        const parts = [...desk.querySelectorAll('[data-part]')];
        const empty = desk.querySelector('[data-no-nodes]');
        const read = (row, field) => row.querySelector('[data-value="'+field+'"]').textContent;
        const visible = () => rows.filter(row => !row.hidden);
        let drag = null;
        if (!parts.some(b => b.dataset.part === view.part)) view.part = '';
        search.value = view.query;
        status.value = view.active;
        for (const row of rows) {
            const {node,parent} = row.dataset;
            if (!peers.has(parent)) peers.set(parent, []);
            peers.get(parent).push(row);
            const toggle = row.querySelector('[data-toggle-node]');
            if (toggle) toggle.onclick = () => {
                if (closed.has(node)) closed.delete(node); else closed.add(node);
                render();
            };
            const mark = row.querySelector('[data-mark]');
            mark.checked = selected.has(node);
            mark.onchange = () => {
                if (mark.checked) selected.add(node); else selected.delete(node);
                updateMarks();
            };
        }

        function updateMarks() {
            const shown = visible();
            const count = shown.filter(r => selected.has(r.dataset.node)).length;
            all.checked = count > 0 && count === shown.length;
            all.indeterminate = count > 0 && !all.checked;
            desk.querySelector('[data-export]').textContent = count ? 'Экспорт · ' + count : 'Экспорт CSV';
        }
        function render() {
            const query = view.query.trim().toLocaleLowerCase('ru');
            const filtering = Boolean(query || view.active);
            const matches = new Set();
            const wanted = new Set();
            for (const r of rows) {
                if (view.part && r.dataset.root !== view.part) continue;
                if (view.active && r.dataset.active !== view.active) continue;
                if (query && !['title','goal'].some(k => read(r,k).toLocaleLowerCase('ru').includes(query))) continue;
                matches.add(r.dataset.node);
                wanted.add(r.dataset.node);
                wanted.add(r.dataset.parent);
                wanted.add(r.dataset.root);
            }
            for (const r of rows) {
                const {node,root,parent} = r.dataset;
                r.hidden = !wanted.has(node) || (!filtering && parent && (closed.has(parent) || closed.has(root)));
                r.classList.toggle('node-context', !matches.has(node));
                const toggle = r.querySelector('[data-toggle-node]');
                if (toggle) {
                    const open = filtering || !closed.has(node);
                    toggle.setAttribute('aria-expanded', String(open));
                    toggle.textContent = open ? '▾' : '▸';
                    toggle.disabled = filtering;
                }
                const grip = r.querySelector('[data-grip]');
                if (grip) {
                    grip.disabled = filtering || !!view.sort || peers.get(parent).length < 2;
                    grip.draggable = !grip.disabled;
                }
            }
            picker.value = view.part;
            for (const b of parts) b.setAttribute('aria-pressed', String(b.dataset.part === view.part));
            fold.disabled = filtering || !rows.length;
            fold.textContent = closed.size ? 'Развернуть всё' : 'Свернуть темы';
            empty.hidden = visible().length > 0;
            if (rows.length) empty.textContent = 'По заданным условиям ничего не найдено.';
            updateMarks();
        }
        function sortRows() {
            function append(parent) {
                const siblings = [...(peers.get(parent) || [])];
                if (view.sort) siblings.sort((a,b) => view.direction * read(a,view.sort).localeCompare(read(b,view.sort),'ru',{numeric:true}));
                for (const r of siblings) {
                    body.append(r);
                    append(r.dataset.node);
                }
            }
            append('');
            for (const b of desk.querySelectorAll('[data-sort]')) {
                b.parentElement.setAttribute('aria-sort', b.dataset.sort !== view.sort ? 'none' :
                    view.direction === 1 ? 'ascending' : 'descending');
            }
            render();
        }
        for (const b of desk.querySelectorAll('[data-sort]')) b.onclick = () => {
            if (view.sort !== b.dataset.sort) { view.sort = b.dataset.sort; view.direction = 1; }
            else if (view.direction === 1) view.direction = -1;
            else view.sort = '';
            sortRows();
        };
        for (const part of parts) part.onclick = () => {
            view.part = part.dataset.part;
            closed.delete(view.part);
            desk.querySelector('.program-scroll').scrollTop = 0;
            render();
        };
        search.oninput = () => { view.query = search.value; render(); };
        status.onchange = () => { view.active = status.value; render(); };
        all.onchange = () => {
            const checked = all.checked;
            for (const r of visible()) {
                r.querySelector('[data-mark]').checked = checked;
                if (checked) selected.add(r.dataset.node); else selected.delete(r.dataset.node);
            }
            updateMarks();
        };
        fold.onclick = () => {
            if (closed.size) closed.clear();
            else for (const r of rows) if (peers.has(r.dataset.node)) closed.add(r.dataset.node);
            render();
        };
        desk.querySelector('[data-export]').onclick = () => {
            const list = [...body.rows].filter(r => !r.hidden);
            const marked = list.filter(r => selected.has(r.dataset.node));
            const lines = [['Раздел','Уровень','Порядок','Название','Цель','Минуты','Активен']];
            for (const r of marked.length ? marked : list) {
                lines.push([parts.find(b => b.dataset.part === r.dataset.root).firstChild.textContent.trim(),
                    r.dataset.level,read(r,'position'),read(r,'title'),read(r,'goal'),read(r,'duration_minutes'),r.dataset.active]);
            }
            const quote = value => '"' + value.replace(/^([\s]*[=+@-])/, "'$1").replaceAll('"','""') + '"';
            const csv = lines.map(line => line.map(quote).join(';')).join('\r\n');
            const a = document.createElement('a');
            a.href = URL.createObjectURL(new Blob(['\ufeff',csv],{type:'text/csv;charset=utf-8'}));
            a.download = 'program.csv';
            a.click();
            setTimeout(() => URL.revokeObjectURL(a.href),1000);
        };

        // Submit through the existing protected drawer. Server errors leave the draft open.
        const panel = button => document.getElementById(button.getAttribute('aria-controls'));
        const add = desk.querySelector('[data-add-node] .drawer-trigger');
        if (add) add.addEventListener('click', () => {
            const parent = panel(add).querySelector('[name=parent_key]');
            parent.value = view.part;
        },true);
        function save(row, field, value) {
            const trigger = row.querySelector('.drawer-trigger');
            trigger.click();
            const form = panel(trigger).querySelector('form');
            if (field === 'move_target') {
                const target = document.createElement('input');
                target.type = 'hidden';
                target.name = field;
                target.value = value;
                form.append(target);
                panel(trigger).addEventListener('close', () => target.remove(), {once:true});
            } else form.elements.namedItem(field).value = value;
            form.requestSubmit();
        }
        for (const r of rows) {
            const grip = r.querySelector('[data-grip]');
            if (!grip) continue;
            const siblings = peers.get(r.dataset.parent);
            grip.ondragstart = e => { if (desk.querySelector('.cell-input')) { e.preventDefault(); return; } drag = r; e.dataTransfer.setData('text/plain',r.dataset.node); };
            grip.ondragend = () => { drag = null; };
            r.ondragover = e => {
                if (drag && drag !== r && siblings.includes(drag)) e.preventDefault();
            };
            r.ondrop = e => {
                if (!drag || drag === r || !siblings.includes(drag)) return;
                e.preventDefault();
                save(drag,'move_target',r.dataset.node);
                drag = null;
            };
            grip.onclick = () => r.querySelector('[data-value=position]').click();
            grip.onkeydown = e => {
                if (desk.querySelector('.cell-input') || !['ArrowUp','ArrowDown'].includes(e.key)) return;
                e.preventDefault();
                const target = siblings[siblings.indexOf(r)+(e.key === 'ArrowUp' ? -1 : 1)];
                if (target) save(r,'move_target',target.dataset.node);
            };
            for (const cell of r.querySelectorAll('[data-value]')) {
                cell.tabIndex = 0;
                cell.setAttribute('role','button');
                cell.title = 'Изменить ячейку';
                cell.onkeydown = e => {
                    if (e.target === cell && ['Enter',' '].includes(e.key)) { e.preventDefault(); cell.click(); }
                };
                cell.onclick = () => {
                    if (cell.hidden) return;
                    const field = cell.dataset.value;
                    const form = panel(r.querySelector('.drawer-trigger')).querySelector('form');
                    const input = form.elements.namedItem(field).cloneNode();
                    input.removeAttribute('name');
                    input.value = cell.textContent;
                    input.setAttribute('aria-label','Значение ячейки');
                    const box = document.createElement('div');
                    box.className = 'cell-input';
                    box.append(input);
                    const close = () => { box.remove(); cell.hidden = false; cell.focus(); };
                    const commit = () => {
                        if (!input.reportValidity()) return;
                        close();
                        if (input.value !== cell.textContent) save(r,field,input.value);
                    };
                    for (const [label,action] of [['✓',commit],['×',close]]) {
                        const b = document.createElement('button');
                        b.type = 'button';
                        b.textContent = label;
                        b.setAttribute('aria-label', label === '✓' ? 'Сохранить ячейку' : 'Отменить правку');
                        b.onclick = action;
                        box.append(b);
                    }
                    input.onkeydown = e => {
                        if (e.key === 'Escape') close();
                        if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); commit(); }
                    };
                    cell.hidden = true;
                    cell.after(box);
                    input.focus();
                    input.select();
                };
            }
        }
        sortRows();
    }
    bind();
    main.addEventListener('crm:workspace-updated', () => queueMicrotask(bind));
})();
