'use strict';

const sidebar = document.querySelector('#sidebar');
const menu = document.querySelector('#navigation');
const finder = document.querySelector('#finder');
const search = finder.querySelector('input');
const results = finder.querySelector('.results');
const entries = [...sidebar.querySelectorAll('nav a')];

function openDialog(dialog, trigger) {
    dialog.addEventListener('close', () => trigger.focus(), {once: true});
    dialog.showModal();
}

function dismissDialog(event) {
    const dialog = event.currentTarget;
    if (event.target.closest('.close')) {
        dialog.close();
    } else if (event.target === dialog) {
        const rect = dialog.getBoundingClientRect();
        if (event.clientX < rect.left || event.clientX > rect.right ||
            event.clientY < rect.top || event.clientY > rect.bottom) dialog.close();
    }
}

for (const dialog of [menu, finder]) dialog.addEventListener('click', dismissDialog);
document.querySelector('.menu-open').addEventListener('click', event => {
    menu.append(sidebar);
    openDialog(menu, event.currentTarget);
});
menu.addEventListener('close', () => document.querySelector('.app-shell').prepend(sidebar));
matchMedia('(min-width: 881px)').addEventListener('change', event => {
    if (event.matches && menu.open) menu.close();
});

function filterLinks() {
    const term = search.value.toLocaleLowerCase('ru').trim();
    const matches = entries.filter(link => link.textContent.toLocaleLowerCase('ru').includes(term));
    results.replaceChildren(...matches.map(link => link.cloneNode(true)));
    finder.querySelector('p').hidden = matches.length > 0;
}
search.addEventListener('input', filterLinks);
search.addEventListener('keydown', event => {
    if (event.key === 'Escape' && !event.isComposing) {
        event.preventDefault();
        finder.close();
        return;
    }
    if (event.key === 'Enter' && !event.isComposing) results.querySelector('a')?.click();
    if (event.key === 'ArrowDown') results.querySelector('a')?.focus();
});
document.querySelector('.search-open').addEventListener('click', event => {
    search.value = '';
    filterLinks();
    openDialog(finder, event.currentTarget);
});
document.addEventListener('keydown', event => {
    if ((event.ctrlKey || event.metaKey) && event.code === 'KeyK' && !document.querySelector('dialog[open]')) {
        event.preventDefault();
        document.querySelector('.search-open').click();
    }
});
document.documentElement.classList.add('enhanced');

const workspace = document.querySelector('#workspace');

