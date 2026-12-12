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
    const calendarScroll = workspace.querySelector('[data-calendar-scroll]');
    if (calendarScroll && !calendarScroll.querySelector('.agenda-mode')) {
        const firstSlot = calendarScroll.querySelector('.schedule-slot');
        if (firstSlot) calendarScroll.scrollTop = firstSlot.getBoundingClientRect().height * 14;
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
    workspace.querySelector('[data-plan-switch]')?.addEventListener('change', event => location.assign(event.target.value));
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
    if (!scheduledDrag || !event.target.closest('[data-calendar-start]')) return;
    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';
});
workspace.addEventListener('drop', event => {
    const slot = event.target.closest('[data-calendar-start]');
    if (!scheduledDrag || !slot) return;
    event.preventDefault();
    const url = new URL(scheduledDrag.href);
    const start = resizeEvent ? scheduledDrag.dataset.eventStart : slot.dataset.calendarStart;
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