function enhanceWorkspace() {
    for (const anchor of workspace.querySelectorAll('nav a')) {
        if (anchor.pathname === location.pathname && !anchor.hash &&
            anchor.search === location.search && !anchor.hasAttribute('rel')) anchor.setAttribute('aria-current', 'page');
    }
    for (const table of workspace.querySelectorAll('.table-card table')) {
        const labels = [...table.querySelectorAll('thead th')].map(cell => cell.textContent.trim());
        for (const row of table.querySelectorAll('tbody tr')) {
            if (labels.length !== row.cells.length) continue;
            [...row.cells].forEach((cell, index) => {
                if (labels[index] && index > 0) cell.dataset.label = labels[index];
            });
        }
    }
    const calendarFilters = workspace.querySelector('[data-calendar-filters]');
    if (calendarFilters) {
        const apply = workspace.querySelector('.schedule-apply');
        apply.hidden = !calendarFilters.querySelector('select[multiple]');
        for (const field of calendarFilters.elements) {
            if (field.tagName === 'SELECT' && !field.multiple) field.addEventListener('change', () => calendarFilters.requestSubmit());
        }
    }
    const calendarScroll = workspace.querySelector('[data-calendar-scroll]');
    if (calendarScroll && !calendarScroll.querySelector('.agenda-mode')) {
        const firstSlot = calendarScroll.querySelector('.schedule-slot');
        if (firstSlot) calendarScroll.scrollTop = firstSlot.getBoundingClientRect().height * 16;
    }
    const plan = workspace.querySelector('[data-plan-topics]');
    if (plan) {
        const search = plan.querySelector('[data-plan-search]');
        const status = plan.querySelector('[data-plan-status]');
        const sort = plan.querySelector('[data-plan-sort]');
        const rows = [...plan.querySelectorAll('[data-topic-row]')];
        const empty = plan.querySelector('[data-plan-empty]');
        function updateTopics() {
            const filter = search.value.toLocaleLowerCase('ru').trim();
            const ordered = [...rows];
            if (sort.value === 'name') ordered.sort((a, b) => a.dataset.topicName.localeCompare(b.dataset.topicName, 'ru'));
            if (sort.value === 'due') ordered.sort((a, b) => (a.dataset.topicDue || '9999').localeCompare(b.dataset.topicDue || '9999'));
            ordered.forEach(row => {
                row.hidden = !row.textContent.toLocaleLowerCase('ru').includes(filter) || (status.value !== '' && row.dataset.topicStatus !== status.value);
                empty.before(row);
            });
            empty.hidden = ordered.some(row => !row.hidden);
        }
        search.addEventListener('input', updateTopics);
        status.addEventListener('change', updateTopics);
        sort.addEventListener('change', updateTopics);
    }
    const sheet = workspace.querySelector('[data-lesson-sheet]');
    if (sheet && !sheet.dataset.enhanced) {
        sheet.dataset.enhanced = 'true';
        const search = sheet.querySelector('[data-lesson-search]');
        const status = sheet.querySelector('[data-lesson-filter]');
        const sort = sheet.querySelector('[data-lesson-sort]');
        const selectAll = sheet.querySelector('[data-lesson-select-all]');
        const edit = sheet.querySelector('[data-edit-selected]');
        const empty = sheet.querySelector('[data-lesson-empty]');
        const rows = [...sheet.querySelectorAll('[data-lesson-row]')];
        const facets = [...sheet.querySelectorAll('[data-sheet-column]')];
        const cellValue = (row, field) => row.cells[Number(field.dataset.sheetColumn)].textContent.trim();
        for (const field of facets) {
            const values = new Set(rows.map(row => cellValue(row, field)));
            for (const value of values) field.add(new Option(value, value));
            if (values.has(field.dataset.restore)) field.value = field.dataset.restore;
            field.addEventListener('change', updateRows);
        }
        const checkbox = row => row.querySelector('input[type="checkbox"]');
        let dragged;
        sheet.addEventListener('dragstart', event => {
            if (!event.target.closest('[data-row-edit]')) return;
            dragged = event.target.closest('[data-lesson-row]');
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', dragged.dataset.position);
        });
        sheet.addEventListener('dragend', () => { dragged = null; });
        sheet.addEventListener('dragover', event => {
            if (dragged && event.target.closest('[data-lesson-row]')) event.preventDefault();
        });
        sheet.addEventListener('drop', event => {
            const target = event.target.closest('[data-lesson-row]');
            if (!dragged || !target) return;
            event.preventDefault();
            if (target === dragged) return;
            const form = document.createElement('form');
            form.method = 'post';
            form.action = sheet.querySelector('[data-row-edit]').href.replace(/\/\d+\/edit$/, '/move');
            for (const field of dragged.querySelectorAll('.sheet-comment form[data-plan-inline] input[type=hidden]')) {
                const input = field.cloneNode();
                if (field.name === 'position') input.value = target.dataset.position;
                form.append(input);
            }
            document.body.append(form);
            form.submit();
        });
        const selected = () => rows.filter(row => checkbox(row)?.checked);
        function updateSelection() {
            if (!selectAll) return;
            const visible = rows.filter(row => !row.hidden);
            const checked = visible.filter(row => checkbox(row).checked).length;
            selectAll.checked = checked > 0 && checked === visible.length;
            selectAll.indeterminate = checked > 0 && !selectAll.checked;
            selectAll.disabled = visible.length === 0;
            edit.disabled = selected().length !== 1;
        }
        function updateRows(event) {
            const query = search.value.toLocaleLowerCase('ru').trim();
            const ordered = [...rows].sort((a, b) => {
                const position = Number(a.dataset.position) - Number(b.dataset.position);
                return sort.value === 'date' ? a.dataset.date.localeCompare(b.dataset.date) || position : position;
            });
            for (const row of ordered) {
                row.hidden = !row.textContent.toLocaleLowerCase('ru').includes(query)
                    || facets.some(field => field.value && cellValue(row, field) !== field.value)
                    || (status.value !== '' && row.dataset.status !== status.value);
                if (row.hidden && checkbox(row)) checkbox(row).checked = false;
                empty.before(row);
            }
            empty.hidden = rows.some(row => !row.hidden);
            updateSelection();
            if (event) sheet.querySelector('.lesson-sheet-scroll').scrollTop = 0;
        }
        search.addEventListener('input', updateRows);
        status.addEventListener('change', updateRows);
        sort.addEventListener('change', updateRows);
        selectAll?.addEventListener('change', () => {
            for (const row of rows.filter(row => !row.hidden)) checkbox(row).checked = selectAll.checked;
        });
        sheet.addEventListener('change', updateSelection);
        if (edit) {
            edit.hidden = false;
            edit.disabled = true;
            edit.addEventListener('click', () => selected()[0]?.querySelector('[data-row-edit]').click());
        }
        updateRows();
    }
    for (const field of workspace.querySelectorAll('[data-plan-switch]')) field.addEventListener('change', event => location.assign(event.target.value));
    const options = workspace.querySelector('.view-options');
    if (options) {
        const calendar = workspace.querySelector('.calendar-week');
        options.hidden = false;
        options.addEventListener('click', event => {
            if (!event.target.dataset.mode) return;
            calendar.classList.toggle('agenda-mode', event.target.dataset.mode === 'agenda');
            for (const button of options.querySelectorAll('button')) {
                button.setAttribute('aria-pressed', String(event.target === button));
            }
        });
    }
}
// Dragging prepares an editable proposal. The existing move form performs the mutation.
let scheduledDrag = null;
let resizeEvent = false;
workspace.addEventListener('dragstart', event => {
    const link = event.target.closest('a[data-event-minutes]');
    if (!link || !event.dataTransfer) return;
    scheduledDrag = link;
    resizeEvent = Boolean(event.target.closest('[data-event-resize]'));
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', link.textContent.trim());
});
workspace.addEventListener('dragover', event => {
    if (!scheduledDrag || !event.target.closest('[data-calendar-start], [data-month-date]')) return;
    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';
});
workspace.addEventListener('drop', event => {
    const slot = event.target.closest('[data-calendar-start], [data-month-date]');
    if (!scheduledDrag || !slot) return;
    event.preventDefault();
    const url = new URL(scheduledDrag.href);
    const proposedStart = slot.dataset.calendarStart
        || slot.dataset.monthDate + scheduledDrag.dataset.eventStart.slice(10);
    if (resizeEvent && !slot.dataset.calendarStart) return;
    const start = resizeEvent ? scheduledDrag.dataset.eventStart : proposedStart;
    const end = resizeEvent ? slot.dataset.calendarStart
        : new Date(Date.parse(start + ':00Z') + Number(scheduledDrag.dataset.eventMinutes) * 60_000).toISOString().slice(0, 16);
    if (end <= start) return;
    url.searchParams.set('starts_at', start);
    url.searchParams.set('ends_at', end);
    const proposal = document.createElement('a');
    proposal.dataset.drawerLink = '';
    proposal.href = url.href;
    proposal.hidden = true;
    scheduledDrag.after(proposal);
    proposal.click();
    proposal.remove();
    scheduledDrag = null;
});
workspace.addEventListener('dragend', () => { scheduledDrag = null; });

workspace.addEventListener('keydown', event => {
    const current = event.target.closest('[data-calendar-start]');
    if (!current || !['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'].includes(event.key)) return;
    const column = current.closest('.schedule-day');
    const horizontal = event.key === 'ArrowLeft' || event.key === 'ArrowRight';
    const targetColumn = horizontal
        ? (event.key === 'ArrowLeft' ? column.previousElementSibling : column.nextElementSibling) : column;
    const slots = [...(targetColumn?.querySelectorAll('[data-calendar-start]') || [])];
    const index = [...column.querySelectorAll('[data-calendar-start]')].indexOf(current);
    const next = slots[index + (horizontal ? 0 : event.key === 'ArrowUp' ? -1 : 1)];
    if (!next) return;
    event.preventDefault();
    current.tabIndex = -1;
    next.tabIndex = 0;
    next.focus();
});
workspace.addEventListener('crm:workspace-updated', enhanceWorkspace);
enhanceWorkspace();

// Keep the first results in view on phones. A manual choice takes precedence.
if (['progress', 'homework'].includes(document.body.dataset.section) && !location.search) {
    const filters = workspace.querySelector('details.filter-drawer');
    if (filters) {
        const narrow = matchMedia('(max-width: 520px)');
        const adapt = () => { filters.open = !narrow.matches; };
        adapt();
        narrow.addEventListener('change', adapt);
        filters.querySelector('summary').addEventListener('click', () => {
            narrow.removeEventListener('change', adapt);
        }, {once: true});
    }
}

// Both full pages and fetched drawers share the same calendar controls.
document.addEventListener('change', event => {
    const field = event.target;
    if (field.matches('[data-event-kind]')) {
        const panel = field.closest('[data-drawer-page]');
        const heading = panel.closest('dialog')?.querySelector('.drawer-heading h2');
        if (heading) heading.textContent = field.value === 'personal' ? 'Новое личное дело' : panel.dataset.drawerPage;
        panel.querySelector('[data-calendar-lesson]').hidden = field.value !== 'lesson';
        panel.querySelector('[data-personal]').hidden = field.value !== 'personal';
        return;
    }
    const form = field.closest('form[data-personal]');
    if (!form) return;
    const f = form.elements;
    if (field.name === 'starts_at_date' && (f.ends_at_date.value < field.value || !f.ends_at_date.value)) {
        f.ends_at_date.value = field.value;
    }
    for (const label of form.querySelectorAll('[data-clock]')) {
        label.hidden = label.querySelector('input').disabled = f.all_day.checked;
    }
    const single = f.scope?.value === 'one';
    f.personal_repeat.disabled = single;
    const days = form.querySelector('[data-days]');
    days.hidden = f.personal_repeat.value !== 'weekdays';
    days.disabled = single || days.hidden;
    const end = form.querySelector('[data-finish]');
    end.hidden = f.personal_repeat.value === 'once';
    end.disabled = single || end.hidden;
    for (const label of end.querySelectorAll('[data-limit]')) {
        label.hidden = label.querySelector('input').disabled = label.dataset.limit !== f.finish.value;
    }
});
document.addEventListener('submit', event => {
    if (!event.target.matches('[data-personal]') || event.submitter?.value !== 'delete') return;
    const scope = event.target.elements.scope?.selectedOptions[0].textContent || 'Только это событие';
    if (!window.confirm('Удалить личное дело? ' + scope)) event.preventDefault();
}, true);
